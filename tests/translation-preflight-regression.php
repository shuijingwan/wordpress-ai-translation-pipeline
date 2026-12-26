<?php
// Offline, with the same native parser and validator as the P9 diagnostic suite.
require __DIR__ . '/p9-history-diagnostics-test.php';
$check = 'diagnostic_check';
foreach ( [
	'搜索 href="http:// 和 src=\'https:// 两处' => [ 'http://', 'https://' ],
	'协议：http://，以及 https://。' => [ 'http://', 'https://' ],
	'go install google.golang.org/api/urlshortener/v1，报错' => [ 'google.golang.org/api/urlshortener/v1' ],
	"can't load package: package google.golang.org/api/urlshortener/v1." => [ 'google.golang.org/api/urlshortener/v1' ],
	'GET {{host}}/qq{{base}}/apps?group_id={{id}}' => [ '{{host}}/qq{{base}}/apps?group_id={{id}}' ],
	'实际请求网址：http:///qq/apps?group_id=1' => [ 'http:///qq/apps?group_id=1' ],
	'参考https://example.test/path，继续阅读' => [ 'https://example.test/path' ],
	'参考 https://例え.test/日本語?x=1 和 //cdn.example.test/a' => [ 'https://例え.test/日本語?x=1', '//cdn.example.test/a' ],
	'“https://例え.test/日本、語?x=1”' => [ 'https://例え.test/日本、語?x=1' ],
	'<code>//comment</code> //cdn.example.test/x' => [ '//cdn.example.test/x' ],
] as $source => $expected ) {
	$map = [];
	$payload = ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'protect_urls' ) )->invokeArgs( null, [ $source, &$map ] );
	$check( ! is_wp_error( $payload ) && array_values( $map ) === $expected && strtr( $payload, $map ) === $source, $source );
	$check( ! is_wp_error( $invoke( 'restore_checked_urls', $payload, $map ) ), 'round trip ' . $source );
	$check( is_wp_error( $invoke( 'validate_exact_urls', $payload, str_replace( array_key_first( $map ), '', $payload ) ) ), 'missing literal rejected' );
}
// A space inserted before a host can turn a valid closing delimiter into an
// ambiguous boundary. The actual translated prose may need different spacing.
foreach ( [
	'这里选择的是www.example.test），在右侧',
	'参照先www.example.test」、次の画面へ',
	'参考www.example.test，继续阅读',
	'See (https://example.test/a?x=1), then continue.',
	'Voir https://example.test/a et continuer.',
	'参照先は https://example.test/a です。',
] as $source ) {
	$map = [];
	$payload = ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'protect_urls' ) )->invokeArgs( null, [ $source, &$map ] );
	$check( ! is_wp_error( $payload ) && count( $map ) === 1, 'protect ' . $source );
	$check( $invoke( 'restore_checked_urls', $payload, $map ) === $source, 'exact boundary ' . $source );
}
$token = array_key_first( $map );
$check( $invoke( 'restore_checked_urls', 'See' . $token . 'here', $map ) === 'See https://example.test/a here', 'separate adjoining Latin prose' );
$check( is_wp_error( $invoke( 'restore_checked_urls', '参照' . $token . '）/path', $map ) ), 'ambiguous translated suffix remains blocked' );

