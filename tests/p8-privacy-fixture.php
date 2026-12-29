<?php
/** Exercise maintenance on the cloned, already-installed P8 WordPress fixture. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || DB_HOST !== '127.0.0.1:32788' || DB_NAME !== 'swq_p8_20261226' || ! is_file( ABSPATH . '.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'P8 cloned fixture only.' );
}
$scenario = array_shift( $args );
$manifest = json_decode( file_get_contents( $args[1] ), true, 512, JSON_THROW_ON_ERROR );
$fixture_controller = $manifest['snippets']['controller']['id'];
$page = $manifest['policies']['zh']['id'];
$menu = $manifest['menus']['ja']['id'];
$original = get_post( $menu, ARRAY_A );
$fixture_priority = (int) get_post_meta( $fixture_controller, '_wpcode_priority', true );
$fixture_cache = get_option( 'wpcode_snippets' );
$fixture_before = array_map( static fn( $id ) => get_post_field( 'post_content', $id, 'raw' ), [ $fixture_controller, $page, $manifest['policies']['en']['id'], $manifest['policies']['ja']['id'] ] );
$reject = [
	'code-only' => 'Injected failure', 'priority-only' => 'Injected failure',
	'cache' => 'Stale or conflicting active configuration', 'order' => 'WPCode cache order',
	'midway' => 'Concurrent change or partial deployment', 'partial' => 'Injected failure', 'meta' => 'Protected metadata', 'menu' => 'Unexpected content',
	'config' => 'WPCode configuration drift', 'concurrent' => 'Concurrent change', 'tamper' => 'Backup digest',
	'old' => 'First installation', 'scope' => 'Unexpected object scope', 'old-backup' => 'Backup belongs',
];
if ( in_array( $scenario, [ 'code-only', 'priority-only' ], true ) ) {
	add_filter( 'update_post_metadata', static function ( $value, $id, $key ) use ( $fixture_controller ) {
		if ( $id === $fixture_controller && $key === '_wpcode_priority' ) { throw new RuntimeException( 'Injected failure' ); }
		return $value;
	}, 10, 3 );
} elseif ( in_array( $scenario, [ 'cache', 'order' ], true ) ) {
	$drift = $fixture_cache;
	if ( $scenario === 'cache' ) {
		foreach ( $drift['site_wide_header'] as &$item ) {
			if ( $item['id'] === $fixture_controller ) { $item['priority'] = 10; }
		}
		unset( $item );
	} else {
		$drift['site_wide_header'] = array_reverse( $drift['site_wide_header'] );
	}
	wpcode()->cache->update_option( $drift );
} elseif ( $scenario === 'partial' ) {
	add_filter( 'wp_insert_post_data', static function ( $data, $post ) use ( $page ) {
		if ( (int) ( $post['ID'] ?? 0 ) === $page ) { throw new RuntimeException( 'Injected failure' ); }
		return $data;
	}, 10, 2 );
} elseif ( $scenario === 'meta' ) {
	add_post_meta( $page, '_p8_fixture_drift', 'unexpected', true );
} elseif ( $scenario === 'menu' ) {
	wp_update_post( wp_slash( [ 'ID'=>$menu, 'post_content'=>$original['post_content'] . ' drift' ] ), true );
} elseif ( $scenario === 'config' ) {
	update_post_meta( $fixture_controller, '_wpcode_priority', 11 );
} elseif ( $scenario === 'concurrent' ) {
	add_filter( 'wp_insert_post_data', static function ( $data, $post ) use ( $fixture_controller, $page ) {
		if ( (int) ( $post['ID'] ?? 0 ) === $fixture_controller ) { add_post_meta( $page, '_p8_fixture_drift', 'concurrent', true ); }
		return $data;
	}, 10, 2 );
} elseif ( $scenario === 'tamper' ) {
	$args[3] = str_repeat( '0', 64 );
} elseif ( ! isset( $reject[$scenario] ) ) {
	throw new RuntimeException( 'Unrecognized fixture test.' );
}
try {
	require dirname( __DIR__ ) . '/tools/site-privacy-config.php';
	throw new RuntimeException( 'Unsafe success: ' . $scenario );
} catch ( Throwable $error ) {
	if ( ! str_contains( $error->getMessage(), $reject[$scenario] ) ) { throw $error; }
	$fixture_after = array_map( static fn( $id ) => get_post_field( 'post_content', $id, 'raw' ), [ $fixture_controller, $page, $manifest['policies']['en']['id'], $manifest['policies']['ja']['id'] ] );
	$interrupted = in_array( $scenario, [ 'partial', 'code-only', 'priority-only' ], true );
	$expected_priority = $scenario === 'partial' ? 9 : $fixture_priority;
	$after_priority = (int) get_post_meta( $fixture_controller, '_wpcode_priority', true );
	if ( $scenario !== 'config' && $after_priority !== $expected_priority ) { throw new RuntimeException( 'Unexpected priority.' ); }
	if ( $interrupted ? ( $fixture_before[0] === $fixture_after[0] || array_slice( $fixture_before, 1 ) !== array_slice( $fixture_after, 1 ) ) : $fixture_before !== $fixture_after ) {
		throw new RuntimeException( 'Unexpected writes: ' . $scenario );
	}
	echo 'PASS ', $scenario, ': ', $error->getMessage(), "\n";
} finally {
	if ( in_array( $scenario, [ 'meta', 'concurrent' ], true ) ) { delete_post_meta( $page, '_p8_fixture_drift' ); }
	if ( $scenario === 'menu' ) {
		// Undo only the injected fixture change, including the original modification timestamps.
		$restore_menu = static function ( $data, $post ) use ( $menu, $original ) {
			if ( (int) ( $post['ID'] ?? 0 ) === $menu ) {
				$data['post_modified'] = $original['post_modified'];
				$data['post_modified_gmt'] = $original['post_modified_gmt'];
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $restore_menu, PHP_INT_MAX, 2 );
		wp_update_post( wp_slash( [ 'ID'=>$menu, 'post_content'=>$original['post_content'] ] ), true );
		remove_filter( 'wp_insert_post_data', $restore_menu, PHP_INT_MAX );
	}
	if ( $scenario === 'config' ) { update_post_meta( $fixture_controller, '_wpcode_priority', $fixture_priority ); }
	if ( in_array( $scenario, [ 'cache', 'order' ], true ) ) { wpcode()->cache->update_option( $fixture_cache ); }
}
