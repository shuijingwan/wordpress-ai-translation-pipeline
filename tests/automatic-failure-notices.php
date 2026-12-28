<?php
/** Disposable P1 fixture. Real queue/cron and persistence, no transport or SMTP. */
require __DIR__ . '/p1-pipeline-integration.php';

const NOTICE_HOOK = 'swq_ml_history_block_notice';
const NOTICE_PREFIX = 'swq_ml_history_notice_event_';
$ml = SWQ_Multilingual_Relations::class;
remove_action( NOTICE_HOOK, [ $ml, 'history_notice_send' ], 10 );
$messages = [];
$delivery = 'accepted';
add_action( NOTICE_HOOK, static function ( $id ) use ( $ml, &$messages, &$delivery ) {
	$ml::history_notice_send( $id, static function ( $to, $subject, $body ) use ( &$messages, &$delivery ) {
		$messages[] = compact( 'to', 'subject', 'body' );
		if ( 'exception' === $delivery ) { throw new RuntimeException( 'mock network outcome unknown' ); }
		return $delivery;
	} );
} );
$dispatch_notice = static function ( $id ) {
	wp_clear_scheduled_hook( NOTICE_HOOK, [ $id ] );
	do_action( NOTICE_HOOK, $id );
};
$notices = static function ( $key, $lang ) use ( $wpdb ) {
	$found = [];
	foreach ( $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( NOTICE_PREFIX ) . '%' ) ) as $name ) {
		$n = get_option( $name );
		if ( $key === ( $n['task_key'] ?? '' ) && $lang === $n['target'] ) { $found[substr( $name, strlen( NOTICE_PREFIX ) )] = $n; }
	}
	return $found;
};
$state = static fn( $key, $lang ) => get_option( $key )['targets'][$lang];
$work = static function ( $key, $id, $lang ) use ( $state ) {
	$entry = $state( $key, $lang );
	$args = [ $entry['job_id'], $id ];
	$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
	check( 'queued' === $entry['status'] && wp_next_scheduled( $hook, $args ), "native $lang waiting" );
	wp_clear_scheduled_hook( $hook, $args );
	wp_set_current_user( 0 );
	do_action( $hook, ...$args );
	wp_set_current_user( 1 );
};
$drain = static function ( $key, $id ) use ( $ml, $work ) {
	for ( $i = 0; $i < 12; ++$i ) {
		$ml::history_tick( 'ja' );
		$pending = false;
		foreach ( get_option( $key )['targets'] as $lang => $entry ) {
			if ( 'queued' === $entry['status'] ) { $work( $key, $id, $lang ); $pending = true; }
			if ( 'pending' === $entry['status'] ) { $pending = true; }
		}
		if ( ! $pending ) { return; }
	}
	throw new RuntimeException( 'automatic work did not settle' );
};
update_option( 'swq_ml_history_notice_email', 'admin@shuijingwanwq.com' );
update_option( 'swq_ml_auto_targets', [ 'en', 'ja' ] );
update_option( 'swq_ml_auto_coordinator', 'ja' );
update_option( 'slytranslate_new_post', '1' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( 'GET' === $args['method'] && in_array( wp_parse_url( $url, PHP_URL_HOST ), [ 'en.swq-p0.test', 'ja.swq-p0.test' ], true ) ) {
		return [ 'headers' => [], 'body' => '<html><head><link rel="canonical" href="' . esc_attr( $url ) . '"></head></html>', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [] ];
	}
	return $pre;
}, PHP_INT_MAX, 3 );

