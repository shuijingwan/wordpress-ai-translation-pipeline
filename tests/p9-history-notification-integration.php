<?php
/** Real disposable WordPress, native history jobs and Cron. No actual mail or API. */
const P9_HOOK = 'swq_ml_history_block_notice';
const P9_PREFIX = 'swq_ml_history_notice_event_';
const P9_EMAIL = 'swq_ml_history_notice_email';

function p9_check( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( 'P9: ' . $label ); }
	echo "PASS P9 $label\n";
}
function p9_notices(): array {
	global $wpdb;
	$keys = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( P9_PREFIX ) . '%' ) );
	$result = [];
	foreach ( $keys as $key ) { $result[ substr( $key, strlen( P9_PREFIX ) ) ] = get_option( $key ); }
	return $result;
}
function p9_dispatch_notice( string $id, bool $advance_clock = false ): void {
	if ( $advance_clock ) {
		$notice = get_option( P9_PREFIX . $id );
		$notice['next_at'] = time() - 1;
		update_option( P9_PREFIX . $id, $notice, false );
	}
	$ts = wp_next_scheduled( P9_HOOK, [ $id ] );
	if ( $ts ) { wp_unschedule_event( $ts, P9_HOOK, [ $id ] ); }
	do_action( P9_HOOK, $id );
}
function p9_capture_mail( array &$messages, bool &$accept ): void {
	// Use real WordPress Cron dispatch and the production state machine, with
	// a simulated SMTP transport. No network or installed credential is needed.
	remove_action( P9_HOOK, [ SWQ_Multilingual_Relations::class, 'history_notice_send' ], 10 );
	add_action( P9_HOOK, static function ( string $id ) use ( &$messages, &$accept ) {
		SWQ_Multilingual_Relations::history_notice_send( $id, static function ( string $to, string $subject, string $message ) use ( &$messages, &$accept ) {
			global $wpdb;
			$translation_lock = 'swq_ml_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix ), 0, 48 );
			p9_check( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_FREE_LOCK(%s)', $translation_lock ) ), 'mail runs outside the shared translation mutex' );
			$messages[] = compact( 'to', 'subject', 'message' );
			return $accept ? 'accepted' : 'failed';
		} );
	}, 10, 1 );
}

if ( 'restart' === ( $argv[2] ?? '' ) ) {
	$root = realpath( $argv[1] ?? '' );
	if ( ! $root || ! str_starts_with( $root, realpath( __DIR__ . '/../tmp' ) . '/' ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) { throw new RuntimeException( 'Use disposable fixture.' ); }
	$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
	$_SERVER['REQUEST_URI'] = '/wp-admin/'; $_SERVER['REQUEST_METHOD'] = 'GET'; define( 'WP_ADMIN', true );
	$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => static fn() => new WP_Error( 'fixture_network_blocked' ), 'accepted_args' => 0 ];
	require $root . '/wp-load.php';
	if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) ) { throw new RuntimeException( 'Not local fixture.' ); }
	$messages = []; $accept = true; p9_capture_mail( $messages, $accept );
	$state = get_option( 'swq_p9_restart_fixture' );
	p9_check( is_array( $state ), 'notification records persisted in a new PHP process' );
	wp_set_current_user( 1 );
	// A real four-language policy group and the approved P8 script exclusion
	// must remain usable after the notification events in this process.
	$policy_ids = [];
	foreach ( [ 'zh', 'en', 'ja', 'de' ] as $lang ) {
		$policy_ids[$lang] = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'P9 privacy regression ' . $lang ], true );
		p9_check( ! is_wp_error( $policy_ids[$lang] ), 'native policy page ' . $lang );
		pll_set_post_language( $policy_ids[$lang], $lang );
	}
	pll_save_post_translations( $policy_ids );
	update_option( 'wp_page_for_privacy_policy', $policy_ids['zh'] );
	$fixture_snippet = new WPCode_Snippet( [ 'title' => 'P9 privacy exclusion regression', 'code' => 'test-loader', 'code_type' => 'html', 'auto_insert' => 0, 'active' => false ] );
	$snippet_id = (int) $fixture_snippet->save();
	p9_check( $snippet_id > 0, 'native WPCode snippet fixture' );
	$snippet = new WPCode_Snippet( $snippet_id );
	$swq_privacy_snippet_ids = [ $snippet_id ];
	require __DIR__ . '/../site-privacy/script-exclusion.php';
	wp_set_current_user( 0 );
	$run = get_option( 'swq_ml_history_run_ja' );
	foreach ( $state['terminal'] as $id => $status ) {
		p9_dispatch_notice( $id );
		p9_check( get_option( P9_PREFIX . $id )['status'] === $status, 'terminal state survives restart: ' . $status );
	}
	p9_check( ! $messages, 'terminal events cannot resend after restart' );
	$pending = $state['pending'];
	p9_check( 'pending' === get_option( P9_PREFIX . $pending )['status'] && 1 === get_option( P9_PREFIX . $pending )['attempts'] && (bool) wp_next_scheduled( P9_HOOK, [ $pending ] ), 'failed first attempt and retry schedule survive restart' );
	p9_dispatch_notice( $pending, true );
	p9_dispatch_notice( $pending );
	p9_check( count( $messages ) === 1 && 'accepted' === get_option( P9_PREFIX . $pending )['status'] && 2 === get_option( P9_PREFIX . $pending )['attempts'], 'definite failed send resumes once after restart' );
	p9_check( ! isset( get_option( P9_PREFIX . $pending )['last_failure'] ), 'successful retry clears the controlled failure reason' );
	p9_dispatch_notice( $state['interrupted'] );
	p9_check( count( $messages ) === 1 && 'uncertain' === get_option( P9_PREFIX . $state['interrupted'] )['status'], 'interrupted send becomes uncertain without automatic duplicate' );
	p9_check( $run === get_option( 'swq_ml_history_run_ja' ), 'restart retries leave translation run byte-identical' );
	global $wp_query;
	$original_query = $wp_query;
	p9_check( (int) get_option( 'wp_page_for_privacy_policy' ) === $policy_ids['zh'], 'P8 privacy policy option unchanged' );
	foreach ( $policy_ids as $lang => $policy_id ) {
		$wp_query = new WP_Query( [ 'page_id' => $policy_id, 'lang' => $lang, 'post_type' => 'page', 'post_status' => 'publish' ] );
		p9_check( is_page() && get_queried_object_id() === $policy_id && '' === apply_filters( 'wpcode_snippet_output', 'test-loader', $snippet ), 'P8 actual policy exclusion ' . $lang );
	}
	$wp_query = new WP_Query( [ 'post_type' => 'post', 'p' => (int) $run['ids'][0], 'lang' => 'zh' ] );
	p9_check( is_single() && 'test-loader' === apply_filters( 'wpcode_snippet_output', 'test-loader', $snippet ), 'P8 ordinary article loader preserved' );
	$wp_query = $original_query;
	$ordinary_calls = 0;
	add_filter( 'pre_wp_mail', static function ( $pre, $atts ) use ( &$ordinary_calls ) {
		if ( 'P9 ordinary WordPress email regression' === $atts['subject'] ) { ++$ordinary_calls; }
		return true;
	}, PHP_INT_MAX, 2 );
	p9_check( true === wp_mail( 'fixture@swq-p0.test', 'P9 ordinary WordPress email regression', 'local only' ) && 1 === $ordinary_calls && 1 === count( $messages ), 'ordinary WordPress mail still follows its original hooks' );
	echo "PASS P9 restart verification; no real mail or external HTTP\n";
	return;
}

