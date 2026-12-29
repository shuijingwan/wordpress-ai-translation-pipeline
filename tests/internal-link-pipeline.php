<?php
/** Isolated WP-CLI eval-file. Uses the real client validator and SlyTranslate save, no provider. */
if ( PHP_SAPI !== 'cli' || ! defined( 'ABSPATH' ) ) { exit( 1 ); }
require_once dirname( __DIR__ ) . '/tools/internal-link-repair.php';
SWQ_Internal_Link_Repair::require_fixture( ABSPATH );
global $wpdb;

function pipeline_check( $value, string $label ) {
	if ( is_wp_error( $value ) ) { throw new RuntimeException( "$label: " . $value->get_error_code() ); }
	if ( ! $value ) { throw new RuntimeException( "FAIL $label" ); }
	echo "PASS $label\n";
	return $value;
}

function pipeline_fixture( string $lang, string $body, string $type = 'post' ): int {
	$id = pipeline_check( wp_insert_post( wp_slash( [
		'post_type' => $type, 'post_title' => '技术文章标题', 'post_content' => $body, 'post_status' => 'draft',
	] ), true ), "create $lang $type" );
	pll_set_post_language( $id, $lang );
	return $id;
}

function pipeline_package( int $source, string $target, bool $overwrite = false ): array {
	$input = [ 'source_post_id' => $source, 'target_language' => $target, 'overwrite' => $overwrite ];
	$p = pipeline_check( SWQ_AI_Translation_Pipeline::prepare_client_translation( $input ), "prepare $target" );
	$units = [];
	foreach ( $p['units'] as $u ) {
		$units[] = [ 'id' => $u['id'], 'translated' => strtr( $u['source'], [
			'技术文章标题' => 'Article title', '前一篇' => 'Previous post', '资料' => 'Details', '说明' => 'Description',
		] ) ];
	}
	return $input + [ 'source_hash' => $p['source_hash'], 'translations' => array_reverse( $units ) ];
}

function pipeline_saved( array $input, string $expected ): int {
	global $wpdb;
	$r = pipeline_check( SWQ_AI_Translation_Pipeline::apply_client_translation( $input ), 'apply validated package' );
	$id = $r['translated_post_id'];
	$db = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM $wpdb->posts WHERE ID=%d", $id ) );
	pipeline_check( $db === $expected && get_post_field( 'post_content', $id, 'raw' ) === $db, 'final content bytes in MySQL and WP' );
	return $id;
}

pipeline_check( in_array( 'de', pll_languages_list(), true ) && ! SWQ_Multilingual_Relations::auto_configured(), 'four languages, no automatic jobs' );
add_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' );
$group = [];
foreach ( [ 'zh', 'en', 'de' ] as $language ) {
	$group[$language] = pipeline_fixture( $language, '<p>Reference</p>' );
}
pll_save_post_translations( $group );
foreach ( [ 'zh', 'de' ] as $language ) {
	pipeline_check( wp_update_post( [ 'ID' => $group[$language], 'post_status' => 'publish' ], true ), "publish $language reference" );
}
$zh = get_permalink( $group['zh'] );
$ordinary = static fn( $url, $label ) => "<!-- wp:paragraph --><p><a target=\"_blank\" href=\"$url\" rel=\"noopener\">$label</a></p><!-- /wp:paragraph -->";
$special = "<!-- wp:paragraph --><p><a href=\"$zh?tag=abc&amp;page=2\">Query</a> <a href=\"$zh#top\">Top</a>"
	. " <a class=\"keep-original-link\" href=\"$zh\">Keep</a> <a href=\"$zh\">Chinese original</a>"
	. " <a data-id=\"1\" href=\"$zh\">Bound</a> <a download href=\"$zh\">File</a>"
	. " <a href=\"$zh\">$zh</a> <code><a href=\"$zh\">example</a></code> <a href=\"$zh\"></a></p><!-- /wp:paragraph -->";
