<?php
/** History FIFO network recovery with the shared offline transport. */
require __DIR__ . '/translation-network-fixture.php';
add_action( 'pre_get_posts', static function ( $query ) use ( &$id ) {
	if ( 'zh' === $query->get( 'lang' ) && 'ids' === $query->get( 'fields' ) && 'post' === $query->get( 'post_type' ) && is_array( $query->get( 'orderby' ) ) ) {
		$query->set( 'post__in', [ $id ] );
	}
} );

function net_start( string $scenario, string $lang = 'ja' ): array {
	global $id, $wire, $hits, $keys, $digests, $target, $mode;
	$target = $lang;
	$mode = $scenario;
	$wire = $hits = $keys = $digests = [];
	foreach ( [ 'swq_ml_history_run_', 'swq_ml_history_job_' ] as $prefix ) { delete_option( $prefix . $target ); }
	$id = wp_insert_post( [
		'post_status' => 'publish', 'post_title' => '技术文章标题', 'post_excerpt' => '文章摘要说明',
		'post_content' => '<!-- wp:paragraph --><p>执行命令</p><!-- /wp:paragraph -->',
	], true );
	net_check( $id, 'disposable source ' . $scenario . ' ' . $target );
	pll_set_post_language( $id, 'zh' );
	$plan = SWQ_Multilingual_Relations::history_preview( $target, 0 );
	net_check( ! is_wp_error( $plan ) && [ $id ] === $plan['post_ids'], 'one source in approved order' );
	$run = SWQ_Multilingual_Relations::history_run_start( $target, $plan['id'] );
	net_check( $run, 'native job started' );
	return $run;
}

function net_run( bool $advance = false ): array {
	global $target, $id;
	$run = get_option( 'swq_ml_history_run_' . $target );
	$key = 'slytranslate_queue_job_' . $run['job_id'];
	$args = [ $run['job_id'], $id ];
	$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
	$ts = wp_next_scheduled( $hook, $args );
	net_check( $ts, 'one native event' );
	wp_unschedule_event( $ts, $hook, $args );
	if ( $advance ) {
		$job = get_option( $key );
		net_check( ( $job['swq_connect_retry']['not_before'] ?? 0 ) === $ts && $ts > time(), 'backoff persisted before redispatch' );
		$job['swq_connect_retry']['not_before'] = time() - 1;
		update_option( $key, $job, false );
	}
	do_action( $hook, ...$args );
	return get_option( 'swq_ml_history_run_' . $target );
}

function net_resume(): array {
	global $target;
	$run = SWQ_Multilingual_Relations::history_run_control( $target, 'resume' );
	net_check( $run, 'resume through the existing coordinator' );
	return $run;
}


foreach ( [ 'ja', 'de' ] as $lang ) {
	$trace = ( new ReflectionClass( SWQ_AI_Translation_Pipeline::class ) )->getConstant( 'TRACE_FILE' );
	clearstatcache( true, $trace );
	$offset = is_file( $trace ) ? filesize( $trace ) : 0;
	$start = net_start( 'connect', $lang );
	$run = net_run();
	$receipt = get_option( $keys['content'] );
	net_check( 'running' === $run['status'] && $run['job_id'] === $start['job_id'] && 0 === $run['cursor'], 'connection failure defers the same FIFO item' );
	net_check( 'not_submitted' === $receipt['failures'][0]['classification'] && 7 === $receipt['failures'][0]['errno'], 'numeric evidence preserved' );
	$mode = 'ok';
	$run = net_run( true );
	net_check( 'completed' === $run['status'] && 1 === $run['cursor'] && 'publish' === get_post_status( pll_get_post( $id, $lang ) ), 'successful bounded recovery and publication' );
	net_check( [ 'title', 'excerpt', 'content', 'content' ] === $wire && [ 'title', 'excerpt' ] === $hits, 'exact 200 replay, one new content attempt' );
	$lines = file_get_contents( $trace, false, null, $offset );
	$usage = 0;
	foreach ( explode( "\n", trim( $lines ) ) as $line ) {
		$record = json_decode( $line, true );
		if ( 'openai_usage' === ( $record['event'] ?? '' ) && $id === $record['data']['post_id'] && $target === $record['data']['target_language'] ) { ++$usage; }
	}
	net_check( 3 === $usage, 'reused completions never double count usage' );
	$received = get_option( $keys['content'] );
	net_check( 'received' === $received['status'] && $receipt['failures'] === $received['failures'], 'first failure survives later 200' );
}