require __DIR__ . '/p1-pipeline-integration.php';
$messages = []; $accept = true; p9_capture_mail( $messages, $accept );
update_option( P9_EMAIL, 'admin@shuijingwanwq.com', false );
update_option( 'slytranslate_new_post', '0' ); update_option( 'slytranslate_translate_terms', '0' );
// Change a visible URL in the simulated bad response, so the strict URL check
// (rather than the earlier HTML attribute/markup check) provides the error.
$body = str_replace( 'tag=affiliate', 'tag=stable', $body ) . "\n<!-- wp:paragraph --><p>https://example.test/docs?tag=affiliate</p><!-- /wp:paragraph -->";
$history = [];
foreach ( [ 'p9-good', 'p9-block' ] as $suffix ) {
	$id = source_post( $suffix );
	wp_set_object_terms( $id, [], 'series' );
	wp_update_post( [ 'ID' => $id, 'post_status' => 'publish', 'post_date' => '1995-01-01 12:00:00', 'post_date_gmt' => '1995-01-01 12:00:00', 'edit_date' => true ] );
	$history[] = $id;
}
add_action( 'pre_get_posts', static function ( $query ) use ( &$history ) {
	if ( 'zh' === $query->get( 'lang' ) && 'ids' === $query->get( 'fields' ) && 'post' === $query->get( 'post_type' ) && 'publish' === $query->get( 'post_status' ) && is_array( $query->get( 'orderby' ) ) ) { $query->set( 'post__in', $history ); }
}, 99 );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	if ( in_array( wp_parse_url( $url, PHP_URL_HOST ), [ 'ja.swq-p0.test', 'de.swq-p0.test' ], true ) && 'GET' === ( $args['method'] ?? 'GET' ) ) {
		$lang = substr( wp_parse_url( $url, PHP_URL_HOST ), 0, 2 );
		return [ 'headers' => [], 'body' => '<html lang="' . $lang . '"><head><link rel="canonical" href="' . esc_attr( $url ) . '"></head></html>', 'response' => [ 'code' => 200, 'message' => 'OK' ], 'cookies' => [], 'filename' => null ];
	}
	return $pre;
}, PHP_INT_MAX, 3 );
function p9_start( string $target ): array {
	wp_clear_scheduled_hook( 'swq_ml_history_tick', [ $target ] );
	delete_option( 'swq_ml_history_run_' . $target ); delete_option( 'swq_ml_history_job_' . $target );
	$plan = good( SWQ_Multilingual_Relations::history_preview( $target, 0 ), 'P9 preview' );
	return good( SWQ_Multilingual_Relations::history_run_start( $target, $plan['id'] ), 'P9 native start' );
}
function p9_worker( string $target ): array {
	$run = SWQ_Multilingual_Relations::history_run_status( $target );
	$args = [ $run['job_id'], $run['next_source'] ];
	$ts = wp_next_scheduled( SlyTranslate\TranslationQueue::WORKER_HOOK, $args );
	p9_check( (bool) $ts, 'native worker event exists' );
	wp_unschedule_event( $ts, SlyTranslate\TranslationQueue::WORKER_HOOK, $args );
	do_action( SlyTranslate\TranslationQueue::WORKER_HOOK, ...$args );
	return SWQ_Multilingual_Relations::history_run_status( $target );
}
function p9_new_notice( array $previous ): string {
	$ids = array_diff( array_keys( p9_notices() ), array_keys( $previous ) );
	p9_check( count( $ids ) === 1, 'exactly one durable event created' );
	return reset( $ids );
}
$run = p9_start( 'ja' );
$run = p9_worker( 'ja' );
p9_check( 'running' === $run['status'] && $run['cursor'] === 1 && ! p9_notices() && ! $messages, 'normal native publication creates no notice' );
$mode = 'bad-body'; $run = p9_worker( 'ja' );
p9_check( 'blocked' === $run['status'] && $run['cursor'] === 1 && ! $messages && ! pll_get_post( $history[1], 'ja' ), 'real strict URL error blocks safely; no synchronous email' );
$id = p9_new_notice( [] ); $notice = get_option( P9_PREFIX . $id );
p9_check( 'swq_openai_url_drift' === $notice['native_code'] && 'history_native_item_failed' === $notice['code'], 'actual bottom-level error persisted from native result' );
$job = get_option( 'slytranslate_queue_job_' . $run['job_id'] );
$diagnosis = $job['results'][0]['history_diagnosis'] ?? [];
$receipt = get_option( $diagnosis['receipt'] ?? 'missing-p9-receipt' );
$receipt_body = json_decode( $receipt['response']['body'] ?? '', true );
p9_check( 'received' === ( $receipt['status'] ?? '' ) && $receipt['post_id'] === $history[1] && 'ja' === $receipt['target'] && hash( 'sha256', trim( $receipt_body['choices'][0]['message']['content'] ?? '' ) ) === $diagnosis['response_sha256'], 'model-error diagnostic binds the exact immutable paid response' );
$before_send = get_option( 'swq_ml_history_run_ja' ); $n = count( $requests );
p9_check( (bool) wp_next_scheduled( P9_HOOK, [ $id ] ), 'separate existing WP-Cron single event scheduled' );
p9_dispatch_notice( $id );
p9_check( count( $messages ) === 1 && 'accepted' === get_option( P9_PREFIX . $id )['status'], 'one transport acceptance recorded' );
$mail_body = $messages[0]['message'];
p9_check( $messages[0]['to'] === 'admin@shuijingwanwq.com' && str_contains( $mail_body, get_permalink( $history[1] ) ) && str_contains( $mail_body, 'post=' . $history[1] . '&action=edit' ) && str_contains( $mail_body, get_the_title( $history[1] ) ) && str_contains( $mail_body, '北京时间' ) && str_contains( $mail_body, '已完成：1' ) && str_contains( $mail_body, '剩余：1' ) && str_contains( $mail_body, 'swq_openai_url_drift' ) && ! str_contains( $mail_body, 'offline-fixture-placeholder' ) && ! str_contains( $mail_body, '<slytranslate-output>' ), 'email contains required actual identifiers and safe explanation' );
p9_check( ! str_contains( $mail_body, '人工修改：' ) && str_contains( $mail_body, '已确认存在模型输出完整性问题' ), 'real model URL parameter drift does not falsely request a source edit' );
for ( $i = 0; $i < 3; ++$i ) { SWQ_Multilingual_Relations::history_tick( 'ja' ); p9_dispatch_notice( $id ); }
p9_check( count( $messages ) === 1 && count( p9_notices() ) === 1 && $before_send === get_option( 'swq_ml_history_run_ja' ) && $n === count( $requests ), 'persistent block and repeated delivery do not resend or affect plan/API' );