// The model can introduce prose inside parentheses without changing the URL.
$iri = 'https://example.test/動画/資料.mp4';
$urls = [];
$source = '（' . $iri . '）と（www.example.test）';
$payload = ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'protect_urls' ) )->invokeArgs( null, [ $source, &$urls ] );
$check( ! is_wp_error( $payload ) && array_values( $urls ) === [ $iri, 'www.example.test' ], 'paired source URLs' );
[ $first, $second ] = array_keys( $urls );
$translated = '（アクセス先：' . $first . '）。次に（ここでは ' . $second . '）を選択。';
$check( $invoke( 'validate_exact_urls', $payload, $translated ) === true, 'translated token identity' );
$restored = $invoke( 'restore_checked_urls', $translated, $urls );
$check( $restored === '（アクセス先：「' . $iri . '」）。次に（ここでは 「www.example.test」）を選択。', 'delimit only the two URLs' );
$check( $invoke( 'validate_exact_urls', $source, $restored ) === true, 'exact reconstructed URL list' );
$check( $invoke( 'restore_checked_urls', $payload, $urls ) === $source, 'preserve already clear boundaries' );
foreach ( [
	'（参照：' . $first . '）/path',
	'（参照：' . $first . '）?x=1',
	'（参照：' . $first . '）#anchor',
	'（参照：' . $first . '）a',
	'参照：' . $first . '）。',
	'（参照：' . $first . '）。' . $first,
	'（参照：' . $first . '）。https://extra.test/file',
] as $bad ) {
	$check( is_wp_error( $invoke( 'restore_checked_urls', $bad . ' ' . $second, $urls ) ), 'reject unresolved boundary or extra URI' );
}
$check( is_wp_error( $invoke( 'restore_checked_urls', strtr( $translated, [ $first => $second, $second => $first ] ), $urls ) ), 'reject reordered parenthetical tokens' );
$check( is_wp_error( $invoke( 'restore_checked_urls', str_replace( $first, '', $translated ), $urls ) ), 'reject missing parenthetical token' );
$check( ! empty( $invoke( 'url_inventory', strtr( $translated, $urls ) )['issues'] ), 'unprotected translated text remains ambiguous' );

$body = '<!-- wp:paragraph --><p>选择的是www.example.test），在右侧 <a href="https://example.test/a?x=1">继续</a></p><!-- /wp:paragraph -->'
	. '<!-- wp:image --><figure><img src="https://example.test/image.png" alt="选择的是www.example.test），在右侧"></figure><!-- /wp:image -->';
