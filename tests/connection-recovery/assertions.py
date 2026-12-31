#!/usr/bin/env python3
"""Offline connection recovery checks. No WordPress bootstrap or credentials."""
import json, sys
from pathlib import Path

ROUTES = ['first', 'edit', 'manual', 'history']
SCENARIOS = ['A1','A2-same','A2-drift','A3-same','A3-drift','A6','B1','B2','B3-same','B3-drift',
             'C1','C2','C3','C4','C5','C6','C3-group','C2-group']
ORIGINAL = {r+'.'+s for r in ROUTES for s in SCENARIOS}
ORIGINAL.update(r+'.'+s for r in ('edit','manual') for s in ('C2-target','C3-target'))
ORIGINAL.update(['history.C2-pause','history.C3-pause','history.H1','history.H2'])
ORIGINAL.update('first.D'+str(i) for i in range(1,7))
EXTRA = {'first.L'+str(i) for i in range(1,10)}
EXTRA.update(r+'.X'+str(i) for r in ROUTES for i in range(1,5))
EXTRA.update(['first.X5','first.X6','manual.X7','first.X8','first.X9','history.C4-pause','edit.C4-target','manual.C4-target'])
EXTRA.update(r+'.C4-group' for r in ROUTES)

EXTRA.update(r+'.Z1' for r in ROUTES)
EXTRA.add('first.Z2')
EXTRA.update(['history.Y1','history.Y2','history.Y3'])
TARGETED = {r+'.'+s for r in ROUTES[:3] for s in ('V4-local','V5')}
TARGETED.update(['first.V4-group','edit.V4-group','history.V7','history.V7-control','history.V8-title','history.V8-excerpt'])

def check(ok, reason):
    if not ok:
        raise ValueError(reason)

