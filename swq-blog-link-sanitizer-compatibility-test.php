<?php
/** Offline translation compatibility test using real WordPress APIs and an explicitly supplied local link sanitizer. */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' || 3 !== $argc ) {
	fwrite( STDERR, "Usage: php swq-blog-link-sanitizer-compatibility-test.php /path/to/local-wordpress-source /path/to/swq-blog-link-sanitizer.php\n" );
	exit( 1 );
}
$root = realpath( $argv[1] );
if ( false === $root || str_starts_with( $root . '/', '/data/wwwroot/' ) ) {
	throw new RuntimeException( 'Provide a local WordPress source snapshot.' );
}
$sanitizer_file = realpath( $argv[2] );
if ( false === $sanitizer_file || ! is_file( $sanitizer_file ) || str_starts_with( $sanitizer_file, '/data/wwwroot/' ) ) {
	throw new RuntimeException( 'Provide an explicit local link sanitizer PHP file.' );
}
define( 'ABSPATH', $root . '/' );
define( 'WPINC', 'wp-includes' );
foreach ( [
	'compat.php', 'compat-utf8.php', 'plugin.php', 'formatting.php', 'utf8.php', 'class-wp-error.php', 'class-wp-token-map.php',
	'html-api/html5-named-character-references.php', 'html-api/class-wp-html-attribute-token.php',
	'html-api/class-wp-html-span.php', 'html-api/class-wp-html-doctype-info.php',
	'html-api/class-wp-html-text-replacement.php', 'html-api/class-wp-html-decoder.php',
	'html-api/class-wp-html-tag-processor.php', 'class-wp-block-processor.php',
	'class-wp-block-parser-block.php', 'class-wp-block-parser-frame.php', 'class-wp-block-parser.php', 'blocks.php',
] as $file ) {
	require ABSPATH . WPINC . '/' . $file;
}
require $sanitizer_file;
require __DIR__ . '/swq-ai-translation-pipeline.php';

function test_check( bool $condition, string $name ): void {
	if ( ! $condition ) {
		throw new RuntimeException( "FAIL: $name" );
	}
	echo "PASS: $name\n";
}

// Link and file-block inputs are kept here to exercise the complete translation workflow independently.
$dirty = '<a href="/p?utm_source=chatgpt.com&amp;tag=affiliate">文档</a>';
$clean = '<a href="/p?tag=affiliate">文档</a>';

$file_before = <<<'HTML'
<!-- wp:file { "href":"https:\/\/example.com\/manual.pdf?tag=a%2Fb\u0026utm_source=chatgpt.com\u0026tag=z#p", "displayPreview":true, "metadata":{"href":"/p?utm_source=chatgpt.com"},"previewHeight":600} -->
<div class="wp-block-file"><object class="wp-block-file__embed" data="https://example.com/manual.pdf?tag=a%2Fb&amp;utm_source=chatgpt.com&amp;tag=z#p" type="application/pdf" style="width:100%;height:600px" aria-label="Manual"></object><a id="wp-block-file--media-1" href="/custom?utm_source=chatgpt.com">Manual</a><a href="https://example.com/manual.pdf?tag=a%2Fb&amp;utm_source=chatgpt.com&amp;tag=z#p" class="wp-block-file__button wp-element-button" download aria-describedby="wp-block-file--media-1">Download</a></div>
<!-- /wp:file -->
HTML;
$file_after = str_replace( [ '\u0026utm_source=chatgpt.com', '&amp;utm_source=chatgpt.com', 'href="/custom?utm_source=chatgpt.com"' ], [ '', '', 'href="/custom"' ], $file_before );

