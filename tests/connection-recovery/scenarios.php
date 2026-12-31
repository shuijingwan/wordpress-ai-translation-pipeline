<?php
use SWQ_Multilingual_Relations as R;
use SWQ_AI_Translation_Pipeline as P;
use SlyTranslate\TranslationQueue as Q;
function worker(){
    global $id,$job_id,$target,$hist,$wire,$hits;
    $job_id=entry()['job_id']??'';
    ensure($job_id,'active worker pointer');
    $ts=wp_next_scheduled(Q::WORKER_HOOK,[$job_id,$id]);
    ensure($ts,'single worker event');
    ev('consume_cron_event',['job'=>$job_id,'source'=>$id]);
    if($hist)net_run();else auto_worker();
    ev('worker_return',['job'=>$job_id,'wire'=>$wire,'hits'=>$hits]);
}
function tick(){
    global $swqRoute,$target;
    R::history_tick($swqRoute==='first'?'ja':$target);
}
function resumeNormal($driftOn=true){
    global $hist,$target,$task_key,$phase,$drift,$mode,$fault,$keys;
    $phase='bare';$drift=$driftOn;$mode='ok';$fault='';
    $r=$hist?R::history_run_control($target,'resume'):R::auto_resume($task_key,$target);
    snap('bare_result',['result'=>codeOf($r),'drift_enabled'=>$drift]);
    if(is_wp_error($r))return;
    if(!$hist)tick();
    snap('requeued');
    $e=entry();
    if(!empty($e['job_id']) && in_array($e['status'],['running','queued'],true))worker();
    snap('after_bare');
}
function freeze(){
    global $keys,$digests,$originJob,$oldkey,$originalKeys,$originalDigests,$originalReceipts,$job_id;
    $originJob=$job_id;
    $oldkey=$keys['content'];
    $originalKeys=$keys;$originalDigests=$digests;
    foreach($keys as $field=>$key)$originalReceipts[$field]=net_hash(rawOpt($key));
    ensure(array_keys($keys)===['title','excerpt','content'],'ordered keys');
    snap('frozen',['request_keys'=>$keys,'digests'=>$digests,'row_hashes'=>$originalReceipts]);
}
function autoSeed($legacy,$unit='content'){
    global $swqRoute,$keys,$task_key,$target,$id,$phase;
    auto_start($swqRoute,$unit,'unknown');worker();auto_kept();
    $job=auto_job();$key=$keys[$unit];$row=rawOpt($key);
    ensure(auto_entry()['status']==='failed'&&$row['status']==='sent' && $row['failures'][0]['classification']==='uncertain'
        && isset($job['results'][0]['connection_failure']) && !isset($job['swq_connect_retry']),'original network failure');
    // Match the accepted auto_uncertain test's numeric fixture. Never supply a final approval, task pointer or consumption.
    $f=&$row['failures'][0];
    $f['errno']=$f['first_errno']=$f['reported_errno']=7;
    $f['direct']=true;$f['metrics']=array_fill_keys(array_keys($f['metrics']),0);
    $f['metrics']['connects']=1;unset($f);
    update_option($key,$row,false);
    if($legacy){
        unset($job['results'][0]['connection_failure']);
        $ja=wp_insert_post(['post_status'=>'publish','post_title'=>'別の記事','post_content'=>'日本語'],true);
        ensure($ja,'JA sibling');pll_set_post_language($ja,'ja');pll_save_post_translations(['zh'=>$id,'ja'=>$ja]);
    }else $job['results'][0]['connection_failure']['receipt_sha256']=net_hash($row);
    update_option('slytranslate_queue_job_'.$job['id'],$job,false);
    ensure(rawOpt($key)===$row && native($job['id'])===$job,'seed readback');
    ev('synthetic_precondition',['schema'=>$legacy?'legacy first without native proof':'native uncertain 7, connects=1',
        'job'=>$job['id'],'has_proof'=>isset($job['results'][0]['connection_failure'])]);
    if($unit==='content')freeze();
}
function autoPreview($input,$when){
    global $task_key,$target;
    $before=entry();
    $preview=R::auto_connection_review($task_key,$target,$input);
    ensure(entry()===$before,'preview read only');
    ev('preview',['when'=>$when,'result'=>codeOf($preview),'input_sha'=>net_hash($input),
        'prior'=>isset($input['prior'])?($input['prior']===''?[]:explode(',',$input['prior'])):null,
        'job'=>$before['job_id']??null,'approved_hash'=>is_wp_error($preview)?null:$preview['review_sha256']]);
    if(is_wp_error($preview))return $preview;
    return $input+['review-sha256'=>$preview['review_sha256'],'accept-possible-charge'=>true,'evidence-sha256'=>net_hash($before['failure_event'])];
}
function reviewSeed(){
    global $hist,$target,$id,$phase,$mode,$task_key,$reviewKey,$approval;
    $phase='seed';
    if($hist){
        $approval=net_review_fixture();
        $reviewKey='swq_ml_history_review_'.net_hash([$approval['plan'],$id,$target]);
        ev('synthetic_precondition',['schema'=>'nine-field historical sent / real legacy network job']);
        freeze();
        $r=P::review_history_connection($approval);
    }else{
        autoSeed(false);
        $approval=autoPreview([],'initial');ensure($approval,'initial preview');
        $r=R::auto_resume($task_key,$target,$approval);
    }
    ensure($r,'approve'); $mode='ok';$phase='approved';
    snap('approved',['input_sha'=>net_hash($approval),'result'=>codeOf($r)]);
}
function dispatchApproved(){
    global $hist,$target,$job_id;
    if($hist){$r=R::history_run_control($target,'resume');ev('history_resume',['result'=>codeOf($r)]);}
    else tick();
    $job_id=entry()['job_id']??'';
    snap('after_dispatch');
}
function runA(){
    global $swqRoute,$scenario,$hist,$mode,$phase,$drift,$fault,$job_id,$keys,$digests,$id,$oldkey,$prefix,$target;
    $phase='initial';$mode='ok';
    if($hist)net_start('ok');else auto_start($swqRoute,'content','ok');
    $job_id=entry()['job_id'];snap('queued');
    if($scenario==='A1'){worker();freeze();return;}
    $changed=str_ends_with($scenario,'-drift');
    if(str_starts_with($scenario,'A2')){
        $fault='throw';worker();$fault='';
        freeze();resumeNormal($changed);return;
    }
    $action=$scenario==='A6'?'saved-kill':'kill';
    finishActor(spawnActor($action),true);
    $before=array_values(array_filter(events(),static fn($e)=>$e['event']==='before_save'));
    ensure(count($before)===1,'terminated within chosen window');
    $keys=$before[0]['keys'];$digests=$before[0]['digests'];
    wp_cache_flush();
    $reader=fixture_db();$new=$reader->query("SELECT option_value FROM ".$prefix."options WHERE option_name='".$keys['content']."'")->fetch_row();
    $persist=maybe_unserialize($new[0]);
    ev('post_kill_readback',['reader'=>$reader->thread_id,'row_hash'=>net_hash($persist),'state'=>$persist['status'],'http'=>$persist['response']['response']['code']??null]);
    ensure($persist===rawOpt($keys['content']),'post-kill agreement');
    freeze();
    $phase='redelivery';$drift=$changed;
    tick();snap('coordinator_recovery');
    if(wp_next_scheduled(Q::WORKER_HOOK,[$job_id,$id]))worker();
    snap('after_redelivery');
}
function runB(){
    global $hist,$scenario,$phase,$mode,$id,$target,$task_key,$approval,$fault,$oldkey,$job_id;
    reviewSeed();
    if($scenario==='B1'){
        addSibling();snap('group_changed_before_dispatch');
    }
    dispatchApproved();
    if($scenario==='B2'){
        $prior=get_post($id)->post_title;
        ensure(wp_update_post(['ID'=>$id,'post_title'=>$prior.' changed'],true),'change after enqueue');
        snap('changed_after_enqueue');
    }
    if(str_starts_with($scenario,'B3'))$fault='throw';
    if($job_id && in_array(entry()['status'],['running','queued'],true))worker();
    $fault='';snap('after_later_failure');
    if($scenario==='B2'){
        ensure(wp_update_post(['ID'=>$id,'post_title'=>$prior],true),'restore transient source edit');
        snap('source_restored');
    }
    $phase='duplicate';
    if(!$hist){
        $rev=R::auto_connection_review($task_key,$target,[]);
        ev('fresh_review',['result'=>codeOf($rev)]);
    }
    $repeat=$hist?P::review_history_connection($approval):R::auto_resume($task_key,$target,$approval);
    snap('same_approval_again',['result'=>codeOf($repeat)]);
    if(is_wp_error($repeat))resumeNormal($scenario!=='B3-same');
    else{ if(!$hist) tick(); if(in_array(entry()['status'],['queued','running'],true))worker(); }
}
function runC(){
    global $scenario,$phase,$crossed,$holder,$oldkey,$job_id,$id,$prefix,$target,$existing;
    reviewSeed();dispatchApproved();
    if(str_starts_with($scenario,'C2'))childAction(explode('-',$scenario)[1]??'source');
    armRace();
    worker();
    if(isset($holder)){
        finishActor($holder,true);
        ensure(rawOpt('swq_test_rollback_marker')===null,'rollback after lock holder death');
        ev('transaction_rolled_back',['marker_absent'=>true,'receipt'=>rec($oldkey)]);
    }
    $check=null;
    if(in_array($scenario,['C2','C3','C4','C2-target','C3-target','C4-target'],true)){
        $who=str_ends_with($scenario,'-target')?$existing:$id;
        $check=readRow("SELECT post_title FROM ".$prefix."posts WHERE ID=".(int)$who)['post_title']==='Parallel WP edit';
    }elseif(str_ends_with($scenario,'-group'))$check=!empty(groupNow($id)['de']);
    elseif(str_ends_with($scenario,'-pause'))$check=entry()['status']==='paused';
    snap('post_worker',['last_check_reached'=>$crossed,'edit_preserved'=>$check]);
    if($scenario==='C4-pause'){
        ensure(entry()['status']==='paused' && entry()['cursor']===0 && native($job_id)['succeeded']===1,'in flight finished');
        ensure(R::history_run_control($target,'resume'),'publish verified draft');
        ensure(entry()['cursor']===1 && entry()['status']==='completed','resumed with no replay');
        snap('pause_settled');
    }
}

