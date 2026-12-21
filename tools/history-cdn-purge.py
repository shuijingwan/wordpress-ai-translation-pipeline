#!/usr/bin/env python3
"""P6 operator: reuse existing CDN clients for exact newly published translation group URLs."""
import fcntl, importlib.util, json, os, pathlib, subprocess, sys, time
from urllib.parse import urlsplit
b = pathlib.Path(sys.argv[1]); target = sys.argv[2]
mode = sys.argv[3] if len(sys.argv) > 3 else 'history'
assert mode in ('history', 'auto')
prefix = mode + '-cdn'
assert b.is_dir() and b.stat().st_mode & 0o777 == 0o700 and b.stat().st_uid == 0
os.umask(0o077)
lock = open(str(b / (prefix + '.lock')), 'a')
try: fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
except BlockingIOError: sys.exit(0)
def save(path, value):
    temp = path.with_suffix('.tmp'); temp.write_text(json.dumps(value, ensure_ascii=False)); os.replace(str(temp), str(path))
state_file = b / (prefix + '-state.json'); offsets = json.loads(state_file.read_text()) if state_file.exists() else {'offset': 0}
offset = offsets['offset']; receipt_path = b / (prefix + '-batch-%04d.json' % offset)
if receipt_path.exists(): receipt = json.loads(receipt_path.read_text())
else:
    args = ['/usr/local/php/bin/php','/usr/local/bin/wp','--allow-root','--path=/data/wwwroot/www.shuijingwanwq.com','--url=https://www.shuijingwanwq.com','--user=1','eval-file',str(b/'history-cdn-manifest.php'),target,str(offset),mode]
    p = subprocess.run(args, stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=True, timeout=60); data = json.loads(p.stdout.decode())
    if not data['records']:
        if data['status'] == 'completed' and offset == data['published']:
            save(b/(prefix+'-complete.json'), {'plan':data['plan'],'published':offset})
        sys.exit(0)
    if 'plan' in offsets and offsets['plan'] != data['plan']: raise RuntimeError('Unexpected history scope')
    urls = {'edgeone': [], 'cloudflare': []}
    for record in data['records']:
        for url in record['urls']:
            parsed = urlsplit(url)
            if parsed.scheme != 'https' or parsed.username or parsed.password or parsed.query or parsed.fragment: raise RuntimeError('Unexpected public URL')
            if parsed.hostname == 'www.shuijingwanwq.com': urls['edgeone'].append(url)
            elif parsed.hostname in ('en.shuijingwanwq.com','ja.shuijingwanwq.com'): urls['cloudflare'].append(url)
            else: raise RuntimeError('Unconfigured CDN host')
    providers = {}
    for provider, value in urls.items():
        exact = list(dict.fromkeys(value))
        if mode == 'auto':
            for i in range(0, len(exact), 20):
                providers[f'{provider}:{i // 20}'] = {'state': 'prepared', 'urls': exact[i:i + 20]}
        else:
            providers[provider] = {'state': 'prepared', 'urls': exact}
    receipt = {'plan':data['plan'],'offset':offset,'count':len(data['records']),'source_ids':[x['source_id'] for x in data['records']], 'providers':providers}
    save(receipt_path, receipt)
spec = importlib.util.spec_from_file_location('p6_cdn_clients', str(b/'edgeone-purge-urls.py')); cdn = importlib.util.module_from_spec(spec); spec.loader.exec_module(cdn)
for label, item in receipt['providers'].items():
    provider = label.split(':', 1)[0]
    if item['state'] == 'success' or not item['urls']: continue
    if item['state'] == 'sent': raise RuntimeError('Unconfirmed prior exact purge; inspect persistent receipt before replay')
    if provider == 'edgeone':
        secret_id,secret_key=cdn.read_secret('/etc/go-tour/edgeone.env',('TENCENTCLOUD_SECRET_ID','TENCENTCLOUD_SECRET_KEY'),exact=True); client=cdn.TencentClient(secret_id,secret_key); zone,_,_=cdn.resolve_edgeone_identity(client,'shuijingwanwq.com','www.shuijingwanwq.com')
        if item['state'] == 'prepared':
            item['state']='sent'; save(receipt_path,receipt)
            result=client.call('CreatePurgeTask',{'ZoneId':zone,'Type':'purge_url','Targets':item['urls']},mutation=True); job=result.get('JobId')
            if not isinstance(job,str) or not job or result.get('FailedList'): raise RuntimeError('EdgeOne exact purge submission failed')
            item['state']='submitted'; item['job_id']=job; save(receipt_path,receipt)
        for attempt in range(6):
            result=client.call('DescribePurgeTasks',{'ZoneId':zone,'Filters':[{'Name':'job-id','Values':[item['job_id']],'Fuzzy':False}],'Limit':100,'Offset':0}); tasks=cdn._complete_page(result,'Tasks','EdgeOne history exact URL task')
            actual=[t.get('Target') for t in tasks]
            if any(t.get('JobId')!=item['job_id'] or t.get('Type')!='purge_url' or t.get('Target') not in item['urls'] for t in tasks) or any(t.get('Status') in ('failed','canceled','timeout') for t in tasks): raise RuntimeError('EdgeOne history purge task failed or identity mismatch')
            if set(actual)==set(item['urls']) and all(t.get('Status')=='success' for t in tasks): item['state']='success'; save(receipt_path,receipt); break
            time.sleep(5)
        if item['state']!='success': print('PENDING exact EdgeOne task, next Cron will query the existing receipt'); sys.exit(0)
    else:
        token,=cdn.read_secret('/etc/go-tour/cloudflare.env',('CF_Token',)); client=cdn.CloudflareClient(token,cdn.UrllibTransport()); zone=client.resolve_zone('shuijingwanwq.com')
        item['state']='sent';save(receipt_path,receipt);client.purge_files(zone,item['urls']);item['state']='success';save(receipt_path,receipt)
    print('PASS exact '+mode+' CDN',provider,len(item['urls']))
if all(item['state']=='success' or not item['urls'] for item in receipt['providers'].values()):
    save(state_file,{'offset':offset+receipt['count'],'plan':receipt['plan'],'last_sources':receipt['source_ids']});print('PASS durable cache progress',offset+receipt['count'])
