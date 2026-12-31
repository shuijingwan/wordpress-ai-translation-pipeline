<?php
/** Real WordPress/Polylang/SlyTranslate/Connector integration; all HTTP is intercepted. */
if ( PHP_SAPI !== 'cli' || $argc !== 2 ) {
	throw new RuntimeException( 'Usage: php <network-integration-test> /path/to/prepared-local-fixture' );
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
$fail_field = 'content';
$id = 0;
$wire = [];
$hits = [];
$keys = [];
$digests = [];
$fixture_error = 'cURL error 7: Failed to connect to openai-api.shuijingwanwq.com port 8443: Connection timed out';
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$target, &$id, &$mode, &$wire, &$hits, &$keys, &$digests, &$fail_field, $fixture_error ) {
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
	if ( ! preg_match( '~\n\nZH:\n\n(.*?)\n\n(EN|JA|DE):$~s', $prompt, $m ) ) { throw new RuntimeException( 'Unexpected frame.' ); }
	$unit = str_contains( $m[1], 'SWQTRANSLATIONTAILGUARDEND' ) ? 'content' : ( str_contains( $m[1], '文章摘要说明' ) ? 'excerpt' : 'title' );
	$run = get_option( 'swq_ml_history_run_' . $target );
	if ( $run ) {
		$key = NET_PREFIX . net_hash( [ $run['plan'], $id, $target, $args['body'] ] );
	} elseif ( 'first' === $GLOBALS['kind'] ) {
		$key = 'swq_ml_auto_api_' . net_hash( [ hash( 'sha256', 'swq_ml_auto_task_post_' . $id ), $id, $target, $args['body'] ] );
	} else {
		$scope = ( new ReflectionProperty( SWQ_AI_Translation_Pipeline::class, 'history_receipts' ) )->getValue();
		$key = 'swq_ml_overwrite_api_' . net_hash( [ $scope['plan'], $id, $target, $args['body'] ] );
	}
	$keys[$unit] = $key;
	$digests[$unit] = hash( 'sha256', $args['body'] );
	if ( false !== $pre ) {
		$hits[] = is_wp_error( $pre ) ? $pre->get_error_code() : $unit;
		return $pre;
	}
	$wire[] = $unit;
	if ( $fail_field === $unit && in_array( $mode, [ 'connect', 'timeout', 'legacy', 'unknown' ], true ) ) {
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
	if ( $fail_field === $unit && in_array( $mode, [ '429', '503' ], true ) ) {
		return apply_filters( 'http_response', net_reply( [ 'error' => [ 'message' => 'fixture' ] ], (int) $mode ), $args, $url );
	}
	$translated = strtr( $m[1], match ( $target ) {
		'en' => [ '技术文章标题' => 'Technical article', '文章摘要说明' => 'Summary', '执行命令' => 'Run the command' ],
		'ja' => [ '技术文章标题' => '技術記事のタイトル', '文章摘要说明' => '記事の概要です', '执行命令' => 'コマンドを実行します' ],
		'de' => [ '技术文章标题' => 'Technischer Beitrag', '文章摘要说明' => 'Kurze Zusammenfassung', '执行命令' => 'Befehl ausführen' ],
	} );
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
