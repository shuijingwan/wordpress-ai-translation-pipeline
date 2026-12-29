<?php
/** P8 maintenance only. The first-install manifest and its rollback format are rejected. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
	throw new RuntimeException( 'Use an authorized WordPress administrator WP-CLI context.' );
}

function swq_privacy_require( bool $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}

$mode = $args[0] ?? '';
$manifest_path = $args[1] ?? '';
$backup_path = $args[2] ?? '';
$asset_dir = dirname( __DIR__ ) . '/site-privacy';
$production = ABSPATH === '/data/wwwroot/www.shuijingwanwq.com/';
$fixture = wp_get_environment_type() === 'local' && DB_HOST === '127.0.0.1:32788' && DB_NAME === 'swq_p8_20261226' && is_file( ABSPATH . '.swq-p0-test-fixture' );
swq_privacy_require( in_array( $mode, [ 'backup', 'apply', 'verify', 'restore' ], true ) && count( $args ) === ( 'backup' === $mode ? 3 : 4 ), 'Expected mode, manifest, private backup and (except for backup) independently recorded backup SHA-256.' );
swq_privacy_require( ( $production || $fixture ) && is_file( $manifest_path ) && ! is_link( $manifest_path ), 'Invalid target or manifest.' );
$manifest_sha = hash_file( 'sha256', $manifest_path );
if ( $production ) {
	swq_privacy_require( realpath( $manifest_path ) === realpath( $asset_dir . '/production-manifest.json' ) &&
		$manifest_sha === '98cc49f9602445c3184e6536617e6a33c857a855cfa27117118d1d7a0722dac1', 'Production requires the reviewed maintenance manifest.' );
}
$manifest = json_decode( file_get_contents( $manifest_path ), true, 512, JSON_THROW_ON_ERROR );
swq_privacy_require( ( $manifest['schema'] ?? '' ) === 'p8-maintenance-20261227-priority9' && $manifest['scope'] === ( $production ? 'production' : 'fixture' ), 'First installation, old backup or wrong scope.' );
$ids = $production ? [
	'snippets' => [ 'controller' => 17917, 'duplicate' => 17860, 'advertising' => 18205, 'shared' => 19367, 'cta' => 17941 ],
	'policies' => [ 'zh' => 8034, 'en' => 20110, 'ja' => 28423 ],
	'menus' => [ 'zh' => 17749, 'en' => 17750, 'ja' => 28426 ],
] : [
	'snippets' => [ 'controller' => 13, 'duplicate' => 14, 'advertising' => 15, 'shared' => 41 ],
	'policies' => [ 'zh' => 17, 'en' => 20, 'ja' => 23 ],
	'menus' => [ 'zh' => 18, 'en' => 21, 'ja' => 24 ],
];
foreach ( $ids as $kind => $expected ) {
	swq_privacy_require( array_map( static fn( $entry ) => $entry['id'], $manifest[$kind] ) === $expected, 'Unexpected object scope: ' . $kind );
}
$controller = $manifest['snippets']['controller'];
swq_privacy_require( $controller['priority'] === 10 && $controller['candidate_priority'] === 9 &&
	$manifest['snippets']['advertising']['priority'] === 10, 'Only priority 10 to 9 is authorized.' );
$dir = dirname( $backup_path );
swq_privacy_require( realpath( $dir ) === $dir && ( fileperms( $dir ) & 0777 ) === 0700 && ! is_link( $backup_path ) &&
	! str_starts_with( $dir . '/', ABSPATH ) && ( ! $production || str_starts_with( $dir, '/data/swq-wordpress-p8-priority9-' ) ), 'Private absolute backup path outside the web root required.' );
add_filter( 'pre_http_request', static fn() => new WP_Error( 'swq_privacy_config_no_external_http' ), PHP_INT_MAX );

function swq_privacy_snapshot( array $manifest ): array {
	global $wpdb;
	// Read the authoritative rows each time, including on restore. Cached metadata may be stale on another Host.
	$option = static function ( string $name ) use ( $wpdb ) {
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name ) );
		swq_privacy_require( null !== $value, 'Missing option ' . $name );
		return maybe_unserialize( $value );
	};
	$pll = $option( 'polylang' );
	swq_privacy_require( (int) $pll['force_lang'] === 3 && $pll['domains'] == $manifest['domains'] && $pll['default_lang'] === 'zh', 'Language domain drift.' );
	$snapshot = [ 'privacy_page_id' => (int) $option( 'wp_page_for_privacy_policy' ), 'domains' => $pll['domains'], 'cache' => $option( 'wpcode_snippets' ) ];
	$active = [];
	foreach ( $snapshot['cache'] as $location => $entries ) {
		foreach ( $entries as $entry ) {
			swq_privacy_require( ! isset( $active[$entry['id']] ), 'Duplicate cached snippet.' );
			$active[$entry['id']] = $entry;
		}
	}
	foreach ( [ 'snippets', 'policies', 'menus' ] as $kind ) {
		foreach ( $manifest[$kind] as $role => $entry ) {
			$id = $entry['id'];
			$post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID=%d", $id ), ARRAY_A );
			swq_privacy_require( $post && $post['post_type'] === [ 'snippets'=>'wpcode', 'policies'=>'page', 'menus'=>'wp_navigation' ][$kind] &&
				$post['post_status'] === $entry['status'] && $post['post_title'] === $entry['title'] &&
				$post['post_name'] === ( $entry['slug'] ?? $post['post_name'] ), 'Object identity changed: ' . $id );
			$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_id,meta_key,meta_value FROM {$wpdb->postmeta} WHERE post_id=%d ORDER BY meta_id", $id ), ARRAY_A );
			$terms = $wpdb->get_results( $wpdb->prepare( "SELECT t.slug,tt.taxonomy,tt.term_taxonomy_id,tt.description,r.term_order FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt USING(term_taxonomy_id) JOIN {$wpdb->terms} t USING(term_id) WHERE r.object_id=%d ORDER BY tt.term_taxonomy_id", $id ), ARRAY_A );
			swq_privacy_require( ! $wpdb->last_error && get_post_field( 'post_content', $id, 'raw' ) === $post['post_content'], 'Object read or cache mismatch: ' . $id );
			$item = compact( 'post', 'meta', 'terms' );
			if ( 'snippets' === $kind ) {
				$snippet = new WPCode_Snippet( $id );
				$cfg = $snippet->get_data_for_caching();
				$enabled = 'duplicate' !== $role;
				$priority = $cfg['priority'];
				$allowed = 'controller' === $role ? [ 10, 9 ] : [ $entry['priority'] ];
				if ( 'controller' === $role ) {
					$rows = array_values( array_filter( $meta, static fn( $row ) => $row['meta_key'] === '_wpcode_priority' ) );
					swq_privacy_require( count( $rows ) === 1 && $rows[0]['meta_value'] === (string) $priority, 'Priority metadata drift: ' . $id );
				}
				swq_privacy_require( $snippet->is_active() === $enabled && isset( $active[$id] ) === $enabled &&
					$cfg['code'] === $post['post_content'] && $cfg['auto_insert'] && ! $cfg['use_rules'] &&
					$cfg['code_type'] === $entry['code_type'] && $cfg['location'] === $entry['location'] &&
					in_array( $priority, $allowed, true ) && hash( 'sha256', wp_json_encode( $cfg['rules'] ) ) === $entry['rules_sha256'], 'WPCode configuration drift: ' . $id );
				if ( $enabled ) {
					swq_privacy_require( $active[$id]['code'] === $cfg['code'] && $active[$id]['location'] === $cfg['location'] &&
						$active[$id]['title'] === $cfg['title'] && $active[$id]['code_type'] === $cfg['code_type'] &&
						$active[$id]['rules'] === $cfg['rules'] && $active[$id]['use_rules'] === $cfg['use_rules'] &&
						$active[$id]['priority'] === $priority && $active[$id]['auto_insert'], 'Stale or conflicting active configuration: ' . $id );
				}
				$item['config'] = $cfg;
			} elseif ( 'policies' === $kind ) {
				$group = $manifest['original_groups'][0];
				$links = array_values( array_filter( $terms, static fn( $term ) => $term['taxonomy'] === 'post_translations' ) );
				swq_privacy_require( pll_get_post_language( $id ) === $role && pll_get_post_translations( $id ) == $group &&
					count( $links ) === 1 && maybe_unserialize( $links[0]['description'] ) == $group &&
					$links[0]['slug'] === ( $manifest['translation_slug'] ?? $links[0]['slug'] ) &&
					rawurldecode( get_permalink( $id ) ) === rawurldecode( $entry['url'] ), 'Policy relation or URL drift: ' . $id );
			}
			$sha = hash( 'sha256', $post['post_content'] );
			swq_privacy_require( in_array( $sha, [ $entry['sha256'], $entry['candidate_sha256'] ?? $entry['sha256'] ], true ), 'Unexpected content: ' . $id );
			$snapshot[$kind][$role] = $item;
		}
	}
	swq_privacy_require( $snapshot['privacy_page_id'] === $manifest['policies']['zh']['id'], 'Privacy page changed.' );
	// WPCode keeps the database order and sorts a fresh cache reader by priority.
	$header = $snapshot['cache']['site_wide_header'] ?? [];
	$controller_id = $manifest['snippets']['controller']['id'];
	$ad_id = $manifest['snippets']['advertising']['id'];
	swq_privacy_require( array_column( $header, 'id' ) === [ $ad_id, $controller_id ] &&
		get_option( 'wpcode_snippets' ) === $snapshot['cache'], 'WPCode cache order or storage drift.' );
	$loaded = ( new WPCode_Snippet_Cache() )->get_cached_snippets()['site_wide_header'] ?? [];
	$ordered = array_map( static fn( $snippet ) => $snippet->get_id(), $loaded );
	$expected = $active[$controller_id]['priority'] === 9 ? [ $controller_id, $ad_id ] : [ $ad_id, $controller_id ];
	swq_privacy_require( $ordered === $expected, 'WPCode sorted header drift.' );
	$snapshot['header_order'] = $ordered;
	return $snapshot;
}

// Preserve the raw cache order and priority row identity. Only the approved
// priority value, its derived output order and the four payloads may vary.
function swq_privacy_protected( array $state ): array {
	foreach ( [ 'snippets', 'policies' ] as $kind ) {
		foreach ( $state[$kind] as $key => &$item ) {
			if ( 'snippets' === $kind && 'controller' !== $key ) { continue; }
			unset( $item['post']['post_content'], $item['post']['post_modified'], $item['post']['post_modified_gmt'], $item['config']['code'], $item['config']['modified'] );
		}
		unset( $item );
	}
	unset( $state['header_order'], $state['snippets']['controller']['config']['priority'] );
	foreach ( $state['snippets']['controller']['meta'] as &$row ) {
		if ( $row['meta_key'] === '_wpcode_priority' ) { unset( $row['meta_value'] ); }
	}
	unset( $row );
	foreach ( $state['cache'] as &$entries ) {
		foreach ( $entries as &$entry ) {
			if ( $entry['id'] === $state['snippets']['controller']['config']['id'] ) { unset( $entry['code'], $entry['modified'], $entry['priority'] ); }
		}
		unset( $entry );
	}
	unset( $entries );
	return $state;
}

function swq_privacy_bodies( array $state ): array {
	$bodies = [ 'controller' => $state['snippets']['controller']['post']['post_content'] ];
	foreach ( $state['policies'] as $lang => $item ) { $bodies[$lang] = $item['post']['post_content']; }
	return $bodies;
}

$targets = [ 'controller' => $manifest['snippets']['controller'] ] + $manifest['policies'];
$candidate = [];
foreach ( $targets as $key => $entry ) {
	$file = $asset_dir . '/' . $entry['file'];
	swq_privacy_require( is_file( $file ) && ! is_link( $file ) && hash_file( 'sha256', $file ) === $entry['candidate_sha256'], 'Candidate hash mismatch: ' . $key );
	$candidate[$key] = file_get_contents( $file );
}
global $wpdb;
$lock = 'swq_p8_' . substr( hash( 'sha256', DB_NAME . $wpdb->prefix ), 0, 48 );
swq_privacy_require( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ), 'Another P8 maintenance session is active.' );
try {
	$current = swq_privacy_snapshot( $manifest );
	$now = swq_privacy_bodies( $current );
	if ( 'backup' === $mode ) {
		swq_privacy_require( $current['snippets']['controller']['config']['priority'] === 10, 'Expected installed priority 10.' );
		foreach ( $targets as $key => $entry ) {
			swq_privacy_require( hash( 'sha256', $now[$key] ) === $entry['sha256'], 'Expected installed P8 baseline: ' . $key );
		}
		$payload = wp_json_encode( [ 'schema'=>$manifest['schema'], 'manifest_sha256'=>$manifest_sha, 'site'=>ABSPATH, 'before'=>$current, 'candidate'=>$candidate ], JSON_THROW_ON_ERROR );
		$previous = umask( 0077 );
		try { $handle = fopen( $backup_path, 'xb' ); } finally { umask( $previous ); }
		swq_privacy_require( $handle && fwrite( $handle, $payload ) === strlen( $payload ) && fflush( $handle ) && fclose( $handle ) &&
			hash_file( 'sha256', $backup_path ) === hash( 'sha256', $payload ), 'Backup already exists or failed; preserve evidence.' );
		echo wp_json_encode( [ 'mode'=>$mode, 'backup_sha256'=>hash( 'sha256', $payload ) ] ), "\n";
		return;
	}
	swq_privacy_require( is_file( $backup_path ) && ( fileperms( $backup_path ) & 0777 ) === 0600 &&
		hash_equals( $args[3], hash_file( 'sha256', $backup_path ) ), 'Backup digest or permission mismatch.' );
	$backup = json_decode( file_get_contents( $backup_path ), true, 512, JSON_THROW_ON_ERROR );
	swq_privacy_require( ( $backup['schema'] ?? '' ) === $manifest['schema'] && $backup['site'] === ABSPATH && $backup['manifest_sha256'] === $manifest_sha &&
		$backup['candidate'] === $candidate, 'Backup belongs to another site, installation or candidate.' );
	$before = $backup['before'];
	$original = swq_privacy_bodies( $before );
	foreach ( $targets as $key => $entry ) {
		swq_privacy_require( hash( 'sha256', $original[$key] ) === $entry['sha256'], 'Invalid recovery evidence: ' . $key );
	}
	swq_privacy_require( $before['snippets']['controller']['config']['priority'] === 10 &&
		$before['header_order'] === [ $manifest['snippets']['advertising']['id'], $controller['id'] ] &&
		array_column( $before['cache']['site_wide_header'], 'priority' ) === [ 10, 10 ], 'Invalid recovery priority or original order.' );
	$protected = swq_privacy_protected( $before );
	swq_privacy_require( swq_privacy_protected( $current ) === $protected, 'Protected metadata, configuration, relationships or other objects changed.' );
	$desired = 'restore' === $mode ? $original : $candidate;
	$priority = $current['snippets']['controller']['config']['priority'];
	$desired_priority = 'restore' === $mode ? 10 : 9;
	if ( 'apply' === $mode && ( $now !== $candidate || $priority !== 9 ) ) {
		swq_privacy_require( $current === $before, 'Concurrent change or partial deployment. Preserve evidence and inspect before recovery.' );
	}
	if ( 'verify' === $mode ) {
		swq_privacy_require( $now === $desired && $priority === 9, 'Incomplete installation.' );
	} else {
		// Each write is independently verified. Recovery permits only the known
		// original and candidate values, including either single-field transition.
		$steps = [ 'controller', 'priority', 'zh', 'en', 'ja' ];
		foreach ( $steps as $key ) {
			$is_priority = 'priority' === $key;
			if ( $is_priority ? $priority === $desired_priority : $now[$key] === $desired[$key] ) { continue; }
			$id = $is_priority ? $controller['id'] : $targets[$key]['id'];
			$check = static function () use ( $manifest, $current, $wpdb, $lock ) {
				swq_privacy_require( (string) $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ) === (string) $wpdb->get_var( 'SELECT CONNECTION_ID()' ) &&
					swq_privacy_snapshot( $manifest ) === $current, 'Concurrent change during maintenance; stop for review.' );
			};
			$check();
			if ( $is_priority ) {
				$guard = static function ( $value, $object_id, $meta_key ) use ( $check, $id ) {
					if ( $object_id === $id && '_wpcode_priority' === $meta_key ) { $check(); }
					return $value;
				};
				add_filter( 'update_post_metadata', $guard, PHP_INT_MAX, 3 );
				try {
					swq_privacy_require( true === update_post_meta( $id, '_wpcode_priority', $desired_priority, $priority ), 'Native priority save failed.' );
				} finally { remove_filter( 'update_post_metadata', $guard, PHP_INT_MAX ); }
				$priority = $desired_priority;
			} else {
				$guard = static function ( $data, $post ) use ( $check, $id ) {
					if ( (int) ( $post['ID'] ?? 0 ) === $id ) { $check(); }
					return $data;
				};
				add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
				try {
					$result = wp_update_post( wp_slash( [ 'ID'=>$id, 'post_content'=>$desired[$key] ] ), true );
					swq_privacy_require( $result === $id, 'Native save failed: ' . $id );
				} finally { remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX ); }
				$now[$key] = $desired[$key];
			}
			if ( $id === $controller['id'] ) { ( new WPCode_Snippet( $id ) )->rebuild_cache(); }
			$current = swq_privacy_snapshot( $manifest );
			swq_privacy_require( swq_privacy_bodies( $current ) === $now && $current['snippets']['controller']['config']['priority'] === $priority &&
				swq_privacy_protected( $current ) === $protected, 'Unexpected change after save: ' . $id );
		}
	}
	$final = swq_privacy_snapshot( $manifest );
	swq_privacy_require( swq_privacy_bodies( $final ) === $desired && $final['snippets']['controller']['config']['priority'] === $desired_priority && swq_privacy_protected( $final ) === $protected, 'Final verification failed.' );
	echo wp_json_encode( [ 'mode'=>$mode, 'sha256'=>array_map( static fn( $body ) => hash( 'sha256', $body ), $desired ), 'priority'=>$desired_priority, 'header_order'=>$final['header_order'], 'duplicate_active'=>false, 'verified'=>true ] ), "\n";
} finally {
	$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
}
