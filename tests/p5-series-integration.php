<?php
/** Verify native source-order maintenance in the disposable P0 WordPress fixture. */
$root = realpath( $argv[1] ?? '' );
if ( PHP_SAPI !== 'cli' || ! $root || ! str_starts_with( $root, realpath( __DIR__ . '/../tmp' ) . '/' ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) { throw new RuntimeException( 'Use the marked local fixture.' ); }
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/';$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => static fn() => new WP_Error( 'fixture_network_blocked' ), 'accepted_args' => 0 ];
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) ) { throw new RuntimeException( 'Not a disposable database.' ); }
wp_set_current_user( 1 );
function p5_check( $ok, string $label ) { if ( ! $ok ) { throw new RuntimeException( $label ); } echo "PASS $label\n"; }
function p5_value( $value ) { if ( is_wp_error( $value ) ) { throw new RuntimeException( $value->get_error_code() ); } return $value; }
$suffix = bin2hex( random_bytes( 4 ) );
$zh = p5_value( wp_insert_term( 'P5 中文系列 ' . $suffix, 'series' ) )['term_id'];pll_set_term_language( $zh, 'zh' );
$ja = p5_value( SWQ_Multilingual_Relations::resolve_term( $zh, 'ja', 'zh', 'P5 日本語シリーズ ' . $suffix ) );
$en = p5_value( wp_insert_term( 'P5 English series ' . $suffix, 'series' ) )['term_id'];pll_set_term_language( $en, 'en' );
p5_value( SWQ_Multilingual_Relations::link( 'term', [ 'zh' => $zh, 'ja' => $ja, 'en' => $en ] ) );
$series = [ 'zh' => $zh, 'ja' => $ja, 'en' => $en ];$posts = [];
foreach ( [ 1, 2, 3 ] as $part ) {
	foreach ( $series as $language => $term ) {
		$id = p5_value( wp_insert_post( [ 'post_title' => "$suffix $language $part", 'post_status' => 'draft', 'post_content' => 'P5', 'post_type' => 'post', 'post_date' => '200' . ( 4 - $part ) . '-01-01 00:00:00', 'post_date_gmt' => '200' . ( 4 - $part ) . '-01-01 00:00:00' ], true ) );
		pll_set_post_language( $id, $language );p5_value( wp_set_object_terms( $id, [ $term ], 'series' ) );$posts[$part][$language] = $id;
	}
	p5_value( SWQ_Multilingual_Relations::link( 'post', $posts[$part] ) );
}
foreach ( [ 'zh', 'en' ] as $language ) { foreach ( [ 1, 2, 3 ] as $part ) { p5_value( wp_update_post( [ 'ID' => $posts[$part][$language], 'post_status' => 'publish' ], true ) ); } }
foreach ( [ 1, 2, 3 ] as $part ) { p5_value( set_series_order( $zh, $posts[$part]['zh'], $part, true ) ); }
$legacy = ppseries_get_numbered_series_post_ids( $en );
foreach ( [ 3, 2 ] as $part ) { p5_value( wp_update_post( [ 'ID' => $posts[$part]['ja'], 'post_status' => 'publish' ], true ) ); }
SWQ_Multilingual_Relations::synchronize_series_orders();
p5_check( ppseries_get_numbered_series_post_ids( $ja ) === [ $posts[2]['ja'], $posts[3]['ja'] ], 'partial target follows native Chinese part order despite reversed dates and completion order' );
p5_value( wp_update_post( [ 'ID' => $posts[1]['ja'], 'post_status' => 'publish' ], true ) );SWQ_Multilingual_Relations::synchronize_series_orders();
p5_check( ppseries_get_numbered_series_post_ids( $ja ) === [ $posts[1]['ja'], $posts[2]['ja'], $posts[3]['ja'] ], 'backfilled early member automatically moves to front' );
p5_value( set_series_order( $zh, $posts[3]['zh'], 1, true ) );SWQ_Multilingual_Relations::synchronize_series_orders();
p5_check( ppseries_get_numbered_series_post_ids( $ja ) === [ $posts[3]['ja'], $posts[1]['ja'], $posts[2]['ja'] ], 'manual original reorder propagates through native life cycle' );
p5_check( ppseries_get_numbered_series_post_ids( $en ) === $legacy, 'legacy existing English series remains unchanged' );
SWQ_Multilingual_Relations::queue_series_order( $zh );SWQ_Multilingual_Relations::synchronize_series_orders();
p5_check( ppseries_get_numbered_series_post_ids( $ja ) === [ $posts[3]['ja'], $posts[1]['ja'], $posts[2]['ja'] ], 'repeated native ordering is idempotent' );