// Recover the same article. An unchanged, invalid paid response deterministically
// blocks again under existing strict receipt replay; this is a distinct event.
$previous = p9_notices(); $accept = false;
$run = good( SWQ_Multilingual_Relations::history_run_control( 'ja', 'resume' ), 'resume same source' );
p9_check( 'running' === $run['status'], 'recovery retains original source' );
$run = p9_worker( 'ja' );
p9_check( 'blocked' === $run['status'] && $run['next_source'] === $history[1] && $run['cursor'] === 1, 'same source independently blocks again' );
$retry = p9_new_notice( $previous ); $before_send = get_option( 'swq_ml_history_run_ja' );
p9_dispatch_notice( $retry );
p9_check( 'pending' === get_option( P9_PREFIX . $retry )['status'] && 1 === get_option( P9_PREFIX . $retry )['attempts'] && (bool) wp_next_scheduled( P9_HOOK, [ $retry ] ), 'definite failure persists and schedules bounded retry' );
p9_dispatch_notice( $retry ); p9_check( count( $messages ) === 2, 'delivery before retry due time does not send' );
p9_dispatch_notice( $retry, true ); p9_dispatch_notice( $retry, true );
p9_dispatch_notice( $retry ); SWQ_Multilingual_Relations::history_tick( 'ja' );
p9_check( 4 === count( $messages ) && 'exhausted' === get_option( P9_PREFIX . $retry )['status'] && 3 === get_option( P9_PREFIX . $retry )['attempts'] && ! wp_next_scheduled( P9_HOOK, [ $retry ] ) && $before_send === get_option( 'swq_ml_history_run_ja' ), 'three attempts maximum, exhausted event never resends, run unchanged' );