// Rebuild from the ordered synthetic transmissions and independently committed rows.
function rebuildD($label,$wrong){
    global $id,$target,$oldkey,$task_key,$originalKeys,$originalReceipts,$originalDigests,$originJob,$scenario;
    $observed=array_values(array_filter(events(),static fn($e)=>$e['event']==='mock_send' && $e['phase']==='seed'));
    ensure(array_column($observed,'unit')===['title','excerpt','content'],'actual original order');
    $e=entry();$original=native($originJob);$current=native($e['job_id']);
    ensure($original && $current && $original['id']===$originJob && $original['post_ids']===[$id] && $original['failed']===1
        && $current['id']===$e['job_id'] && $current['post_ids']===[$id] && $current['options']['auto_task']===$task_key
        && $original['options']['auto_task']===$task_key,'traceable original and current jobs');
    $frozen=array_values(array_filter(events(),static fn($e)=>$e['event']==='frozen'))[0];
    ensure(net_hash($original)===$frozen['original_job_hash'],'original job immutable');
    $order=[];$checks=[];
    foreach(['title','excerpt'] as $n=>$f){
        $key=$observed[$n]['key']; $r=rawOpt($key);
        ensure($key===$originalKeys[$f] && net_hash($r)===$originalReceipts[$f] && $r['status']==='received'
            && $r['response']['response']['code']===200 && $r['request_sha256']===$observed[$n]['request']
            && $r['post_id']===$id && $r['target']===$target && $r['plan']===hash('sha256',$task_key),'independent prior '.$f);
        $order[]=$key;$checks[]=['unit'=>$f,'key'=>$key,'request'=>$r['request_sha256'],'sha'=>net_hash($r)];
    }
    ensure(count(array_unique($order))===2 && $observed[2]['key']===$oldkey
        && net_hash(rawOpt($oldkey))===$originalReceipts['content'],'two distinct priors and original sent');
    $provided=$order;
    if($wrong)$provided=match($scenario){'D4','L2'=>[$order[0]],'D5','L3'=>array_reverse($order),default=>[]};
    $fresh=['receipt'=>$observed[2]['key'],'prior'=>implode(',',$provided)];
    if($label==='corrected'){
        $old=array_values(array_filter(events(),static fn($e)=>$e['event']==='prior_input'))[0];
        ensure($old['provided']!==$provided && count($provided)===2 && $provided===$order && $old['input_sha']!==net_hash($fresh),'actually corrected prior');
    }
    ev('prior_input',['when'=>$label,'provided'=>$provided,'input_sha'=>net_hash($fresh),'receipt'=>$fresh['receipt'],
        'ordered_verified'=>$checks,'origin_job'=>$originJob,'origin_sha'=>net_hash($original),'current_job'=>$current['id'],
        'current_sha'=>net_hash($current),'approval_original'=>$e['connection_review']['job']??null,'correct'=>$provided===$order]);
    return $fresh;
}
function tryD($input,$when){
    global $task_key,$target,$mode;
    $approval=autoPreview($input,$when);
    if(is_wp_error($approval))return false;
    $r=R::auto_resume($task_key,$target,$approval);
    snap('D_approval',['when'=>$when,'result'=>codeOf($r),'argument_sha'=>net_hash($approval)]);
    if(is_wp_error($r))return false;
    $mode='ok';dispatchApproved();
    if(entry()['status']==='queued')worker();
    snap('D_after_worker',['when'=>$when]);return true;
}
function runD(){
    global $phase,$scenario;
    $phase='seed';autoSeed(true);
    $phase='approved';
    $bad=$scenario!=='D1';
    $input=rebuildD('initial',$bad);
    tryD($input,'initial');
    if(!$bad || entry()['status']==='completed')return;
    if($scenario!=='D2'){
        $phase='correction';
        $when=$scenario==='D6'?'still_wrong':'corrected';
        $newInput=rebuildD($when,$scenario==='D6');
        tryD($newInput,$when);
    }
    if(entry()['status']==='failed')resumeNormal(false);
}
function runFIFO(){
    global $phase,$mode,$id,$target,$keys,$job_id,$oldkey,$originalKeys,$originJob;
    $ids=[];$target='ja';$phase='fifo1';$mode='ok';
    add_action('pre_get_posts',static function($q)use(&$ids){
        if($q->get('lang')==='zh' && $q->get('fields')==='ids' && $q->get('post_type')==='post' && is_array($q->get('orderby')))$q->set('post__in',$ids);
    });
    foreach([1,2,3] as $n){
        $post=wp_insert_post(['post_status'=>'publish','post_title'=>'技术文章标题 '.$n,'post_excerpt'=>'文章摘要说明',
            'post_content'=>'<!-- wp:paragraph --><p>执行命令</p><!-- /wp:paragraph -->'],true);
        ensure($post,'FIFO source');pll_set_post_language($post,'zh');$ids[]=$post;
    }
    $plan=R::history_preview($target,0);ensure($plan['post_ids']===$ids,'FIFO scope');
    $id=$ids[0];ensure(R::history_run_start($target,$plan['id']),'FIFO run');
    $job_id=entry()['job_id'];snap('fifo_start');
    $deliver=static function(){
        global $job_id,$id;
        $job_id=entry()['job_id'];$args=[$job_id,$id];$h=Q::WORKER_HOOK;
        $t=wp_next_scheduled($h,$args);ensure($t&&wp_unschedule_event($t,$h,$args),'FIFO event');do_action($h,...$args);
    };
    $deliver();snap('first_done');
    $id=$ids[1];$phase='fifo2';$mode=$GLOBALS['scenario']==='H1'?'legacy':'429';
    $deliver();freeze();snap('second_blocked');
    ensure(R::history_run_control($target,'resume'),'FIFO resume blocked');
    $job_id=entry()['job_id'];snap('second_requeued');
    ensure(R::history_run_control($target,'pause'),'FIFO pause');snap('paused');
    do_action(Q::WORKER_HOOK,$job_id,$id);snap('paused_delivery');
    ensure(R::history_run_control($target,'resume'),'FIFO resume in-flight');
    $phase='fifo_retry';$mode='ok';$deliver();snap('second_retried');
    if(entry()['cursor']===2 && entry()['status']==='running'){
        $phase='fifo3';$id=$ids[2];$deliver();snap('third_done');
    }
}
// Targeted regressions from the independent review. Use the same native events,
// synthetic title proof, loopback refusal and independent readback as the V2 cases.
function runTargeted(){
    global $scenario,$swqRoute,$task_key,$target,$phase,$mode,$keys,$id,$wire,$fail_field,$job_id;
    $phase='initial';
    if(str_starts_with($scenario,'V4')){
        auto_start($swqRoute,'title','ok');
        if($scenario==='V4-group'){
            $de=wp_insert_post(['post_title'=>'DE sibling','post_status'=>'draft'],true);
            ensure($de,'draft');pll_set_post_language($de,'de');
            pll_save_post_translations(pll_get_post_translations($id)+['de'=>$de]);
            snap('sibling',['de'=>$de]);
        }else{
            // Refuse the same pre-write check without killing a database connection.
            $reject=static function($sql){
                if(!str_contains($sql,'/* swq reservation */'))return $sql;
                ev('preflight_refused');return 'SELECT 0';
            };
            add_filter('query',$reject,PHP_INT_MAX);
        }
        worker();
        if(isset($reject))remove_filter('query',$reject,PHP_INT_MAX);
        snap('initial_result',['wire'=>$wire,'title'=>rec($keys['title']),
            'index'=>rawOpt('swq_ml_attempt_'.net_hash([$task_key,$id,$target]))]);
        if(entry()['status']==='failed'){
            auto_kept();autoPreview([],'local');resumeNormal(false);
        }
        if(entry()['status']==='completed')auto_done();
        return;
    }
    if($scenario==='V5'){
        autoSeed(false,'title');
        $old=autoPreview([],'title');ensure($old,'title preview');
        ensure(R::auto_resume($task_key,$target,$old),'approve title');tick();
        $mode='connect';$fail_field='content';$phase='body';
        worker();
        foreach([60,180] as $delay){
            ev('backoff',['seconds'=>$delay,'job'=>entry()['job_id']]);
            auto_worker($delay);
        }
        auto_kept();
        $before=entry();$title=rawOpt($keys['title']);$body=rawOpt($keys['content']);
        $proof=P::auto_connection_proof(auto_job(),[]);
        snap('second_failure',['title'=>rec($keys['title']),'proof_result'=>codeOf($proof),
            'classes'=>array_column($body['failures'],'classification'),
            'plain'=>codeOf(R::auto_resume($task_key,$target)),'stale'=>codeOf(R::auto_resume($task_key,$target,$old))]);
        ensure(entry()===$before,'denials read only');
        $next=autoPreview([],'body');
        if(is_wp_error($next))return;
        $phase='approved';$mode='ok';
        ensure(R::auto_resume($task_key,$target,$next),'approve body');
        ensure(is_wp_error(R::auto_resume($task_key,$target,$next)),'duplicate body approval');
        tick();worker();auto_done();
        $done=rawOpt($keys['content']);
        ensure($done['review']['original']===$body && rawOpt($keys['title'])===$title,'intact receipts');
        snap('body_done',['title'=>rec($keys['title']),'previous'=>net_hash(entry()['connection_review']['previous']??null)]);
        return;
    }
    if(str_starts_with($scenario,'V7')){
        reviewSeed();dispatchApproved();
        $other=wp_insert_user(['user_login'=>'fixture_other','user_pass'=>wp_generate_password(),'role'=>'administrator']);
        ensure($other,'second administrator');
        $job=native($job_id);
        if($scenario==='V7'){
            $job['user_id']=$other;
            ensure(update_option('slytranslate_queue_job_'.$job_id,$job,false),'change retry actor');
        }
        snap('actor_check',['actor'=>entry()['actor'],'native_actor'=>native($job_id)['user_id']]);
        add_filter('http_response',static function($r,$args,$url){
            if($url===NET_ENDPOINT)ev('actor_response',['actor'=>get_current_user_id()]);
            return $r;
        },PHP_INT_MAX,3);
        worker();tick();return;
    }
    $unit=explode('-',$scenario)[1];
    net_start('ok');
    $pause=static function($r,$args,$url)use($unit){
        global $keys,$target;
        if($url===NET_ENDPOINT && fieldOf($args['body'])===$unit){
            ensure(rec($keys[$unit])['http']===200,'durable success');
            ensure(R::history_run_control($target,'pause'),'pause between fields');
            snap('pause_committed',['unit'=>$unit,'paid'=>rec($keys[$unit])]);
        }
        return $r;
    };
    add_filter('http_response',$pause,PHP_INT_MAX,3);
    worker();remove_filter('http_response',$pause,PHP_INT_MAX);
    snap('paused',['wire'=>$wire]);
    resumeNormal(false);
    ev('continued',['paid'=>rec($keys[$unit])]);
}
function executeCase(){
    global $scenario,$swqRoute,$hist,$phase,$target,$id,$task_key,$fault,$job_id;
    if(!$hist){
        update_option('slytranslate_translate_terms','0');update_option('swq_ml_auto_coordinator','ja');
        update_option('swq_ml_history_notice_email',(new ReflectionClass(R::class))->getConstant('HISTORY_NOTICE_SMTP_ADDRESS'));
    }
    match($scenario[0]){'A'=>runA(),'B'=>runB(),'C'=>runC(),'D'=>runD(),'H'=>runFIFO(),'L'=>runLegacy(),'X','Z'=>runExtra(),'Y'=>runHistoryChange(),'V'=>runTargeted()};
    $phase='final';snap('end');
    foreach(events() as $e)ensure($e['event']!=='probe_error','nested error');
}
