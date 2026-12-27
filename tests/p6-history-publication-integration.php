<?php
/** Real isolated WordPress, queue, persistence, publication and receipt replay. */
require __DIR__ . '/p1-pipeline-integration.php';
require __DIR__ . '/publication-without-cdn.php';
$check_no_cdn = watch_retired_cdn( false );
$target = 'ja';
wp_clear_scheduled_hook('swq_ml_history_tick',[$target]);
delete_option('swq_ml_history_run_'.$target);
delete_option('swq_ml_history_job_'.$target);
$ids=[];
$series_p6=term('P6 '.bin2hex(random_bytes(3)).' 技術系列','series');
$series_ja=good(SWQ_Multilingual_Relations::resolve_term($series_p6,'ja','zh','P6 日本語系列 '.bin2hex(random_bytes(3))),'history series mapping');
foreach (['p6-first','p6-second','p6-third','p6-fourth'] as $label) {
    $id=source_post($label);
    wp_set_object_terms($id,[$series_p6],'series');
    wp_update_post(['ID'=>$id,'post_date'=>'1998-01-01 12:00:00','post_date_gmt'=>'1998-01-01 12:00:00','post_status'=>'publish','edit_date'=>true]);
    $ids[]=$id;
    set_series_order($series_p6,$id,count($ids),true);
}
// Limit the integration scope to our isolated controlled posts; actual WP queries and groups remain real.
add_action('pre_get_posts',static function($query)use($ids){if($query->get('lang')==='zh'&&$query->get('fields')==='ids'&&$query->get('post_type')==='post'&&$query->get('post_status')==='publish'&&is_array($query->get('orderby')))$query->set('post__in',$ids);});
$publication_available = false;
add_filter('pre_http_request',static function($pre,$args,$url)use(&$publication_available){if(wp_parse_url($url,PHP_URL_HOST)==='ja.swq-p0.test'&&'GET'===($args['method']??'GET'))return $publication_available ? ['headers'=>[],'body'=>'<html lang="ja"><head><link rel="canonical" href="'.esc_attr($url).'"></head></html>','response'=>['code'=>200,'message'=>'OK'],'cookies'=>[],'filename'=>null] : new WP_Error('http_request_failed','Simulated origin connection failure');return $pre;},PHP_INT_MAX,3);
$plan=good(SWQ_Multilingual_Relations::history_preview($target,0),'full immutable history preview');
check($plan['post_ids']===$ids,'complete ordered fixture scope');
$run=good(SWQ_Multilingual_Relations::history_run_start($target,$plan['id']),'start durable history run');
check($run['status']==='running'&&$run['next_source']===$ids[0]&&$run['native_job']['total']===1,'native single-item job, strict source order');
function p6_run_item($target,$id){$run=SWQ_Multilingual_Relations::history_run_status($target);$args=[$run['job_id'],$id];$time=wp_next_scheduled(SlyTranslate\TranslationQueue::WORKER_HOOK,$args);check((bool)$time,'real native cron event');wp_unschedule_event($time,SlyTranslate\TranslationQueue::WORKER_HOOK,$args);do_action(SlyTranslate\TranslationQueue::WORKER_HOOK,...$args);return SWQ_Multilingual_Relations::history_run_status($target);}
$run=p6_run_item($target,$ids[0]);
$first=pll_get_post($ids[0],$target);
check($run['status']==='blocked'&&$run['cursor']===0&&$run['error']['code']==='history_public_http'&&get_post_status($first)==='publish','origin failure blocks after publishing the successfully translated article');
$original_job=$run['job_id'];$original_native=SlyTranslate\TranslationQueue::get_job_status($original_job);$original_body=get_post_field('post_content',$first,'raw');$n=count($requests);
$publication_available=true;
$run=good(SWQ_Multilingual_Relations::history_run_control($target,'resume'),'resume failed publication verification from saved job');
check(count($requests)===$n&&$run['last_published']['target_id']===$first&&pll_get_post($ids[0],$target)===$first&&get_post_field('post_content',$first,'raw')===$original_body&&SlyTranslate\TranslationQueue::get_job_status($original_job)===$original_native,'publication-only recovery reuses successful native receipt and article without another model request');
if($run['status']!=='running')throw new RuntimeException('P6 first source blocked: '.json_encode($run));
check($run['cursor']===1&&$run['next_source']===$ids[1]&&$run['last_published']['source_id']===$ids[0],'first verified publication precedes second job');
$first=pll_get_post($ids[0],$target);check(get_post_status($first)==='publish'&&get_post_field('post_date_gmt',$first,'raw')===get_post_field('post_date_gmt',$ids[0],'raw'),'native publication and original date');
$run=good(SWQ_Multilingual_Relations::history_run_control($target,'pause'),'pause at durable boundary');$n=count($requests);p6_run_item($target,$ids[1]);check(count($requests)===$n&&!pll_get_post($ids[1],$target),'paused worker cannot submit model requests');
$run=good(SWQ_Multilingual_Relations::history_run_control($target,'resume'),'resume same native job');$run=p6_run_item($target,$ids[1]);check($run['cursor']===2&&$run['last_published']['source_id']===$ids[1]&&$run['next_source']===$ids[2],'ordered continuation');
$mode='429';$run=p6_run_item($target,$ids[2]);check($run['status']==='blocked'&&$run['cursor']===2&&!pll_get_post($ids[2],$target),'known rate limit stops the sequence');
$mode='ok';$run=good(SWQ_Multilingual_Relations::history_run_control($target,'resume'),'explicit bounded rate-limit recovery');$run=p6_run_item($target,$ids[2]);check($run['cursor']===3&&$run['next_source']===$ids[3],'confirmed rate limit resumes same article');
$mode='timeout';$run=p6_run_item($target,$ids[3]);check($run['status']==='blocked'&&$run['cursor']===3&&!pll_get_post($ids[3],$target),'unknown transport outcome blocks without publishing');
$mode='ok';$n=count($requests);$run=good(SWQ_Multilingual_Relations::history_run_control($target,'resume'),'reviewed retry retains prior receipt');$run=p6_run_item($target,$ids[3]);check($run['status']==='blocked'&&count($requests)===$n,'uncertain paid request cannot be silently repeated');
$check_no_cdn( 'history publication and blocked recovery' );
echo "PASS P6 durable history publication, pause, resume, uncertain request protection; zero real API calls\n";
