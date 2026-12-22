<?php
/** Run in a marked local WordPress fixture, either directly, via WP-CLI eval-file, or a local HTTP router. */
$local_root = realpath( __DIR__ . '/../tmp' );
if ( defined( 'ABSPATH' ) ) {
	$root = realpath( ABSPATH );
	$ids_arg = $args[0] ?? '';
	$context = 'wp-cli';
} elseif ( PHP_SAPI === 'cli' ) {
	$root = realpath( $argv[1] ?? '' );
	$ids_arg = $argv[2] ?? '';
	$context = $argv[3] ?? 'cron';
	if ( 'cron' === $context ) { define( 'DOING_CRON', true ); }
	elseif ( 'admin' === $context ) {
		define( 'WP_ADMIN', true );
		$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
		$_SERVER['REQUEST_URI'] = '/wp-admin/';
		$_SERVER['REQUEST_METHOD'] = 'GET';
	} else { throw new RuntimeException( 'Unsupported fixture context.' ); }
} else {
	$root = realpath( $_SERVER['DOCUMENT_ROOT'] ?? '' );
	$ids_arg = $_GET['ids'] ?? '';
	$context = 'http';
}
if ( ! $root || ! ( ( $local_root && str_starts_with( $root, $local_root . '/' ) ) || str_starts_with( $root, '/tmp/' ) ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'Use only a marked disposable local WordPress fixture.' );
}
if ( ! defined( 'ABSPATH' ) ) {
	$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => static fn() => new WP_Error( 'fixture_network_blocked' ), 'accepted_args' => 0 ];
	require $root . '/wp-load.php';
}
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
	throw new RuntimeException( 'Refusing uncontrolled WordPress bootstrap.' );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'fixture_network_blocked' ), PHP_INT_MAX );
if ( ! is_string( $ids_arg ) || ! preg_match( '/^[1-9][0-9]*(?:,[1-9][0-9]*){0,3}$/D', $ids_arg ) ) { throw new RuntimeException( 'Supply one to four fixture post IDs.' ); }

$result = [];
foreach ( array_map( 'intval', explode( ',', $ids_arg ) ) as $id ) {
	$item = SWQ_IndexNow::candidate( $id );
	$terms = wp_get_object_terms( $id, [ 'category', 'post_tag', 'series' ], [ 'fields' => 'ids', 'orderby' => 'term_id', 'lang' => '' ] );
	if ( ! $item || is_wp_error( $terms ) || ! $terms ) { throw new RuntimeException( 'Fixture article or terms unavailable.' ); }
	$permute = static function ( $list, $ids, $taxonomies, $args ) use ( $id, $terms ) {
		if ( in_array( $id, $ids, true ) && 'ids' === ( $args['fields'] ?? '' ) && in_array( 'category', $taxonomies, true ) && in_array( 'post_tag', $taxonomies, true ) ) {
			return array_merge( array_map( 'strval', array_reverse( $terms ) ), [ (int) reset( $terms ) ] );
		}
		return $list;
	};
	add_filter( 'get_object_terms', $permute, PHP_INT_MAX, 4 );
	$changed_order = SWQ_IndexNow::candidate( $id );
	remove_filter( 'get_object_terms', $permute, PHP_INT_MAX );
	if ( ! $changed_order || $changed_order['fingerprint'] !== $item['fingerprint'] ) { throw new RuntimeException( 'Identical membership changed the fingerprint.' ); }
	$result[] = [ 'post_id' => $id, 'language' => $item['language'], 'fingerprint' => $item['fingerprint'], 'permuted_mixed_duplicate_set_matches' => true ];
}
echo wp_json_encode( [ 'context' => $context, 'host' => $_SERVER['HTTP_HOST'] ?? null, 'results' => $result ], JSON_UNESCAPED_SLASHES ), "\n";
