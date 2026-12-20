<?php
/** Prepare an explicitly marked, disposable WP source tree using three isolated invocations. */
if ( PHP_SAPI !== 'cli' || $argc !== 3 ) {
	fwrite( STDERR, "Usage: php prepare-multilingual-fixture.php /path/to/fixture install|activate|languages|refresh\n" );
	exit( 2 );
}
$root = realpath( $argv[1] );
$local_root = realpath( __DIR__ . '/../tmp' );
if ( ! $root || ! ( ( $local_root && str_starts_with( $root, $local_root . '/' ) ) || str_starts_with( $root, '/tmp/' ) ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'Use an explicitly marked disposable WordPress fixture under tmp.' );
}
$mode = $argv[2];
if ( ! in_array( $mode, [ 'install', 'activate', 'languages', 'refresh' ], true ) ) { throw new RuntimeException( 'Unknown fixture step.' ); }
$_SERVER['HTTP_HOST'] = 'zh.swq-p0.test';
$_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
if ( 'install' === $mode ) { define( 'WP_INSTALLING', true ); }
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) ) { throw new RuntimeException( 'Refusing to modify a non-fixture database.' ); }
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$parts = wp_parse_url( $url );
	if ( in_array( $parts['host'] ?? '', [ 'zh.swq-p0.test', 'en.swq-p0.test', 'ja.swq-p0.test', 'de.swq-p0.test' ], true ) && str_contains( $parts['query'] ?? '', 'deactivate-polylang=1' ) ) {
		return [ 'response' => [ 'code' => 200, 'message' => 'OK' ], 'body' => '', 'headers' => [], 'cookies' => [] ];
	}
	return new WP_Error( 'fixture_http_blocked', 'The fixture cannot access the network.' );
}, PHP_INT_MAX, 3 );
if ( 'install' === $mode ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	if ( ! is_blog_installed() ) { wp_install( 'SWQ P0 fixture', 'fixture-admin', 'admin@swq-p0.test', true, '', 'local-fixture-only' ); }
} else {
	wp_set_current_user( 1 );
	if ( 'activate' === $mode ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( [ 'polylang/polylang.php', 'slytranslate/slytranslate.php', 'organize-series/orgSeries.php' ] as $plugin ) {
			if ( ! is_plugin_active( $plugin ) ) {
				$result = activate_plugin( $plugin );
				if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
			}
		}
	} elseif ( 'languages' === $mode ) {
		foreach ( [ 'zh_CN', 'en_US', 'ja', 'de_DE' ] as $locale ) {
			if ( ! PLL()->model->get_language( $locale ) ) {
				$result = PLL()->model->add_language( [ 'locale' => $locale ] );
				if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
			}
		}
		update_option( 'permalink_structure', '/%year%/%monthnum%/%day%/%post_id%/' );
		$options = [ 'force_lang' => 3, 'domains' => [ 'zh' => 'http://zh.swq-p0.test', 'en' => 'http://en.swq-p0.test', 'ja' => 'http://ja.swq-p0.test', 'de' => 'http://de.swq-p0.test' ], 'sync' => [ 'taxonomies' ], 'media_support' => true, 'taxonomies' => [ 'series', 'series_group' ] ];
		foreach ( $options as $key => $value ) { PLL()->options->set( $key, $value ); }
		PLL()->options->save();
		update_option( 'slytranslate_translate_terms', '1' );
	} else {
		PLL()->model->clean_languages_cache();
		flush_rewrite_rules( false );
	}
}
echo "Fixture step complete: $mode\n";
