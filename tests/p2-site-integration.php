<?php
/** Controlled public-site data and real plugin integration. */
if ( PHP_SAPI !== 'cli' || $argc !== 2 ) { exit( 2 ); }
$root = realpath( $argv[1] );
if ( ! $root || ! str_starts_with( $root, realpath( __DIR__ . '/../tmp' ) . '/' ) || ! is_file( $root . '/.swq-p2-fixture' ) ) { throw new RuntimeException( 'Disposable fixture required.' ); }
$_SERVER['HTTP_HOST'] = 'www.swq-p2.test';
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p2_site' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! WP_HTTP_BLOCK_EXTERNAL ) { throw new RuntimeException( 'Not the local fixture.' ); }
wp_set_current_user( 1 );
function expect( $condition, string $label ): void {
	if ( ! $condition ) { throw new RuntimeException( 'FAIL ' . $label ); }
	echo "PASS $label\n";
}
function result( $value ) {
	if ( is_wp_error( $value ) ) { throw new RuntimeException( $value->get_error_code() . ': ' . $value->get_error_message() ); }
	return $value;
}
function make_term( string $name, string $taxonomy, string $lang, array $args = [] ): int {
	return (int) result( PLL()->model->term->insert( $name, $taxonomy, PLL()->model->get_language( $lang ), $args ) )['term_id'];
}
function make_post( string $title, string $slug, string $language, string $kind = 'post', string $status = 'publish', string $body = '' ): int {
	$id = result( wp_insert_post( [ 'post_author' => 1, 'post_title' => $title, 'post_name' => $slug, 'post_type' => $kind, 'post_status' => $status, 'post_content' => $body ?: '<!-- wp:paragraph --><p>' . esc_html( $title ) . '</p><!-- /wp:paragraph -->', 'post_date' => '2026-12-01 01:00:00' ], true ) );
	pll_set_post_language( $id, $language );
	return $id;
}
function block( string $name, array $attrs = [], string $inside = '' ): string {
	$attributes = $attrs ? ' ' . wp_json_encode( $attrs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) : '';
	return '<!-- wp:' . $name . $attributes . ( $inside === '' ? ' /-->' : ' -->' . $inside . '<!-- /wp:' . $name . ' -->' );
}

expect( get_bloginfo( 'version' ) === '7.2' && POLYLANG_VERSION === '3.9.3' && get_file_data( WP_PLUGIN_DIR . '/wordpress-seo/wp-seo.php', [ 'version' => 'Version' ] )['version'] === '29.1', 'real core / Polylang / Yoast versions' );
expect( PLL()->model->get_language( 'ja' )->locale === 'ja' && PLL()->model->get_language( 'ja' )->name === '日本語', 'Japanese WP locale ja and language name' );
expect( \SlyTranslate\TranslationQueue::get_transport() === 'wp_cron' && ! has_action( 'init', 'wp_cron' ) && ! has_action( 'shutdown', '_wp_cron' ), 'native queue available with dedicated external cron and no browser spawn' );
expect( apply_filters( 'slytranslate_default_model_slug', 'glm-5.3' ) === 'gpt-6.2-sol' && false === get_option( 'slytranslate_model_slug' ), 'unset production-style model option resolves to Sol' );

update_option( 'blogname', '永夜' );
update_option( 'blogdescription', '没有不值得去解决的问题，也没有不值得去学习的技术！' );
update_option( 'upload_url_path', 'http://media.swq-p2.test/wp-content/uploads' );
update_option( 'blog_public', 1 );
$names = [ 'zh' => ['首页','关于我','隐私政策','编程','工具','技术','系列','系列分组','搜索','中文页脚'], 'en' => ['Home','About','Privacy Policy','Programming','Tools','Technology','Series','Series group','Search','English footer'], 'ja' => ['ホーム','プロフィール','プライバシーポリシー','プログラミング','ツール','技術','シリーズ','シリーズグループ','検索','日本語フッター'] ];
$descriptions = [ 'zh' => '没有不值得去解决的问题，也没有不值得去学习的技术！', 'en' => 'There is no problem not worth solving, and no technology not worth learning!', 'ja' => '解決する価値のない問題も、学ぶ価値のない技術もない！' ];
$site_titles = [ 'zh' => '永夜', 'en' => 'Yongye', 'ja' => '永夜' ];
foreach ( $names as $lang => $text ) {
	$language = PLL()->model->get_language( $lang );
	$mo = new PLL_MO();
	$mo->import_from_db( $language );
	foreach ( [ '永夜' => $site_titles[$lang], $descriptions['zh'] => $descriptions[$lang] ] as $original => $translation ) {
		$mo->add_entry( new Translation_Entry( [ 'singular' => $original, 'translations' => [ $translation ] ] ) );
	}
	$mo->export_to_db( $language );
}