$previous = p9_notices(); good( SWQ_Multilingual_Relations::history_run_control( 'ja', 'resume' ), 'resume again' ); p9_worker( 'ja' );
$pending = p9_new_notice( $previous ); p9_dispatch_notice( $pending );
p9_check( 'pending' === get_option( P9_PREFIX . $pending )['status'], 'retry pending for process-restart test' );

// A fourth registered language was blocked before notifications were enabled.
$previous = p9_notices(); delete_option( P9_EMAIL ); $accept = true;
$de_source = source_post( 'p9-fourth' ); wp_set_object_terms( $de_source, [], 'series' ); wp_update_post( [ 'ID' => $de_source, 'post_status' => 'publish', 'post_date' => '1995-02-01 12:00:00', 'post_date_gmt' => '1995-02-01 12:00:00', 'edit_date' => true ] );
$history = [ $de_source ]; p9_start( 'de' ); $run = p9_worker( 'de' );
p9_check( 'blocked' === $run['status'] && p9_notices() === $previous, 'no recipient configured means no mail event or change to blocked behavior' );
// Simulate a pre-P9 blocked run and native receipt without stored error code.
$old = get_option( 'swq_ml_history_run_de' ); unset( $old['error']['event_id'] ); update_option( 'swq_ml_history_run_de', $old, false );
$job_key = 'slytranslate_queue_job_' . $old['job_id']; $job = get_option( $job_key ); unset( $job['results'][0]['error_code'], $job['results'][0]['history_diagnosis'] ); update_option( $job_key, $job, false );
update_option( P9_EMAIL, 'admin@shuijingwanwq.com', false ); SWQ_Multilingual_Relations::history_tick( 'de' );
$de = p9_new_notice( $previous ); $de_notice = get_option( P9_PREFIX . $de );
p9_check( 'de' === $de_notice['target'] && $de_notice['source_id'] === $de_source && 'swq_openai_url_drift' === $de_notice['native_code'], 'fourth language existing blocked run and exact legacy URL diagnostic recognized' );