// Compatibility test: use the installed SlyTranslate Polylang adapter and the
// maintained pipeline's real validation/finalization methods. Model transport,
// database and Polylang public API state are isolated in memory.
function wp_json_encode( $value, $flags = 0, $depth = 512 ) { return json_encode( $value, $flags, $depth ); }
function absint( $value ): int { return abs( (int) $value ); }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function is_utf8_charset( $charset = null ): bool { return true; }
function get_option( $name, $default = false ) { return $default; }
function get_post( $id ) { return isset( $GLOBALS['fixture_posts'][ $id ] ) ? (object) $GLOBALS['fixture_posts'][ $id ] : null; }
function get_post_status( $id ) { return get_post( $id )->post_status ?? false; }
function get_post_field( $field, $id, $context = 'display' ) { return get_post( $id )->$field ?? ''; }
function get_post_thumbnail_id( $id ): int { return 0; }
function clean_post_cache( $id ): void {}
function get_object_taxonomies( $type, $output ): array { return []; }
function update_post_meta( $id, $key, $value ): void { $GLOBALS['fixture_meta'][ $id ][ $key ] = $value; }
function pll_languages_list( $args = [] ): array { return [ 'zh', 'en' ]; }
function pll_get_post_language( $id ) { return $GLOBALS['fixture_languages'][ $id ] ?? false; }
function pll_set_post_language( $id, $language ): bool { $GLOBALS['fixture_languages'][ $id ] = $language; return true; }
function pll_get_post( $id, $language ): int { return $GLOBALS['fixture_relations'][ $id ][ $language ] ?? 0; }
function pll_save_post_translations( $relations ): array {
	foreach ( $relations as $id ) {
		$GLOBALS['fixture_relations'][ $id ] = $relations;
	}
	return $relations;
}
function wp_insert_post( array $data ) {
	$id = $data['ID'] ?? count( $GLOBALS['fixture_posts'] ) + 1;
	$existing = $GLOBALS['fixture_posts'][ $id ] ?? [];
	$slashed = array_merge( wp_slash( $existing ), $data );
	$filtered = apply_filters( 'wp_insert_post_data', $slashed, $slashed, $data, [] !== $existing );
	$GLOBALS['fixture_posts'][ $id ] = wp_unslash( $filtered );
	return $id;
}
function wp_update_post( array $data, bool $wp_error = false ) {
	global $wpdb;
	// The current persistence guard uses native wp_update_post(), so exercise
	// both native failure and a mismatched saved body at that actual boundary.
	if ( 'failure' === $wpdb->mode ) { return $wp_error ? new WP_Error( 'fixture_database_failure' ) : 0; }
	if ( 'mismatch' === $wpdb->mode ) { return $data['ID']; }
	return wp_insert_post( $data );
}

final class LinkSanitizerFixtureDb {
	public string $posts = 'fixture_posts';
	public string $last_error = 'fixture database failure';
	public string $mode = 'success';
	public int $writes = 0;
	public function update( $table, $data, $where, $formats, $where_formats ) {
		++$this->writes;
		if ( 'failure' === $this->mode ) {
			return false;
		}
		if ( 'success' === $this->mode ) {
			$GLOBALS['fixture_posts'][ $where['ID'] ]['post_content'] = $data['post_content'];
		}
		return 1;
	}
}
$adapter_dir = ABSPATH . 'wp-content/plugins/slytranslate/inc/';
foreach ( [ 'TranslationPluginAdapter.php', 'TranslationMutationAdapter.php', 'AutoPublishTranslationService.php', 'PolylangAdapter.php' ] as $file ) {
	require $adapter_dir . $file;
}
$adapter = new SlyTranslate\PolylangAdapter();
$validate_urls = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'validate_exact_urls' );
$signature = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'paragraph_run_block_signature' );
$persist = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'persist_exact_post_content' );
$finalize = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'finalize_full_article_result' );

$fixture_posts = [];
$fixture_languages = [];
$fixture_relations = [];
$fixture_meta = [];
$wpdb = new LinkSanitizerFixtureDb();
$source_before = '<!-- wp:paragraph --><p>中文文档 ' . $dirty . '</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:code --><pre class="wp-block-code"><code>&lt;a href="/p?utm_source=chatgpt.com"&gt;C:\\path&lt;/a&gt;</code></pre><!-- /wp:code -->' . "\n" . $file_before;
$source_after = str_replace( [ $dirty, $file_before ], [ $clean, $file_after ], $source_before );
$source_id = wp_insert_post( wp_slash( [
	'post_type' => 'post', 'post_status' => 'draft', 'post_title' => '中文',
	'post_content' => $source_before, 'post_author' => 1, 'post_date' => '2026-12-19 00:00:00',
	'post_date_gmt' => '2026-12-18 16:00:00', 'post_modified' => '2026-12-19 00:00:00', 'post_modified_gmt' => '2026-12-18 16:00:00',
] ) );
pll_set_post_language( $source_id, 'zh' );
test_check( $source_after === get_post_field( 'post_content', $source_id, 'raw' ), 'Chinese normal save cleans source before translation preparation' );

