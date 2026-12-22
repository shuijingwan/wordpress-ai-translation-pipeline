<?php
/** Real isolated WordPress and HTTPS loopback transport; started by p6-public-origin-integration.py. */
$root = realpath( $argv[1] ?? '' );
$port = (int) ( $argv[2] ?? 0 );
$ca = realpath( $argv[3] ?? '' );
$refused_port = (int) ( $argv[4] ?? 0 );
if ( PHP_SAPI !== 'cli' || ! $root || ! str_starts_with( $root, realpath( __DIR__ . '/../tmp' ) . '/' ) || ! is_file( $root . '/.swq-p0-test-fixture' ) || $port < 1024 || $refused_port < 1024 || ! $ca ) { throw new RuntimeException( 'Use the disposable WordPress and TLS fixture.' ); }
$hosts = [ 'zh' => 'zh.swq-p0.test', 'en' => 'en.swq-p0.test', 'ja' => 'ja.swq-p0.test', 'de' => 'de.swq-p0.test' ];
$homes = array_map( static fn( $host ) => "https://$host:$port", $hosts );
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = $hosts['zh'];
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTPS'] = 'on';
define( 'WP_ADMIN', true );
define( 'PLL_CACHE_HOME_URL', false );
define( 'PLL_CACHE_LANGUAGES', false );
define( 'WP_ACCESSIBLE_HOSTS', implode( ',', $hosts ) . ',external.swq-p0.test' );
$bootstrap_block = static fn() => new WP_Error( 'fixture_network_blocked' );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => $bootstrap_block, 'accepted_args' => 0 ];
$GLOBALS['wp_filter']['option_polylang'][PHP_INT_MAX][] = [ 'function' => static function ( $option ) use ( $homes ) { $option['domains'] = $homes; return $option; }, 'accepted_args' => 1 ];
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! WP_HTTP_BLOCK_EXTERNAL ) { throw new RuntimeException( 'Unsafe fixture.' ); }
remove_filter( 'pre_http_request', $bootstrap_block, PHP_INT_MAX );
remove_action( 'shutdown', '_wp_cron' );

function origin_check( $condition, string $label ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	echo "PASS $label\n";
}

