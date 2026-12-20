<?php
/** Initialize a marked, disposable WordPress fixture. No production data/config. */
if ( PHP_SAPI !== 'cli' || $argc !== 3 ) { exit( 2 ); }
$root = realpath( $argv[1] );
$mode = $argv[2];
if ( ! $root || ! str_starts_with( $root, realpath( __DIR__ . '/../tmp' ) . '/' ) || ! is_file( $root . '/.swq-p2-fixture' ) || ! in_array( $mode, [ 'install', 'activate', 'languages', 'refresh' ], true ) ) {
	throw new RuntimeException( 'Disposable P2 fixture required.' );
}
$site = basename( $root ) === 'p2-site';
$host = $site ? 'www.swq-p2.test' : 'www.shuijingwanwq.com';
$_SERVER['HTTP_HOST'] = $host;
$_SERVER['SERVER_NAME'] = $host;
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
if ( 'install' === $mode ) { define( 'WP_INSTALLING', true ); }
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || DB_NAME !== ( $site ? 'swq_p2_site' : 'swq_p2_tags' ) || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
	throw new RuntimeException( 'Refusing a non-fixture database.' );
}
if ( 'install' === $mode ) {
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	if ( ! is_blog_installed() ) { wp_install( '永夜', 'fixture-admin', 'admin@swq-p2.test', true, '', 'fixture-only' ); }
	if ( $site ) {
		wp_mkdir_p( WP_LANG_DIR . '/plugins' );
		$pack = 'tms-extensions-polylang-ja.l10n.php';
		if ( ! copy( __DIR__ . '/../site-languages/plugins/' . $pack, WP_LANG_DIR . '/plugins/' . $pack ) ) {
			throw new RuntimeException( 'Could not copy the public TMS Japanese language pack.' );
		}
	}
	if ( ! $site ) {
		// Preserve public IDs from the audit while isolating fixture-generated IDs.
		$wpdb->query( "ALTER TABLE {$wpdb->terms} AUTO_INCREMENT=100000" );
		$wpdb->query( "ALTER TABLE {$wpdb->term_taxonomy} AUTO_INCREMENT=100000" );
		$wpdb->query( "ALTER TABLE {$wpdb->posts} AUTO_INCREMENT=100000" );
	}
} elseif ( 'activate' === $mode ) {
	wp_set_current_user( 1 );
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$plugins = [ 'polylang/polylang.php' ];
	if ( $site ) {
		$plugins = array_merge( $plugins, [ 'slytranslate/slytranslate.php', 'organize-series/orgSeries.php', 'tms-extensions-polylang/tms-extensions-polylang.php', 'wordpress-seo/wp-seo.php' ] );
		switch_theme( 'twentytwentyfive' );
	}
	foreach ( $plugins as $plugin ) {
		if ( ! is_plugin_active( $plugin ) ) {
			$result = activate_plugin( $plugin );
			if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
		}
	}
} elseif ( 'languages' === $mode ) {
	wp_set_current_user( 1 );
	foreach ( $site ? [ 'zh_CN', 'en_US', 'ja' ] : [ 'zh_CN', 'en_US' ] as $locale ) {
		if ( ! PLL()->model->get_language( $locale ) ) {
			$result = PLL()->model->add_language( [ 'locale' => $locale ] );
			if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
		}
	}
	update_option( 'permalink_structure', '/%year%/%monthnum%/%day%/%post_id%/' );
	$domains = $site ? [ 'zh' => 'http://www.swq-p2.test', 'en' => 'http://en.swq-p2.test', 'ja' => 'http://ja.swq-p2.test' ] : [ 'zh' => 'https://www.shuijingwanwq.com', 'en' => 'https://en.shuijingwanwq.com' ];
	foreach ( [ 'force_lang' => 3, 'domains' => $domains, 'default_lang' => 'zh', 'sync' => [ 'post_date', 'post_format' ], 'browser' => false, 'hide_default' => false, 'media_support' => true, 'taxonomies' => $site ? [ 'series', 'series_group' ] : [] ] as $key => $value ) {
		PLL()->options->set( $key, $value );
	}
	PLL()->options->save();
} else {
	PLL()->model->clean_languages_cache();
	flush_rewrite_rules( false );
}
echo "PASS $mode " . DB_NAME . "\n";