def verify(d):
    sc=d['scenario']
    data=d['events']
    def events(name):
        return [e for e in data if e['event']==name]
    def last(name):
        check(events(name),name+' never reached')
        return events(name)[-1]
    def ordered(*names):
        it=iter(data)
        for name in names:
            check(any(e['event']==name for e in it),'order '+name)
    n=d['summary']
    end=last('end')
    sends=events('mock_send')
    content=[e for e in sends if e['unit']=='content']
    boots=events('boot')
    check(d['case'] in ORIGINAL|EXTRA|TARGETED and d['case']==d['route']+'.'+sc,'unknown case')
    check(not events('probe_error') and events('worker') and boots,'execution')
    check(len({b['conn'] for b in boots})==len(boots) and all(b['reader']!=b['conn'] for b in boots),'independent connections')
    check(all(e['receipt']['state']=='sent' for e in sends),'commit before mock')
    check(all(e['receipt']['state']=='received' for e in events('after_save')),'confirmation')
    check(len(content)==n['content'] and n['consume']==sum(int(c['consumed']) for c in d['changes']),'independent counts')
    if d['case'] in TARGETED:
        units=[s['unit'] for s in sends]
        jobs=[e['job'] for e in events('worker')]
        reused=[e['unit'] for e in events('preempt') if e['result']=='reuse']
        fields=['title','excerpt','content']
        if sc.startswith('V4'):
            initial=last('initial_result')
            if sc=='V4-group':
                sibling=last('sibling')
                check(sibling['group']['de']==sibling['de']==end['group']['de'] and 'de' not in sibling['bound_group'],'added language')
                check(initial['status']=='completed' and len(jobs)==1,'new sibling prevented normal translation')
            else:
                ordered('preflight_refused','initial_result','preview','bare_result')
                check(initial['status']=='failed' and not initial['wire'] and not initial['title'] and not initial['index']
                      and not initial['proof'] and not initial['translation']['written'],'zero reservation')
                check(last('bare_result')['result']=='accepted' and initial['native_code']=='swq_article_not_reserved'
                      and last('preview')['result']=='swq_auto_review_denied' and len(set(jobs))==2,'local failure recovery')
            check(units==fields and n['consume']==0,'exact normal requests')
        elif sc=='V5':
            failed=last('second_failure')
            check(failed['status']=='failed' and failed['proof_result']=='accepted' and failed['proof']
                  and failed['classes']==['not_submitted']*3 and failed['plain']!='accepted' and failed['stale']!='accepted'
                  and failed['title']['http']==200 and failed['title']['review']==failed['approval'],'second failure reached')
            check([e['seconds'] for e in events('backoff')]==[60,180] and jobs[1:4]==[failed['native_job']]*3,'bounded backoff')
            check([p['result'] for p in events('preview')]==['accepted','accepted'],'new review refused')
            done=last('body_done')
            check(done['title']==failed['title'] and done['previous']==failed['approval']!=done['approval']
                  and done['current_receipt']['review']==done['approval'] and done['approval_job']==failed['native_job']
                  and done['current_receipt']['http']==200 and len(set(jobs))==3,'separate review and receipts')
            check([c['k'] for c in d['changes'] if int(c['consumed'])]==[done['title']['key'],done['current_receipt']['key']]
                  and units==['title','title','excerpt']+['content']*4 and reused==fields[:2]*3,'one consumption per unit')
        elif sc.startswith('V7'):
            actor=last('actor_check')
            check((actor['actor']==actor['native_actor'])==(sc=='V7-control') and actor['approval'],'actor setup')
            if sc=='V7':
                check(not events('actor_response') and n['consume']==0 and units==fields
                      and end['original_receipt']==actor['original_receipt'] and not end['translation']['id']
                      and end['status']=='blocked' and end['error']=='swq_history_job_identity'
                      and end['history']['cursor']==0 and not end['history']['published'],'actor mismatch not stopped')
                return n
            check(last('actor_response')['actor']==actor['actor'] and units==fields+['content']
                  and reused==fields[:2] and n['consume']==1,'correct retry actor')
        else:
            paused=last('paused')
            paid=last('pause_committed')
            prefix=fields[:fields.index(paid['unit'])+1]
            check(paused['status']=='paused' and paused['wire']==prefix and not paused['approval']
                  and paused['history']['cursor']==0 and not paused['translation']['id'],'pause boundary')
            check(paused['processed']==0 and last('bare_result')['status']=='running' and jobs==[paused['job_pointer']]*2
                  and len(events('bare_result'))==1,'resume once with same job')
            check(last('continued')['paid']==paid['paid'] and reused==prefix and units==fields and n['consume']==0,'reuse on resume')
        check(end['status']=='completed' and n['written'] and end['translation']['status']=='publish','publication')
        if end['history']:
            check(end['history']['cursor']==1 and end['history']['published']==[end['source']],'publish once')
        return n
    check(sends,'execution')
    check(n['consume']==len(events('consumption_committed')) or sc in ['X8','L9'],'consumption commit')
    check(n['consume']<=1,'duplicate consumption')
    def totals(c,a,w):
        check((len(content),n['consume'],n['written'])==(c,a,w),'content / consume / applied')
    if sc[0] in ('A','B','C','D','L','Y','Z') or sc in ('X1','X2','X3','X4','X5','X6','X9'):
        check([e['unit'] for e in sends]==['title','excerpt']+['content']*len(content),'unexpected extra short-field transmission')
    if sc[0]=='L' or sc=='X1':
        ordered('upgrade_seed','upgraded')
        check(all(v['version']=='2026.12.31.1' for v in last('upgrade_seed')['mu'].values()),'V1 bootstrap')
        check(last('upgraded')['mu']==d['mu'] and last('upgraded')['original_job_hash']==last('upgrade_seed')['original_job_hash'],'upgrade continuity')
    if sc[0] in 'BCD' or sc[0]=='L':
        frozen=last('frozen')
        check(frozen['original_job_hash']==end['original_job_hash'],'original job')
        if sc!='L7':
            check(end['prior']==frozen['prior'],'ordered prior unchanged')
    if sc[0]=='A' or sc in ['X1','X2','X3','X4','Z1']:
        frozen=last('frozen')
        check(any(e['unit']=='content' and e['http']==e['usage']==200 for e in events('mock_reply')),'200 with usage')
        if sc in ['A1','A6']:
            totals(1,0,True)
            check(end['original_receipt']['http']==200 and end['original_receipt']==frozen['original_receipt'],'paid success')
            if sc=='A6':
                check(last('joined')['signal']==9 and last('post_kill_readback')['http']==200 and
                      any(e['unit']=='content' and e['result']=='reuse' for e in events('preempt')),'confirmed replay')
        else:
            totals(1,0,False)
            if sc=='Z1':
                check(last('pointer_restored')['pending']==frozen['original_receipt']['key'] and
                      last('pointer_restored')['confirmed']==frozen['prior']['excerpt']['key'],'stale pointer reached')
            kill=sc.startswith('A3')
            check(last('before_save')['fault']==('kill' if kill else 'throw'),'injection')
            if kill:
                check(last('joined')['signal']==9 and last('post_kill_readback')['state']=='sent','SIGKILL')
            check(frozen['original_receipt']['state']=='sent' and (sc=='X3' or frozen['original_receipt']==end['original_receipt']),'untouched reservation')
            jobs=[e['job'] for e in events('worker')]
            check(len(jobs)==2 and (jobs[0]==jobs[1])==kill,'delivery')
            attempt=last('preempt')
            check(attempt['unit']=='content' and attempt['result']=='swq_history_api_unconfirmed','denial at transport')
            drift=not sc.endswith('same')
            check((attempt['key']!=content[0]['key'])==drift and attempt['bytes']-content[0]['bytes']==int(drift)
                  and attempt['semantic']==content[0]['semantic'] and attempt['source_digest']==content[0]['source_digest'],'strict request')
            if drift: check(last('whitespace')['before']==content[0]['request'],'one space')
    elif sc[0]=='B':
        orig=last('approved')['approval']
        check(orig and all(last(e)['approval']==orig for e in ('after_later_failure','bare_result','end')),'approval lost')
        check(last('same_approval_again')['result']!='accepted' and n['extra']==0,'re-approval')
        if sc=='B1':
            check(last('group_changed_before_dispatch')['group']['de'],'group changed')
            if d['route']=='history':
                check(last('after_dispatch')['error']=='history_review_identity_changed' and
                      last('after_dispatch')['bound_group']==last('approved')['bound_group'] and end['history']['cursor']==0,'group rebinding')
        if sc=='B2':
            check(last('changed_after_enqueue')['source_digest']!=frozen['source_digest']==last('source_restored')['source_digest'],'edit / restore')
        if sc.startswith('B3'):
            check(last('before_save')['fault']=='throw' and last('after_later_failure')['original_receipt']['review']==orig,'post-consumption crash')
            totals(2,1,False)
        else: totals(1,0,False)
    elif sc[0]=='C':
        check(last('approved')['approval'] and last('after_dispatch')['job_pointer'],'approval dispatched')
        check(len(events('identity_passed_before_cas'))==int(not sc.startswith('C2')),'actual lock boundary')
        if sc in ['C1','C5','C6']:
            totals(2,1,True)
            check(end['processed']==1,'single result')
        if sc=='C5':
            ordered('identity_passed_before_cas','overlap','contender_returned','cas_released','consumption_committed','mock_send')
            check(last('contender_returned')['processed']==0 and last('overlap')['mutex_owner']==last('worker_return')['conn'],'overlapping delivery')
        if sc=='C6':
            ordered('holder_locked','cas_released','lock_wait_observed','consumption_committed','transaction_rolled_back')
            wait=last('lock_wait_observed')
            check(int(wait['holder'])==last('holder_locked')['holder'] and int(wait['waiter'])==last('identity_passed_before_cas')['conn']
                  and last('joined')['signal']==9 and last('transaction_rolled_back')['marker_absent'],'InnoDB rollback')
        if sc.startswith(('C2','C3','C4')):
            check(last('post_worker')['edit_preserved'] and last('independent_readback')['confirmed'] and
                  last('edit_committed')['conn']!=last('worker')['conn'],'edit visible')
            if sc.startswith('C4'):
                ordered('cas_released','consumption_committed','edit_start','edit_committed','independent_readback','mock_send','after_save','post_worker')
                totals(2,1,sc=='C4-pause')
                if sc=='C4-pause':
                    check(last('pause_settled')['history']['cursor']==1,'settlement')
            else:
                totals(1,0,False)
                if sc.startswith('C3'):
                    ordered('identity_passed_before_cas','edit_start','edit_committed','independent_readback','cas_released','post_worker')
                else: ordered('edit_committed','independent_readback','worker','post_worker')
                check(last('independent_readback')['receipt']==end['original_receipt'],'receipt changed')
                if sc.endswith('pause'):
                    check(end['processed']==0 and end['history']['cursor']==0 and end['status']=='paused' and end['job_pointer']==last('after_dispatch')['job_pointer'],'paused job')
    elif sc[0] in 'DL':
        keys=[frozen['request_keys'][k] for k in ['title','excerpt']]
        check(keys==[e['key'] for e in sends[:2]] and not frozen['proof'] and frozen['group']['ja'],'legacy identity')
        first=events('preview')[0]
        check(first['prior']=={'D1':keys,'D4':keys[:1],'D5':keys[::-1],'L2':keys[:1],'L3':keys[::-1]}.get(sc,[]),'prefix')
        for x,y in zip(events('prior_input'),events('preview'),strict=True):
            check(x['input_sha']==y['input_sha'] and x['provided']==y['prior'] and x['current_job']==y['job'],'actual CLI input')
        if sc[0]=='D' and sc!='D1':
            check(first['result']=='swq_auto_review_denied','early refusal')
        if sc[0]=='L':
            check(first['result']=='accepted' and last('upgraded')['job_pointer']!=frozen['original_job'],'V1 invalid approval')
        if sc in ['D1','D3','D4','D5','L1','L2','L3','L4']:
            check(last('preview')['prior']==keys and last('preview')['result']=='accepted','actual correction')
            totals(2,1,True)
            if sc[0]=='L':
                check(last('correction_verified')['previous']==last('upgraded')['approval'],'preserved old review')
            if sc=='L4':
                check(len(events('correction_result'))==2 and sum(e['result']=='accepted' for e in events('correction_result'))==1,'concurrent reviewers')
        else:
            totals(1,int(sc=='L9'),sc=='L5')
            check(last('preview')['result']=='swq_auto_review_denied','invalid review')
            if sc=='D6': check(len(events('preview'))==2,'repeat')
    elif sc[0]=='H':
        ids=last('fifo_start')['history']['ids']
        check(len(ids)==3 and last('first_done')['history']['published']==ids[:1] and last('second_blocked')['history']['failed_item']==ids[1],'FIFO')
        check(last('second_requeued')['job_pointer']==last('paused_delivery')['job_pointer']!=last('frozen')['original_job']
              and last('paused_delivery')['processed']==0 and last('paused_delivery')['status']=='paused','in-flight')
        check(end['history']['published']==(ids[:1] if sc=='H1' else ids) and len(content)==(2 if sc=='H1' else 4),'ordered publications')
        check(end['history']['cursor']==(1 if sc=='H1' else 3),'cursor')
        check([e['phase'] for e in content]==(['fifo1','fifo2'] if sc=='H1' else ['fifo1','fifo2','fifo_retry','fifo3']),'FIFO body order')
        check(len(sends)==(6 if sc=='H1' else 10),'FIFO no extra calls')
        if sc=='H2':
            check(any(e['unit']=='content' and e['http']==429 and e['phase']=='fifo2' for e in events('mock_reply')),'explicit rejection')
    elif sc in ('Y1','Y2'):
        totals(1,0,False)
        check(end['error']=='history_review_identity_changed' and end['bound_group']==last('approved')['bound_group']
              and end['history']['cursor']==0 and end['approval']==last('approved')['approval'],'history group')
    elif sc=='Y3':
        totals(2,1,True)
        ordered('edit_committed','cas_released','paused_before_use','worker','worker','consumption_committed','mock_send')
        check(last('paused_before_use')['processed']==0 and last('paused_before_use')['status']=='paused'
              and end['history']['cursor']==1,'same job after pause')
    elif sc in ('X5','X6','Z2'):
        if sc!='X5':
            fault=last('storage_fault')
            check(fault['mode']==sc and fault['pointer_preserved'] and fault['receipt']==last('frozen')['original_receipt'],'storage failure rollback')
        totals(1,0,False)
        last('transaction_checked')
    elif sc=='X7': totals(2,0,True)
    elif sc=='X8': totals(1,1,True)
    elif sc=='X9':
        totals(1,0,False)
        check(len(events('preview'))==6 and all(e['result']=='swq_auto_review_denied' for e in events('preview')),'bad prefixes')
    else: raise ValueError('no oracle')
    return n

if __name__=='__main__':
    for filename in sys.argv[1:]:
        d=json.loads(Path(filename).read_text())
        print(d['case'],verify(d))