function net_review_fixture(): array {
	global $target, $id, $keys, $digests;
	net_start( 'legacy' );
	$run = net_run();
	$job = get_option( 'slytranslate_queue_job_' . $run['job_id'] );
	$key = $keys['content'];
	// Simulate the exact pre-upgrade schema in this disposable DB only.
	$r = get_option( $key );
	$before = [];
	foreach ( [ 'status', 'model', 'reasoning_effort', 'max_completion_tokens', 'stream', 'plan', 'post_id', 'target', 'sent_at' ] as $name ) { $before[$name] = $r[$name]; }
	update_option( $key, $before, false );
	// Pre-index sites have neither the pointer nor owner metadata on the earlier responses.
	delete_option( 'swq_ml_attempt_' . net_hash( [ $run['plan'], $id, $target ] ) );
	foreach ( [ 'title', 'excerpt' ] as $unit ) {
		$prior = get_option( $keys[$unit] );
		unset( $prior['owner'] );
		update_option( $keys[$unit], $prior, false );
	}
	net_check( 'blocked' === $run['status'] && 'prompt_network_error' === $job['results'][0]['error_code'] && ! pll_get_post( $id, $target ), 'original legacy connection failure' );
	return [
		'target' => $target, 'source' => $id, 'plan' => $run['plan'], 'source-hash' => $run['source_hash'], 'job' => $run['job_id'],
		'job-sha256' => net_hash( $job ), 'request-sha256' => $digests['content'], 'receipt' => $key, 'receipt-sha256' => net_hash( $before ),
		'prior' => $keys['title'] . ',' . $keys['excerpt'], 'evidence-sha256' => net_hash( $run['error'] ), 'accept-possible-charge' => true,
	];
}

$review = [ SWQ_AI_Translation_Pipeline::class, 'review_history_connection' ];
$options = net_review_fixture();
$original = get_option( $options['receipt'] );
foreach ( [
	'job' => 'anotherjob', 'source' => $id + 1, 'plan' => str_repeat( '0', 64 ), 'source-hash' => str_repeat( '2', 64 ),
	'job-sha256' => str_repeat( '3', 64 ), 'receipt-sha256' => str_repeat( '4', 64 ), 'prior' => $options['receipt'], 'accept-possible-charge' => false,
] as $name => $value ) {
	net_check( is_wp_error( $review( [ $name => $value ] + $options ) ), 'reject invalid review ' . $name );
}
wp_update_post( [ 'ID' => $id, 'post_title' => '已经更改' ] );
net_check( is_wp_error( $review( $options ) ), 'uncached source changed' );
wp_update_post( [ 'ID' => $id, 'post_title' => '技术文章标题' ] );
net_check( $review( $options ), 'CLI operator approves one exact legacy request' );
net_check( is_wp_error( $review( $options ) ) && $original === get_option( $options['receipt'] ), 'duplicate review refused and original sent untouched' );
$mode = 'ok';
$resumed = net_resume();
$job_option = 'slytranslate_queue_job_' . $resumed['job_id'];
// Independent connection holds the item mutex, just like a competing worker.
$other = new wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
$mutex = 'swq_item_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':' . $job_option . ':' . $id ), 0, 48 );
net_check( '1' === (string) $other->get_var( $other->prepare( 'SELECT GET_LOCK(%s, 0)', $mutex ) ), 'second connection acquired native worker mutex' );
do_action( SlyTranslate\TranslationQueue::WORKER_HOOK, $resumed['job_id'], $id );
net_check( $original === get_option( $options['receipt'] ) && count( $wire ) === 3, 'competing worker cannot consume approval' );
$other->get_var( $other->prepare( 'SELECT RELEASE_LOCK(%s)', $mutex ) );
$other->close();
$run = net_run();
$done = get_option( $options['receipt'] );
net_check( 'completed' === $run['status'] && [ 'title', 'excerpt' ] === $hits && [ 'title', 'excerpt', 'content', 'content' ] === $wire, 'review reuses both 200s before the sole authorized send' );
net_check( $original === $done['review']['original'] && $resumed['job_id'] === $done['review']['job'] && 'received' === $done['status'], 'original bytes and consumption identity preserved' );
net_check( ! $invoke( 'receipt_write', $options['receipt'], $original, $original + [ 'stale' => true ] ), 'stale snapshot cannot win compare-and-swap' );
net_check( ! $invoke( 'receipt_write', $options['receipt'], null, $original ), 'insert race cannot overwrite received response' );
do_action( SlyTranslate\TranslationQueue::WORKER_HOOK, $resumed['job_id'], $id );
net_check( count( $wire ) === 4 && $done === get_option( $options['receipt'] ) && is_wp_error( $review( $options ) ), 'repeat delivery and command cannot send twice' );

