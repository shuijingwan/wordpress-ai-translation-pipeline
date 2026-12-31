<?php
use SWQ_Multilingual_Relations as R;
use SWQ_AI_Translation_Pipeline as P;
use SlyTranslate\TranslationQueue as Q;

// Run in a separate process with the pinned V1 MU files on this case's own tables.
function seedUpgrade(){
    global $base,$scenario,$hist,$phase,$swqRoute,$mode,$fault,$job_id,$mu;
    if(!$hist){
        update_option('slytranslate_translate_terms','0');
        update_option('swq_ml_auto_coordinator','ja');
        update_option('swq_ml_history_notice_email',(new ReflectionClass(R::class))->getConstant('HISTORY_NOTICE_SMTP_ADDRESS'));
    }
    $phase='seed';
    if($scenario==='X1'){
        $mode='ok';
        if($hist)net_start('ok');else auto_start($swqRoute,'content','ok');
        $fault='throw';worker();$fault='';freeze();
    }else{
        autoSeed(true);
        $phase='approved';
        $input=rebuildD('initial',true);
        ensure(tryD($input,'initial') && entry()['status']==='failed','V1 accepted bad prefix');
        ensure(entry()['job_id']!==$GLOBALS['originJob'] && !isset(rawOpt($GLOBALS['oldkey'])['review']),'old pointer');
    }
    snap('upgrade_seed',['mu'=>$mu]);
    $ctx=[];
    foreach(['id','existing','target','task_key','job_id','keys','digests','originJob','oldkey',
        'originalKeys','originalDigests','originalReceipts','fail_field','wire','hits'] as $name)$ctx[$name]=$GLOBALS[$name]??null;
    file_put_contents($base.'upgrade',json_encode($ctx,JSON_THROW_ON_ERROR));
}
function loadUpgrade(){
    global $base,$mu;
    foreach(json_decode(file_get_contents($base.'upgrade'),true,512,JSON_THROW_ON_ERROR) as $k=>$v)$GLOBALS[$k]=$v;
    $previous=array_values(array_filter(events(),static fn($e)=>$e['event']==='upgrade_seed'))[0];
    ensure(entry()['job_id']===$previous['job_pointer'] && $previous['mu']!==$mu &&
        $previous['original_receipt']===rec($GLOBALS['oldkey']),'V1 database carried forward');
    snap('upgraded',['mu'=>$mu]);
}
function runLegacy(){
    global $scenario,$phase,$target,$task_key,$originalKeys,$originJob,$oldkey,$id,$mode,$base,$approval;
    loadUpgrade();
    $phase='correction';
    $input=rebuildD('corrected',false);
    $saved=entry()['connection_review'];
    if($scenario==='L5'){
        $partial=wp_insert_post(['post_status'=>'draft','post_title'=>'Partial'],true);
        ensure($partial,'partial');pll_set_post_language($partial,$target);
        pll_save_post_translations(pll_get_post_translations($id)+[$target=>$partial]);
    }
    if($scenario==='L6'){
        $additional=rawOpt($oldkey);
        $additional['attempt']=wp_generate_uuid4();
        ensure(add_option('swq_ml_auto_api_'.net_hash('later'),$additional,'',false),'later reservation');
    }
    if($scenario==='L7'){
        $key=$originalKeys['title'];$row=rawOpt($key);
        $row['response']['response']['code']=503;
        ensure(update_option($key,$row,false),'expired prior');
    }
    if($scenario==='L8')ensure(wp_update_post(['ID'=>$id,'post_title'=>'Changed after approval'],true),'legacy change');
    if($scenario==='L9'){
        $r=rawOpt($oldkey);$r['review']=['consumed_at'=>gmdate('c')];
        ensure(update_option($oldkey,$r,false),'already spent');
    }
    $before=targetView();
    $approval=autoPreview($input,'corrected');
    if((int)$scenario[1]>=5){
        ensure(targetView()===$before && is_wp_error($approval) && entry()['connection_review']===$saved,'unsafe correction refused');
        return;
    }
    ensure($approval,'correction offered');
    if($scenario==='L4'){
        $actor=spawnActor('correction');
        ensure(fgets($actor[1][1])==="READY\n",'two reviewers ready');
        fwrite($actor[1][0],"GO\n");fflush($actor[1][0]);
    }
    $winner=R::auto_resume($task_key,$target,$approval);
    ev('correction_result',['result'=>codeOf($winner)]);
    if(isset($actor))finishActor($actor);
    $accepted=array_filter(events(),static fn($e)=>$e['event']==='correction_result' && $e['result']==='accepted');
    ensure(count($accepted)===1 && entry()['connection_review']['supersedes']===$saved,'unique correction with history');
    ensure(is_wp_error(R::auto_resume($task_key,$target,$approval)),'duplicate before delivery');
    $mode='ok';dispatchApproved();worker();
    ensure(entry()['status']==='completed' && is_wp_error(R::auto_resume($task_key,$target,$approval))
        && is_wp_error(R::auto_connection_review($task_key,$target,$input)),'post-consumption repeat');
    ev('correction_verified',['previous'=>net_hash($saved),'original_job'=>$originJob]);
}
function runExtra(){
    global $swqRoute,$scenario,$hist,$phase,$mode,$fault,$id,$oldkey,$keys,$target,$prefix,$wpdb,$checkdb,$task_key,$job_id,$existing;
    if($scenario==='X1'){
        loadUpgrade();resumeNormal(true);return;
    }
    if(in_array($scenario,['X2','X3','X4','X7','Z1'],true)){
        $phase='initial';$mode='ok';
        if($hist)net_start('ok');else auto_start($swqRoute,'content','ok');
        if($scenario==='Z1'){
            // Preserve the real pointer at the previous confirmed unit, before the new attempt.
            add_filter('http_response',static function($reply,$args,$url){
                global $keys,$previousIndex;
                if($url===NET_ENDPOINT && fieldOf($args['body'])==='excerpt'){
                    $row=rawOpt($keys['excerpt']);
                    $previousIndex=rawOpt($row['owner']['index']);
                }
                return $reply;
            },PHP_INT_MAX,3);
        }
        $fault='throw';worker();$fault='';freeze();
        $index=rawOpt($oldkey)['owner']['index'];
        $pointer=rawOpt($index);
        ensure($pointer['receipt']===$oldkey,'pointer');
        if($scenario==='X7'){
            $phase='independent';
            update_option('slytranslate_new_post','0');
            ensure(wp_update_post(['ID'=>$id,'post_title'=>'全新中文标题','post_content'=>'<!-- wp:paragraph --><p>新命令</p><!-- /wp:paragraph -->'],true),'independent edit');
            $task=$task_key;
            $new=P::translate_bulk(['post_ids'=>[$id],'source_language'=>'zh','target_language'=>$target,
                'background'=>true,'overwrite'=>true,'model_slug'=>NET_MODEL]);
            ensure($new,'new task');
            $task_key=$new['tasks'][$id]['task_key'];
            ensure($task_key!==$task,'independent key');tick();worker();
            ensure(rawOpt($index)===$pointer && entry()['status']==='completed','old preserved new succeeded');
            return;
        }
        if($scenario==='Z1'){
            $earlier=$GLOBALS['previousIndex'];
            ensure($earlier['receipt']===$keys['excerpt'] && rawOpt($earlier['receipt'])['status']==='received','confirmed earlier pointer');
            ensure(update_option($index,$earlier,false) && rawOpt($index)===$earlier,'stale but well-formed pointer');
            ev('pointer_restored',['confirmed'=>$earlier['receipt'],'pending'=>$oldkey]);
        }
        if($scenario==='X2')ensure(delete_option($index),'missing index');
        if($scenario==='X3')ensure(delete_option($oldkey),'missing receipt');
        if($scenario==='X4')ensure(update_option($index,['attempt'=>'broken']+$pointer,false),'diverged index');
        resumeNormal(true);return;
    }
    if($scenario==='X8'){
        $phase='seed';auto_start('first','title','unknown');worker();
        $job=auto_job();$key=$keys['title'];$row=rawOpt($key);
        $f=&$row['failures'][0];$f['errno']=$f['first_errno']=$f['reported_errno']=7;
        $f['direct']=true;$f['metrics']=array_fill_keys(array_keys($f['metrics']),0);$f['metrics']['connects']=1;
        unset($f);$job['results'][0]['connection_failure']['receipt_sha256']=net_hash($row);
        update_option($key,$row,false);update_option('slytranslate_queue_job_'.$job['id'],$job,false);
        ensure(tryD(['prior'=>'','receipt'=>$key],'none') && entry()['status']==='completed','valid empty prefix');return;
    }
    if($scenario==='X9'){
        $phase='seed';autoSeed(true);
        $invalid=[[$keys['title'],$keys['title']],[$keys['content']],['swq_ml_auto_api_'.net_hash('foreign')]];
        foreach(['target'=>'de','plan'=>net_hash('other-task'),'object_kind'=>'term'] as $field=>$value){
            $other='swq_ml_auto_api_'.net_hash($field);
            ensure(add_option($other,[$field=>$value]+rawOpt($keys['title']),'',false),'unrelated success');
            $invalid[]=[$other,$keys['excerpt']];
        }
        foreach($invalid as $wrong){
            ensure(is_wp_error(autoPreview(['prior'=>implode(',',$wrong),'receipt'=>$oldkey],'invalid')),'invalid prior');
        }
        return;
    }
    reviewSeed();dispatchApproved();
    $index=rawOpt($oldkey)['owner']['index'];
    $pointer=rawOpt($index);
    if($scenario==='X5'){
        add_filter('query',static function($sql)use($wpdb){
            if(str_contains($sql,'/* swq reservation */')){
                $db=$wpdb->dbh;
                ensure($db->begin_transaction() && $db->query("INSERT INTO {$wpdb->options}(option_name,option_value,autoload) VALUES ('swq_caller','open','off')"),'caller transaction');
            }
            return $sql;
        });
        worker();
        ensure(rawOpt('swq_caller')===null && $wpdb->get_var("SELECT option_value FROM {$wpdb->options} WHERE option_name='swq_caller'")==='open','caller still open');
        $wpdb->dbh->rollback();
    }else{
        $change=$scenario==='Z2' ? "IF NEW.option_name='$index' THEN SET @swq_fault_seen=1; SET NEW.option_value='damaged'; END IF;"
            : "IF NEW.option_name='$oldkey' THEN SET @swq_fault_seen=1; SET NEW.option_value=OLD.option_value; END IF;";
        $checkdb->query("CREATE TRIGGER ".$prefix."deny BEFORE UPDATE ON ".$prefix."options FOR EACH ROW BEGIN $change END");
        worker();
        ensure((int)$wpdb->get_var('SELECT @swq_fault_seen')===1,'actual database trigger reached');
        ev('storage_fault',['mode'=>$scenario,'pointer_preserved'=>rawOpt($index)===$pointer,'receipt'=>rec($oldkey)]);
    }
    ensure(rawOpt($index)===$pointer && empty(rawOpt($oldkey)['review']),'reservation rolled back');
    ev('transaction_checked',['caller'=>$scenario==='X5','index'=>net_hash($pointer)]);
}

