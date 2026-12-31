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
	'Only on www.example.org/path/?x=1',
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

// A sentence stop after the subdomain label must survive both URL scans.
$body = '<!-- wp:paragraph --><p>两者都在 www。打开 www.example.org/path/?x=1#test 即可核实。入口只设在 www。</p><!-- /wp:paragraph -->';
$protected = $invoke( 'protect_content', $body, false, 'en' );
$check( ! is_wp_error( $protected ) && 'www.example.org/path/?x=1#test' === $protected['map']['SWQURL000001END'], 'protect the complete www address' );
$translated = strtr( $protected['payload'], [ '两者都在 www。打开' => 'Both were on www. If you open', '即可核实。入口只设在 www。' => 'you can check it. The entry point is only on www.' ] );
$check( true === $invoke( 'validate_exact_urls', $protected['payload'], $translated ), 'www sentence stops before restoration' );
$check( $invoke( 'restore_checked_urls', $translated, $protected['map'] ) === str_replace( 'SWQURL000001END', 'www.example.org/path/?x=1#test', $translated ), 'www sentence stops after restoration' );
$check( $invoke( 'history_url_candidate_valid', $body, $protected, $translated, 'en' ), 'www sentence stops in Gutenberg' );
$check( true === $invoke( 'validate_exact_urls', '子域名为 www。', 'The subdomain is www.' ), 'plain text sentence end' );
foreach ( [
	'Only on www.<em>example.org</em>', '<em>Only on www.</em>example.org',
	'Only on www.SWQINLINE000001ENDexample.org', 'Only on www.SWQSTRUCT000001ENDexample.org',
	'<code>Only on www. If you open</code>', 'Run GET www.', 'Run ping www.', 'Run dig www.', 'DNS CNAME www.',
	'Only on https://www.', 'Only on www.example.org/path.', 'www.', 'Only on www. example.org', 'Only on www. Example.org',
] as $ambiguous ) {
	$check( 'punctuation_boundary' === ( $invoke( 'url_inventory', $ambiguous )['issues'][0]['reason'] ?? '' ), 'retain uncertain www boundary ' . $ambiguous );
}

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

// Real block parser and serializer. Verify complete reconstruction, including
// the final expansion, rather than treating successful tokenization as proof.
$round_trip = static function ( string $source, string $language = 'ja' ) use ( $invoke, $check ): array {
	$p = $invoke( 'protect_content', $source, false, $language );
	$check( ! is_wp_error( $p ), 'protect article fixture ' . $language );
	$check( $invoke( 'history_url_candidate_valid', $source, $p, $p['payload'], $language ), 'strict article replay ' . $language );
	$text = $invoke( 'restore_checked_urls', $p['payload'], $p['map'] );
	$text = $invoke( 'restore_paragraph_runs', $text, $p['paragraph_runs'] );
	$text = $invoke( 'restore_translatable_regions', $text, $p['plain_regions'], $p['alt_regions'] );
	$full = $invoke( 'expand_article_map', $text, $p['map'], $p['examples'] );
	$check( $source === $full && serialize_blocks( parse_blocks( $source ) ) === serialize_blocks( parse_blocks( $full ) ), 'exact bytes and Gutenberg round trip' );
	return $p;
};
$check( function_exists( 'serialize_block_attributes' ) && function_exists( 'serialize_blocks' ), 'native Gutenberg serialization loaded' );
foreach ( [
	'http://localhost/v1/resource: dial unix',
	'https://host.test/v1/%2Fn: Could not resolve host: host.test',
	'https://host.test/graphql: 0 Unknown Error',
	'https://host.test/?id=123&amp;',
	'https://host.test/docs/...',
] as $literal ) {
	$source = '<!-- wp:paragraph -->' . "\n" . '<p>' . $literal . ( str_ends_with( $literal, 'dial unix' ) ? ' /run/socket' : '' ) . '</p>' . "\n" . '<!-- /wp:paragraph -->';
	$p = $round_trip( $source );
	$check( in_array( $literal, $p['map'], true ), 'protect the entire literal ' . $literal );
	$check( is_wp_error( $invoke( 'validate_exact_urls', $source, str_replace( 'http', 'ftp', $source ) ) ), 'changed literal refused' );
}
foreach ( [
	'http://localhost/v1/resource: more prose',
	'https://example.test/%zz: dial unix /tmp/test',
	'see https://host.test/docs/...',
	'https://host.test/docs/...',
	'<p>https://host.test/docs/...</a>',
	'网址https://example.test代表什么？说明',
	'https://example.test/x?key=y: 0 Unknown Error',
] as $bad ) {
	$check( ! empty( $invoke( 'url_inventory', $bad )['issues'] ), 'ambiguous sample remains blocked ' . $bad );
}
$agent = 'Agent/1.0 (+https://example.test/project?x=1&y=2)，然后继续';
$map = [];
$payload = ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'protect_urls' ) )->invokeArgs( null, [ $agent, &$map ] );
$check( [ 'https://example.test/project?x=1&y=2' ] === array_values( $map ) && $invoke( 'restore_checked_urls', $payload, $map ) === $agent, 'paired contact boundaries' );
$check( is_wp_error( $invoke( 'validate_exact_urls', $agent, str_replace( '&y=2', '', $agent ) ) ), 'contact parameters mandatory' );
$check( is_wp_error( $invoke( 'validate_exact_urls', $agent, $agent . '/more https://extra.test/x' ) ), 'unexpected URI refused' );

