<?php
/** Offline tests using WordPress core's real HTML, block and hook APIs. */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' || 2 !== $argc ) {
	fwrite( STDERR, "Usage: php swq-blog-link-sanitizer-test.php /path/to/local-wordpress-source\n" );
	exit( 1 );
}
$root = realpath( $argv[1] );
if ( false === $root || str_starts_with( $root . '/', '/data/wwwroot/' ) ) {
	throw new RuntimeException( 'Provide a local WordPress source snapshot.' );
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
require __DIR__ . '/swq-blog-link-sanitizer.php';
require __DIR__ . '/swq-ai-translation-pipeline.php';

function test_check( bool $condition, string $name ): void {
	if ( ! $condition ) {
		throw new RuntimeException( "FAIL: $name" );
	}
	echo "PASS: $name\n";
}

function check_content( string $name, string $before, string $expected ): void {
	$actual = SWQ_Blog_Link_Sanitizer::sanitize_content( $before );
	if ( $expected !== $actual ) {
		fwrite( STDERR, "Expected: $expected\nActual:   $actual\n" );
	}
	test_check( $expected === $actual, $name );
	test_check( $actual === SWQ_Blog_Link_Sanitizer::sanitize_content( $actual ), "$name: idempotent" );
}

$urls = [
	'first' => [ 'https://example.com/p?utm_source=chatgpt.com&tag=affiliate', 'https://example.com/p?tag=affiliate' ],
	'middle' => [ '/p?x=1&amp;utm_source=chatgpt.com&#38;tag=a%2Fb', '/p?x=1&#38;tag=a%2Fb' ],
	'last' => [ '/p?x=1&amp;utm_source=chatgpt.com#section', '/p?x=1#section' ],
	'only' => [ '/p?utm_source=chatgpt.com', '/p' ],
	'only with fragment' => [ '/p?utm_source=chatgpt.com#section', '/p#section' ],
	'repeated' => [ '/p?utm_source=chatgpt.com&amp;x=1&amp;utm_source=chatgpt.com&amp;x=2&amp;utm_source=chatgpt.com#f', '/p?x=1&amp;x=2#f' ],
	'all repeated' => [ '/p?utm_source=chatgpt.com&amp;utm_source=chatgpt.com#f', '/p#f' ],
	'affiliate and encoding' => [ 'https://www.amazon.com/dp/B0EXAMPLE?tag=swq-20&amp;linkCode=ll1&amp;ascsubtag=a%2Fb%26c%3D%2B&amp;utm_source=chatgpt.com&amp;tag=second&amp;ref_=as_li_ss_tl&amp;q=hello+world&amp;empty=&amp;flag#reviews', 'https://www.amazon.com/dp/B0EXAMPLE?tag=swq-20&amp;linkCode=ll1&amp;ascsubtag=a%2Fb%26c%3D%2B&amp;tag=second&amp;ref_=as_li_ss_tl&amp;q=hello+world&amp;empty=&amp;flag#reviews' ],
	'case sensitive' => [ '/p?UTM_SOURCE=chatgpt.com&utm_source=ChatGPT.com&utm_source=chatgpt.com.evil&utm_source=other&utm_source=chatgpt.com', '/p?UTM_SOURCE=chatgpt.com&utm_source=ChatGPT.com&utm_source=chatgpt.com.evil&utm_source=other' ],
	'encoding of target' => [ '/p?%75tm_source=chatgpt%2Ecom&amp;utm%5Fsource=chatgpt.com&amp;q=%2526', '/p?q=%2526' ],
	'mixed character references' => [ '/p&#63;utm_source&#61;chatgpt&#46;com&AMP;x=1&#x26;y=2&num;f', '/p&#63;x=1&#x26;y=2&num;f' ],
	'encoded amp in value' => [ '/p?q=utm_source%3Dchatgpt.com%26x%3D1&amp;utm_source=chatgpt.com', '/p?q=utm_source%3Dchatgpt.com%26x%3D1' ],
	'entity in value' => [ '/p?x=a&#x3f;b&copy;&quot;c&amp;utm_source=chatgpt.com&amp;z=1', '/p?x=a&#x3f;b&copy;&quot;c&amp;z=1' ],
	'no false nested parameter' => [ '/p?redirect=https%3A%2F%2Fa%3Futm_source%3Dchatgpt.com&amp;utm_source[]=chatgpt.com&amp;utm_source=chatgpt.com%2B&amp;utm_source=chatgpt.com=more', '/p?redirect=https%3A%2F%2Fa%3Futm_source%3Dchatgpt.com&amp;utm_source[]=chatgpt.com&amp;utm_source=chatgpt.com%2B&amp;utm_source=chatgpt.com=more' ],
	'path and fragment untouched' => [ '/utm_source=chatgpt.com#x?utm_source=chatgpt.com', '/utm_source=chatgpt.com#x?utm_source=chatgpt.com' ],
	'empty fields' => [ '/p?&utm_source=chatgpt.com&&x=1&', '/p?&&x=1&' ],
	'query-only' => [ '?utm_source=chatgpt.com#f', '?#f' ],
	'query-only with no fragment' => [ '?utm_source=chatgpt.com', '?' ],
	'semicolon in value' => [ '/p?ref=1;utm_source=chatgpt.com&x=2', '/p?ref=1;utm_source=chatgpt.com&x=2' ],
	'scheme relative' => [ '//example.com/p?utm_source=chatgpt.com', '//example.com/p' ],
	'relative path' => [ 'docs/readme?utm_source=chatgpt.com', 'docs/readme' ],
	'non-web scheme' => [ 'javascript:fn()?utm_source=chatgpt.com', 'javascript:fn()?utm_source=chatgpt.com' ],
	'query fragment with amp' => [ '/p?utm_source=chatgpt.com#?x=1&amp;y=2', '/p#?x=1&amp;y=2' ],
	'no target' => [ '/p?utm_source=google&amp;utm_medium=chatgpt.com&amp;tag=a%2F%2b#f', '/p?utm_source=google&amp;utm_medium=chatgpt.com&amp;tag=a%2F%2b#f' ],
];
foreach ( $urls as $name => [ $before, $after ] ) {
	check_content( $name, '<A class="x" HREF = "' . $before . '" data-x="keep">中文 &amp; English</A>', '<A class="x" HREF = "' . $after . '" data-x="keep">中文 &amp; English</A>' );
}
check_content( 'single quote and literal backslash', "<a href='/x?utm_source=chatgpt.com&amp;x=a\\b'>Link</a>", "<a href='/x?x=a\\b'>Link</a>" );
check_content( 'unquoted href', '<a href=https://example.com/?utm_source=chatgpt.com&amp;ref=1 rel=nofollow>Link</a>', '<a href=https://example.com/?ref=1 rel=nofollow>Link</a>' );
check_content( 'query-only unquoted href', '<a href=?utm_source=chatgpt.com rel=nofollow>Link</a>', '<a href=? rel=nofollow>Link</a>' );
check_content( 'image map hyperlink', '<area shape="rect" href="/map?utm_source=chatgpt.com">', '<area shape="rect" href="/map">' );
check_content( 'attribute string is not a tag', '<div title=\'<a href="/p?utm_source=chatgpt.com">\'>Keep</div><a title=\'href="/p?utm_source=chatgpt.com"\' href="/p?utm_source=chatgpt.com">Go</a>', '<div title=\'<a href="/p?utm_source=chatgpt.com">\'>Keep</div><a title=\'href="/p?utm_source=chatgpt.com"\' href="/p">Go</a>' );

$dirty = '<a href="/p?utm_source=chatgpt.com&amp;tag=affiliate">文档</a>';
$clean = '<a href="/p?tag=affiliate">文档</a>';
$protected = <<<HTML
<!-- Plain text: {$dirty} -->
<p>https://example.com/?utm_source=chatgpt.com &lt;a href="/p?utm_source=chatgpt.com"&gt; [link](/p?utm_source=chatgpt.com)</p>
<img src="/p?utm_source=chatgpt.com" alt="utm_source=chatgpt.com"><div data-href="/p?utm_source=chatgpt.com"></div>
<link href="/p?utm_source=chatgpt.com"><object data="/p?utm_source=chatgpt.com"></object>
<script>var link = '{$dirty}';</script><style>/* {$dirty} */</style><textarea>{$dirty}</textarea>
<pre>{$dirty}</pre><code>{$dirty}</code><kbd>{$dirty}</kbd><samp>{$dirty}</samp><template>{$dirty}</template>
<!-- wp:code --><div>{$dirty}</div><!-- /wp:code -->
<!-- wp:preformatted --><pre>{$dirty}</pre><!-- /wp:preformatted -->
<!-- wp:kevinbatdorf/code-block-pro {"language":"plaintext","code":"/p?utm_source=chatgpt.com","codeHTML":"\\u003ca href=\\u0022/p?utm_source=chatgpt.com\\u0022\\u003e"} --><div>{$dirty}</div><!-- /wp:kevinbatdorf/code-block-pro -->
<!-- wp:kevinbatdorf/code-block-pro {"language":"html"} --><div>{$dirty}</div><!-- /wp:kevinbatdorf/code-block-pro -->
<!-- wp:syntaxhighlighter/code --><div>{$dirty}</div><!-- /wp:syntaxhighlighter/code -->
<!-- wp:embed {"url":"https://example.com/?utm_source=chatgpt.com"} --><figure class="wp-block-embed"><div class="wp-block-embed__wrapper">https://example.com/?utm_source=chatgpt.com</div></figure><!-- /wp:embed -->
HTML;
check_content( 'protected plain text, raw HTML, code and nonlink attributes', $protected . $dirty, $protected . $clean );
check_content( 'plaintext HTML element to EOF', '<plaintext>' . $dirty, '<plaintext>' . $dirty );
check_content( 'protected empty and unrelated content', $protected, $protected );

$nested_before = '<!-- wp:group {"layout":{"type":"constrained"}} --><div class="wp-block-group">' . "\n" . '<!-- wp:paragraph --><p>中文 ' . $dirty . '</p><!-- /wp:paragraph -->' . "\n" . '<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.com/?utm_source=chatgpt.com">Read</a></div><!-- /wp:button --></div><!-- /wp:buttons -->' . "\n" . '<!-- wp:image {"id":7,"linkDestination":"custom"} --><figure class="wp-block-image"><a href="/x?utm_source=chatgpt.com"><img src="/x?utm_source=chatgpt.com" class="wp-image-7" alt=""/></a></figure><!-- /wp:image --></div><!-- /wp:group -->';
$nested_after = str_replace( [ $dirty, 'href="https://example.com/?utm_source=chatgpt.com"', 'href="/x?utm_source=chatgpt.com"' ], [ $clean, 'href="https://example.com/"', 'href="/x"' ], $nested_before );
check_content( 'nested Gutenberg paragraph, button and image', $nested_before, $nested_after );

$file_before = <<<'HTML'
<!-- wp:file { "href":"https:\/\/example.com\/manual.pdf?tag=a%2Fb\u0026utm_source=chatgpt.com\u0026tag=z#p", "displayPreview":true, "metadata":{"href":"/p?utm_source=chatgpt.com"},"previewHeight":600} -->
<div class="wp-block-file"><object class="wp-block-file__embed" data="https://example.com/manual.pdf?tag=a%2Fb&amp;utm_source=chatgpt.com&amp;tag=z#p" type="application/pdf" style="width:100%;height:600px" aria-label="Manual"></object><a id="wp-block-file--media-1" href="/custom?utm_source=chatgpt.com">Manual</a><a href="https://example.com/manual.pdf?tag=a%2Fb&amp;utm_source=chatgpt.com&amp;tag=z#p" class="wp-block-file__button wp-element-button" download aria-describedby="wp-block-file--media-1">Download</a></div>
<!-- /wp:file -->
HTML;
$file_after = str_replace( [ '\u0026utm_source=chatgpt.com', '&amp;utm_source=chatgpt.com', 'href="/custom?utm_source=chatgpt.com"' ], [ '', '', 'href="/custom"' ], $file_before );
check_content( 'core/file JSON href, HTML download, text link, preview and nested metadata', $file_before, $file_after );
$file_block = parse_blocks( $file_after )[0];
$tags = new WP_HTML_Tag_Processor( $file_block['innerHTML'] );
test_check( $tags->next_tag( 'OBJECT' ) && $file_block['attrs']['href'] === $tags->get_attribute( 'data' ), 'file block preview agrees with stored href' );
test_check( $tags->next_tag( 'A' ) && '/custom' === $tags->get_attribute( 'href' ) && $tags->next_tag( 'A' ) && $file_block['attrs']['href'] === $tags->get_attribute( 'href' ), 'file block download agrees with stored href; text link stays independent' );
$query_file = '<!-- wp:file {"href":"?utm_source=chatgpt.com","displayPreview":true} --><div class="wp-block-file"><object class="wp-block-file__embed" data="?utm_source=chatgpt.com"></object><a href="?utm_source=chatgpt.com" download>Download</a></div><!-- /wp:file -->';
check_content( 'query-only file keeps nonempty relative destination in all representations', $query_file, str_replace( '?utm_source=chatgpt.com', '?', $query_file ) );
$dynamic_before = <<<'HTML'
<!-- wp:navigation-link {"label":"Docs","url":"https:\/\/example.com\/x?utm_source=chatgpt.com\u0026tag=one\u0026tag=two#f","description":"/x?utm_source=chatgpt.com"} /-->
<!-- wp:navigation-submenu {"label":"More","url":"/p?utm_source=chatgpt.com"} --><!-- wp:navigation-link {"url":"/child?utm_source=chatgpt.com"} /--><!-- /wp:navigation-submenu -->
<!-- wp:social-link {"url":"https://example.com/?utm_source=chatgpt.com","service":"chain"} /-->
HTML;
$dynamic_after = str_replace( [ '?utm_source=chatgpt.com\u0026tag', '"url":"/p?utm_source=chatgpt.com"', '"url":"/child?utm_source=chatgpt.com"', '"url":"https://example.com/?utm_source=chatgpt.com"' ], [ '?tag', '"url":"/p"', '"url":"/child"', '"url":"https://example.com/"' ], $dynamic_before );
check_content( 'dynamic link attributes and unrelated description', $dynamic_before, $dynamic_after );

foreach ( [ 'draft', 'pending', 'publish', 'future', 'private' ] as $status ) {
	$data = wp_slash( [ 'post_type' => 'post', 'post_status' => $status, 'post_content' => $nested_before . $file_before . $protected, 'post_title' => 'Title \\ "utm_source=chatgpt.com"', 'post_excerpt' => $dirty, 'post_author' => 42 ] );
	$expected = $data;
	$expected['post_content'] = wp_slash( $nested_after . $file_after . $protected );
	$actual = apply_filters( 'wp_insert_post_data', $data, $data, $data, true );
	test_check( $actual === $expected, "$status: real hook uses slashed content only" );
	test_check( wp_unslash( $actual['post_content'] ) === $nested_after . $file_after . $protected, "$status: stored body matches exactly after unslash" );
}
foreach ( [ 'page', 'revision', 'attachment', 'wp_navigation', 'custom_post' ] as $type ) {
	$data = wp_slash( [ 'post_type' => $type, 'post_content' => $dirty ] );
	test_check( $data === apply_filters( 'wp_insert_post_data', $data ), "$type unchanged" );
}
$data = wp_slash( [ 'post_type' => 'post', 'post_content' => $protected ] );
test_check( $data === apply_filters( 'wp_insert_post_data', $data ), 'no target hyperlink: slashed body and all data unchanged' );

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
function wp_update_post( array $data ) { return wp_insert_post( $data ); }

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
