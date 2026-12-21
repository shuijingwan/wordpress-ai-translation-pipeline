<?php
/** Apply or restore the reviewed site privacy configuration through native WP APIs. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! current_user_can( 'manage_options' ) || ! current_user_can( 'unfiltered_html' ) ) {
	throw new RuntimeException( 'Use an authorized WordPress administrator WP-CLI context.' );
}

$mode = $args[0] ?? '';
$manifest_path = $args[1] ?? '';
$backup_path = $args[2] ?? '';
$manifest = json_decode( file_get_contents( $manifest_path ), true, 512, JSON_THROW_ON_ERROR );
$asset_dir = dirname( __DIR__ ) . '/site-privacy';
$production = ABSPATH === '/data/wwwroot/www.shuijingwanwq.com/';
$fixture = wp_get_environment_type() === 'local' && DB_HOST === '127.0.0.1:32788' && is_file( ABSPATH . '.swq-p0-test-fixture' );
if ( ! in_array( $mode, [ 'backup', 'apply', 'restore' ], true ) ||
	! ( $production && $manifest['scope'] === 'production' || $fixture && $manifest['scope'] === 'fixture' ) ||
	! is_dir( dirname( $backup_path ) ) || ( fileperms( dirname( $backup_path ) ) & 0777 ) !== 0700 ) {
	throw new RuntimeException( 'Invalid target, scope, operation or private backup directory.' );
}
if ( $production && realpath( $manifest_path ) !== realpath( $asset_dir . '/production-manifest.json' ) ) {
	throw new RuntimeException( 'Production requires the approved manifest.' );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'swq_privacy_config_no_external_http' ), PHP_INT_MAX );

function swq_privacy_require( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function swq_privacy_group( int $id ): array {
	$group = pll_get_post_translations( $id );
	ksort( $group );
	return $group;
}

function swq_privacy_post_snapshot( int $id ): array {
	$post = get_post( $id, ARRAY_A );
	swq_privacy_require( is_array( $post ), 'Missing object ' . $id );
	return [ 'post' => $post, 'meta' => get_post_meta( $id ) ];
}

function swq_privacy_snapshot( array $manifest ): array {
	$snapshot = [ 'privacy_page_id' => (int) get_option( 'wp_page_for_privacy_policy' ) ];
	foreach ( $manifest['snippets'] as $role => $entry ) {
		$id = $entry['id'];
		$snippet = new WPCode_Snippet( $id );
		$snapshot['snippets'][ $role ] = swq_privacy_post_snapshot( $id ) + [ 'config' => $snippet->get_data_for_caching(), 'active' => $snippet->is_active() ];
	}
	foreach ( $manifest['policies'] as $lang => $entry ) {
		$id = $entry['id'];
		$snapshot['policies'][ $lang ] = swq_privacy_post_snapshot( $id ) + [
			'language' => pll_get_post_language( $id ), 'translations' => swq_privacy_group( $id ), 'url' => get_permalink( $id ),
			'translation_term_ids' => wp_get_object_terms( $id, 'post_translations', [ 'fields' => 'ids' ] ),
		];
		$snapshot['menus'][ $lang ] = swq_privacy_post_snapshot( $manifest['menus'][ $lang ]['id'] );
	}
	return $snapshot;
}

function swq_privacy_check_baseline( array $manifest, array $snapshot ): void {
	swq_privacy_require( $snapshot['privacy_page_id'] === $manifest['policies']['zh']['id'], 'Configured privacy policy page differs.' );
	foreach ( $manifest['snippets'] as $role => $entry ) {
		$current = $snapshot['snippets'][ $role ];
		$cfg = $current['config'];
		swq_privacy_require( $current['post']['post_type'] === 'wpcode' && $current['active'] && $cfg['auto_insert'] && ! $cfg['use_rules'] &&
			$cfg['title'] === $entry['title'] && $cfg['code_type'] === $entry['code_type'] && $cfg['location'] === $entry['location'] &&
			(int) $cfg['priority'] === $entry['priority'] && hash( 'sha256', wp_json_encode( $cfg['rules'] ) ) === $entry['rules_sha256'] &&
			hash( 'sha256', $cfg['code'] ) === $entry['sha256'], 'WPCode baseline differs: ' . $role );
	}
	foreach ( $manifest['policies'] as $lang => $entry ) {
		$current = $snapshot['policies'][ $lang ];
		$post = $current['post'];
		swq_privacy_require( $post['post_type'] === 'page' && $post['post_status'] === 'publish' && $post['post_title'] === $entry['title'] &&
			$post['post_name'] === $entry['slug'] && $current['language'] === $lang && rawurldecode( $entry['url'] ) === rawurldecode( $current['url'] ) &&
			hash( 'sha256', $post['post_content'] ) === $entry['sha256'], 'Policy identity differs: ' . $lang );
		foreach ( $manifest['original_groups'] as $group ) {
			if ( isset( $group[ $lang ] ) ) {
				ksort( $group );
				swq_privacy_require( $current['translations'] === $group, 'Policy translation group differs: ' . $lang );
			}
		}
		$menu = $snapshot['menus'][ $lang ]['post'];
		swq_privacy_require( $menu['post_type'] === 'wp_navigation' && $menu['post_status'] === 'publish' &&
			hash( 'sha256', $menu['post_content'] ) === $manifest['menus'][ $lang ]['sha256'], 'Footer menu baseline differs: ' . $lang );
	}
}

function swq_privacy_menu_candidate( string $original, array $policy, array $menu ): string {
	$existing = array_filter( parse_blocks( $original ), static fn( $block ) => (int) ( $block['attrs']['id'] ?? 0 ) === $policy['id'] );
	swq_privacy_require( count( $existing ) === (int) $menu['policy_link_exists'] && ! str_contains( $original, 'swq-privacy-choices' ), 'Unexpected existing privacy links.' );
	$make = static fn( array $attrs ) => serialize_block( [ 'blockName' => 'core/navigation-link', 'attrs' => $attrs, 'innerBlocks' => [], 'innerContent' => [] ] );
	$content = $original;
	if ( ! $existing ) {
		$content .= "\n\n" . $make( [ 'label' => $menu['label'], 'type' => 'page', 'id' => $policy['id'], 'url' => $policy['url'], 'kind' => 'post-type' ] );
	}
	return $content . "\n\n" . $make( [ 'label' => $menu['choices_label'], 'type' => 'custom', 'url' => $policy['url'] . '#privacy-choices', 'kind' => 'custom', 'className' => 'swq-privacy-choices' ] );
}

function swq_privacy_candidate( array $manifest, array $before, string $asset_dir ): array {
	$candidate = [ 'controller' => file_get_contents( $asset_dir . '/analytics-consent.html' ) ];
	$loader_ids = [];
	foreach ( [ 'controller', 'duplicate', 'advertising' ] as $role ) {
		$loader_ids[] = $manifest['snippets'][ $role ]['id'];
	}
	$exclusion = file_get_contents( $asset_dir . '/script-exclusion.php' );
	swq_privacy_require( str_starts_with( $exclusion, "<?php\n" ) && ! str_contains( $before['snippets']['shared']['config']['code'], '$swq_privacy_snippet_ids' ), 'Unexpected script exclusion source.' );
	$candidate['shared'] = $before['snippets']['shared']['config']['code'] . "\n\n" . '$swq_privacy_snippet_ids = ' . var_export( $loader_ids, true ) . ";\n" . substr( $exclusion, 6 );
	foreach ( $manifest['policies'] as $lang => $entry ) {
		$candidate['policies'][ $lang ] = file_get_contents( $asset_dir . '/' . $entry['file'] );
		swq_privacy_require( str_contains( $candidate['policies'][ $lang ], 'href="/"' ) && str_contains( $candidate['policies'][ $lang ], 'id="privacy-choices"' ) &&
			! str_contains( $candidate['policies'][ $lang ], 'data-swq-privacy-revoke' ), 'Invalid policy privacy choices guidance.' );
		$candidate['menus'][ $lang ] = swq_privacy_menu_candidate( $before['menus'][ $lang ]['post']['post_content'], $entry, $manifest['menus'][ $lang ] );
	}
	return $candidate;
}

function swq_privacy_save_content( int $id, string $content ): void {
	$result = wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => $content ] ), true );
	swq_privacy_require( ! is_wp_error( $result ) && $result === $id && get_post_field( 'post_content', $id, 'raw' ) === $content, 'Native content save failed: ' . $id );
}

function swq_privacy_save_snippet( int $id, string $title, string $code, bool $active ): void {
	$snippet = new WPCode_Snippet( $id );
	$snippet->title = wp_slash( $title );
	$snippet->code = wp_slash( $code );
	$snippet->active = $active;
	// Match WPCode's native admin save context for activation of slashed PHP source.
	wpcode()->execute->set_activation_code_slashed( true );
	try {
		$saved = (int) $snippet->save();
	} finally {
		wpcode()->execute->set_activation_code_slashed( false );
	}
	swq_privacy_require( $saved === $id, 'WPCode save failed: ' . $id );
	$actual = new WPCode_Snippet( $id );
	swq_privacy_require( $actual->get_code() === $code && $actual->get_title() === $title && $actual->is_active() === $active, 'WPCode save verification failed: ' . $id );
}

function swq_privacy_config_without_code( array $cfg ): array {
	unset( $cfg['code'], $cfg['compiled_code'], $cfg['modified'], $cfg['title'] );
	return $cfg;
}

function swq_privacy_verify( array $manifest, array $before, array $candidate, bool $restored ): array {
	$after = swq_privacy_snapshot( $manifest );
	swq_privacy_require( $after['privacy_page_id'] === $before['privacy_page_id'], 'Configured privacy policy page changed.' );
	$ids = array_column( $manifest['policies'], 'id' );
	$group = array_combine( array_keys( $manifest['policies'] ), $ids );
	ksort( $group );
	foreach ( $manifest['snippets'] as $role => $entry ) {
		$a = $after['snippets'][ $role ];
		$b = $before['snippets'][ $role ];
		$code = ! $restored && isset( $candidate[ $role ] ) ? $candidate[ $role ] : $b['config']['code'];
		$title = ! $restored && $role === 'controller' ? $entry['new_title'] : $b['config']['title'];
		swq_privacy_require( $a['config']['code'] === $code && $a['config']['title'] === $title &&
			$a['active'] === ( $restored || $role !== 'duplicate' ) &&
			swq_privacy_config_without_code( $a['config'] ) === swq_privacy_config_without_code( $b['config'] ), 'Snippet verification failed: ' . $role );
	}
	foreach ( $manifest['policies'] as $lang => $entry ) {
		$a = $after['policies'][ $lang ];
		$b = $before['policies'][ $lang ];
		$expected = $restored ? $b['post']['post_content'] : $candidate['policies'][ $lang ];
		$expected_menu = $restored ? $before['menus'][ $lang ]['post']['post_content'] : $candidate['menus'][ $lang ];
		$expected_terms = $restored ? $b['translation_term_ids'] : $before['policies']['zh']['translation_term_ids'];
		swq_privacy_require( $a['post']['post_content'] === $expected && $a['post']['post_title'] === $b['post']['post_title'] &&
			$a['post']['post_status'] === $b['post']['post_status'] && $a['post']['post_name'] === $b['post']['post_name'] && $a['language'] === $lang &&
			$a['post']['post_date'] === $b['post']['post_date'] && $a['url'] === $b['url'] &&
			$a['translations'] === ( $restored ? $b['translations'] : $group ) && $a['translation_term_ids'] === $expected_terms && $after['menus'][ $lang ]['post']['post_content'] === $expected_menu,
			'Policy, relation or navigation verification failed: ' . $lang );
	}
	return $after;
}

$manifest_sha = hash_file( 'sha256', $manifest_path );
if ( $mode === 'backup' ) {
	$before = swq_privacy_snapshot( $manifest );
	swq_privacy_check_baseline( $manifest, $before );
	$candidate = swq_privacy_candidate( $manifest, $before, $asset_dir );
	swq_privacy_require( ! file_exists( $backup_path ), 'Existing backup must be preserved.' );
	$payload = wp_json_encode( [ 'manifest_sha256' => $manifest_sha, 'before' => $before, 'candidate' => $candidate ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	swq_privacy_require( file_put_contents( $backup_path, $payload, LOCK_EX ) === strlen( $payload ), 'Backup write failed.' );
	chmod( $backup_path, 0600 );
	echo wp_json_encode( [ 'backup_sha256' => hash_file( 'sha256', $backup_path ), 'mode' => $mode ] ), "\n";
	return;
}
$backup = json_decode( file_get_contents( $backup_path ), true, 512, JSON_THROW_ON_ERROR );
swq_privacy_require( ( fileperms( $backup_path ) & 0777 ) === 0600 && $backup['manifest_sha256'] === $manifest_sha, 'Backup identity differs.' );
$before = $backup['before'];
$candidate = swq_privacy_candidate( $manifest, $before, $asset_dir );
swq_privacy_require( $candidate === $backup['candidate'], 'Candidate changed after backup.' );
$current = swq_privacy_snapshot( $manifest );
$controller = $manifest['snippets']['controller'];
$duplicate = $manifest['snippets']['duplicate'];
$shared = $manifest['snippets']['shared'];
if ( $mode === 'apply' ) {
	swq_privacy_check_baseline( $manifest, $current );
	swq_privacy_require( $current === $before, 'Objects changed since backup.' );
	swq_privacy_save_snippet( $shared['id'], $shared['title'], $candidate['shared'], true );
	// Inactivate the old independent loader first, so no request can run both implementations.
	swq_privacy_save_snippet( $duplicate['id'], $duplicate['title'], $before['snippets']['duplicate']['config']['code'], false );
	swq_privacy_save_snippet( $controller['id'], $controller['new_title'], $candidate['controller'], true );
	$group = [];
	foreach ( $manifest['policies'] as $lang => $entry ) {
		swq_privacy_save_content( $entry['id'], $candidate['policies'][ $lang ] );
		swq_privacy_save_content( $manifest['menus'][ $lang ]['id'], $candidate['menus'][ $lang ] );
		$group[ $lang ] = $entry['id'];
	}
	pll_save_post_translations( $group );
} else {
	// Only restore objects still at their reviewed old or candidate content, including a partial apply.
	swq_privacy_require( $current['privacy_page_id'] === $before['privacy_page_id'], 'Configured privacy policy page changed outside P8.' );
	foreach ( $manifest['policies'] as $lang => $entry ) {
		foreach ( [ 'post_type', 'post_status', 'post_title', 'post_name', 'post_date', 'post_date_gmt' ] as $field ) {
			swq_privacy_require( $current['policies'][ $lang ]['post'][ $field ] === $before['policies'][ $lang ]['post'][ $field ] &&
				$current['menus'][ $lang ]['post'][ $field ] === $before['menus'][ $lang ]['post'][ $field ], 'Policy or menu identity changed outside P8.' );
		}
		swq_privacy_require( $current['policies'][ $lang ]['language'] === $lang && $current['policies'][ $lang ]['url'] === $before['policies'][ $lang ]['url'], 'Policy language or URL changed outside P8.' );
		swq_privacy_require( in_array( $current['policies'][ $lang ]['post']['post_content'], [ $before['policies'][ $lang ]['post']['post_content'], $candidate['policies'][ $lang ] ], true ) &&
			in_array( $current['menus'][ $lang ]['post']['post_content'], [ $before['menus'][ $lang ]['post']['post_content'], $candidate['menus'][ $lang ] ], true ), 'Policy or menu changed outside P8.' );
		foreach ( $current['policies'][ $lang ]['translations'] as $translation_lang => $translation_id ) {
			swq_privacy_require( ( $manifest['policies'][ $translation_lang ]['id'] ?? null ) === $translation_id, 'Unrelated translation member found.' );
		}
	}
	swq_privacy_require( in_array( $current['snippets']['controller']['config']['code'], [ $before['snippets']['controller']['config']['code'], $candidate['controller'] ], true ) &&
		in_array( $current['snippets']['shared']['config']['code'], [ $before['snippets']['shared']['config']['code'], $candidate['shared'] ], true ) &&
		$current['snippets']['duplicate']['config']['code'] === $before['snippets']['duplicate']['config']['code'] &&
		$current['snippets']['advertising'] === $before['snippets']['advertising'], 'Snippet changed outside P8.' );
	foreach ( [ 'controller', 'duplicate', 'shared' ] as $role ) {
		swq_privacy_require( swq_privacy_config_without_code( $current['snippets'][ $role ]['config'] ) === swq_privacy_config_without_code( $before['snippets'][ $role ]['config'] ), 'Snippet configuration changed outside P8.' );
	}
	swq_privacy_require( in_array( $current['snippets']['controller']['config']['title'], [ $controller['title'], $controller['new_title'] ], true ) &&
		$current['snippets']['duplicate']['config']['title'] === $duplicate['title'] &&
		$current['snippets']['shared']['config']['title'] === $shared['title'], 'Snippet title changed outside P8.' );
	foreach ( $manifest['policies'] as $lang => $entry ) {
		swq_privacy_save_content( $entry['id'], $before['policies'][ $lang ]['post']['post_content'] );
		swq_privacy_save_content( $manifest['menus'][ $lang ]['id'], $before['menus'][ $lang ]['post']['post_content'] );
	}
	foreach ( $manifest['original_groups'] as $group ) {
		pll_save_post_translations( $group );
	}
	swq_privacy_save_snippet( $controller['id'], $controller['title'], $before['snippets']['controller']['config']['code'], true );
	swq_privacy_save_snippet( $duplicate['id'], $duplicate['title'], $before['snippets']['duplicate']['config']['code'], true );
	swq_privacy_save_snippet( $shared['id'], $shared['title'], $before['snippets']['shared']['config']['code'], true );
}
$after = swq_privacy_verify( $manifest, $before, $candidate, $mode === 'restore' );
echo wp_json_encode( [ 'mode' => $mode, 'controller_sha256' => hash( 'sha256', $after['snippets']['controller']['config']['code'] ), 'shared_sha256' => hash( 'sha256', $after['snippets']['shared']['config']['code'] ), 'duplicate_active' => $after['snippets']['duplicate']['active'], 'policies' => array_map( static fn( $p ) => [ 'id' => $p['post']['ID'], 'url' => $p['url'], 'group' => $p['translations'], 'translation_term_ids' => $p['translation_term_ids'] ], $after['policies'] ) ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ), "\n";