foreach ( [ 'clean source' => $source_after, 'legacy source' => $source_before ] as $name => $source ) {
	// Seed the legacy source directly in the offline database fixture. No migration.
	$fixture_posts[ $source_id ]['post_content'] = $source;
	$translated = str_replace( [ '中文文档', '>文档</a>' ], [ 'English documentation', '>Docs</a>' ], $source );
	test_check( true === $validate_urls->invoke( null, $source, $translated ), "$name: original URL validator accepts exact inherited URLs" );
	test_check( $signature->invoke( null, $source ) === $signature->invoke( null, $translated ), "$name: original Gutenberg structure validator accepts translation" );
	test_check( is_wp_error( $validate_urls->invoke( null, $source, str_replace( 'tag=affiliate', 'tag=changed', $translated ) ) ), "$name: changed affiliate URL still rejected" );
	$job = static function () use ( $adapter, $source_id, $translated, $finalize, $name ) {
		$target_id = $adapter->create_translation( $source_id, 'en', [
			'post_content' => $translated, 'post_title' => 'English title', 'post_status' => 'draft', 'overwrite' => true,
		] );
		test_check( is_int( $target_id ), "$name: actual adapter creates or updates English translation" );
		test_check( $translated === get_post_field( 'post_content', $target_id, 'raw' ), "$name: dispatch override preserves exact validated content during apply" );
		$result = $finalize->invoke( null, [ 'translated_post_id' => $target_id ], [ 'source_post_id' => $source_id, 'target_language' => 'en' ], $target_id, $translated );
		test_check( is_array( $result ), "$name: pipeline finalization succeeds" );
		return $result;
	};
	add_filter( 'rest_dispatch_request', $job, 10 );
	$result = apply_filters( 'rest_dispatch_request', null, null, '/ai-translate/v1/ai-translate/translate-content/run', [] );
	remove_filter( 'rest_dispatch_request', $job, 10 );
	$target_id = $result['translated_post_id'];
	test_check( hash( 'sha256', $translated ) === hash( 'sha256', get_post_field( 'post_content', $target_id, 'raw' ) ), "$name: exact persistence SHA-256" );
	test_check( $source === get_post_field( 'post_content', $source_id, 'raw' ) && 'draft' === get_post_status( $target_id ), "$name: source and target status preserved" );
	test_check( 'en' === pll_get_post_language( $target_id ) && 'zh' === pll_get_post_language( $source_id ) && $source_id === pll_get_post( $target_id, 'zh' ) && $target_id === pll_get_post( $source_id, 'en' ), "$name: Polylang association preserved" );
	test_check( '1' === $fixture_meta[ $target_id ][ SlyTranslate\AutoPublishTranslationService::GENERATED_META_KEY ], "$name: automatic translation loop guard preserved" );
}
test_check( 0 === $wpdb->writes, 'sanitizer causes no additional exact-persistence database update during translation' );

// A legacy translation can be edited normally later. The REST dispatch filter
// has unwound, so the very same save hook now cleans its hyperlinks.
wp_update_post( wp_slash( [ 'ID' => $target_id, 'post_status' => 'publish', 'post_content' => $translated ] ) );
test_check( SWQ_Blog_Link_Sanitizer::sanitize_content( $translated ) === get_post_field( 'post_content', $target_id, 'raw' ), 'English manual update and publication clean legacy hyperlinks' );
test_check( $source_before === get_post_field( 'post_content', $source_id, 'raw' ) && $source_id === pll_get_post( $target_id, 'zh' ), 'English manual save does not rewrite the Chinese source or association' );

// Existing exact persistence still restores a body altered by an earlier save
// filter and rejects both a failed update and a mismatched database round trip.
$fixture_posts[ $target_id ]['post_content'] = 'simulated KSES alteration';
test_check( true === $persist->invoke( null, $target_id, $translated ) && $translated === get_post_field( 'post_content', $target_id, 'raw' ), 'exact persistence restores validated body byte-for-byte' );
foreach ( [ 'failure' => 'swq_full_article_exact_persist_database_failed', 'mismatch' => 'swq_full_article_exact_persist_hash_mismatch' ] as $mode => $code ) {
	$wpdb->mode = $mode;
	$fixture_posts[ $target_id ]['post_content'] = 'simulated KSES alteration';
	$result = $persist->invoke( null, $target_id, $translated );
	test_check( is_wp_error( $result ) && $code === $result->get_error_code(), "$mode: exact persistence guard remains fail-closed" );
}