// A second DB connection holds the delivery lock; the duplicate callback must
// return immediately without changing delivery state or doing network work.
global $wpdb;
$connection = mysqli_init(); $parts = explode( ':', DB_HOST ); $connection->real_connect( $parts[0], DB_USER, DB_PASSWORD, DB_NAME, (int) $parts[1] );
$lock = 'swq_notice_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':' . $de ), 0, 48 );
p9_check( '1' === (string) $connection->query( "SELECT GET_LOCK('$lock',0)" )->fetch_row()[0], 'second connection claims separate notice lock' );
$n = count( $messages ); SWQ_Multilingual_Relations::history_notice_send( $de );
p9_check( count( $messages ) === $n && get_option( P9_PREFIX . $de ) === $de_notice, 'contending callback makes no send or state mutation' );
$connection->query( "SELECT RELEASE_LOCK('$lock')" ); $connection->close();
p9_dispatch_notice( $de ); p9_dispatch_notice( $de );
p9_check( count( $messages ) === $n + 1 && 'accepted' === get_option( P9_PREFIX . $de )['status'], 'fourth language sends once after lock release' );

// Interrupted send ambiguity: simulate another distinct legacy event without
// invoking mail, then leave its durable claim for the new process.
$previous = p9_notices(); $old['error']['event_id'] = wp_generate_uuid4(); update_option( 'swq_ml_history_run_de', $old, false ); SWQ_Multilingual_Relations::history_tick( 'de' );
$interrupted = p9_new_notice( $previous ); $claim = get_option( P9_PREFIX . $interrupted ); $claim['status'] = 'sending'; $claim['attempts'] = 1; update_option( P9_PREFIX . $interrupted, $claim, false );

