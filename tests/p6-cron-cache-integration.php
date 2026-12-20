<?php
/** Real WordPress option/Cron APIs with an intentionally stale Host's autoloaded option. */
$root=realpath($argv[1]??'');if(PHP_SAPI!=='cli'||!$root||!str_starts_with($root,realpath(__DIR__.'/../tmp').'/')||!is_file($root.'/.swq-p0-test-fixture'))throw new RuntimeException('Use disposable fixture');
$_SERVER['HTTP_HOST']=$_SERVER['SERVER_NAME']='zh.swq-p0.test';$_SERVER['REQUEST_URI']='/wp-admin/';$_SERVER['REQUEST_METHOD']='GET';define('WP_ADMIN',true);$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][]=['function'=>static fn()=>new WP_Error('fixture_network_blocked'),'accepted_args'=>0];require $root.'/wp-load.php';if(wp_get_environment_type()!=='local'||DB_NAME!=='swq_p0'||!str_starts_with(DB_HOST,'127.0.0.1:'))throw new RuntimeException('Not local fixture');
function p6cron($ok,$label){if(!$ok)throw new RuntimeException($label);echo "PASS $label\n";}
wp_using_ext_object_cache(true);$filter='polylang_w3tc_cache_compat_fresh_cron_option';p6cron(has_filter('pre_option_cron',$filter)!==false,'actual targeted cron option hook registered');
remove_filter('pre_option_cron',$filter,PHP_INT_MAX);$stale=wp_load_alloptions();$stale['cron']=maybe_serialize(get_option('cron'));$ts=time()+900;$first='swq_p6_cron_'.bin2hex(random_bytes(3));$second=$first.'_next';
p6cron(wp_schedule_single_event($ts,$first,['source'])===true,'native first Host schedules event');
wp_cache_set('alloptions',$stale,'options');wp_cache_delete('cron','options');p6cron(!wp_next_scheduled($first,['source']),'reproduce stale Host alloptions missing real scheduled event');
add_filter('pre_option_cron',$filter,PHP_INT_MAX);p6cron((int)wp_next_scheduled($first,['source'])===$ts,'authoritative read sees first scheduled event despite stale Host');
p6cron(wp_schedule_single_event($ts+1,$second,['target'])===true,'native second Host schedules new event');p6cron((int)wp_next_scheduled($first,['source'])===$ts&&(int)wp_next_scheduled($second,['target'])===$ts+1,'both same-site events survive second Host update');
p6cron(wp_unschedule_event($ts,$first,['source'])===true&&wp_next_scheduled($second,['target'])!==false,'native unscheduling retains unrelated event');wp_unschedule_event($ts+1,$second,['target']);wp_using_ext_object_cache(false);echo "PASS native cron cross-Host stale option regression; no external HTTP\n";