$alt = '<!-- wp:image --><figure><img src="https://example.test/img" alt="See &lt;!-- wp:code --&gt; here"></figure><!-- /wp:image -->';
$p = $round_trip( $alt, 'de' );
$marker = $p['alt_regions'][0]['comments'][0];
$check( is_wp_error( $invoke( 'restore_translatable_regions', str_replace( $marker, '', $p['payload'] ), [], $p['alt_regions'] ) ), 'missing alt literal refused' );
$check( is_wp_error( $invoke( 'restore_translatable_regions', str_replace( $marker, $marker . $marker, $p['payload'] ), [], $p['alt_regions'] ) ), 'repeated alt literal refused' );
$open = '<!-- wp:kevinbatdorf/code-block-pro {"language":"json"} -->';
$close = '<!-- /wp:kevinbatdorf/code-block-pro -->';
$big = $open . '<pre>' . str_repeat( '0123456789', 120000 ) . '</pre>' . $close;
$p = $round_trip( $big . "\n\n" . $open . '<pre>[]</pre>' . $close );
$check( $p['map']['SWQBLOCK000001END'] === $big && count( $p['map'] ) === 2, 'large adjacent code blocks independent' );
foreach ( [ $open, $close, $open . $big . $close ] as $bad ) {
	$check( is_wp_error( $invoke( 'protect_content', $bad ) ), 'unpaired or nested code refused' );
}
$example = '<!-- wp:paragraph -->' . "\n" . '<p>Example <code>SWQSTRUCT000001END</code></p>' . "\n" . '<!-- /wp:paragraph -->';
$literal_block = $block( "SWQBLOCK000001END\nSWQTRANSLATIONTAILGUARDEND\n" );
$p = $round_trip( $example . "\n\n" . $literal_block );
$check( ! str_contains( $p['payload'], 'SWQTRANSLATIONTAILGUARDEND' ), 'literal guard never reaches transport' );
$check( null === $invoke( 'expand_article_map', 'SWQBLOCK000001END', $p['map'], $p['examples'] ), 'lost literal example refused' );
$check( null === $invoke( 'expand_article_map', 'SWQBLOCK000001END SWQBLOCK000001END', $p['map'], $p['examples'] ), 'duplicated literal example refused' );
foreach ( [ 'SWQTRANSLATIONTAILGUARDEND', 'SWQSTRUCT000001END', $block( "说明\nSWQBLOCK000001END" ), $example . 'SWQSTRUCT000001END' ] as $bad ) {
	$check( 'swq_full_article_token_collision' === $invoke( 'protect_content', $bad )->get_error_code(), 'editable token collision still refused' );
}
foreach ( [ 'https://example.test/docs/...', 'location: https://example.test/...', 'https://example.test/&lt;slug>', 'www.example.test: 3140', '(+https://example.test/proj)' ] as $line ) {
	$p = $invoke( 'protect_content', $block( "说明\n" . $line . "\n结束" ) );
	$region = $p['plain_regions'][0];
	$check( [ $line ] === array_values( $region['fixed_lines'] ) && str_contains( $p['payload'], '说明' ), 'mixed example preserves machine line and exposes prose' );
	$check( is_wp_error( $invoke( 'validate_plaintext_regions', str_replace( array_key_first( $region['fixed_lines'] ), '', $p['payload'] ), [ $region ] ) ), 'missing machine line refused' );
}
$pre = '<!-- wp:preformatted --><pre class="wp-block-preformatted"> <code>线上地址' . "\n" . 'https://host.test/path</code></pre><!-- /wp:preformatted -->';
$p = $invoke( 'protect_content', $pre, false, 'ja' );
$plain = $invoke( 'restore_checked_urls', $p['payload'], $p['map'] );
$translated = $invoke( 'restore_translatable_regions', str_replace( '线上地址', '公開先', $plain ), $p['plain_regions'], [] );
$check( $translated === str_replace( '线上地址', '公開先', $pre ), 'preformatted code wrapper and external whitespace unchanged' );
$machine = str_replace( '线上地址' . "\n" . 'https://host.test/path', 'https://host.test/...', $pre );
$check( $invoke( 'validate_client_content', $machine, $machine, 'ja' ) === true, 'immutable preformatted template verified' );
$check( is_wp_error( $invoke( 'validate_client_content', $machine, str_replace( 'host.test', 'other.test', $machine ), 'ja' ) ), 'immutable preformatted template drift refused' );
foreach ( [ 'ws://host.test:8443/path?x=1&y=2', 'wss://node.example.test/graphql?bucket_id=gid://store/Shop/123' ] as $url ) {
	$line = "WebSocket connection to '" . $url . "' failed";
	$map = [];
	$value = ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'protect_urls' ) )->invokeArgs( null, [ $line, &$map ] );
	$check( [ $url ] === array_values( $map ) && $invoke( 'restore_checked_urls', $value, $map ) === $line, 'entire WebSocket endpoint protected' );
	foreach ( [ str_replace( 'ws', 'http', $line ), str_replace( 'host.', 'else.', str_replace( 'node.', 'other.', $line ) ), explode( '?', $line )[0] . "' failed" ] as $bad ) {
		$check( is_wp_error( $invoke( 'validate_exact_urls', $line, $bad ) ), 'WebSocket protocol, host and query mandatory' );
	}
}

