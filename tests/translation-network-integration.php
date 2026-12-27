<?php
/** Real WordPress/Polylang/SlyTranslate/Connector integration; all HTTP is intercepted. */
if ( PHP_SAPI !== 'cli' || $argc !== 2 ) {
	throw new RuntimeException( 'Usage: php translation-network-integration.php /path/to/prepared-local-fixture' );
}
$root = realpath( $argv[1] );
$local_root = realpath( __DIR__ . '/../tmp' );
if ( ! $root || ! ( ( $local_root && str_starts_with( $root, $local_root . '/' ) ) || str_starts_with( $root, '/tmp/' ) ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'Use an explicitly marked disposable WordPress fixture.' );
}
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
$bootstrap_block = static fn() => new WP_Error( 'fixture_network_blocked', 'No HTTP during fixture bootstrap.' );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => $bootstrap_block, 'accepted_args' => 0 ];
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
	throw new RuntimeException( 'Refusing to modify a non-fixture database or use uncontrolled HTTP.' );
}
if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
	throw new RuntimeException( 'Enable WP-Cron only in this disposable fixture to test the native queue transport.' );
}
wp_set_current_user( 1 );
remove_filter( 'pre_http_request', $bootstrap_block, PHP_INT_MAX );
$invoke = static fn( $m, ...$args ) => ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, $m ) )->invoke( null, ...$args );

const NET_MODEL = 'gpt-6.2-sol';
const NET_ENDPOINT = 'https://openai-api.shuijingwanwq.com:8443/v1/chat/completions';
const NET_PREFIX = 'swq_ml_history_api_';

function net_check( $ok, string $name ): void {
	if ( ! $ok || is_wp_error( $ok ) ) { throw new RuntimeException( 'FAIL ' . $name . ( is_wp_error( $ok ) ? ' ' . $ok->get_error_code() : '' ) ); }
	echo "PASS $name\n";
}

function net_hash( $v ): string { return hash( 'sha256', serialize( $v ) ); }
function net_reply( array $body, int $status = 200 ): array {
	return [ 'headers' => [], 'body' => wp_json_encode( $body ), 'response' => [ 'code' => $status, 'message' => 'Fixture' ], 'cookies' => [], 'filename' => null ];
}

$target = 'ja';
$mode = 'ok';
$id = 0;
$wire = [];
$hits = [];
$keys = [];
$digests = [];
$fixture_error = 'cURL error 7: Failed to connect to openai-api.shuijingwanwq.com port 8443: Connection timed out';
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$target, &$id, &$mode, &$wire, &$hits, &$keys, &$digests, $fixture_error ) {
	if ( 'GET' === $args['method'] && str_ends_with( $url, '/models' ) ) {
		return net_reply( [ 'object' => 'list', 'data' => [ [ 'id' => NET_MODEL, 'object' => 'model' ] ] ] );
	}
	if ( 'GET' === $args['method'] && $target . '.swq-p0.test' === wp_parse_url( $url, PHP_URL_HOST ) ) {
		return [ 'body' => '<html lang="' . $target . '"><head><link rel="canonical" href="' . esc_attr( $url ) . '"></head></html>' ] + net_reply( [] );
	}
	if ( NET_ENDPOINT !== $url || 'POST' !== $args['method'] ) { return new WP_Error( 'offline', 'Unlisted transport blocked.' ); }
	$body = json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR );
	$prompt = $body['messages'][0]['content'];
	if ( is_array( $prompt ) ) { $prompt = implode( '', array_column( $prompt, 'text' ) ); }
	if ( ! preg_match( '~\n\nZH:\n\n(.*?)\n\n(JA|DE):$~s', $prompt, $m ) ) { throw new RuntimeException( 'Unexpected frame.' ); }
	$unit = str_contains( $m[1], 'SWQTRANSLATIONTAILGUARDEND' ) ? 'content' : ( str_contains( $m[1], '文章摘要说明' ) ? 'excerpt' : 'title' );
	$run = get_option( 'swq_ml_history_run_' . $target );
	$key = NET_PREFIX . net_hash( [ $run['plan'], $id, $target, $args['body'] ] );
	$keys[$unit] = $key;
	$digests[$unit] = hash( 'sha256', $args['body'] );
	if ( false !== $pre ) {
		$hits[] = is_wp_error( $pre ) ? $pre->get_error_code() : $unit;
		return $pre;
	}
	$wire[] = $unit;
	if ( 'content' === $unit && in_array( $mode, [ 'connect', 'timeout', 'legacy', 'unknown' ], true ) ) {
		$error = new WP_Error( 'http_request_failed', 'timeout' === $mode ? 'cURL error 28: response timeout' : $fixture_error );
		if ( 'legacy' === $mode ) { return $error; }
		if ( 'connect' === $mode ) {
			// Real errno 7 from loopback only. No headers, POST data, TLS or HTTP request.
			$ch = curl_init( $url );
			$host = wp_parse_url( $url, PHP_URL_HOST );
			if ( ! curl_setopt_array( $ch, [
				CURLOPT_CONNECT_ONLY => true, CURLOPT_TIMEOUT => 2, CURLOPT_PROXY => '',
				CURLOPT_CONNECT_TO => [ "$host:8443:127.0.0.1:1" ], CURLOPT_RESOLVE => [ "$host:8443:127.0.0.1" ],
			] ) ) { throw new RuntimeException( 'Could not pin loopback.' ); }
			$hooks = new WP_HTTP_Requests_Hooks( $url, $args );
			$hooks->dispatch( 'curl.before_send', [ &$ch ] );
			curl_exec( $ch );
			$hooks->dispatch( 'curl.after_send' );
			net_check( 7 === curl_errno( $ch ), 'real loopback port refused before HTTP' );
		}
		do_action( 'http_api_debug', $error, 'response', 'WpOrg\Requests\Requests', $args, $url );
		return $error;
	}
	if ( 'content' === $unit && in_array( $mode, [ '429', '503' ], true ) ) {
		return apply_filters( 'http_response', net_reply( [ 'error' => [ 'message' => 'fixture' ] ], (int) $mode ), $args, $url );
	}
	$translated = strtr( $m[1], 'ja' === $target
		? [ '技术文章标题' => '技術記事のタイトル', '文章摘要说明' => '記事の概要です', '执行命令' => 'コマンドを実行します' ]
		: [ '技术文章标题' => 'Technischer Beitrag', '文章摘要说明' => 'Kurze Zusammenfassung', '执行命令' => 'Befehl ausführen' ] );
	$reply = net_reply( [
		'object' => 'chat.completion', 'id' => 'local', 'created' => time(), 'model' => NET_MODEL,
		'choices' => [ [ 'index' => 0, 'finish_reason' => 'stop', 'message' => [ 'role' => 'assistant', 'content' => '<slytranslate-output>' . $translated . '</slytranslate-output>' ] ] ],
		'usage' => [ 'prompt_tokens' => 120, 'completion_tokens' => 80, 'total_tokens' => 200 ],
	] );
	return apply_filters( 'http_response', $reply, $args, $url );
}, PHP_INT_MAX, 3 );

delete_option( 'slytranslate_meta_translate' );
delete_option( 'slytranslate_meta_clear' );
SlyTranslate\MetaTranslationService::reset_cache();
add_filter( 'pre_wp_mail', '__return_true' );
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