$body = $ordinary( $zh, '前一篇' ) . $special . $ordinary( $zh, '资料' );
$expected = static fn( $url ) => $ordinary( $url, 'Previous post' ) . $special . $ordinary( $url, 'Details' );
$source = pipeline_fixture( 'zh', $body );
remove_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' );
$input = pipeline_package( $source, 'en' );
$bad = $input;
foreach ( $bad['translations'] as &$unit ) {
	if ( 'content' === $unit['id'] ) { $unit['translated'] = str_replace( $zh, get_permalink( $group['de'] ), $unit['translated'] ); }
}
unset( $unit );
$denied = SWQ_AI_Translation_Pipeline::apply_client_translation( $bad );
pipeline_check( is_wp_error( $denied ) && ! pll_get_post( $source, 'en' ), 'client URL drift blocked before save' );
$draft_id = pipeline_saved( $input, $expected( $zh ) );
pipeline_check( 'draft' === get_post_status( $draft_id ) && ! $wpdb->get_var( $wpdb->prepare(
	"SELECT permalink FROM {$wpdb->prefix}yoast_indexable WHERE object_type='post' AND object_id=%d", $draft_id
) ), 'current draft without a permalink index, draft reference preserved' );
add_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' );
$overwrite = pipeline_package( $source, 'en', true );
foreach ( [ [ 'publish', '' ], [ 'publish', 'fixture' ], [ 'private', '' ], [ 'publish', '' ] ] as [ $status, $password ] ) {
	pipeline_check( wp_update_post( [ 'ID' => $group['en'], 'post_status' => $status, 'post_password' => $password ], true ), "reference $status" );
	$url = 'publish' === $status && ! $password ? get_permalink( $group['en'] ) : $zh;
	pipeline_check( $draft_id === pipeline_saved( $overwrite, $expected( $url ) ), 'same draft, fresh target facts' );
}
$drift = static fn( $url, $post ) => $post->ID === $group['en'] ? $url . 'changed/' : $url;
add_filter( 'post_link', $drift, 99, 2 );
pipeline_saved( $overwrite, $expected( $zh ) );
remove_filter( 'post_link', $drift, 99 );
$invalid = SWQ_Internal_Links::translate( $source, 'en', $body . 'old', $expected( $zh ) );
pipeline_check( is_wp_error( $invalid ) && 'stale_source' === $invalid->get_error_code(), 'stale prepared body refused' );
pipeline_saved( pipeline_package( $source, 'de' ), $expected( get_permalink( $group['de'] ) ) );
$page = pipeline_fixture( 'zh', $body, 'page' );
pipeline_saved( pipeline_package( $page, 'en' ), $expected( $zh ) );
$parallel = $ordinary( get_permalink( $group['de'] ), 'Version' );
$other = pipeline_fixture( 'zh', $body . $parallel );
pipeline_saved( pipeline_package( $other, 'en' ), $expected( $zh ) . $parallel );
remove_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' );

// Exercise SlyTranslate's real ACF merge with one synthetic text-field definition.
if ( ! function_exists( 'acf_get_field' ) ) {
	function acf_get_field( $ref ) {
		return 'field_swq_example' === $ref ? [ 'type' => 'text' ] : false;
	}
	$acf = '<!-- wp:acf/example {"name":"acf/example","data":{"label":"说明","_label":"field_swq_example"}} /-->';
	$with_acf = pipeline_fixture( 'zh', $ordinary( $zh, '前一篇' ) . $acf );
	$package = pipeline_package( $with_acf, 'en' );
	foreach ( $package['translations'] as &$item ) {
		if ( 'content' === $item['id'] ) { $item['translated'] = $ordinary( $zh, 'Previous post' ) . $acf; }
	}
	unset( $item );
	pipeline_check( count( array_filter( $package['translations'], static fn( $u ) => str_starts_with( $u['id'], 'acf_block:' ) ) ) === 1, 'ACF field unit' );
	pipeline_saved( $package, $ordinary( get_permalink( $group['en'] ), 'Previous post' ) . str_replace( '说明', 'Description', $acf ) );
}