function runHistoryChange(){
    global $scenario,$id,$target,$phase,$job_id,$oldkey;
    if($scenario==='Y3'){
        reviewSeed();dispatchApproved();$original=$job_id;
        armRace();worker();
        ensure(entry()['status']==='paused' && native($job_id)['processed']===0 && !rec($oldkey)['review'],'pause won');
        snap('paused_before_use');
        do_action(Q::WORKER_HOOK,$job_id,$id);
        ensure(native($job_id)['processed']===0,'paused replay');
        $phase='continued';
        ensure(R::history_run_control($target,'resume'),'continue approved worker');
        ensure(entry()['job_id']===$original,'same job');
        worker();
        ensure(entry()['cursor']===1 && entry()['status']==='completed','settle once');
        return;
    }
    add_action('pre_get_posts',static function($query){
        static $added=false;
        if(!$added && $query->get('lang')==='zh' && $query->get('fields')==='ids' && $query->get('post_type')==='post' && is_array($query->get('orderby'))){
            $added=true;
            addSibling();
        }
    },1);
    reviewSeed();
    $start=entry()['source_group'];
    ensure(isset($start['de']) && wp_delete_post($start['de'],true),'remove previous member');
    if($scenario==='Y2')addSibling();
    $live=R::group('post',$id);
    ensure(!is_wp_error($live) && ($live['de']??null)!==$start['de'] && isset($live['de'])===($scenario==='Y2'),'changed membership');
    snap('group_replaced');
    dispatchApproved();
    ensure(entry()['status']==='blocked' && entry()['source_group']===$start && entry()['cursor']===0,'pinned group');
}