$body = str_replace( 'tag=affiliate', 'tag=stable', $body );
$id = source_post( 'notification-both' );
wp_set_object_terms( $id, [], 'series' );
$key = 'swq_ml_auto_task_post_' . $id;
wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] );
check( 'pending' === $state( $key, 'en' )['status'] && ! $notices( $key, 'en' ), 'new publication pending is silent' );
$waiting = get_option( $key );
$waiting['targets']['en']['status'] = 'enqueuing';
( new ReflectionMethod( $ml, 'auto_notice_ensure' ) )->invoke( null, $key, $waiting, 'en' );
check( ! $notices( $key, 'en' ), 'enqueuing is silent until a confirmed failure transition' );
$mode = 'bad-body';
$ml::history_tick( 'ja' );
$ml::history_tick( 'ja' );
check( ! $notices( $key, 'ja' ) && ! $notices( $key, 'en' ), 'queue wait is silent' );
$drain( $key, $id );
check( ! $messages, 'failure does not call mail inline' );
$attempts = count( $requests );
foreach ( [ 'en', 'ja' ] as $lang ) {
	$entry = $state( $key, $lang );
	$notice = $notices( $key, $lang );
	$event = array_key_first( $notice );
	$native = get_option( 'slytranslate_queue_job_' . $entry['job_id'] )['results'][0];
	check( 'failed' === $entry['status'] && 'swq_auto_native_failed' === $entry['error'] && 1 === count( $notice ), "one terminal event $lang" );
	check( 'swq_openai_url_drift' === $native['error_code'] && 'url_token' === $native['history_diagnosis']['reason']
		&& 'received' === get_option( $native['history_diagnosis']['receipt'] )['status'] && $native['history_diagnosis']['lines'] === $notice[$event]['diagnosis_lines'], "bound native URL diagnosis $lang" );
	check( $entry['failure_event']['event_id'] === $notice[$event]['event_id'] && wp_next_scheduled( NOTICE_HOOK, [ $event ] ), "stable scheduled ID $lang" );
	wp_clear_scheduled_hook( NOTICE_HOOK, [ $event ] );
	// Simulate a process exit between writing the English failure and its event.
	if ( 'en' === $lang ) { delete_option( NOTICE_PREFIX . $event ); }
	$ml::history_tick( 'ja' );
	$recovered = $notices( $key, $lang );
	check( [ $event ] === array_keys( $recovered ) && $notice[$event]['event_id'] === $recovered[$event]['event_id'] && wp_next_scheduled( NOTICE_HOOK, [ $event ] ), "repair lost schedule without duplication $lang" );
	$delivery = 'en' === $lang ? 'failed' : 'accepted';
	$dispatch_notice( $event );
	$last = end( $messages );
	foreach ( [ '新文章自动翻译', '北京时间', get_permalink( $id ), get_the_title( $id ), "post=$id&action=edit", $entry['job_id'], $entry['error'], $native['error_code'], "auto resume --task=$key --target=$lang", '保护标记' ] as $required ) {
		check( str_contains( $last['body'], $required ), "safe automatic mail field $lang" );
	}
	check( str_contains( $last['subject'], '新文章' ) && ! preg_match( '~历史|offline-fixture|<slytranslate-output>|tag=wrong~', $last['body'] ), 'no history alarm, prompt or raw response' );
	if ( 'en' === $lang ) {
		$retry = get_option( NOTICE_PREFIX . $event );
		check( 'pending' === $retry['status'] && 1 === $retry['attempts'] && $retry['next_at'] > time(), 'SMTP failure persists bounded retry' );
		$dispatch_notice( $event );
		check( 1 === count( $messages ), 'early delivery ignored' );
		$retry['next_at'] = time() - 1;
		update_option( NOTICE_PREFIX . $event, $retry, false );
		$delivery = 'accepted';
		$dispatch_notice( $event );
	}
	$dispatch_notice( $event );
	$ml::history_tick( 'ja' );
	check( 'accepted' === get_option( NOTICE_PREFIX . $event )['status'] && $entry === $state( $key, $lang ), 'terminal duplicate and coordinator leave failure intact' );
}
check( 3 === count( $messages ) && $attempts === count( $requests ), 'two languages with one retry, no extra generation' );

$broken = source_post( 'preflight' );
wp_set_object_terms( $broken, [], 'series' );
$k = 'swq_ml_auto_task_post_' . $broken;
wp_update_post( [ 'ID' => $broken, 'post_status' => 'publish', 'post_content' => '<!-- wp:paragraph --><p>http://服务代号.命名空间:端口?token=mock-secret</p><!-- /wp:paragraph -->' ] );
$drain( $k, $broken );
$events = $notices( $k, 'ja' );
$old = array_key_first( $events );
check( $attempts === count( $requests ) && 'swq_url_source_boundary_ambiguous' === $events[$old]['native_code'], 'source failure before model transport' );
$delivery = 'exception';
$dispatch_notice( $old );
$dispatch_notice( $old );
check( 'uncertain' === get_option( NOTICE_PREFIX . $old )['status'] && ! str_contains( end( $messages )['body'], 'mock-secret' ), 'unknown SMTP outcome no resend, no private query' );
good( $ml::auto_resume( $k, 'ja' ), 'explicit failed resume' );
$drain( $k, $broken );
$again = array_diff_key( $notices( $k, 'ja' ), $events );
check( 1 === count( $again ) && $again[array_key_first( $again )]['event_id'] !== $events[$old]['event_id'], 'same fault after resume is a distinct failure' );
$mode = 'ok';
wp_update_post( wp_slash( [ 'ID' => $broken, 'post_content' => $body ] ) );
good( $ml::auto_resume( $k, 'ja' ), 'explicit corrected resume' );
$drain( $k, $broken );
$delivery = 'accepted';
$dispatch_notice( array_key_first( $again ) );
check( 'completed' === $state( $k, 'ja' )['status'] && 4 === count( $messages ) && 'superseded' === get_option( NOTICE_PREFIX . array_key_first( $again ) )['status'], 'later success cancels stale delivery, other language and task unaffected' );

