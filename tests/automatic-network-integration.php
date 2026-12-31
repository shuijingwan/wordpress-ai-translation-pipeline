<?php
/** Real native worker, task options, Polylang, WP-Cron and MySQL. All model responses are synthetic. */
require __DIR__ . '/translation-network-fixture.php';

use SWQ_Multilingual_Relations as Coordinator;
use SlyTranslate\TranslationQueue as NativeQueue;

update_option( 'slytranslate_translate_terms', '0' );
update_option( 'swq_ml_auto_coordinator', 'ja' );
update_option( 'swq_ml_history_notice_email', ( new ReflectionClass( Coordinator::class ) )->getConstant( 'HISTORY_NOTICE_SMTP_ADDRESS' ) );

function auto_entry(): array {
	global $task_key, $target;
	return get_option( $task_key )['targets'][$target];
}

function auto_job(): array {
	return get_option( 'slytranslate_queue_job_' . auto_entry()['job_id'] );
}

function auto_dispatch(): void {
	global $target, $kind;
	Coordinator::history_tick( 'first' === $kind ? 'ja' : $target );
	net_check( 'queued' === auto_entry()['status'], 'dispatched ' . $kind . ' ' . $target );
}

function auto_start( string $type, string $field = 'content', string $scenario = 'connect', string $lang = 'en' ): void {
	global $wire, $hits, $keys, $digests, $target, $id, $task_key, $mode, $kind, $fail_field, $existing;
	$target = $lang;
	$kind = $type;
	$mode = $scenario;
	$fail_field = $field;
	$wire = $hits = $keys = $digests = [];
	update_option( 'swq_ml_auto_targets', [ $target ] );
	update_option( 'slytranslate_new_post', '0' );
	$id = wp_insert_post( [
		'post_status' => 'draft', 'post_title' => '技术文章标题', 'post_excerpt' => '文章摘要说明',
		'post_content' => '<!-- wp:paragraph --><p>执行命令</p><!-- /wp:paragraph -->',
	], true );
	net_check( $id, 'new source for ' . $scenario . ' ' . $field );
	pll_set_post_language( $id, 'zh' );
	$existing = 0;
	if ( 'first' === $type ) {
		update_option( 'slytranslate_new_post', '1' );
		wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] );
		$task_key = 'swq_ml_auto_task_post_' . $id;
	} else {
		wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] );
		$existing = wp_insert_post( [ 'post_status' => 'publish', 'post_title' => 'Earlier version', 'post_content' => 'Keep me' ] );
		pll_set_post_language( $existing, $target );
		pll_save_post_translations( [ 'zh' => $id, $target => $existing ] );
		update_option( 'slytranslate_new_post', '1' );
		if ( 'manual' === $kind ) {
			$q = SWQ_AI_Translation_Pipeline::translate_bulk( [ 'post_ids' => [ $id ], 'source_language' => 'zh',
				'target_language' => $target, 'background' => true, 'overwrite' => true, 'model_slug' => NET_MODEL ] );
			net_check( $q, 'manual overwrite admitted' );
			$task_key = $q['tasks'][$id]['task_key'];
		} else {
			wp_update_post( [ 'ID' => $id, 'post_title' => '技术文章标题 2' ] );
			$task_key = array_key_last( Coordinator::auto_status( $id )['tasks'] );
		}
	}
	net_check( 'pending' === auto_entry()['status'] && ! $wire, 'no editor transport' );
	auto_dispatch();
}

function auto_worker( int $delay = 0 ): void {
	global $id;
	$job = auto_job();
	$args = [ $job['id'], $id ];
	$hook = NativeQueue::WORKER_HOOK;
	$time = wp_next_scheduled( $hook, $args );
	net_check( $time && wp_unschedule_event( $time, $hook, $args ), 'consume scheduled native event' );
	if ( $delay ) {
		$retry = $job['swq_connect_retry'];
		net_check( $time === $retry['not_before'] && abs( $time - time() - $delay ) < 12, 'persisted delay ' . $delay );
		$job['swq_connect_retry']['not_before'] = time() - 1;
		update_option( 'slytranslate_queue_job_' . $job['id'], $job, false );
	}
	wp_set_current_user( 0 );
	do_action( $hook, ...$args );
	net_check( 0 === get_current_user_id(), 'worker restores actor' );
	wp_set_current_user( 1 );
}

function auto_kept(): void {
	global $id, $target, $existing;
	net_check( $existing ? ( $existing === pll_get_post( $id, $target ) && 'Keep me' === get_post( $existing )->post_content ) :
		! pll_get_post( $id, $target ), 'no partial target or overwrite' );
}

