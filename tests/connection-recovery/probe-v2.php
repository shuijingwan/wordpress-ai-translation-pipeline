<?php
use SWQ_Multilingual_Relations as R;
use SWQ_AI_Translation_Pipeline as P;
use SlyTranslate\TranslationQueue as Queue;
fixture_require(in_array($argv[1],['/tmp/wp-cases','/tmp/wp-v1'],true) && preg_match('/^(first|edit|manual|history)\.[A-Z][0-9](-[a-z]+)?$/D',$argv[2]),'scenario');
[$site,$case,$role]=array_slice($argv,1,3);
[$swqRoute,$scenario]=explode('.',$case,2);
$hist=$swqRoute==='history';
$prefix=getenv('SWQ_PREFIX');
$base='/tmp/'.$prefix;
$phase='init';
$drift=false;
$fault='';
$crossed=false;
$reviewKey='';
$oldkey='';
$originJob='';
$originalKeys=[];
$originalDigests=[];
$originalReceipts=[];
$existing=0;
$target=$hist?'ja':'en';
$kind=$swqRoute;
$task_key='';
$job_id='';
$checkdb=fixture_db();
function ev($name,$fields=[]){
    global $base,$phase,$role,$wpconn;
    file_put_contents($base.'events',json_encode(['event'=>$name,'phase'=>$phase,'role'=>$role,'pid'=>getmypid(),
        'conn'=>$wpconn??0,'mono_ns'=>hrtime(true)]+$fields,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n",FILE_APPEND|LOCK_EX);
}
function ensure($ok,$label){
    if(!$ok || is_wp_error($ok)){ ev('probe_error',['reason'=>$label,'code'=>is_wp_error($ok)?$ok->get_error_code():null]); throw new RuntimeException($label); }
}
function events(){
    global $base;
    return array_map(static fn($s)=>json_decode($s,true,512,JSON_THROW_ON_ERROR),file($base.'events',FILE_IGNORE_NEW_LINES));
}
function readRow($sql){
    global $checkdb;
    $q=$checkdb->query($sql);
    ensure($q!==false,'independent SELECT');
    return $q->fetch_assoc();
}
function rawOpt($key){
    global $checkdb,$prefix;
    if(!$key) return null;
    $sql="SELECT option_value FROM ".$prefix."options WHERE option_name='".$checkdb->real_escape_string($key)."'";
    $r=readRow($sql);
    return $r?maybe_unserialize($r['option_value']):null;
}
function entry(){
    global $hist,$target,$task_key;
    return $hist?rawOpt('swq_ml_history_run_'.$target):(rawOpt($task_key)['targets'][$target]??[]);
}
function native($job){
    return $job?rawOpt('slytranslate_queue_job_'.$job):null;
}
function codeOf($r){return is_wp_error($r)?$r->get_error_code():'accepted';}
function rec($key){
    $r=rawOpt($key);
    if(!$r) return null;
    return ['key'=>$key,'sha'=>net_hash($r),'state'=>$r['status'],'request'=>$r['request_sha256']??null,
        'attempt'=>$r['attempt']??null,'http'=>$r['response']['response']['code']??null,
        'review'=>$r['review']['review_sha256']??null,'consumer'=>$r['review']['job']??null,
        'failure'=>$r['failures'][0]['classification']??null];
}
function sourceHash($post){
    global $prefix;
    return net_hash(readRow("SELECT ID,post_status,post_title,post_excerpt,post_content,post_date,post_date_gmt FROM ".$prefix."posts WHERE ID=".(int)$post));
}
function groupNow($post){
    global $prefix;
    $g=readRow("SELECT tt.description d FROM ".$prefix."term_relationships rel JOIN ".$prefix."term_taxonomy tt ON tt.term_taxonomy_id=rel.term_taxonomy_id WHERE rel.object_id=".(int)$post." AND tt.taxonomy='post_translations'");
    return $g?maybe_unserialize($g['d']):[];
}
function targetView(){
    global $id,$existing,$target,$prefix;
    $g=groupNow($id);
    $tid=(int)($g[$target]??$existing);
    if(!$tid) return ['id'=>0,'written'=>false];
    $r=readRow("SELECT post_title,post_content,post_status FROM ".$prefix."posts WHERE ID=$tid");
    return ['id'=>$tid,'status'=>$r['post_status'],'written'=>$r['post_content']!=='Keep me',
        'title_sha'=>hash('sha256',$r['post_title']),'body_sha'=>hash('sha256',$r['post_content'])];
}
function snap($name,$extra=[]){
    global $hist,$id,$task_key,$oldkey,$originJob,$originalKeys,$reviewKey,$keys,$job_id,$target;
    $e=entry(); $j=$e['job_id']??''; $job=native($j?:$job_id);
    $approval=$hist?rawOpt($reviewKey):($e['connection_review']??null);
    $x=$job['results'][0]??[];
    $prior=[];
    foreach(['title','excerpt'] as $f) if(isset($originalKeys[$f])) $prior[$f]=rec($originalKeys[$f]);
    ev($name,$extra+['source'=>$id,'target'=>$target,'task'=>$hist?$e['plan']:$task_key,'status'=>$e['status']??'',
        'error'=>$hist?($e['error']['code']??''):($e['error']??''),'event_id'=>$e['failure_event']['event_id']??$e['error']['event_id']??null,
        'job_pointer'=>$j,'native_job'=>$job['id']??null,'native_state'=>$job['status']??null,'processed'=>$job['processed']??null,
        'native_code'=>$x['error_code']??'','proof'=>isset($x['connection_failure']),'job_hash'=>$job?net_hash($job):null,
        'original_job'=>$originJob,'original_job_hash'=>$originJob?net_hash(native($originJob)):null,
        'approval'=>$approval?net_hash($approval):null,'approval_job'=>$approval['job']??null,'approved_prior'=>$approval['prior']??null,
        'source_digest'=>sourceHash($id),'group'=>groupNow($id),'bound_group'=>$e['source_group']??null,
        'approval_binds_group_field'=>isset($approval['source_group']),'original_receipt'=>rec($oldkey),
        'current_receipt'=>rec($keys['content']??''),'prior'=>$prior,'translation'=>targetView(),
        'history'=>$hist?['ids'=>$e['ids'],'cursor'=>$e['cursor'],'published'=>array_keys($e['published']),
          'reused'=>array_keys($e['reused']),'failed_item'=>$e['error']['source_id']??null,'retry_id'=>$e['retry_source_id']??null,
          'fifo_until'=>$e['fifo_until']??null,'source_hash'=>$e['source_hash']??null,'approval_key'=>$reviewKey]:null]);
}
function fieldOf($body){
    $m=json_decode($body,true,512,JSON_THROW_ON_ERROR)['messages'][0]['content'];
    if(is_array($m)) $m=implode('',array_column($m,'text'));
    return str_contains($m,'SWQTRANSLATIONTAILGUARDEND')?'content':(str_contains($m,'文章摘要说明')?'excerpt':'title');
}
// Registered after the formal request guard, before the unchanged offline transport.
function transportWitness($pre,$args,$url){
    global $invoke,$role,$scenario,$oldkey,$phase,$crossed,$job_id,$id;
    if(!defined('NET_ENDPOINT') || $url!==NET_ENDPOINT || $args['method']!=='POST')return $pre;
    $body=$args['body']; $unit=fieldOf($body);
    $key=$invoke('history_receipt_key',$args);
    $r=rec($key);
    $data=['unit'=>$unit,'key'=>$key,'request'=>hash('sha256',$body),'semantic'=>net_hash(json_decode($body,true,512,JSON_THROW_ON_ERROR)),
        'bytes'=>strlen($body),'source_digest'=>sourceHash($id),'job'=>$job_id?: (entry()['job_id']??''),'receipt'=>$r];
    if($pre!==false){
        ev('preempt',$data+['result'=>is_wp_error($pre)?$pre->get_error_code():'reuse']);
        return $pre;
    }
    ensure($r && $r['state']==='sent','reservation before mock');
    if($unit==='content' && $r['review']){
        ev('consumption_committed',['receipt'=>$r]);
        if(str_starts_with($scenario,'C4') && $phase==='approved' && $crossed){
            childAction(explode('-',$scenario)[1]??'source');
        }
    }
    ev('mock_send',$data+['send_source_digest'=>sourceHash($id)]);
    return $pre;
}
$GLOBALS['wp_filter']['wp_loaded'][PHP_INT_MAX][]=['function'=>static function(){
    add_filter('pre_http_request','transportWitness',PHP_INT_MAX,3);
},'accepted_args'=>0];
// wp-load.php and the mock endpoint remain exactly as supplied by the candidate.
$argv=[$argv[0],$site]; $argc=2;
require '/input/tests/translation-network-fixture.php';
$wpconn=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
$mu=[];
foreach([P::class,R::class] as $cl){
    $path=(new ReflectionClass($cl))->getFileName();
    $mu[basename($path)]=['sha256'=>hash_file('sha256',$path),'version'=>get_file_data($path,['v'=>'Version'])['v']];
}
ensure($mu===json_decode(file_get_contents($role==='legacy'?'/input/extension/v1.json':'/input/extension/mu.json'),true),'candidate runtime');
ensure($wpdb->prefix===$prefix && current_user_can('manage_options') && Queue::get_transport()==='wp_cron'
    && has_action(Queue::WORKER_HOOK,[P::class,'process_queued_translation'])===10,'clone / actor / worker');
ev('boot',['reader'=>$checkdb->thread_id,'mu'=>net_hash($mu),'prefix'=>$prefix]);
require '/input/tests/auto-functions.php';
if($hist && $scenario[0]!=='H') require '/input/tests/history-functions.php';
require __DIR__.'/actors.php';
require __DIR__.'/scenarios.php';
add_filter('http_request_args',static function($a,$url){
    global $drift;
    if($url===NET_ENDPOINT && $a['method']==='POST' && fieldOf($a['body'])==='content' && $drift){
        $orig=$a['body']; $a['body'].=' ';
        ensure(json_decode($orig,true)===json_decode($a['body'],true),'JSON equality');
        ev('whitespace',['before'=>hash('sha256',$orig),'after'=>hash('sha256',$a['body']),'delta'=>1]);
    }
    return $a;
},PHP_INT_MAX,2);
add_filter('http_response',static function($reply,$args,$url){
    global $fault,$keys,$digests;
    if($url!==NET_ENDPOINT)return $reply;
    $unit=fieldOf($args['body']); $k=$keys[$unit];
    $status=wp_remote_retrieve_response_code($reply);
    $usage=json_decode(wp_remote_retrieve_body($reply),true)['usage']['total_tokens']??null;
    $wire=$GLOBALS['wire'];
    ensure(end($wire)===$unit,'actual fixture wire');
    ev('mock_reply',['unit'=>$unit,'key'=>$k,'http'=>$status,'usage'=>$usage,'receipt'=>rec($k),'wire_position'=>count($wire)]);
    if($unit==='content' && $fault){
        ensure($status===200 && $usage===200 && rec($k)['state']==='sent','HTTP window');
        ev('before_save',['fault'=>$fault,'keys'=>$keys,'digests'=>$digests,'receipt'=>rec($k)]);
        if($fault==='throw')throw new RuntimeException('isolated response hook exception');
        if($fault==='kill')posix_kill(getmypid(),9);
    }
    return $reply;
},PHP_INT_MIN,3);
add_filter('http_response',static function($reply,$args,$url){
    global $keys,$fault;
    if($url===NET_ENDPOINT){
        $unit=fieldOf($args['body']); $r=rec($keys[$unit]);
        ev('after_save',['unit'=>$unit,'receipt'=>$r]);
        if($unit==='content' && $fault==='saved-kill'){
            ensure($r['state']==='received' && $r['http']===200,'after-save stop');
            posix_kill(getmypid(),9);
        }
    }
    return $reply;
},PHP_INT_MAX,3);
add_action(Queue::WORKER_HOOK,static function($job,$post){
    global $job_id;
    $job_id=$job;
    ev('worker',['job'=>$job,'source'=>$post]);
},1,2);
require __DIR__.'/upgrades.php';
if($role==='legacy'){ seedUpgrade();exit; }
if($role!=='main'){ actor($role); exit; }
executeCase();
$all=events();
$changes=$checkdb->query("SELECT * FROM ".$prefix."changes ORDER BY seq")->fetch_all(MYSQLI_ASSOC);
$sends=array_values(array_filter($all,static fn($e)=>$e['event']==='mock_send' && $e['unit']==='content'));
$extra=array_values(array_filter($sends,static fn($s)=>in_array($s['phase'],['bare','redelivery','duplicate','correction'],true)));
$summary=['content'=>count($sends),'extra'=>count($extra),'consume'=>array_sum(array_column($changes,'consumed')),
    'written'=>targetView()['written'],'final'=>entry()['status']??null];
fixture_result(['route'=>$swqRoute]+compact('case','scenario','prefix','mu','summary','changes')+['events'=>$all]);