$fixed = [];
foreach ( ['en','ja'] as $lang ) {
	foreach ( [3,4,5,6,7] as $index ) { $fixed[$names['zh'][$index]][$lang] = $names[$lang][$index]; }
	$fixed['系列说明'][$lang] = $lang === 'ja' ? 'シリーズの説明' : 'Series description';
}
add_filter( 'swq_ml_term_translation', static fn( $value, $text, $to ) => $fixed[$text][$to] ?? new WP_Error( 'fixture_missing', 'Unknown controlled translation: ' . $text ), 10, 3 );

$cat = ['zh' => make_term( $names['zh'][3], 'category', 'zh' )];
$child = ['zh' => make_term( $names['zh'][4], 'category', 'zh', [ 'parent' => $cat['zh'] ] )];
$tag = ['zh' => make_term( $names['zh'][5], 'post_tag', 'zh' )];
$series = ['zh' => make_term( $names['zh'][6], 'series', 'zh', [ 'description' => '系列说明' ] )];
$series_group = ['zh' => make_term( $names['zh'][7], 'series_group', 'zh' )];
result( wp_set_object_terms( orgseries_group_id( $series['zh'] ), [ $series_group['zh'] ], 'series_group' ) );
foreach ( ['en','ja'] as $lang ) {
	// Existing formal Japanese tag tests exact-name reuse.
	if ( $lang === 'ja' ) { $existing = make_term( $names[$lang][5], 'post_tag', $lang ); }
	$child[$lang] = result( SWQ_Multilingual_Relations::resolve_term( $child['zh'], $lang, 'zh' ) );
	$cat[$lang] = pll_get_term( $cat['zh'], $lang );
	$tag[$lang] = result( SWQ_Multilingual_Relations::resolve_term( $tag['zh'], $lang, 'zh' ) );
	$series[$lang] = result( SWQ_Multilingual_Relations::resolve_term( $series['zh'], $lang, 'zh' ) );
	$series_group[$lang] = pll_get_term( $series_group['zh'], $lang );
	expect( (int) get_term( $child[$lang] )->parent === $cat[$lang], "$lang parent category mapped" );
	expect( in_array( $series_group[$lang], wp_get_object_terms( orgseries_group_id( $series[$lang] ), 'series_group', [ 'fields' => 'ids', 'lang' => '' ] ), true ), "$lang series grouping mapped" );
	expect( get_term( $series[$lang] )->description === $fixed['系列说明'][$lang], "$lang series description" );
}
expect( $tag['ja'] === $existing && count( pll_get_term_translations( $tag['zh'] ) ) === 3, 'exact Japanese tag reused with all three languages' );
$articles = [];
foreach ( $names as $lang => $text ) {
	foreach ( [1,2] as $part ) {
		$articles[$part][$lang] = make_post( $text[6] . " $part", "p2-series-$lang-$part", $lang, 'post', 'draft' );
		$id = $articles[$part][$lang];
		result( wp_set_object_terms( $id, [ $child[$lang] ], 'category' ) );
		result( wp_set_object_terms( $id, [ $tag[$lang] ], 'post_tag' ) );
		result( wp_set_object_terms( $id, [ $series[$lang] ], 'series' ) );
	}
}
foreach ( $articles as $group ) { result( SWQ_Multilingual_Relations::link( 'post', $group ) ); }
foreach ( ['zh','en','ja'] as $lang ) {
	foreach ( $lang === 'ja' ? [2,1] : [1,2] as $part ) { result( wp_update_post( [ 'ID' => $articles[$part][$lang], 'post_status' => 'publish' ], true ) ); }
}
expect( ppseries_get_numbered_series_post_ids( $series['ja'] ) === [ $articles[2]['ja'], $articles[1]['ja'] ], 'native publish order exposes reversed historical sequence' );
$plan = result( SWQ_Multilingual_Relations::series_order( $series['zh'], 'ja' ) );
expect( $plan['expected'] === [ $articles[1]['ja'], $articles[2]['ja'] ] && is_wp_error( SWQ_Multilingual_Relations::series_order( $series['zh'], 'ja', 'stale' ) ), 'series preview and stale approval protection' );
result( SWQ_Multilingual_Relations::series_order( $series['zh'], 'ja', $plan['id'] ) );
expect( ppseries_get_numbered_series_post_ids( $series['ja'] ) === $plan['expected'] && ppseries_get_numbered_series_post_ids( $series['en'] ) === [ $articles[1]['en'], $articles[2]['en'] ], 'history order repaired only for Japanese' );
$repeat = result( SWQ_Multilingual_Relations::series_order( $series['zh'], 'ja' ) );
result( SWQ_Multilingual_Relations::series_order( $series['zh'], 'ja', $repeat['id'] ) );
expect( ppseries_get_numbered_series_post_ids( $series['ja'] ) === $repeat['expected'], 'series order idempotent' );
$source_part_key = apply_filters( 'orgseries_part_key', SERIES_PART_KEY, $series['zh'] );
update_post_meta( $articles[2]['zh'], $source_part_key, 1 );
$invalid_order = SWQ_Multilingual_Relations::series_order( $series['zh'], 'ja' );
update_post_meta( $articles[2]['zh'], $source_part_key, 2 );
expect( is_wp_error( $invalid_order ) && 'swq_ml_series_source_order_invalid' === $invalid_order->get_error_code(), 'duplicate source series parts are rejected' );