// Exercise the new diagnostic at the actual native failure and through the
// existing independent delivery hook, for both Japanese and a fourth language.
$body = str_replace( 'tag=affiliate', 'tag=stable', $body ) . "\n<!-- wp:paragraph --><p>查看文档https://example.test/boundary说明</p><!-- /wp:paragraph -->";
$mode = 'ok';
foreach ( [ 'ja', 'de' ] as $language ) {
	$diagnostic_source = source_post( 'p9-diagnostic-' . $language );
	wp_set_object_terms( $diagnostic_source, [], 'series' );
	wp_update_post( [ 'ID' => $diagnostic_source, 'post_status' => 'publish' ] );
	$history = [ $diagnostic_source ];
	$original_body = get_post_field( 'post_content', $diagnostic_source, 'raw' );
	$previous = p9_notices();
	$before_requests = count( $requests );
	p9_start( $language ); $run = p9_worker( $language );
	$diagnostic_id = p9_new_notice( $previous );
	$notice = get_option( P9_PREFIX . $diagnostic_id );
	$job = get_option( 'slytranslate_queue_job_' . $run['job_id'] );
	$diagnosis = $job['results'][0]['history_diagnosis'] ?? [];
	p9_check( 'swq_url_source_boundary_ambiguous' === $notice['native_code'] && count( $requests ) === $before_requests && empty( $diagnosis['receipt'] ), 'ambiguous source stops before any paid request ' . $language );
	p9_check( 'blocked' === $run['status'] && 0 === $run['cursor'] && ! pll_get_post( $diagnostic_source, $language ) && $original_body === get_post_field( 'post_content', $diagnostic_source, 'raw' ), 'diagnostic leaves native strict failure and source unchanged ' . $language );
	p9_check( ! empty( $notice['diagnosis_lines'] ) && $notice['diagnosis_lines'] === $diagnosis['lines'] && hash( 'sha256', $original_body ) === $diagnosis['body_sha256'] && $language === $diagnosis['target'], 'actual validated diagnostic persists in native result and notification ' . $language );
	$before = count( $requests ); $count = count( $messages );
	if ( 'de' === $language ) {
		// A saved source change between scheduling and delivery makes advice stale.
		wp_update_post( [ 'ID' => $diagnostic_source, 'post_content' => wp_slash( str_replace( 'https://example.test/boundary', '<code>https://example.test/boundary</code>', $original_body ) ) ] );
	}
	p9_dispatch_notice( $diagnostic_id ); p9_dispatch_notice( $diagnostic_id );
	$mail = $messages[$count]['message'];
	p9_check( count( $messages ) === $count + 1 && count( $requests ) === $before, 'diagnostic delivery deduplicates without model requests ' . $language );
	p9_check( 'ja' === $language ? ! str_contains( $mail, 'https://example.test/boundary说明' ) && str_contains( $mail, hash( 'sha256', 'https://example.test/boundary说明' ) ) && str_contains( $mail, 'Gutenberg 区块' ) && str_contains( $mail, '人工确认' ) : ! str_contains( $mail, '人工确认：' ) && str_contains( $mail, '诊断已过期' ), 'actual email source evidence or stale-source suppression ' . $language );
	$terminal_diagnostics[$diagnostic_id] = 'accepted';
}
update_option( 'swq_p9_restart_fixture', [ 'terminal' => [ $id => 'accepted', $retry => 'exhausted', $de => 'accepted' ] + $terminal_diagnostics, 'pending' => $pending, 'interrupted' => $interrupted ], false );
echo "PASS P9 notification native integration; restart evidence saved; zero real API or mail\n";