$protected = $invoke( 'protect_content', $body, false, 'ja' );
$check( ! is_wp_error( $protected ), 'paragraph and image preflight' );
$payload = $protected['payload'];
$tokens = $invoke( 'url_tokens_in_order', $payload );
$check( $tokens === [ 'SWQURL000001END', 'SWQURL000002END' ], 'separate tokens for repeated host' );
$restored = $invoke( 'restore_checked_urls', $payload, $protected['map'] );
$check( ! is_wp_error( $restored ) && substr_count( $restored, 'www.example.test' ) === 2, 'paragraph and alt URL round trip' );
$check( $invoke( 'history_url_candidate_valid', $body, $protected, $payload, 'ja' ), 'complete Gutenberg restoration' );
foreach ( [
	str_replace( $tokens[0], '', $payload ),
	str_replace( $tokens[0], $tokens[0] . ' ' . $tokens[0], $payload ),
	strtr( $payload, [ $tokens[0] => $tokens[1], $tokens[1] => $tokens[0] ] ),
	str_replace( $tokens[0], 'www.other.test', $payload ),
	str_replace( 'https://example.test/a?x=1', 'https://example.test/a?x=2', $payload ),
] as $bad ) {
	$check( is_wp_error( $invoke( 'validate_exact_urls', $payload, $bad ) ), 'reject URL count, order or value drift' );
}
foreach ( [ 'ahttps://host.test/x', 'https://host.test/x,', 'https://host.test/路径、说明', 'http:///x', 'https://host.test/%zz', '//internal/path', 'www.example.test），在右侧', '选择www.example.test）/path' ] as $source ) {
	$check( ! empty( $invoke( 'url_inventory', $source )['issues'] ), 'ambiguous ' . $source );
}
$block = static function ( string $code ): string {
	$attrs = json_encode( [ 'language' => 'plaintext', 'code' => $code ], JSON_UNESCAPED_UNICODE );
	return '<!-- wp:kevinbatdorf/code-block-pro ' . $attrs . ' --><pre>' . htmlspecialchars( $code ) . '</pre><!-- /wp:kevinbatdorf/code-block-pro -->';
};
foreach ( [
	"PS C:\\src> composer update\n正在更新依赖\nhttps://example.test/a,",
	"文章内容文章内容文章内容文章内容文章内容00https://example.test/a中文\n10000(发布成功)\n134(字符串长度，保留 URL)",
	"version:0.1.7\npc_text.js:1 version:0.1.7\n(index):1 A cookie at http://example.test/ was blocked.\nhttps://example.test/a,",
] as $code ) {
	$source = $block( $code );
	$p = $invoke( 'protect_content', $source );
	$check( 'SWQBLOCK000001END' === $p['payload'] && $source === $p['map'][$p['payload']], 'immutable transcript' );
	$check( is_wp_error( $invoke( 'validate_client_content', $source, $block( $code . 'x' ), 'ja' ) ), 'immutable client data' );
}
$p = $invoke( 'protect_content', $block( "中文说明\n2020-02-10 16:46:04 [pid: 123] - 中文日志\n继续操作" ) );
$region = $p['plain_regions'][0];
$line = array_key_first( $region['fixed_lines'] );
$output = str_replace( [ '中文说明', '继续操作' ], [ '説明', '操作を続ける' ], $p['payload'] );
$check( true === $invoke( 'validate_plaintext_regions', $output, $p['plain_regions'] ), 'mixed Plaintext accepted' );
foreach ( [ $line . '文字', '', $line . "\n" . $line, 'SWQSTRUCT000001END' ] as $bad ) {
	$check( is_wp_error( $invoke( 'validate_plaintext_regions', str_replace( $line, $bad, $output ), $p['plain_regions'] ) ), 'invalid Plaintext boundary' );
}
$body = '<!-- wp:image --><figure><img src="https://example.test/i" alt="查看https://host.test/a中文"><figcaption>参考https://host.test/b中文</figcaption></figure><!-- /wp:image -->';
$prepared = [ 'source_post_id' => 42, 'target_language' => 'ja', 'units' => [
	[ 'id' => 'title', 'field' => 'title', 'source' => '标题https://host.test/c中文' ],
	[ 'id' => 'excerpt', 'field' => 'excerpt', 'source' => '摘要https://host.test/d中文' ],
	[ 'id' => 'content', 'field' => 'content', 'source' => $body ],
], 'swq_structured_meta' => [ 'seo' => [ 'a' => 'https://host.test/%zz', 'b' => 'https://host.test/b?secret=x,' ] ] ];
$error = $invoke( 'preflight_article', $prepared, true );
$check( is_wp_error( $error ) && 6 === count( $error->get_error_data()['url_issues'] ), 'all source issues in one pass' );
$message = $error->get_error_message();
foreach ( [ '42', 'title', 'excerpt', '图片替代文本', '图片说明', 'core/image', 'seo/a', 'seo/b' ] as $field ) {
	$check( str_contains( $message, $field ), 'diagnosis ' . $field );
}
$check( ! str_contains( $message, 'secret=x' ), 'sensitive query suppressed' );
$fence = "\x60\x60\x60php\nprint('文字');\n\x60\x60\x60";
$source = $block( "中文示例\n" . $fence . "\n结束说明" );
$p = $invoke( 'protect_content', $source );
$region = $p['plain_regions'][0];
$check( [ $fence ] === array_values( $region['fixed_lines'] ), 'fenced code belongs to its Plaintext region' );
$output = str_replace( [ '中文示例', '结束说明' ], [ '例', '終了' ], $p['payload'] );
$check( true === $invoke( 'validate_plaintext_regions', $output, $p['plain_regions'] ), 'owned fence accepted' );
$restored = $invoke( 'restore_translatable_regions', $output, $p['plain_regions'], [] );
$check( "例\n" . $fence . "\n終了" === $invoke( 'extract_plaintext_code_block_pro_text', $restored ), 'fence preserved and prose translated' );
$check( is_wp_error( $invoke( 'validate_plaintext_regions', str_replace( '例', 'SWQBLOCK000999END', $output ), $p['plain_regions'] ) ), 'foreign block still rejected' );
