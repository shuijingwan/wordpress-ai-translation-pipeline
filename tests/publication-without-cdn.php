<?php
/** Install after the isolated P1 bootstrap. Observe attempts as well as the final database state. */
function watch_retired_cdn( bool $seed_legacy ): Closure {
	global $wpdb;
	$key = 'swq_ml_auto_publications';
	if ( $seed_legacy ) {
		check( add_option( $key, [ 'past:en' => [ 'source_id' => 1, 'kind' => 'post', 'target' => 'en' ] ], '', false ), 'seed a prior CDN work item' );
	}
	$read = static function () use ( $wpdb, $key ) {
		return $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
	};
	$initial = $read();
	check( $seed_legacy === ( null !== $initial ), 'expected initial CDN state' );
	$access = [];
	foreach ( [ 'pre_option_', 'pre_update_option_', 'add_option_', 'delete_option_' ] as $prefix ) {
		add_filter( $prefix . $key, static function ( $value ) use ( &$access, $prefix ) {
			$access[] = $prefix;
			return $value;
		} );
	}
	add_filter( 'pre_http_request', static function ( $response, $args, $url ) use ( &$access ) {
		if ( preg_match( '~(?:^|\.)(?:cloudflare\.com|tencentcloudapi\.com)$~i', (string) wp_parse_url( $url, PHP_URL_HOST ) ) ) {
			$access[] = 'provider';
			return new WP_Error( 'no_test_cdn' );
		}
		return $response;
	}, 0, 3 );
	return static function ( string $label ) use ( &$access, $read, $initial ) {
		check( ! $access && $initial === $read(), $label . ' without CDN access or new CDN work' );
	};
}