$verify = new ReflectionMethod( SWQ_Multilingual_Relations::class, 'verify_published_url' );
$error_code = static fn( $result ) => is_wp_error( $result ) ? $result->get_error_code() : '';
$allowed_hosts = array_merge( array_values( $hosts ), [ 'external.swq-p0.test' ] );
$trusted = true;
$nested = false;
$seen_requests = 0;
$intercept = false;
// Restrict every real HTTP request to the local TLS fixture. Ordinary requests are explicitly
// routed to an unused loopback address by the test hook, never to the Internet.
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( $allowed_hosts, $port, $refused_port, &$nested, &$seen_requests, &$intercept, $error_code ) {
	$parts = wp_parse_url( $url );
	if ( ! in_array( $parts['host'] ?? '', $allowed_hosts, true ) || ! in_array( $parts['port'] ?? null, [ $port, $refused_port ], true ) || 'https' !== ( $parts['scheme'] ?? '' ) || 'GET' !== ( $args['method'] ?? '' ) ) { return new WP_Error( 'fixture_network_blocked' ); }
	++$seen_requests;
	if ( $intercept ) { return [ 'response' => [ 'code' => 200 ], 'body' => '<link rel="canonical" href="' . esc_attr( $url ) . '">' ]; }
	if ( $nested && isset( $args['swq_publication_origin'] ) ) {
		$nested = false;
		foreach ( [ $url, "https://external.swq-p0.test:$port/ordinary" ] as $ordinary ) {
			$response = wp_remote_get( $ordinary, [ 'timeout' => 2, 'swq_fixture_ordinary' => true ] );
			origin_check( 'http_request_failed' === $error_code( $response ), 'nested ordinary request retains its own transport: ' . wp_parse_url( $ordinary, PHP_URL_HOST ) );
		}
	}
	return false;
}, PHP_INT_MAX, 3 );
add_filter( 'http_request_args', static function ( $args, $url ) use ( $ca, $allowed_hosts, &$trusted ) {
	if ( in_array( wp_parse_url( $url, PHP_URL_HOST ), $allowed_hosts, true ) && ( isset( $args['swq_publication_origin'] ) || isset( $args['swq_fixture_ordinary'] ) ) ) {
		origin_check( true === $args['sslverify'], 'certificate verification requested' );
		if ( $trusted ) { $args['sslcertificates'] = $ca; }
		if ( isset( $args['swq_publication_origin'] ) ) { origin_check( 0 === $args['redirection'], 'publication redirects disabled' ); }
	}
	return $args;
}, PHP_INT_MAX, 2 );
add_action( 'http_api_curl', static function ( $handle, $args, $url ) use ( $port ) {
	if ( ! empty( $args['swq_fixture_ordinary'] ) ) {
		curl_setopt_array( $handle, [ CURLOPT_RESOLVE => [ wp_parse_url( $url, PHP_URL_HOST ) . ":$port:127.0.0.2" ], CURLOPT_PROXY => '' ] );
	}
}, PHP_INT_MAX - 1, 3 );
$callbacks = static fn() => array_map( 'array_keys', $GLOBALS['wp_filter']['http_api_curl']->callbacks );
$initial_callbacks = $callbacks();
foreach ( $homes as $language => $home ) {
	$actual_home = pll_home_url( $language );
	origin_check( untrailingslashit( $actual_home ) === $home, "$language actual Polylang HTTPS origin ($actual_home)" );
	$result = $verify->invoke( null, $home . '/ok', $language );
	origin_check( true === $result, "$language HTTPS origin returns HTTP 200 and exact canonical" );
	origin_check( $callbacks() === $initial_callbacks, "$language request removed its cURL hook" );
}
foreach ( [ 'unavailable' => 'history_public_http', 'redirect' => 'history_public_http', 'drop' => 'history_public_http', 'canonical-mismatch' => 'history_public_canonical' ] as $path => $expected ) {
	$result = $verify->invoke( null, $homes['ja'] . '/' . $path, 'ja' );
	origin_check( $error_code( $result ) === $expected, "$path retains strict failure code $expected" );
	origin_check( $callbacks() === $initial_callbacks, "$path removed its cURL hook" );
}
$refused_home = "https://{$hosts['ja']}:$refused_port";
$refused_language = static fn( $home, $language ) => 'ja' === $language['slug'] ? $refused_home . '/' : $home;
add_filter( 'pll_language_home_url', $refused_language, PHP_INT_MAX, 2 );
try {
	origin_check( pll_home_url( 'ja' ) === $refused_home . '/', 'registered origin temporarily uses a closed local port' );
	origin_check( $error_code( $verify->invoke( null, $refused_home . '/refused', 'ja' ) ) === 'history_public_http', 'actual connection refusal blocks publication verification' );
} finally { remove_filter( 'pll_language_home_url', $refused_language, PHP_INT_MAX ); }
origin_check( $callbacks() === $initial_callbacks, 'connection refusal removed its cURL hook' );
$trusted = false;
origin_check( $error_code( $verify->invoke( null, $homes['ja'] . '/untrusted', 'ja' ) ) === 'history_public_http', 'untrusted TLS certificate rejected' );
origin_check( $callbacks() === $initial_callbacks, 'TLS error removed its cURL hook' );
$trusted = true;
$prior_requests = $seen_requests;
foreach ( [ [ "https://external.swq-p0.test:$port/ok", 'ja' ], [ $homes['en'] . '/ok', 'ja' ], [ $homes['ja'] . '/ok', 'unknown' ], [ str_replace( 'https://', 'http://', $homes['ja'] ) . '/ok', 'ja' ], [ $homes['ja'] . '/ok#fragment', 'ja' ] ] as [ $url, $language ] ) {
	origin_check( $error_code( $verify->invoke( null, $url, $language ) ) === 'history_permalink', 'rejects URL outside the registered article origin: ' . $language );
}
origin_check( $seen_requests === $prior_requests, 'invalid origins did not execute HTTP requests' );
$intercept = true;
origin_check( $error_code( $verify->invoke( null, $homes['ja'] . '/synthetic', 'ja' ) ) === 'history_public_http', 'synthetic response without origin transport cannot pass' );
$intercept = false;
$nested = true;
origin_check( true === $verify->invoke( null, $homes['ja'] . '/nested', 'ja' ), 'outer scoped verification still reaches the TLS origin' );
origin_check( $callbacks() === $initial_callbacks, 'nested verification leaves existing HTTP hooks intact' );
origin_check( 'http_request_failed' === $error_code( wp_remote_get( $homes['ja'] . '/ordinary', [ 'timeout' => 2, 'swq_fixture_ordinary' => true ] ) ), 'later same-origin ordinary HTTP request remains unaffected' );
echo "PASS HTTPS origin publication verification, dynamic languages, transport scope and failure handling\n";