function auto_done(): void {
	global $id, $target, $existing;
	$translated = pll_get_post( $id, $target );
	net_check( 'completed' === auto_entry()['status'] && $translated && 'publish' === get_post_status( $translated )
		&& ( ! $existing || $existing === $translated ) && 'Keep me' !== get_post( $translated )->post_content, 'published or updated the exact target' );
}

foreach ( [ [ 'first', 'content', 'en' ], [ 'edit', 'title', 'ja' ], [ 'manual', 'excerpt', 'de' ] ] as [ $type, $field, $lang ] ) {
	auto_start( $type, $field, 'connect', $lang );
	$job_id = auto_entry()['job_id'];
	auto_worker();
	$job = auto_job();
	$receipt = get_option( $keys[$field] );
	net_check( 'queued' === auto_entry()['status'] && ! $job['processed'] && ! $job['results'] && isset( $job['swq_connect_retry'] )
		&& 'not_submitted' === $receipt['failures'][0]['classification'], 'same FIFO item with a proven pre-send failure' );
	auto_kept();
	$before = $wire;
	$mode = 'ok';
	auto_worker();
	net_check( $before === $wire && $job === auto_job(), 'early event cannot retry' );
	Coordinator::history_tick( 'first' === $kind ? 'ja' : $target );
	auto_worker( 60 );
	auto_done();
	$expected = [ 'title', 'excerpt', 'content' ];
	array_splice( $expected, array_search( $field, $expected, true ), 0, [ $field ] );
	net_check( $job_id === auto_entry()['job_id'] && $expected === $wire && $hits === array_slice( $before, 0, -1 ), 'only failed unit retried, prior responses reused' );
	$done = get_option( $keys[$field] );
	net_check( $receipt['failures'] === $done['failures'] && 'received' === $done['status'] && $receipt['attempt'] !== $done['attempt'], 'attempt history preserved' );
	do_action( NativeQueue::WORKER_HOOK, $job_id, $id );
	net_check( $wire === $expected, 'duplicate delivery inert' );
}

auto_start( 'edit' );
auto_worker();
auto_worker( 60 );
auto_worker( 180 );
net_check( 'failed' === auto_entry()['status'] && 5 === count( $wire ) && 3 === count( get_option( $keys['content'] )['failures'] )
	&& is_wp_error( Coordinator::auto_resume( $task_key, $target ) ), 'two retries only, resume cannot refill the budget' );
auto_kept();
$exhausted = Coordinator::auto_connection_review( $task_key, $target );
net_check( ! is_wp_error( $exhausted ) && 'not_submitted' === $exhausted['classification'] && 5 === count( $wire ), 'exhaustion allows only an operator review' );

// A deterministic transport snapshot. Only the number of connections differs from
// a confirmed refusal. Recreate the pre-upgrade format without the native proof too.
function auto_uncertain( string $type = 'first', string $field = 'content', bool $legacy = false ): array {
	global $task_key, $target, $keys, $id, $wire;
	auto_start( $type, $field, 'unknown' );
	auto_worker();
	auto_kept();
	$job = auto_job();
	$key = $keys[$field];
	$row = get_option( $key );
	net_check( 'failed' === auto_entry()['status'] && 'sent' === $row['status']
		&& 'uncertain' === $row['failures'][0]['classification'] && ! isset( $job['swq_connect_retry'] )
		&& is_wp_error( Coordinator::auto_connection_review( $task_key, $target ) ), 'missing numeric evidence stops automatic and manual retries' );
	$f = &$row['failures'][0];
	$f['errno'] = $f['first_errno'] = $f['reported_errno'] = 7;
	$f['direct'] = true;
	$f['metrics'] = array_fill_keys( array_keys( $f['metrics'] ), 0 );
	$f['metrics']['connects'] = 1;
	unset( $f );
	update_option( $key, $row, false );
	$options = [];
	if ( $legacy ) {
		unset( $job['results'][0]['connection_failure'] );
		$options = [ 'receipt' => $key, 'prior' => implode( ',', array_slice( $keys, 0, -1 ) ) ];
		// The other language completed while the operator was investigating.
		$ja = wp_insert_post( [ 'post_status' => 'publish', 'post_title' => '別の記事', 'post_content' => '日本語' ] );
		pll_set_post_language( $ja, 'ja' );
		pll_save_post_translations( [ 'zh' => $id, 'ja' => $ja ] );
	} else {
		$job['results'][0]['connection_failure']['receipt_sha256'] = net_hash( $row );
	}
	update_option( 'slytranslate_queue_job_' . $job['id'], $job, false );
	$before = auto_entry();
	if ( $legacy ) {
		net_check( is_wp_error( Coordinator::auto_connection_review( $task_key, $target, [ 'receipt' => $key ] ) ), 'old receipt requires explicit ordered prefix' );
	}
	net_check( is_wp_error( Coordinator::auto_resume( $task_key, $target ) ) && $before === auto_entry(), 'bare resume does not lose native pointer' );
	$preview = Coordinator::auto_connection_review( $task_key, $target, $options );
	net_check( $preview, 'preview exact failed request' );
	net_check( $preview['receipt'] === $key && $preview['receipt_sha256'] === net_hash( $row )
		&& count( $preview['prior'] ) === count( $wire ) - 1 && $job === auto_job() && $before === auto_entry(), 'preview read only and bound to original prefix' );
	return $options + [ 'review-sha256' => $preview['review_sha256'], 'accept-possible-charge' => true, 'evidence-sha256' => net_hash( $before['failure_event'] ) ];
}