$nojob = source_post( 'pre-dispatch' );
wp_set_object_terms( $nojob, [], 'series' );
$k = 'swq_ml_auto_task_post_' . $nojob;
wp_update_post( [ 'ID' => $nojob, 'post_status' => 'publish' ] );
$t = get_option( $k );
$t['actor'] = 0;
$t['targets']['en'] = [ 'status' => 'failed', 'error' => 'swq_auto_native_failed' ];
update_option( $k, $t, false );
$ml::history_tick( 'ja' );
$n = $notices( $k, 'ja' );
$dispatch_notice( array_key_first( $n ) );
check( ! $notices( $k, 'en' ) && ! isset( $state( $k, 'ja' )['job_id'] ) && str_contains( end( $messages )['body'], 'swq_auto_actor_forbidden' ) && str_contains( end( $messages )['body'], '未记录' ), 'pre-dispatch reason, no native ID and no legacy backfill' );
$mode = 'bad-body';
$plain = source_post( 'ordinary-failure' );
$submitted = good( $ml::submit_ordinary( $plain, 'ja', [
	'source_language' => 'zh', 'post_status' => 'draft', 'model_slug' => 'gpt-6.2-sol',
] ), 'ordinary submission' );
$ordinary = $submitted['task_key'];
$drain( $ordinary, $plain );
$n = $notices( $ordinary, 'ja' );
$dispatch_notice( array_key_first( $n ) );
check( 'ordinary' === reset( $n )['kind'] && str_contains( end( $messages )['subject'], '普通文章翻译' )
	&& str_contains( end( $messages )['body'], '保护标记' ), 'ordinary notice includes actual response evidence' );

// F02: change just the relative path in a simulated response before the
// pipeline receives it. No absolute URI or protected token has changed.
$mode = 'ok';
$damage = static function ( $response ) {
	$response['body'] = str_replace( 'protected-guide', 'changed-guide', $response['body'] );
	return $response;
};
add_filter( 'http_response', $damage, -1 );
foreach ( [ 'closed' => '查看文档 href="../protected-guide"', 'open' => '查看文档 href="../protected-guide' ] as $case => $example ) {
	$probe = source_post( 'relative-' . $case );
	wp_set_object_terms( $probe, [], 'series' );
	$attrs = wp_json_encode( [ 'language' => 'plaintext', 'code' => $example ] );
	$article = $body . "\n<!-- wp:kevinbatdorf/code-block-pro $attrs --><pre>" . htmlspecialchars( $example ) . '</pre><!-- /wp:kevinbatdorf/code-block-pro -->';
	$task = 'swq_ml_auto_task_post_' . $probe;
	$before = count( $requests );
	wp_update_post( wp_slash( [ 'ID' => $probe, 'post_status' => 'publish', 'post_content' => $article ] ) );
	$drain( $task, $probe );
	check( ( 'open' === $case ) === ( $before === count( $requests ) ), "source and response failure stages $case" );
	foreach ( [ 'en', 'ja' ] as $lang ) {
		$entry = $state( $task, $lang );
		$native = get_option( 'slytranslate_queue_job_' . $entry['job_id'] )['results'][0];
		$found = $notices( $task, $lang );
		$reason = 'closed' === $case ? 'technical_fragment' : 'source_boundary';
		check( 'failed' === $entry['status'] && 1 === count( $found ) && $reason === $native['history_diagnosis']['reason']
			&& ! pll_get_post( $probe, $lang ), "relative example stopped before publication $case $lang" );
		$dispatch_notice( array_key_first( $found ) );
		$mail = end( $messages )['body'];
		check( ! str_contains( $mail, 'protected-guide' ) && ! str_contains( $mail, 'changed-guide' )
			&& ( 'closed' === $case ? str_contains( $mail, '第 1 个链接技术示例' ) && str_contains( $mail, '暂无依据' )
				: str_contains( $mail, 'example_boundary' ) && str_contains( $mail, 'Gutenberg 区块' ) ), "scoped redacted diagnosis $case $lang" );
	}
}
remove_filter( 'http_response', $damage, -1 );

// Tag removal before dispatch and an unavailable term translator have no native post job.
$mode = 'timeout';
$category_id = term( "$prefix 消息分类", 'category' );
$tag_id = term( "$prefix 消息标签", 'post_tag' );
wp_add_object_terms( $broken, [ $tag_id ], 'post_tag' );
wp_remove_object_terms( $broken, [ $tag_id ], 'post_tag' );
for ( $i = 0; $i < 5; ++$i ) { $ml::history_tick( 'ja' ); }
foreach ( [ 'term' => 'swq_ml_auto_task_term_' . $category_id, 'tag' => 'swq_ml_auto_task_tag_' . $broken . '_' . $tag_id ] as $kind => $task ) {
	$n = $notices( $task, 'ja' );
	check( 1 === count( $n ) && $kind === reset( $n )['kind'] && ! reset( $n )['job_id'], "automatic $kind failure is separate" );
	$dispatch_notice( array_key_first( $n ) );
	check( str_contains( end( $messages )['body'], "auto resume --task=$task --target=ja" )
		&& str_contains( end( $messages )['body'], 'term' === $kind ? "中文术语 ID：$category_id" : "标签 ID：$tag_id" ), "correct $kind identity and recovery" );
}
echo "PASS automatic failure lifecycle with intercepted HTTP and delivery\n";
