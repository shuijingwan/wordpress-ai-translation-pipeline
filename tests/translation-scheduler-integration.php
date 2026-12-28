<?php
/** Real WP-Cron, Polylang and native queue. All external traffic uses P1 mocks. */
require __DIR__ . '/translation-overwrite-integration.php';

$target = 'ja';
$coordinator = SWQ_Multilingual_Relations::class;
$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
$dispatch = static function ( string $job, int $id ) use ( $hook ) {
	$args = [ $job, $id ];
	$when = wp_next_scheduled( $hook, $args );
	check( (bool) $when, "scheduled native item $id" );
	wp_unschedule_event( $when, $hook, $args );
	wp_set_current_user( 0 );
	do_action( $hook, ...$args );
	check( 0 === get_current_user_id(), 'worker restores cron actor' );
	wp_set_current_user( 1 );
};
$state = static fn( string $key ) => get_option( $key )['targets']['ja'];
$submit = static function ( int $id ) {
	$result = good( SWQ_AI_Translation_Pipeline::translate_bulk( [
		'post_ids' => [ $id ], 'target_language' => 'ja', 'source_language' => 'zh', 'background' => true, 'overwrite' => true,
	] ), 'submit ordinary task' );
	return $result['tasks'][$id]['task_key'];
};
update_option( 'slytranslate_new_post', '0' );
$encoded = 'https://example.test/v1/%2Fpkg?q=a%20b#part%25';
$history = [];
foreach ( [ 'first', 'second', 'third' ] as $label ) {
	$id = source_post( 'history-' . $label );
	wp_update_post( [ 'ID' => $id, 'post_title' => '技术文章标题 ' . $encoded ] );
	wp_set_object_terms( $id, [], 'series' );
	wp_update_post( [ 'ID' => $id, 'post_status' => 'publish', 'edit_date' => true, 'post_date' => '1997-01-01 12:00:00', 'post_date_gmt' => '1997-01-01 12:00:00' ] );
	$history[] = $id;
}
add_action( 'pre_get_posts', static function ( $query ) use ( $history ) {
	if ( 'zh' === $query->get( 'lang' ) && 'ids' === $query->get( 'fields' ) && 'post' === $query->get( 'post_type' ) && 'publish' === $query->get( 'post_status' ) && is_array( $query->get( 'orderby' ) ) ) {
		$query->set( 'post__in', $history );
	}
}, 99 );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( 'ja.swq-p0.test' === wp_parse_url( $url, PHP_URL_HOST ) && 'GET' === ( $args['method'] ?? '' ) ) {
		return [ 'headers' => [], 'body' => '<html lang="ja"><head><link rel="canonical" href="' . esc_attr( $url ) . '"></head></html>', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
	}
	return $pre;
}, PHP_INT_MAX, 3 );
$other = source_post( 'ordinary-second' );
$other_target = article( rest( 'translate-content', [ 'post_id' => $other, 'target_language' => 'ja' ] ), 'second target' );
wp_update_post( [ 'ID' => $other_target, 'post_status' => 'publish' ] );
$before = get_post( $other_target );
$plan = good( $coordinator::history_preview( $target, 0 ), 'preview' );
check( $plan['post_ids'] === $history, 'fixed scope before ordinary submissions' );
$run = good( $coordinator::history_run_start( $target, $plan['id'] ), 'start' );
update_option( 'swq_ml_auto_targets', [ 'ja' ] );
update_option( 'swq_ml_auto_coordinator', 'ja' );
update_option( 'slytranslate_new_post', '1' );
$single = good( wp_get_ability( 'ai-translate/translate-content' )->execute( [
	'post_id' => $other, 'target_language' => 'ja', 'source_language' => 'zh', 'overwrite' => true,
] ), 'single article capability admission' );
check( $single['queued'] && '' === $single['job_id'] && 'pending' === $single['status'], 'single capability reports pending without a false native ID' );
$first = $single['task_key'];
$second = $submit( $source_id );
check( $first === $submit( $other ), 'duplicate admission reuses durable task' );
check( is_wp_error( $coordinator::submit_ordinary( $history[0], 'ja', [] ) ), 'history-owned source cannot be admitted again' );
$new = source_post( 'priority' );
wp_set_object_terms( $new, [], 'series' );
wp_update_post( [ 'ID' => $new, 'post_title' => '技术文章标题 ' . $encoded, 'post_status' => 'publish' ] );
$auto_key = 'swq_ml_auto_task_post_' . $new;
$coordinator::history_tick( $target );
check( $run['job_id'] === $coordinator::history_run_status( $target )['job_id'] && 'pending' === $state( $first )['status'], 'no preemption or second native worker' );
$dispatch( $run['job_id'], $history[0] );
check( 'queued' === $state( $auto_key )['status'] && 'pending' === $state( $first )['status'], 'new publication takes next boundary' );
$dispatch( $state( $auto_key )['job_id'], $new );
foreach ( [ 'history' => $history[0], 'automatic' => $new ] as $route => $source ) {
	$translated = pll_get_post( $source, $target );
	check( 'publish' === get_post_status( $translated ) && '技術記事のタイトル ' . $encoded === get_post_field( 'post_title', $translated, 'raw' ), "$route publication preserves encoded URL" );
}
$coordinator::history_tick( $target );
check( 'queued' === $state( $first )['status'] && 'pending' === $state( $second )['status'], 'FIFO follows insertion order, not article ID' );
$run = get_option( 'swq_ml_history_run_ja' );
$third = source_post( 'ordinary-late' );
$late = good( rest( 'translate-content-bulk', [ 'post_ids' => [ $third ], 'background' => true, 'target_language' => 'ja' ] ), 'ordinary article admission' );
$late_key = $late['tasks'][$third]['task_key'];
$dispatch( $state( $first )['job_id'], $other );
check( 'completed' === $state( $first )['status'] && $state( $first )['target_id'] === $other_target, 'first overwrite receipt kept separately' );
check( get_post( $other_target )->post_name === $before->post_name && get_post( $other_target )->post_date_gmt === $before->post_date_gmt && pll_get_post( $other, 'ja' ) === $other_target, 'overwrite identity retained' );
$coordinator::history_tick( $target );
$dispatch( $state( $second )['job_id'], $source_id );
check( 'completed' === $state( $second )['status'] && 'pending' === $state( $late_key )['status'], 'second succeeds while later request waits' );
$after_run = get_option( 'swq_ml_history_run_ja' );
foreach ( [ 'plan', 'cursor', 'published', 'ids' ] as $field ) { check( $run[$field] === $after_run[$field], "ordinary completion preserves $field" ); }
check( $after_run['cursor'] === 1 && $after_run['job_id'] && $after_run['ids'][1] === $history[1], 'reserved history precedes later submission without resume' );
$dispatch( $after_run['job_id'], $history[1] );
check( 'queued' === $state( $late_key )['status'], 'ordinary article precedes next history item' );
$dispatch( $state( $late_key )['job_id'], $third );
$run = $coordinator::history_run_status( $target );
check( $run['cursor'] === 2 && $run['next_source'] === $history[2] && $run['status'] === 'running', 'history continues naturally' );
$dispatch( $run['job_id'], $history[2] );
$run = $coordinator::history_run_status( $target );
check( $run['status'] === 'completed' && $run['completed'] === 3 && $run['cursor'] === 3, 'only history increments cursor' );
echo "PASS shared scheduling and FIFO\n";

