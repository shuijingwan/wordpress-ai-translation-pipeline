<?php
use SWQ_Multilingual_Relations as R;
use SlyTranslate\TranslationQueue as Q;

function spawnActor($action){
    global $base,$site,$case;
    $variables=['id','kind','existing','target','task_key','keys','digests','oldkey','reviewKey','job_id','originJob','originalKeys','phase','mode','wpconn','approval'];
    $ctx=[];
    foreach($variables as $k)$ctx[$k]=$GLOBALS[$k]??null;
    file_put_contents($base.'ctx',json_encode($ctx,JSON_THROW_ON_ERROR));
    $proc=proc_open(['/input/src/php',__DIR__.'/probe-v2.php',$site,$case,$action],[0=>['pipe','r'],1=>['pipe','w'],2=>STDERR],$pipes);
    ensure(is_resource($proc),'spawn');
    stream_set_timeout($pipes[1],35);
    return [$proc,$pipes,$action];
}
function finishActor($child,$kill=false){
    [$proc,$pipes,$action]=$child;
    try {
        $output=stream_get_contents($pipes[1]);
        ensure(!stream_get_meta_data($pipes[1])['timed_out'],'child timeout');
        $status=proc_get_status($proc);
        $deadline=microtime(true)+4;
        while($status['running'] && microtime(true)<$deadline){usleep(10000);$status=proc_get_status($proc);}
        ev('joined',['action'=>$action,'exit'=>$status['exitcode'],'signal'=>$status['termsig']]);
        ensure($kill?($status['signaled'] && $status['termsig']===9):$status['exitcode']===0,'child result '.$action);
    }finally{
        foreach ($pipes as $p)fclose($p);
        if(empty($status)||$status['running'])proc_terminate($proc,9);
        proc_close($proc);
    }
}
function childAction($action){
    global $id,$existing,$target,$prefix,$oldkey,$checkdb;
    $was=rec($oldkey);
    $child=spawnActor($action);
    // Process start and EOF form the two sides of the barrier.
    finishActor($child);
    if(in_array($action,['source','target'],true)){
        $what=$action==='source'?$id:$existing;
        $ok=readRow("SELECT post_title FROM ".$prefix."posts WHERE ID=".(int)$what)['post_title']==='Parallel WP edit';
    }elseif($action==='group'){
        $ok=!empty(groupNow($id)['de']);
    }elseif($action==='pause'){
        $ok=entry()['status']==='paused';
    }else $ok=rec($oldkey)===$was;
    ev('independent_readback',['action'=>$action,'reader'=>$checkdb->thread_id,'confirmed'=>$ok,'receipt'=>rec($oldkey)]);
    ensure($ok && $was===rec($oldkey),'readback without receipt mutation');
}
function addSibling(){
    global $id;
    $prev=get_option('slytranslate_new_post');
    update_option('slytranslate_new_post','0');
    $group=pll_get_post_translations($id);
    $de=wp_insert_post(['post_title'=>'DE sibling','post_status'=>'publish','post_content'=>'DE'],true);
    ensure($de,'sibling');
    pll_set_post_language($de,'de');
    pll_save_post_translations($group+['de'=>$de]);
    update_option('slytranslate_new_post',$prev);
    ensure((int)pll_get_post($id,'de')===$de,'language edge');
}
function actor($action){
    global $base,$wpconn,$checkdb,$prefix,$id,$existing,$oldkey,$job_id,$target,$fault,$wpdb,$phase;
    $ctx=json_decode(file_get_contents($base.'ctx'),true,512,JSON_THROW_ON_ERROR);
    $owner=$ctx['wpconn']; unset($ctx['wpconn']);
    foreach($ctx as $k=>$v)$GLOBALS[$k]=$v;
    ensure($wpconn!==$owner,'independent wpdb');
    ev('child_ready',['action'=>$action,'worker_conn'=>$owner]);
    if(in_array($action,['kill','saved-kill'],true)){
        $fault=$action;
        worker();
        ensure(false,'kill window missed');
    }
    if($action==='correction'){
        fwrite(STDOUT,"READY\n");fflush(STDOUT);
        ensure(fgets(STDIN)==="GO\n",'simultaneous correction');
        $result=R::auto_resume($GLOBALS['task_key'],$target,$GLOBALS['approval']);
        ev('correction_result',['result'=>codeOf($result)]);
        return;
    }
    if($action==='competitor'){
        $lock='swq_item_'.substr(hash('sha256',$wpdb->dbname.':'.$prefix.':slytranslate_queue_job_'.$job_id.':'.$id),0,48);
        $ownerNow=(int)$wpdb->get_var("SELECT IS_USED_LOCK('$lock')");
        ensure($ownerNow===$owner,'worker owns item mutex');
        ev('overlap',['mutex_owner'=>$ownerNow,'job'=>$job_id]);
        wp_set_current_user(0);do_action(Q::WORKER_HOOK,$job_id,$id);wp_set_current_user(1);
        ev('contender_returned',['receipt'=>rec($oldkey),'processed'=>native($job_id)['processed']]);
        return;
    }
    if($action==='holder'){
        $db=$checkdb; $conn=$db->thread_id;
        $table=$prefix.'options';
        ensure($db->begin_transaction(),'holder begin');
        ensure($db->query("SELECT option_id FROM $table WHERE option_name='$oldkey' FOR UPDATE")->num_rows===1,'lock receipt');
        ensure($db->query("INSERT INTO $table(option_name,option_value,autoload) VALUES ('swq_test_rollback_marker','isolated','off')"),'rollback marker');
        ev('holder_locked',['holder'=>$conn,'worker'=>$owner]);
        fwrite(STDOUT,"LOCKED\n");fflush(STDOUT);
        $deadline=microtime(true)+15;
        $q="SELECT r.PROCESSLIST_ID as waiter,b.PROCESSLIST_ID as holder FROM performance_schema.data_lock_waits w
          JOIN performance_schema.threads r ON r.THREAD_ID=w.REQUESTING_THREAD_ID
          JOIN performance_schema.threads b ON b.THREAD_ID=w.BLOCKING_THREAD_ID
          WHERE r.PROCESSLIST_ID=$owner AND b.PROCESSLIST_ID=$conn";
        do{
            $waiting=$db->query($q)->fetch_assoc();
            if($waiting)break;
            usleep(10000);
        }while(microtime(true)<$deadline);
        ensure($waiting,'wait graph');
        ev('lock_wait_observed',$waiting);
        posix_kill(getmypid(),9);
        exit(79);
    }
    ev('edit_start',['action'=>$action,'receipt'=>rec($oldkey)]);
    if($action==='group')addSibling();
    elseif($action==='pause')ensure(R::history_run_control($target,'pause'),'pause plan');
    else{
        ensure(in_array($action,['source','target'],true),'writer role');
        $change=$action==='source'?$id:$existing;
        ensure($change>0 && wp_update_post(['ID'=>$change,'post_title'=>'Parallel WP edit'],true)===$change,'wp_update_post');
    }
    ensure((string)$wpdb->get_var('SELECT @@session.autocommit')==='1','writer autocommit');
    if(in_array($action,['source','target'],true)){
        ensure(readRow("SELECT post_title FROM ".$prefix."posts WHERE ID=".(int)$change)['post_title']==='Parallel WP edit','edit visible on second connection');
    }
    ev('edit_committed',['action'=>$action,'source'=>sourceHash($id),'group'=>groupNow($id),'translation'=>targetView(),'receipt'=>rec($oldkey)]);
}
function armRace(){
    add_filter('query',static function($sql){
        global $scenario,$crossed,$oldkey,$phase,$holder,$wpconn;
        if($phase!=='approved'||$crossed||!str_contains($sql,'/* swq reservation */'))return $sql;
        $stack=array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS),'function');
        if(!in_array('consume_retry',$stack,true)||!in_array('reserve_article',$stack,true))return $sql;
        $crossed=true;
        ev('identity_passed_before_cas',['source'=>'consume_retry > begin_attempt > reserve_article > before locks','receipt'=>rec($oldkey)]);
        $action=['C3'=>'source','C3-target'=>'target','C3-group'=>'group','C3-pause'=>'pause','Y3'=>'pause','C5'=>'competitor'][$scenario]??'';
        if($action)childAction($action);
        if($scenario==='C6'){
            $holder=spawnActor('holder');
            ensure(fgets($holder[1][1])==="LOCKED\n",'lock barrier');
        }
        ev('cas_released',['worker'=>$wpconn]);
        return $sql;
    },PHP_INT_MAX);
}
