<?php
// Offline regression against the actual WordPress block parser and native validator.
// Pass private, locally retained P6 source/response snapshots as arguments.
$root = dirname( __DIR__ );
$wp = $root . '/tmp/p3-closeout-p0/';
define( 'ABSPATH', $wp );
function add_filter( ...$args ): void {}
function do_action( ...$args ): void {}
function __( string $text, string $domain = '' ): string { return $text; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function shortcode_exists( $name ): bool { return false; }
function parse_blocks( $text ): array { return ( new WP_Block_Parser() )->parse( $text ); }
require $wp . 'wp-includes/class-wp-error.php';
require $wp . 'wp-includes/html-api/class-wp-html-span.php';
require $wp . 'wp-includes/class-wp-block-processor.php';
foreach ( [ 'block', 'frame', '' ] as $suffix ) {
	require $wp . 'wp-includes/class-wp-block-parser' . ( $suffix ? '-' . $suffix : '' ) . '.php';
}
require $wp . 'wp-includes/formatting.php';
require $root . '/tmp/p8-fixture/wp-content/plugins/slytranslate/inc/TranslationRuntime.php';
require $root . '/tmp/p8-fixture/wp-content/plugins/slytranslate/inc/TranslationValidator.php';
require $root . '/swq-ai-translation-pipeline.php';
$invoke = static fn( string $method, ...$args ) => ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, $method ) )->invoke( null, ...$args );
function diagnostic_check( bool $condition, string $label ): void {
	if ( ! $condition ) { throw new RuntimeException( $label ); }
	echo "PASS $label\n";
}
foreach ( array_slice( $argv, 1 ) as $path ) {
	$data = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
	$source = $data['source']['post_content'];
	$id = (int) $data['source']['ID'];
	$identity = hash( 'sha256', serialize( [ $id, $data['source']['post_status'], $data['source']['post_title'], $data['source']['post_excerpt'], $source, $data['source']['post_date'], $data['source']['post_date_gmt'] ] ) );
	diagnostic_check( $identity === $data['run_source_identity'], "$id actual blocked source identity" );
	$receipt = end( $data['source_api'] );
	diagnostic_check( 200 === $receipt['http'] && 'stop' === $receipt['response']['choices'][0]['finish_reason'], "$id completed paid response" );
	$raw = $receipt['response']['choices'][0]['message']['content'];
	$target = $receipt['target'] ?? 'ja';
	$p = $invoke( 'protect_content', $source, false, $target );
	$tail = $invoke( 'remove_translation_tail_guard', $invoke( 'unwrap_model_output', $raw ) );
	diagnostic_check( 'present' === $tail['translation_tail_guard_status'], "$id response tail guard" );
	$tokens = ( new ReflectionClass( SWQ_AI_Translation_Pipeline::class ) )->getConstant( 'PROTECTED_TOKEN_REGEX' );
	preg_match_all( $tokens, $p['payload'], $expected );
	$out = $invoke( 'normalize_unique_protected_tokens', $tail['translated'], $expected[0] );
	$out = $invoke( 'recover_uniquely_located_missing_token', $out, $p['payload'], $expected[0] );
	$out = $invoke( 'repair_uniquely_misnumbered_adjacent_token', $out, $expected[0] );
	diagnostic_check( true === $invoke( 'validate_protected_tokens', $out, $expected[0], $p['payload'], $p['map'], $raw )
		&& true === $invoke( 'validate_paragraph_runs', $out, $p['paragraph_runs'] )
		&& true === $invoke( 'validate_plaintext_regions', $out, $p['plain_regions'] )
		&& true === $invoke( 'validate_markup', $p['payload'], $out ), "$id actual preceding strict validators" );
	$error = $invoke( 'validate_exact_urls', $p['payload'], $out );
	diagnostic_check( is_wp_error( $error ) && 'swq_openai_url_drift' === $error->get_error_code(), "$id real URL failure reproduced" );
	$diagnostic = $invoke( 'history_url_diagnosis', $source, $p, $out, $target );
	$lines = implode( "\n", $diagnostic['lines'] );
	echo "ID $id\n$lines\n";
	diagnostic_check( str_contains( $lines, '离线验证：' ), "$id concrete verified remediation" );
	diagnostic_check( $diagnostic['body_sha256'] === hash( 'sha256', $source ) && ! str_contains( $lines, $raw ), "$id diagnosis identity, no entire response" );
}

// Responses with genuine URL drift, ambiguous domains, query changes or a
// normally protected hyperlink must never get an automatic source-edit instruction.
foreach ( [
	[ 'https://example.test/a', 'https://example.test/b' ],
	[ '访问https://example.test/a?tag=one', 'https://example.test/a?tag=two' ],
	[ '访问https://example.test/中文路径', 'https://different.test/' ],
	[ '访问https://example.test/中文路径', 'https://example.test/' ],
	[ '//example.test/path', '//different.test/path' ],
	[ '&lt;script&gt;<br>//String类型示例<br>&lt;/script&gt;', '&lt;script&gt;<br>//example.test/path<br>&lt;/script&gt;' ],
	[ '<a href="https://example.test/a">链接</a>', '<a href="https://example.test/b">リンク</a>' ],
] as $index => [ $source, $response ] ) {
	$content = '<!-- wp:paragraph --><p>' . $source . '</p><!-- /wp:paragraph -->';
	$p = $invoke( 'protect_content', $content, false, 'ja' );
	$output = str_replace( $source, $response, $p['payload'] );
	$diagnosis = $invoke( 'history_url_diagnosis', $content, $p, $output, 'ja' );
	$lines = implode( "\n", $diagnosis['lines'] );
	diagnostic_check( ! str_contains( $lines, '人工修改：' ), 'unknown or model drift case ' . ( $index + 1 ) );
	if ( 0 === $index ) { diagnostic_check( str_contains( $lines, '已确认存在模型输出完整性问题' ), 'genuine changed full URL is classified as model output drift' ); }
}
echo "PASS P9 diagnostics offline regression; no WordPress write, model call or mail\n";