// Code Block Pro stores a logical example and three rendered copies.
$example_block = static function ( string $text ): string {
	$html = '<pre class="shiki"><code><span class="line"><span style="color: #000000">'
		. htmlspecialchars( $text, ENT_QUOTES, 'UTF-8', false ) . '</span></span></code></pre>';
	$attrs = serialize_block_attributes( [ 'language' => 'plaintext', 'code' => $text, 'codeHTML' => $html ] );
	return '<!-- wp:kevinbatdorf/code-block-pro ' . $attrs . ' --><textarea class="code-block-pro-copy-button-textarea">'
		. $text . '</textarea>' . $html . '<!-- /wp:kevinbatdorf/code-block-pro -->';
};
$examples = [
	"SWQPLAINSTART000001END\n这里是正文\nSWQPLAINSTOP000001END" => [ '这里是正文', 'ここは本文です' ],
	"预期：\nSWQSTRUCT000018END\n\n实际：\nSWQSTRUCT00018END" => [ '预期：', 'Expected:' ],
	'示例：SWQHTML000001END、SWQHTML00001END、SWQHTML000001end、SWQHTML 000001 END、SWQHTML000 001END。' => [ '示例：', 'Beispiel:' ],
	'示例地址：https://example.test/&lt;path>' => [ '示例地址：', 'Example URL: ' ],
];
foreach ( $examples as $text => [ $source_label, $target_label ] ) {
	$source = $example_block( $text );
	$p = $invoke( 'protect_content', $source, false, 'ja' );
	$check( ! is_wp_error( $p ) && count( $p['plain_regions'] ) === 1, 'example prose stays editable' );
	$check( str_contains( $p['payload'], $source_label ) && ! str_contains( $p['payload'], 'SWQSTRUCT00018END' ), 'label exposed and misspelling hidden' );
	$translated = str_replace( $source_label, $target_label, $p['payload'] );
	$check( $invoke( 'history_url_candidate_valid', $source, $p, $translated, 'ja' ), 'translated examples keep their protected anchors' );
	$rebuilt = $invoke( 'restore_translatable_regions', $translated, $p['plain_regions'], [] );
	$full = $invoke( 'expand_article_map', $rebuilt, $p['map'], $p['examples'] );
	$code = parse_blocks( $full )[0]['attrs']['code'];
	$check( str_replace( $source_label, $target_label, $text ) === $code, 'preserve exact logical literals, including malformed examples' );
	$check( true === $invoke( 'validate_client_content', $source, $full, 'ja' ), 'translated client example accepted' );
	preg_match_all( '/SWQHTML[0-9]{6}END/', $translated, $marks );
	$anchor = $marks[0][0];
	$check( ! str_contains( $text, $anchor ), 'allocated anchor does not collide with source' );
	foreach ( [ '', $anchor . $anchor, 'SWQHTML900000END', $anchor . 'SWQSTRUCT000007END', $anchor . "\n" ] as $bad ) {
		$check( ! $invoke( 'history_url_candidate_valid', $source, $p, str_replace( $anchor, $bad, $translated ), 'ja' ), 'missing, duplicated, foreign or moved example refused' );
	}
	if ( isset( $marks[0][1] ) ) {
		$other = $marks[0][1];
		$check( ! $invoke( 'history_url_candidate_valid', $source, $p, strtr( $translated, [ $anchor => $other, $other => $anchor ] ), 'ja' ), 'exchanged example anchors refused' );
	}
	if ( str_contains( $text, '&lt;' ) ) {
		$check( is_wp_error( $invoke( 'validate_client_content', $source, str_replace( 'path', 'slug', $full ), 'ja' ) ), 'altered URI template refused' );
		$check( is_wp_error( $invoke( 'validate_client_content', $source, str_replace( 'example.test', 'another.test', $full ), 'ja' ) ), 'changed URI template host refused' );
	}
}
foreach ( [
	"说明\nSWQSTRUCT000001END",
	"示例：https://host.test/SWQSTRUCT000001END、SWQSTRUCT00001END",
	"SWQPLAINSTART000001END\n说明\nSWQPLAINSTOP000002END",
	"示例：https://host.test/&lt;path>另一段",
] as $unsafe ) {
	$check( is_wp_error( $invoke( 'protect_content', $example_block( $unsafe ) ) ), 'unproven marker or URL boundaries still blocked' );
}