// The pre-upgrade queue may already contain a valid native job without a
// business record. It owns its target until the scheduled worker finishes.
update_option( 'slytranslate_new_post', '0' );
update_option( 'swq_ml_history_notice_email', 'admin@shuijingwanwq.com' );
$notice_keys = static fn() => $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'swq_ml_history_notice_event_%'" );
$notices = $notice_keys();
$legacy = source_post( 'legacy-busy' );
$legjob = good( SlyTranslate\TranslationQueue::enqueue_bulk( [ $legacy ], 'ja', [ 'model_slug' => 'gpt-6.2-sol' ] ), 'pre-existing native job' );
$pending = $submit( $other );
$coordinator::history_tick( 'ja' );
check( 'pending' === $state( $pending )['status'] && $notices === $notice_keys(), 'legitimate same-target occupancy is silent waiting' );
$time = wp_next_scheduled( $hook, [ $legjob['job_id'], $legacy ] );
wp_unschedule_event( $time, $hook, [ $legjob['job_id'], $legacy ] );
$lease = 'swq_item_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':slytranslate_queue_job_' . $legjob['job_id'] . ':' . $legacy ), 0, 48 );
check( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lease ) ), 'worker owns item lock after consuming event' );
try {
	$coordinator::history_tick( 'ja' );
	check( 'pending' === $state( $pending )['status'] && $notices === $notice_keys(), 'running worker without an event is still busy' );
} finally {
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lease ) );
}
do_action( $hook, $legjob['job_id'], $legacy );
$coordinator::history_tick( 'ja' );
check( 'queued' === $state( $pending )['status'], 'waiting task dispatched on next natural tick' );
$dispatch( $state( $pending )['job_id'], $other );
check( 'completed' === $state( $pending )['status'], 'waiting task completed without manual recovery' );