function auto_approve( array $approval ): void {
	global $task_key, $target, $mode;
	$mode = 'ok';
	net_check( Coordinator::auto_resume( $task_key, $target, $approval ), 'approve and resume through the original task' );
	net_check( is_wp_error( Coordinator::auto_resume( $task_key, $target, $approval ) ), 'duplicate resume denied' );
	auto_dispatch();
}

foreach ( [ [ 'first', 'content', true ], [ 'edit', 'excerpt', false ], [ 'manual', 'title', false ] ] as [ $type, $field, $legacy ] ) {
	$approval = auto_uncertain( $type, $field, $legacy );
	$row = get_option( $keys[$field] );
	$original = auto_job();
	$before = $wire;
	$ja = pll_get_post( $id, 'ja' );
	foreach ( [ 'accept-possible-charge' => false, 'review-sha256' => str_repeat( '0', 64 ), 'evidence-sha256' => '', 'receipt' => 'bad' ] as $key => $bad ) {
		net_check( is_wp_error( Coordinator::auto_resume( $task_key, $target, [ $key => $bad ] + $approval ) ), 'reject invalid ' . $key );
	}
	wp_set_current_user( 0 );
	net_check( is_wp_error( Coordinator::auto_resume( $task_key, $target, $approval ) ), 'no approval without operator permissions' );
	wp_set_current_user( 1 );
	net_check( $row === get_option( $keys[$field] ) && $original === auto_job(), 'invalid approvals cannot change receipts or job' );
	auto_approve( $approval );
	$retry_job = auto_entry()['job_id'];
	net_check( $row === get_option( $keys[$field] ) && $wire === $before, 'scheduling does not spend approval' );
	auto_worker();
	auto_done();
	$done = get_option( $keys[$field] );
	net_check( 'received' === $done['status'] && $row === $done['review']['original'] && $done['review']['job'] === $retry_job
		&& $original === get_option( 'slytranslate_queue_job_' . $original['id'] ), 'original job and original receipt retained in full' );
	net_check( 4 === count( $wire ) && $hits === array_slice( $before, 0, -1 ) && 2 === array_count_values( $wire )[$field]
		&& $ja === pll_get_post( $id, 'ja' ), 'one reviewed request plus remaining units only, sibling unchanged' );
	do_action( NativeQueue::WORKER_HOOK, $retry_job, $id );
	net_check( 4 === count( $wire ) && is_wp_error( Coordinator::auto_resume( $task_key, $target, $approval ) ), 'no second consumption' );
}

