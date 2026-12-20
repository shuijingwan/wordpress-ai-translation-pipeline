<?php
/** Exercise actual cache invalidation across publication and withdrawal. */
if ( PHP_SAPI !== 'cli' || $argc < 3 || $argc > 4 ) { exit( 2 ); }
$root = realpath( $argv[1] );
if ( ! $root || ! str_starts_with( $root, realpath( __DIR__ . '/../tmp' ) . '/' ) || ! is_file( $root . '/.swq-p2-fixture' ) ) { throw new RuntimeException( 'Disposable fixture required.' ); }
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'www.swq-p2.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p2_site' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! WP_HTTP_BLOCK_EXTERNAL || ! function_exists( 'w3tc_flush_url' ) ) {
	throw new RuntimeException( 'Use the local site fixture with W3TC activated.' );
}
wp_set_current_user( 1 );
function required( $value ) {
	if ( is_wp_error( $value ) ) { throw new RuntimeException( $value->get_error_message() ); }
	return $value;
}
function create_post( string $lang, string $status ): int {
	$id = required( wp_insert_post( [ 'post_title' => 'P2 cache fixture ' . $lang, 'post_content' => '<!-- wp:paragraph --><p>P2 cache fixture</p><!-- /wp:paragraph -->', 'post_type' => 'post', 'post_status' => $status ], true ) );
	pll_set_post_language( $id, $lang );
	return $id;
}
$mode = $argv[2];
if ( 'create' === $mode ) {
	$zh = create_post( 'zh', 'publish' ); $en = create_post( 'en', 'publish' );
	required( SWQ_Multilingual_Relations::link( 'post', [ 'zh' => $zh, 'en' => $en ] ) );
	echo wp_json_encode( [ 'source' => $zh, 'zh' => get_permalink( $zh ), 'en' => get_permalink( $en ) ] );
} else {
	$source = (int) ( $argv[3] ?? 0 );
	if ( 'draft' === $mode ) {
		$target = create_post( 'ja', 'draft' );
		required( SWQ_Multilingual_Relations::link( 'post', [ 'zh' => $source, 'ja' => $target ] ) );
	} elseif ( in_array( $mode, [ 'publish', 'withdraw' ], true ) ) {
		$target = pll_get_post( $source, 'ja' );
		if ( ! $target ) { throw new RuntimeException( 'Japanese test translation missing.' ); }
		required( wp_update_post( [ 'ID' => $target, 'post_status' => 'publish' === $mode ? 'publish' : 'draft' ], true ) );
	} else { throw new RuntimeException( 'Unknown step.' ); }
	echo wp_json_encode( [ 'target' => $target, 'ja' => get_permalink( $target ) ] );
}