// Reuse the existing featured-image synchronizer with a controlled shared resource.
$upload = wp_upload_dir();
wp_mkdir_p( $upload['basedir'] );
$filename = 'p2-public-fixture.png';
$file = trailingslashit( $upload['basedir'] ) . $filename;
file_put_contents( $file, base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j6l8AAAAASUVORK5CYII=' ) );
$source_post = $articles[1]['zh'];
$attachment = result( wp_insert_attachment( [ 'post_title' => 'P2 image', 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_parent' => $source_post ], $file, $source_post, true ) );
pll_set_post_language( $attachment, 'zh' );
update_post_meta( $attachment, '_wp_attachment_metadata', [ 'width' => 1, 'height' => 1, 'file' => $filename, 'sizes' => [] ] );
update_post_meta( $attachment, '_wp_attachment_image_alt', '中文图片' );
update_post_meta( $source_post, '_thumbnail_id', $attachment );
$sync = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'sync_featured_image' );
$media = [ 'zh' => $attachment ];
foreach ( [ 'en' => 'English image', 'ja' => '日本語画像' ] as $lang => $alt ) {
	$translation = result( $sync->invoke( null, $source_post, $articles[1][$lang], $lang, '', $alt ) );
	$media[$lang] = $translation['target_attachment_id'];
	expect( get_post_thumbnail_id( $articles[1][$lang] ) === $media[$lang] && wp_get_attachment_url( $media[$lang] ) === wp_get_attachment_url( $attachment ), "$lang featured image shares actual public resource URL" );
}
expect( count( pll_get_post_translations( $attachment ) ) === 3 && str_contains( wp_get_attachment_url( $attachment ), 'media.swq-p2.test' ), 'three-language media group on shared media host' );
update_post_meta( $media['ja'], '_wp_attachment_image_alt', '手動設定の画像' );
result( $sync->invoke( null, $source_post, $articles[1]['ja'], 'ja', '', '自動更新しない' ) );
expect( '手動設定の画像' === get_post_meta( $media['ja'], '_wp_attachment_image_alt', true ), 'manual Japanese image alt preserved' );

$pages = [ 'about' => [], 'privacy' => [] ];
$navigation = [];
$footer = $search_slots = '';
foreach ( $names as $lang => $text ) {
	$pages['about'][$lang] = make_post( $text[1], "about-$lang", $lang, 'page' );
	$pages['privacy'][$lang] = make_post( $text[2], "privacy-$lang", $lang, 'page' );
	$nav = '';
	foreach ( [ [$text[0], pll_home_url( $lang )], [$text[1], get_permalink( $pages['about'][$lang] )], [$text[3], result( get_term_link( $cat[$lang] ) )], [$text[2], get_permalink( $pages['privacy'][$lang] )] ] as [$label,$url] ) {
		$nav .= block( 'navigation-link', [ 'label' => $label, 'url' => $url, 'kind' => 'custom', 'type' => 'custom' ] );
	}
	$navigation[$lang] = result( wp_insert_post( [ 'post_type' => 'wp_navigation', 'post_status' => 'publish', 'post_title' => 'P2 ' . $lang, 'post_content' => $nav ], true ) );
	$footer .= block( 'tepll/pll-language-visibility', ['lang'=>$lang,'mode'=>'show_if'], block( 'paragraph', [], '<p>' . esc_html( $text[9] ) . '</p>' ) );
	$search_slots .= block( 'tepll/pll-language-visibility', ['lang'=>$lang,'mode'=>'show_if'], block( 'search', ['label'=>$text[8],'placeholder'=>$text[8],'buttonText'=>$text[8],'buttonPosition'=>'button-outside'] ) );
}
foreach ( $pages as $group ) { result( SWQ_Multilingual_Relations::link( 'post', $group ) ); }
update_option( 'wp_page_for_privacy_policy', $pages['privacy']['zh'] );
$menu = '';
foreach ( $navigation as $lang => $id ) {
	$menu .= block( 'tepll/pll-menu-by-language-slot', ['lang'=>$lang], block( 'navigation', ['ref'=>$id] ) );
}
$header = block( 'site-title' ) . block( 'site-tagline' ) . block( 'tepll/pll-menu-by-language', [], $menu ) . block( 'tepll/pll-language-switcher', ['display'=>'dropdown','label'=>'name','hide_if_no_translation'=>true,'show_flags'=>true] ) . $search_slots;
foreach ( ['header'=>$header,'footer'=>$footer] as $slug => $content ) {
	$id = result( wp_insert_post( [ 'post_type'=>'wp_template_part', 'post_status'=>'publish', 'post_name'=>$slug, 'post_title'=>$slug, 'post_content'=>$content ], true ) );
	result( wp_set_object_terms( $id, 'twentytwentyfive', 'wp_theme' ) );
}
$single = block( 'template-part', ['slug'=>'header','theme'=>'twentytwentyfive'] ) . block( 'post-title' ) . block( 'post-featured-image' ) . block( 'post-content' ) . block( 'template-part', ['slug'=>'footer','theme'=>'twentytwentyfive'] );
foreach ( ['single','page'] as $slug ) {
	$id = result( wp_insert_post( [ 'post_type'=>'wp_template', 'post_status'=>'publish', 'post_name'=>$slug, 'post_title'=>$slug, 'post_content'=>$single ], true ) );
	result( wp_set_object_terms( $id, 'twentytwentyfive', 'wp_theme' ) );
}
$untranslated = make_post( '仅中文文章', 'p2-only-zh', 'zh' );
$untranslated_ja = make_post( '日本語のみの記事', 'p2-only-ja', 'ja' );
$upload = wp_upload_dir();
expect( str_contains( $upload['baseurl'], 'media.swq-p2.test' ) && str_contains( admin_url(), 'admin.swq-p2.test' ), 'independent admin and public media URLs' );
flush_rewrite_rules( false );
echo 'MANIFEST ' . wp_json_encode( [ 'articles'=>$articles,'pages'=>$pages,'category'=>$cat,'tag'=>$tag,'series'=>$series,'untranslated'=>$untranslated,'untranslated_ja'=>$untranslated_ja ], JSON_UNESCAPED_UNICODE ) . "\n";