// A genuinely invalid request must retain the original target and the
// native diagnostic. Notifications belong to the independent task.
wp_update_post( wp_slash( [ 'ID' => $other, 'post_content' => $body . '<!-- wp:paragraph --><p>缓存配置说明</p><!-- /wp:paragraph -->' ] ) );
$failed = $submit( $other );
$coordinator::history_tick( 'ja' );
$old_body = get_post_field( 'post_content', $other_target, 'raw' );
$mode = 'bad-body';
$dispatch( $state( $failed )['job_id'], $other );
$mode = 'ok';
check( 'failed' === $state( $failed )['status'] && 'swq_auto_native_failed' === $state( $failed )['error'] && $old_body === get_post_field( 'post_content', $other_target, 'raw' ), 'bad model response fails before overwrite' );
$coordinator::history_tick( 'ja' );
$new_notices = array_diff( $notice_keys(), $notices );
check( 1 === count( $new_notices ) && get_option( reset( $new_notices ) )['task_key'] === $failed, 'one durable ordinary notification' );
$notice_key = reset( $new_notices );
$event = substr( $notice_key, strlen( 'swq_ml_history_notice_event_' ) );
$sent = [];
$deliver = static function ( $to, $subject, $message ) use ( &$sent ) {
	$sent[] = [ $subject, $message ];
	return 'accepted';
};
$coordinator::history_notice_send( $event, $deliver );
$coordinator::history_notice_send( $event, $deliver );
check( 1 === count( $sent ) && str_contains( $sent[0][0], '覆盖翻译' )
	&& str_contains( $sent[0][1], $state( $failed )['job_id'] )
	&& str_contains( $sent[0][1], "auto resume --task=$failed --target=ja" ), 'overwrite notice distinguishes workflow, native ID and recovery' );
check( 'completed' === $coordinator::history_run_status( 'ja' )['status'], 'failure isolated from historical progress' );
$changed = $submit( $source_id );
$coordinator::history_tick( 'ja' );
wp_update_post( [ 'ID' => $source_id, 'post_title' => '原文身份已变化' ] );
$before_calls = count( $requests );
$dispatch( $state( $changed )['job_id'], $source_id );
$coordinator::history_tick( 'ja' );
check( 'failed' === $state( $changed )['status'] && 'swq_auto_source_changed' === $state( $changed )['error'] && count( $requests ) === $before_calls, 'stale source stops before paid request' );
echo "PASS waiting, failure isolation and identity guards\n";