$options = net_review_fixture();
$partial = wp_insert_post( [ 'post_status' => 'draft', 'post_title' => 'Partial target' ] );
pll_set_post_language( $partial, $target );
pll_save_post_translations( [ 'zh' => $id, $target => $partial ] );
net_check( is_wp_error( $review( $options ) ) && is_wp_error( SWQ_Multilingual_Relations::history_run_control( $target, 'resume' ) ), 'partial target blocks both review and resume' );
wp_update_post( [ 'ID' => $partial, 'post_status' => 'publish' ] );
net_check( is_wp_error( $review( $options ) ), 'published target prevents recovery' );

foreach ( [ 'request', 'model', 'prefix', 'job', 'interrupted', 'timeout', 'connect' ] as $case ) {
	$options = net_review_fixture();
	$mode = 'ok';
	$before = get_option( $options['receipt'] );
	net_check( $review( $options ), 'approved fixture ' . $case );
	if ( 'job' === $case ) {
		$old_key = 'slytranslate_queue_job_' . $options['job'];
		$old = get_option( $old_key );
		$old['results'][0]['error'] .= ' changed';
		update_option( $old_key, $old, false );
	}
	$resumed = net_resume();
	if ( in_array( $case, [ 'request', 'model', 'prefix' ], true ) ) {
		$mutate = static function ( $args, $url ) use ( $case ) {
			if ( NET_ENDPOINT === $url && ( 'prefix' === $case || str_contains( $args['body'], 'SWQTRANSLATIONTAILGUARDEND' ) ) ) {
				$args['body'] = 'model' === $case ? str_replace( NET_MODEL, 'other-model', $args['body'] ) : $args['body'] . ' ';
			}
			return $args;
		};
		add_filter( 'http_request_args', $mutate, PHP_INT_MAX, 2 );
	} elseif ( 'interrupted' === $case ) {
		$mode = 'legacy'; // No terminal HTTP hook after consumption.
	} elseif ( 'timeout' === $case || 'connect' === $case ) { $mode = $case; }
	$run = net_run();
	if ( isset( $mutate ) ) { remove_filter( 'http_request_args', $mutate, PHP_INT_MAX ); unset( $mutate ); }
	$after = get_option( $options['receipt'] );
	net_check( 'blocked' === $run['status'] && ! pll_get_post( $id, $target ), 'fail closed on ' . $case );
	if ( in_array( $case, [ 'interrupted', 'timeout', 'connect' ], true ) ) {
		net_check( isset( $after['review']['consumed_at'] ) && count( $wire ) === 4 && 'sent' === $after['status'], 'consume before any result ' . $case );
		$mode = 'ok';
		net_resume();
		$run = net_run();
		net_check( 'blocked' === $run['status'] && 4 === count( $wire ) && $after === get_option( $options['receipt'] ), 'no re-consumption after ' . $case );
	} else {
		net_check( $before === $after && 3 === count( $wire ), 'changed ' . $case . ' cannot initiate another send' );
	}
}

net_start( 'connect' );
net_run();
net_run( true );
$run = net_run( true );
$failed = get_option( $keys['content'] );
net_check( 'blocked' === $run['status'] && 5 === count( $wire ) && count( $failed['failures'] ) === 3, 'exactly two additional connection attempts' );
net_check( 3 === count( array_unique( array_column( $failed['failures'], 'attempt' ) ) ), 'unique attempts with preserved diagnostics' );
$mode = 'ok';
net_resume();
$run = net_run();
net_check( 'blocked' === $run['status'] && count( $wire ) === 5, 'ordinary resume cannot replenish exhausted transport attempts' );

foreach ( [ 'unknown', 'timeout', '503', '429' ] as $scenario ) {
	net_start( $scenario );
	$run = net_run();
	$failed = get_option( $keys['content'] );
	net_check( 'blocked' === $run['status'] && ! pll_get_post( $id, $target ), 'initial stop for ' . $scenario );
	if ( 'timeout' === $scenario || 'unknown' === $scenario ) {
		net_check( 'uncertain' === $failed['failures'][0]['classification'] && ! str_contains( serialize( $failed ), 'cURL error' ), 'no replay from error text alone, diagnostic redacted' );
	}
	net_resume();
	$run = net_run();
	if ( '429' === $scenario ) {
		$next = get_option( $keys['content'] );
		net_check( 4 === count( $wire ) && $next['prior_rejection']['response'] === $failed['response'], 'one original 429 retry' );
		net_resume();
		$run = net_run();
	}
	net_check( 'blocked' === $run['status'] && count( $wire ) === ( '429' === $scenario ? 4 : 3 ), 'no unsafe or repeated retry for ' . $scenario );
}


