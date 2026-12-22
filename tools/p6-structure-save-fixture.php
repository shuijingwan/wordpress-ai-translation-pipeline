<?php
/** Exercise every accepted local candidate through real WordPress post APIs.
 * This script can only write to an explicitly marked disposable loopback fixture.
 * No model transport, production mutation, or real mail is permitted.
 */
if ( PHP_SAPI !== 'cli' || $argc !== 3 ) { throw new RuntimeException( 'Usage: php p6-structure-save-fixture.php <disposable WP> <private audit dir>' ); }
umask(0077);
$root = realpath($argv[1]); $work = realpath($argv[2]); $local = realpath(__DIR__ . '/../tmp');
if (!$root || !$work || !str_starts_with($root, $local . '/') || !str_starts_with($work, $local . '/') || !is_file($root . '/.swq-p0-test-fixture')) { throw new RuntimeException('Refusing non-fixture paths'); }
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/'; $_SERVER['REQUEST_METHOD'] = 'GET'; define('WP_ADMIN',true);
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = ['function'=>static fn()=>new WP_Error('fixture_network_blocked'),'accepted_args'=>0];
require $root . '/wp-load.php';
if ('local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || !str_starts_with(DB_HOST, '127.0.0.1:') || !WP_HTTP_BLOCK_EXTERNAL || !DISABLE_WP_CRON) { throw new RuntimeException('Refusing non-isolated database or uncontrolled Cron'); }
wp_set_current_user(1);
$http = 0; $model = 0; $mail = 0;
add_filter('pre_http_request', static function($pre,$args,$url) use (&$http,&$model) { ++$http; if (str_contains($url,'chat/completions') || str_contains($url,'openai-api.')) ++$model; return new WP_Error('fixture_network_blocked'); }, PHP_INT_MAX,3);
add_filter('pre_wp_mail', static function() use (&$mail) { ++$mail; return true; }, PHP_INT_MAX);
function p6_fixture_ok($value) { if (is_wp_error($value) || false === $value) throw new RuntimeException('WordPress fixture API rejected the operation.'); return $value; }
function p6_fixture_json(string $line): array { return json_decode($line,true,512,JSON_THROW_ON_ERROR); }
function p6_fixture_emit($file,array $row):void { fwrite($file,json_encode($row,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n"); }
function p6_fixture_body(int $id):string { return (string)get_post_field('post_content',$id,'raw'); }
function p6_fixture_state(int $id):array {
	$post=get_post($id); $terms=[];
	foreach(get_object_taxonomies('post') as $taxonomy) { $ids=wp_get_object_terms($id,$taxonomy,['fields'=>'ids','lang'=>'']); if(is_wp_error($ids))throw new RuntimeException('Term lookup failed'); sort($ids);$terms[$taxonomy]=$ids; }
	$meta=[];foreach(['_thumbnail_id','_yoast_wpseo_title','_yoast_wpseo_metadesc','_yoast_wpseo_primary_category'] as $key) $meta[$key]=get_post_meta($id,$key,true);
	foreach($terms['series']??[] as $series_id){$key=apply_filters('orgseries_part_key',SERIES_PART_KEY,$series_id);$meta[$key]=get_post_meta($id,$key,true);}
	return ['title'=>$post->post_title,'excerpt'=>$post->post_excerpt,'date'=>$post->post_date,'date_gmt'=>$post->post_date_gmt,'slug'=>$post->post_name,'status'=>$post->post_status,'author'=>$post->post_author,'language'=>pll_get_post_language($id),'group'=>pll_get_post_translations($id),'terms'=>$terms,'meta'=>$meta];
}
function p6_fixture_apply(int $id,string $expected,string $new):string {
	return p6_fixture_ok(SWQ_Multilingual_Relations::locked(static fn()=>p6_fixture_apply_locked($id,$expected,$new)));
}
function p6_fixture_apply_locked(int $id,string $expected,string $new):string {
	$current=p6_fixture_body($id);
	if($current===$new)return 'already_applied';
	if($current!==$expected)throw new RuntimeException('Fixture source content identity changed');
	// A content-only save can still invoke Polylang's native term/date sync hooks.
	// Suppress copying from this source during this single save and restore the hooks.
	$protect = static fn($keys,$sync,$from) => $sync && (int)$from === $id ? [] : $keys;
	add_filter('pll_copy_taxonomies',$protect,PHP_INT_MAX,3);
	add_filter('pll_copy_post_metas',$protect,PHP_INT_MAX,3);
	try {
		p6_fixture_ok(SWQ_Multilingual_Relations::run_without_date_sync(static fn()=>wp_update_post(wp_slash(['ID'=>$id,'post_content'=>$new]),true)));
	} finally {
		remove_filter('pll_copy_taxonomies',$protect,PHP_INT_MAX);
		remove_filter('pll_copy_post_metas',$protect,PHP_INT_MAX);
	}
	if(p6_fixture_body($id)!==$new)throw new RuntimeException('WordPress saved different content');
	return 'applied';
}
function p6_fixture_revision_contains(int $id,string $body):bool { foreach(wp_get_post_revisions($id) as $revision)if($revision->post_content===$body)return true;return false; }
function p6_fixture_task_keys():array {
	global $wpdb;
	return $wpdb->get_results("SELECT option_name, SHA2(option_value,256) AS digest FROM {$wpdb->options} WHERE option_name LIKE 'swq_ml_auto_task_%' OR option_name LIKE 'swq_ml_auto_api_%' OR option_name LIKE 'swq_ml_history_api_%' OR option_name LIKE 'swq_ml_history_run_%' OR option_name LIKE 'slytranslate_queue_job_%' OR option_name LIKE 'swq_ml_history_notice_event_%' ORDER BY option_name", ARRAY_A);
}

$plans=[];$f=fopen($work.'/final-plan.jsonl','rb');while($line=fgets($f)){$r=p6_fixture_json($line);if('article'===$r['kind']&&!empty($r['candidate']))$plans[$r['ID']]=$r;}fclose($f);
if(!$plans)throw new RuntimeException('No validated candidates in plan.');
update_option('timezone_string','Asia/Shanghai');
update_option('slytranslate_new_post','0');update_option('slytranslate_translate_terms','0');
$term=p6_fixture_ok(wp_insert_term('隔离历史正文标签 '.wp_generate_password(8,false),'post_tag'));$tag=(int)$term['term_id'];pll_set_term_language($tag,'zh');
$term_en=p6_fixture_ok(wp_insert_term('Fixture historic tag '.wp_generate_password(8,false),'post_tag'));$tag_en=(int)$term_en['term_id'];pll_set_term_language($tag_en,'en');pll_save_term_translations(['zh'=>$tag,'en'=>$tag_en]);
$series=p6_fixture_ok(wp_insert_term('隔离历史正文系列 '.wp_generate_password(8,false),'series'));$series_zh=(int)$series['term_id'];pll_set_term_language($series_zh,'zh');
$series=p6_fixture_ok(wp_insert_term('Fixture historic series '.wp_generate_password(8,false),'series'));$series_en=(int)$series['term_id'];pll_set_term_language($series_en,'en');pll_save_term_translations(['zh'=>$series_zh,'en'=>$series_en]);
$img=p6_fixture_ok(wp_insert_attachment(['post_title'=>'Fixture media reference','post_mime_type'=>'image/png','post_status'=>'inherit'], '',0,true));
$control=p6_fixture_ok(wp_insert_post(['post_title'=>'P6 unrelated fixture control','post_content'=>'<!-- wp:paragraph --><p>独立文章</p><!-- /wp:paragraph -->','post_status'=>'publish','post_type'=>'post'],true));pll_set_post_language($control,'zh');$control_state=p6_fixture_state($control);$control_body=p6_fixture_body($control);
$f=fopen($work.'/source-snapshot.jsonl','rb');$records=[];$result=fopen($work.'/fixture-save-results.jsonl','wb');
while($line=fgets($f)){
	$p=p6_fixture_json($line);if('article'!==$p['kind']||!isset($plans[$p['ID']]))continue;
	$id=$p['ID'];$plan=$plans[$id]['candidate'];$original=file_get_contents($work.'/candidates/'.$id.'.before.html');$candidate=file_get_contents($work.'/candidates/'.$id.'.after.html');
	try{
		if(hash('sha256',$original)!==$plan['before_sha256']||hash('sha256',$candidate)!==$plan['after_sha256']||$original!==$p['post_content'])throw new RuntimeException('Candidate file identity mismatch');
		$local_id=p6_fixture_ok(wp_insert_post(wp_slash(['post_title'=>$p['post_title'],'post_excerpt'=>$p['post_excerpt'],'post_content'=>$original,'post_date'=>$p['post_date'],'post_date_gmt'=>$p['post_date_gmt'],'post_status'=>'publish','post_type'=>'post','post_author'=>1,'post_name'=>'p6-fixture-'.$id]),true));
		if(p6_fixture_body($local_id)!==$original)throw new RuntimeException('Original source changed on fixture initial save');
		pll_set_post_language($local_id,'zh');p6_fixture_ok(wp_set_object_terms($local_id,[$tag],'post_tag'));p6_fixture_ok(set_post_format($local_id,'aside'));update_post_meta($local_id,'_thumbnail_id',$img);update_post_meta($local_id,'_yoast_wpseo_title','fixture title '.$id);update_post_meta($local_id,'_yoast_wpseo_metadesc','fixture description '.$id);
		p6_fixture_ok(wp_set_object_terms($local_id,[$series_zh],'series'));update_post_meta($local_id,apply_filters('orgseries_part_key',SERIES_PART_KEY,$series_zh),count($records)+1);
		$translation=p6_fixture_ok(wp_insert_post(['post_title'=>'Fixture English '.$id,'post_content'=>'<!-- wp:paragraph --><p>Existing independent English content for verification '.$id.'</p><!-- /wp:paragraph -->','post_status'=>'publish','post_type'=>'post','post_name'=>'p6-fixture-en-'.$id],true));pll_set_post_language($translation,'en');p6_fixture_ok(wp_set_object_terms($translation,[$tag_en],'post_tag'));
		p6_fixture_ok(wp_set_object_terms($translation,[$series_en],'series'));update_post_meta($translation,apply_filters('orgseries_part_key',SERIES_PART_KEY,$series_en),count($records)+1);pll_save_post_translations(['zh'=>$local_id,'en'=>$translation]);
		wp_save_post_revision($local_id);
		$records[$id]=['local_id'=>$local_id,'translation'=>$translation,'before_state'=>p6_fixture_state($local_id),'translation_state'=>p6_fixture_state($translation),'translation_body'=>p6_fixture_body($translation)];
	}catch(Throwable $e){p6_fixture_emit($result,['ID'=>$id,'passed'=>false,'stage'=>'original_import','error'=>$e->getMessage()]);}
	if(0===count($records)%50)fwrite(STDERR,'Imported '.count($records).'/'.count($plans)."\n");
}fclose($f);

// Exercise existing-published-source updates under the real P7 enabled hooks.
update_option('swq_ml_auto_coordinator','ja',false);update_option('swq_ml_auto_targets',['en','ja'],false);update_option('slytranslate_new_post','1');update_option('slytranslate_translate_terms','1');
if(!SWQ_Multilingual_Relations::auto_configured()||array_diff(['en','ja'],SWQ_Multilingual_Relations::auto_targets()))throw new RuntimeException('P7 fixture not enabled');
// Match the verified production date/format options, and stress the taxonomy
// guard against an independently maintained English category as well.
$sync_options = ['post_date','post_format','taxonomies'];
PLL()->options->set('sync',$sync_options);
$task_before=p6_fixture_task_keys();$n=0;
foreach($records as $id=>$local_record){
	$plan=$plans[$id]['candidate'];$original=file_get_contents($work.'/candidates/'.$id.'.before.html');$candidate=file_get_contents($work.'/candidates/'.$id.'.after.html');$local_id=$local_record['local_id'];$translation=$local_record['translation'];
	try{
		$checks=['original_saved_exact'=>p6_fixture_body($local_id)===$original,'original_revision_present'=>p6_fixture_revision_contains($local_id,$original)];
		$checks['candidate_saved_exact']='applied'===p6_fixture_apply($local_id,$original,$candidate)&&hash('sha256',p6_fixture_body($local_id))===$plan['after_sha256'];
		$modified=get_post($local_id)->post_modified;$revision_count=count(wp_get_post_revisions($local_id));
		$checks['idempotent_no_write']='already_applied'===p6_fixture_apply($local_id,$original,$candidate)&&get_post($local_id)->post_modified===$modified&&count(wp_get_post_revisions($local_id))===$revision_count;
		$checks['stale_source_rejected']=false;
		try { p6_fixture_apply($local_id,$original.'stale',$candidate.'unexpected'); } catch (RuntimeException $e) { $checks['stale_source_rejected']=$e->getMessage()==='Fixture source content identity changed'&&p6_fixture_body($local_id)===$candidate; }
		$checks['rollback_exact']='applied'===p6_fixture_apply($local_id,$candidate,$original)&&hash('sha256',p6_fixture_body($local_id))===$plan['before_sha256'];
		$checks['reapply_exact']='applied'===p6_fixture_apply($local_id,$original,$candidate)&&hash('sha256',p6_fixture_body($local_id))===$plan['after_sha256'];
		$checks['metadata_relations_terms_unchanged']=p6_fixture_state($local_id)===$local_record['before_state'];
		$english_body_unchanged=p6_fixture_body($translation)===$local_record['translation_body'];
		$english_after=p6_fixture_state($translation);
		$checks['existing_english_unchanged']=$english_body_unchanged&&$english_after===$local_record['translation_state'];
		$checks['revision_preserved']=p6_fixture_revision_contains($local_id,$original);
		$checks['unrelated_control_unchanged']=p6_fixture_body($control)===$control_body&&p6_fixture_state($control)===$control_state;
		$checks['no_auto_queue_or_model_request']=p6_fixture_task_keys()===$task_before&&0===$model;
		$checks['sync_options_restored']=PLL()->options['sync']===$sync_options;
		$detail=[];if(!$checks['existing_english_unchanged']){foreach($english_after as $key=>$value){if($value!==$local_record['translation_state'][$key])$detail[$key]=['before'=>$local_record['translation_state'][$key],'after'=>$value];}$detail['body_unchanged']=$english_body_unchanged;}
		p6_fixture_emit($result,['ID'=>$id,'passed'=>!in_array(false,$checks,true),'local_id'=>$local_id,'checks'=>$checks,'saved_sha256'=>hash('sha256',p6_fixture_body($local_id)),'translation_differences'=>$detail]);
	}catch(Throwable $e){p6_fixture_emit($result,['ID'=>$id,'passed'=>false,'stage'=>'candidate_save','error'=>$e->getMessage()]);}
	if(0===++$n%25||$n===count($records))fwrite(STDERR,"Saved/restored $n/".count($records)."\n");
}
p6_fixture_emit($result,['kind'=>'footer','planned'=>count($plans),'imported'=>count($records),'network_attempts_blocked'=>$http,'model_attempts_blocked'=>$model,'mail_attempts_blocked'=>$mail,'task_keys_unchanged'=>p6_fixture_task_keys()===$task_before,'control_unchanged'=>p6_fixture_body($control)===$control_body&&p6_fixture_state($control)===$control_state]);fclose($result);