// Changes between authorization, dispatch, replay and consumption must spend nothing.
foreach ( [ 'target', 'source', 'group', 'prefix', 'request', 'native', 'approval', 'crash', 'again' ] as $case ) {
	$approval = auto_uncertain( 'target' === $case ? 'manual' : 'first' );
	$original = auto_job();
	$receipt = $keys['content'];
	$sent = get_option( $receipt );
	$before = $wire;
	auto_approve( $approval );
	if ( 'target' === $case ) {
		wp_update_post( [ 'ID' => $existing, 'post_title' => 'Editor changed this' ] );
	} elseif ( 'source' === $case ) {
		wp_update_post( [ 'ID' => $id, 'post_title' => '技术文章标题 changed' ] );
	} elseif ( 'group' === $case ) {
		update_option( 'slytranslate_new_post', '0' );
		$partial = wp_insert_post( [ 'post_title' => 'Manual draft', 'post_status' => 'draft' ] );
		pll_set_post_language( $partial, $target );
		pll_save_post_translations( [ 'zh' => $id, $target => $partial ] );
	} elseif ( 'prefix' === $case ) {
		delete_option( $keys['title'] );
	} elseif ( 'request' === $case ) {
		$changed = static function ( $args, $url ) {
			if ( NET_ENDPOINT === $url && str_contains( $args['body'], 'SWQTRANSLATIONTAILGUARDEND' ) ) { $args['body'] .= ' '; }
			return $args;
		};
		add_filter( 'http_request_args', $changed, PHP_INT_MAX, 2 );
	} elseif ( 'approval' === $case ) {
		$stored = get_option( $task_key );
		$stored['targets'][$target]['connection_review']['prior'] = [];
		update_option( $task_key, $stored, false );
	} elseif ( 'native' === $case ) {
		$original['results'][0]['error'] .= ' changed';
		update_option( 'slytranslate_queue_job_' . $original['id'], $original, false );
	} else {
		// Simulate no completion hook after the reservation, or a second real loopback refusal.
		$mode = 'crash' === $case ? 'legacy' : 'connect';
	}
	auto_worker();
	if ( isset( $changed ) ) { remove_filter( 'http_request_args', $changed, PHP_INT_MAX ); unset( $changed ); }
	$after = get_option( $receipt );
	net_check( 'failed' === auto_entry()['status'], 'fail closed ' . $case );
	if ( in_array( $case, [ 'crash', 'again' ], true ) ) {
		net_check( 4 === count( $wire ) && 'sent' === $after['status'] && $after['review']['original'] === $sent
			&& is_wp_error( Coordinator::auto_resume( $task_key, $target, $approval ) )
			&& is_wp_error( Coordinator::auto_resume( $task_key, $target ) ), 'spent review never replenished ' . $case );
	} else {
		net_check( $after === $sent && $before === $wire, 'no new send or consumption ' . $case );
	}
	if ( 'group' === $case ) {
		net_check( 'draft' === get_post_status( $partial ) && 'Manual draft' === get_post( $partial )->post_title, 'manual draft kept' );
	} else { auto_kept(); }
}

auto_start( 'edit', 'content', 'connect' );
auto_worker();
$old_job = auto_job();
$before = $wire;
wp_update_post( [ 'ID' => $existing, 'post_content' => 'Manual edit' ] );
auto_worker( 60 );
net_check( 'failed' === auto_entry()['status'] && auto_job()['id'] === $old_job['id'] && $before === $wire
	&& 'Manual edit' === get_post( $existing )->post_content, 'automatic overwrite protects an edit during backoff' );

auto_start( 'first', 'content', 'connect' );
auto_worker();
$before = $wire;
$old = get_option( $keys['excerpt'] );
update_option( $keys['excerpt'], $old + [ 'changed' => true ], false );
auto_worker( 60 );
net_check( 'failed' === auto_entry()['status'] && $before === $wire, 'changed prefix stops a deferred attempt' );

auto_start( 'first', 'content', '429' );
auto_worker();
net_check( 'failed' === auto_entry()['status'] && is_wp_error( Coordinator::auto_connection_review( $task_key, $target ) ), 'HTTP 429 stays outside connection review' );
$mode = 'ok';
net_check( Coordinator::auto_resume( $task_key, $target ), 'existing 429 resume' );
auto_dispatch();
auto_worker();
auto_done();
net_check( 4 === count( $wire ) && isset( get_option( $keys['content'] )['prior_rejection'] ), 'one confirmed rejection followed by success' );

auto_start( 'edit', 'title', 'unknown' );
auto_worker();
$failure = auto_entry();
$event = net_hash( [ $target, $task_key, 0, $failure['job_id'], [ 'source_id' => $id, 'code' => $failure['error'] ] + $failure['failure_event'] ] );
$sent_mail = [];
$log_notice = static function ( $to, $subject, $message ) use ( &$sent_mail ) {
	$sent_mail[] = $message;
	return 'accepted';
};
Coordinator::history_notice_send( $event, $log_notice );
Coordinator::history_notice_send( $event, $log_notice );
net_check( 1 === count( $sent_mail ) && str_contains( $sent_mail[0], 'auto review-connection' )
	&& str_contains( $sent_mail[0], '尚未确认' ) && ! str_contains( $sent_mail[0], 'cURL error' )
	&& ! str_contains( $sent_mail[0], 'openai-api.' ) && ! str_contains( $sent_mail[0], 'auto resume' ), 'one redacted review-first notice for wrapped network failure' );
echo "PASS automatic network matrix, no external HTTP\n";