// Deterministic transfer matrix including multi-exec, proxies, absent evidence and a partial response.
$empty = array_fill_keys( [ 'http_code', 'redirect_count', 'connects', 'proxy_code', 'request_size', 'header_size', 'upload', 'download', 'connect_time', 'pretransfer_time', 'starttransfer_time' ], 0 );
foreach ( [
	[ 'DNS lookup failure', 6, 6, true, [], true ],
	[ 'direct TCP refusal', 7, 7, true, [], true ],
	[ 'connect timeout reported as 28', 28, 28, true, [], false ],
	[ 'timeout after sending', 28, 28, true, [ 'upload' => 900 ], false ],
	[ 'partial response', 18, 18, true, [ 'download' => 4 ], false ],
	[ 'TLS negotiation', 35, 35, true, [], false ],
	[ 'proxy enabled', 7, 7, false, [], false ],
	[ 'earlier write failure', 7, 23, true, [], false ],
	[ 'earlier decode failure', 7, 61, true, [], false ],
	[ 'redirect', 7, 7, true, [ 'redirect_count' => 1 ], false ],
	[ 'bytes sent', 7, 7, true, [ 'request_size' => 23 ], false ],
	[ 'incomplete counters', 6, 6, true, [ 'upload' => null ], false ],
	[ 'response status', 7, 7, true, [ 'http_code' => 200 ], false ],
	[ 'prior connect', 7, 7, true, [ 'connects' => 1 ], false ],
	[ 'no numeric result', null, null, true, [], false ],
] as [ $case, $errno, $first, $direct, $metrics, $eligible ] ) {
	$error = new WP_Error( 'http_request_failed', "cURL error $errno: synthetic" );
	net_check( $eligible === $invoke( 'connection_failed_before_send', $errno, $first, $direct, NET_ENDPOINT, $metrics + $empty, $error ), "classification $case" );
}

// Refuse both a lost pre-send reservation and an unpersisted 200, even after restart.
foreach ( [ 'reserve', 'response', 'diagnostic' ] as $fault ) {
	net_start( 'diagnostic' === $fault ? 'connect' : 'ok' );
	$inject = static function ( $sql ) use ( $fault, $wpdb ) {
		if ( ! str_contains( $sql, NET_PREFIX ) ) { return $sql; }
		$insert = str_starts_with( $sql, 'INSERT IGNORE' );
		$update = str_starts_with( $sql, 'UPDATE' ) && str_contains( $sql, 'BINARY option_value' );
		if ( ( 'reserve' === $fault && $insert ) || ( 'response' === $fault && $update && str_contains( $sql, 'received_at' ) )
			|| ( 'diagnostic' === $fault && $update && str_contains( $sql, 'not_submitted' ) ) ) {
			return "UPDATE {$wpdb->options} SET option_value=option_value WHERE 1=0";
		}
		return $sql;
	};
	add_filter( 'query', $inject );
	$run = net_run();
	remove_filter( 'query', $inject );
	net_check( 'blocked' === $run['status'] && ! pll_get_post( $id, $target ), "database fault $fault blocks publication" );
	if ( 'reserve' === $fault ) {
		net_check( ! $wire, 'no transport when reservation fails' );
	} else {
		$key = $keys[ 'response' === $fault ? 'title' : 'content' ];
		$before = get_option( $key );
		net_check( 'sent' === $before['status'] && empty( $before['failures'] ) && empty( $before['response'] ), "original sent survives $fault" );
		$mode = 'ok';
		$n = count( $wire );
		net_resume();
		$run = net_run();
		net_check( 'blocked' === $run['status'] && $before === get_option( $key ) && $n === count( $wire ), "no replay after $fault storage failure" );
	}
}

net_review_fixture();
$mode = 'ok';
net_resume();
$run = net_run();
net_check( 'blocked' === $run['status'] && count( $wire ) === 3 && in_array( 'swq_history_api_unconfirmed', $hits, true ), 'unreviewed legacy sent remains blocked' );
// Exercise notification deduplication using a local callback, never the SMTP transport.
$address = ( new ReflectionClass( SWQ_Multilingual_Relations::class ) )->getConstant( 'HISTORY_NOTICE_SMTP_ADDRESS' );
update_option( 'swq_ml_history_notice_email', $address, false );
net_start( 'timeout' );
$run = net_run();
$notice = net_hash( [ $target, $run['plan'], $run['cursor'], $run['job_id'], $run['error'] ] );
$deliveries = 0;
$deliver = static function ( $to, $subject, $body ) use ( &$deliveries ) {
	++$deliveries;
	net_check( ! str_contains( $body, 'cURL error' ) && str_contains( $body, 'prompt_network_error' ), 'network notice uses a safe identifier' );
	return 'accepted';
};
foreach ( [ 1, 2 ] as $call ) {
	SWQ_Multilingual_Relations::history_tick( $target );
	SWQ_Multilingual_Relations::history_notice_send( $notice, $deliver );
}
net_check( 1 === $deliveries && 'accepted' === get_option( 'swq_ml_history_notice_event_' . $notice )['status'], 'one notification for one blocked network event' );
echo "PASS network recovery matrix, zero paid test requests\n";
