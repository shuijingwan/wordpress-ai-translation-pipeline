<?php
/** Create local P8 integration data from the audited public sources. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || DB_HOST !== '127.0.0.1:32788' || ! is_file( ABSPATH . '.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'P8 local fixture only.' );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'p8_fixture_no_external_http' ), PHP_INT_MAX );
if ( $args[0] === 'extend-policy' ) {
	$out = $args[1];
	$manifest = json_decode( file_get_contents( $out . '/fixture-manifest.json' ), true, 512, JSON_THROW_ON_ERROR );
	$group = pll_get_post_translations( $manifest['policies']['zh']['id'] );
	foreach ( $manifest['policies'] as $lang => $policy ) {
		if ( ( $group[ $lang ] ?? null ) !== $policy['id'] ) {
			throw new RuntimeException( 'Apply the three-language privacy configuration first.' );
		}
	}
	if ( ! isset( $group['de'] ) ) {
		$id = wp_insert_post( [ 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Datenschutzerklärung', 'post_name' => 'p8-datenschutz',
			'post_content' => '<!-- wp:heading {"anchor":"privacy-choices"} --><h2 class="wp-block-heading" id="privacy-choices">Datenschutzeinstellungen</h2><!-- /wp:heading --><!-- wp:paragraph --><p><a href="/">Zur Startseite</a></p><!-- /wp:paragraph -->' ], true );
		if ( is_wp_error( $id ) ) {
			throw new RuntimeException( $id->get_error_message() );
		}
		pll_set_post_language( $id, 'de' );
		$group['de'] = $id;
		pll_save_post_translations( $group );
	}
	ksort( $group );
	foreach ( $group as $member ) {
		$actual = pll_get_post_translations( $member );
		ksort( $actual );
		if ( $actual !== $group ) {
			throw new RuntimeException( 'Fourth-language policy group is incomplete.' );
		}
	}
	$pages = json_decode( file_get_contents( $out . '/fixture-pages.json' ), true, 512, JSON_THROW_ON_ERROR );
	$pages['policies']['de'] = get_permalink( $group['de'] );
	file_put_contents( $out . '/fixture-pages.json', wp_json_encode( $pages, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
	echo wp_json_encode( $group ), "\n";
	return;
}
update_option( 'slytranslate_new_post', '0' );
update_option( 'slytranslate_translate_terms', '0' );
$source_dir = $args[0];
$out = $args[1];
$site = json_decode( file_get_contents( $source_dir . '/production-site.json' ), true, 512, JSON_THROW_ON_ERROR );
$privacy = json_decode( file_get_contents( $source_dir . '/production-privacy.json' ), true, 512, JSON_THROW_ON_ERROR );
$manifest = json_decode( file_get_contents( dirname( __DIR__ ) . '/site-privacy/production-manifest.json' ), true, 512, JSON_THROW_ON_ERROR );
$manifest['scope'] = 'fixture';
$snippets = array_column( $site['snippets'], null, 'id' );
$pages = array_column( $privacy['pages'], null, 'ID' );
$layouts = array_column( $site['layout'], null, 'ID' );
foreach ( $manifest['snippets'] as &$entry ) {
	$old = $snippets[ $entry['id'] ];
	$snippet = new WPCode_Snippet( wp_slash( [ 'title' => $entry['title'], 'code' => $old['code_sanitized'], 'code_type' => $entry['code_type'],
		'auto_insert' => 1, 'location' => $entry['location'], 'priority' => $entry['priority'], 'use_rules' => false, 'active' => true ] ) );
	wpcode()->execute->set_activation_code_slashed( true );
	try {
		$id = (int) $snippet->save();
	} finally {
		wpcode()->execute->set_activation_code_slashed( false );
	}
	if ( $id < 1 || ! ( new WPCode_Snippet( $id ) )->is_active() ) {
		throw new RuntimeException( 'Fixture WPCode seed failed.' );
	}
	$entry['id'] = $id;
	$entry['sha256'] = hash( 'sha256', (new WPCode_Snippet( $id ))->get_code() );
}
unset( $entry );
$footer = $layouts[17746]['code_sanitized'];
$header = $layouts[17393]['code_sanitized'];
$primary_menus = [ 'zh' => 17546, 'en' => 17551, 'ja' => 28425 ];
$articles = [];
$policy_ids = [];
foreach ( [ 'zh', 'en', 'ja', 'de' ] as $lang ) {
	$pid = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'P8 local article ' . $lang, 'post_content' => '<!-- wp:paragraph --><p>Privacy fixture article.</p><!-- /wp:paragraph -->' ], true );
	if ( is_wp_error( $pid ) ) {
		throw new RuntimeException( $pid->get_error_message() );
	}
	pll_set_post_language( $pid, $lang );
	$articles[ $lang ] = $pid;
	if ( $lang === 'de' ) {
		continue;
	}
	$entry = &$manifest['policies'][ $lang ];
	$old = $pages[ $entry['id'] ];
	$id = wp_insert_post( wp_slash( [ 'post_title' => $old['post_title'], 'post_name' => $old['post_name'], 'post_content' => $old['post_content'], 'post_status' => 'publish', 'post_type' => 'page' ] ), true );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	pll_set_post_language( $id, $lang );
	$policy_ids[ $lang ] = $id;
	$old_id = $entry['id'];
	$entry['id'] = $id;
	$entry['slug'] = get_post_field( 'post_name', $id );
	$entry['sha256'] = hash( 'sha256', get_post_field( 'post_content', $id, 'raw' ) );
	$entry['url'] = get_permalink( $id );
	$menu = &$manifest['menus'][ $lang ];
	$old_menu_id = $menu['id'];
	$content = $layouts[ $old_menu_id ]['code_sanitized'];
	if ( $menu['policy_link_exists'] ) {
		foreach ( parse_blocks( $content ) as $block ) {
			if ( (int) ( $block['attrs']['id'] ?? 0 ) === $old_id ) {
				$content = str_replace( [ '"id":' . $old_id . ',', '"url":"' . $block['attrs']['url'] . '"' ], [ '"id":' . $id . ',', '"url":"' . $entry['url'] . '"' ], $content );
			}
		}
	}
	$nav_id = wp_insert_post( wp_slash( [ 'post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => 'P8 footer ' . $lang, 'post_content' => $content ] ), true );
	if ( is_wp_error( $nav_id ) ) {
		throw new RuntimeException( $nav_id->get_error_message() );
	}
	$menu['id'] = $nav_id;
	$menu['sha256'] = hash( 'sha256', get_post_field( 'post_content', $nav_id, 'raw' ) );
	$footer = str_replace( '"ref":' . $old_menu_id . ',', '"ref":' . $nav_id . ',', $footer );
	$primary = $layouts[ $primary_menus[ $lang ] ];
	$primary_id = wp_insert_post( wp_slash( [ 'post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => 'P8 primary ' . $lang, 'post_content' => $primary['code_sanitized'] ] ), true );
	if ( is_wp_error( $primary_id ) ) {
		throw new RuntimeException( $primary_id->get_error_message() );
	}
	$header = str_replace( '"ref":' . $primary_menus[ $lang ], '"ref":' . $primary_id, $header );
	unset( $entry, $menu );
}
pll_save_post_translations( $articles );
pll_save_post_translations( [ 'zh' => $policy_ids['zh'], 'ja' => $policy_ids['ja'] ] );
$manifest['original_groups'] = [ [ 'zh' => $policy_ids['zh'], 'ja' => $policy_ids['ja'] ], [ 'en' => $policy_ids['en'] ] ];
update_option( 'wp_page_for_privacy_policy', $policy_ids['zh'] );
$part = wp_insert_post( wp_slash( [ 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_title' => 'Footer', 'post_name' => 'footer', 'post_content' => $footer ] ), true );
if ( is_wp_error( $part ) ) {
	throw new RuntimeException( $part->get_error_message() );
}
wp_set_object_terms( $part, 'twentytwentyfive', 'wp_theme' );
wp_set_object_terms( $part, 'footer', 'wp_template_part_area' );
$header_id = wp_insert_post( wp_slash( [ 'post_type' => 'wp_template_part', 'post_status' => 'publish', 'post_title' => 'Header', 'post_name' => 'header', 'post_content' => $header ] ), true );
if ( is_wp_error( $header_id ) ) {
	throw new RuntimeException( $header_id->get_error_message() );
}
wp_set_object_terms( $header_id, 'twentytwentyfive', 'wp_theme' );
wp_set_object_terms( $header_id, 'header', 'wp_template_part_area' );
wpcode()->cache->cache_all_loaded_snippets();
file_put_contents( $out . '/fixture-manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
file_put_contents( $out . '/fixture-pages.json', wp_json_encode( [ 'articles' => array_map( 'get_permalink', $articles ), 'policies' => array_map( 'get_permalink', $policy_ids ), 'footer' => $part ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo "Fixture pages and verified native WPCode snippets created.\n";
