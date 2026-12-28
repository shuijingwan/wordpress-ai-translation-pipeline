<?php
// Offline. Use the existing WordPress parser, native validator and preflight fixtures.
require __DIR__ . '/translation-preflight-regression.php';

$examples = "http://\nhttps://\nhref='http://\nhref=\"https://";
$article = $block( $examples ) . "\n<!-- wp:paragraph --><p>这是说明 \"标题\"</p><!-- /wp:paragraph -->";
$p = $invoke( 'protect_content', $article, false, 'ja' );
$check( ! is_wp_error( $p ) && 4 === count( $invoke( 'url_tokens_in_order', $p['payload'] ) ), 'four bare protocols keep original token contract' );
$translated = str_replace( '这是说明', 'ここは説明です', $p['payload'] );
$check( $invoke( 'history_url_candidate_valid', $article, $p, $translated, 'ja' ), 'later translation can change beyond unclosed operand' );
$check( ! $invoke( 'url_inventory', $translated )['attributes'], 'no attributes in four-line example' );
$restored = $invoke( 'restore_checked_urls', $translated, $p['map'] );
$restored = $invoke( 'restore_translatable_regions', $restored, $p['plain_regions'], $p['alt_regions'] );
$check( str_contains( $restored, $block( $examples ) ), 'unchanged Code Block Pro bytes including both open quotes' );
$check( is_wp_error( $invoke( 'validate_exact_urls', $p['payload'], str_replace( 'href="', "src='", $translated ) ) ), 'changed technical operand rejected' );

foreach ( [ 'href', 'src' ] as $key ) {
	foreach ( [ "'", '"' ] as $quote ) {
		$text = '搜索 ' . $key . '=' . $quote . 'https://' . "\nSWQPLAINSTOP000002END\nSWQSTRUCT000005END\n"
			. '<!-- wp:paragraph --><p>后面的说明' . $quote . '</p><!-- /wp:paragraph -->';
		$check( [] === $invoke( 'url_inventory', $text )['attributes'], 'unclosed search fragment is local' );
		$check( true === $invoke( 'validate_exact_urls', $text, str_replace( '后面的说明', 'translated prose', $text ) ), 'no cross-region attribute comparison' );
	}
}
$check( [] === $invoke( 'url_inventory', 'Log: href="foo" src="not markup" <!-- href="comment" --> &lt;a href="literal"&gt;' )['attributes'], 'examples, comments and escaped tags do not own real attributes' );
$check( [] === $invoke( 'url_inventory', '<span title="search href=\'technical\'">quoted</span>' )['attributes'], 'no attribute inside a quoted value' );
$check( [] === $invoke( 'url_inventory', '<a href="incomplete</p><p>new paragraph" >' )['attributes'], 'incomplete tag cannot swallow a paragraph' );
$check( ! empty( $invoke( 'url_inventory', '<a href="x SWQSTRUCT000004END y">' )['issues'] ), 'attributes cannot swallow a structural marker' );
$attrs = [ 'href', 'src', 'srcset', 'action', 'formaction', 'poster', 'cite', 'background', 'longdesc', 'data', 'xlink:href', 'data-src', 'data-srcset', 'data-href', 'data-url' ];
foreach ( $attrs as $attr ) {
	$html = "<custom-link disabled title=\"a > b\" \n" . $attr . "\t=\n'../路径?tag=affiliate&amp;l=ja'>";
	$links = $invoke( 'url_inventory', $html )['attributes'];
	$check( 1 === count( $links ) && $attr === $links[0][0] && '../路径?tag=affiliate&amp;l=ja' === $links[0][1], "raw multiline $attr" );
	foreach ( [ str_replace( 'affiliate', 'other', $html ), str_replace( $attr . "\t=", 'title=', $html ), '<custom-link>' . $html ] as $bad ) {
		$check( is_wp_error( $invoke( 'validate_exact_urls', $html, $bad ) ), "reject $attr value, owner or position drift" );
	}
}
$html = "<a HREF=/relative>文档</a><img src='//cdn.example.test/图片.jpg'\nsrcset=\"https://例え.test/日本語 1x,\n //cdn.example.test/two 2x\">";
$check( 3 === count( $invoke( 'url_inventory', $html )['attributes'] ) && true === $invoke( 'validate_exact_urls', $html, str_replace( '文档', 'Docs', $html ) ), 'real image, unquoted relative href, international srcset' );
foreach ( [ str_replace( ' 2x', ' 3x', $html ), str_replace( '日本語', '中国語', $html ), str_replace( '/relative', '/other', $html ), $html . $html, '' ] as $bad ) {
	$check( is_wp_error( $invoke( 'validate_exact_urls', $html, $bad ) ), 'reject structural link damage' );
}
$check( is_wp_error( $invoke( 'validate_exact_urls', '<a href="doc"></a><a></a>', '<a></a><a href="doc"></a>' ) ), 'same raw value cannot move to another owner' );
$check( is_wp_error( $invoke( 'validate_exact_urls', '<a href="doc">SWQSTRUCT000001END', 'SWQSTRUCT000001END<a href="doc">' ) ), 'relative link cannot cross structural anchor' );
$md = '[Docs](https://example.test/路径?tag=affiliate&order=2)';
$check( true === $invoke( 'validate_exact_urls', $md, str_replace( 'Docs', '資料', $md ) ), 'Markdown label translatable' );
$check( is_wp_error( $invoke( 'validate_exact_urls', $md, str_replace( 'tag=affiliate&', '', $md ) ) ), 'must preserve affiliate parameters' );
$check( true === $invoke( 'validate_exact_urls', '{"url":"https:\/\/example.test\/path"}', '{"url":"https://example.test/path"}' ), 'JSON-equivalent slash representation' );

$template = 'http://服务代号.命名空间:端口';
$raw = $block( $template );
$locked = $invoke( 'protect_content', $raw );
$check( ! is_wp_error( $locked ) && $raw === $locked['map'][$locked['payload']], 'whole code-only word-port template fixed byte-for-byte' );
$mix = $invoke( 'protect_content', $block( "示例说明\n$template\n结束" ) );
$check( ! is_wp_error( $mix ) && [ $template ] === array_values( $mix['plain_regions'][0]['fixed_lines'] ), 'only complete example line frozen' );
$moved = str_replace( [ '示例说明', '结束' ], [ 'Example', 'End' ], $mix['payload'] );
$check( true === $invoke( 'validate_plaintext_regions', $moved, $mix['plain_regions'] ), 'surrounding Plaintext is translatable' );
$check( is_wp_error( $invoke( 'validate_plaintext_regions', str_replace( array_key_first( $mix['plain_regions'][0]['fixed_lines'] ), 'changed', $moved ), $mix['plain_regions'] ) ), 'missing template refused' );
foreach ( [ $template, '标题 ' . $template, 'https://example.test:bogus', 'http://bad:port/path', 'https://host.test/%xx' ] as $bad ) {
	$check( ! empty( $invoke( 'url_inventory', $bad )['issues'] ), 'ordinary title or prose still blocked' );
}
foreach ( [ 'url_token' => 'SWQURL000002END', 'url_position' => 'SWQURL000001END SWQSTRUCT000001END', 'restored_boundary' => 'SWQSTRUCT000001END SWQURL000001END）/path' ] as $why => $out ) {
	$probe = [ 'payload' => 'SWQSTRUCT000001END SWQURL000001END', 'map' => [ 'SWQURL000001END' => 'https://example.test/日本語' ] ];
	$diag = $invoke( 'history_url_diagnosis', 'article', $probe, $out, 'de' );
	$check( $why === $diag['reason'], 'diagnose ' . $why );
}
foreach ( [
	'link_attribute' => [ '<a href="/q?a=1">link</a>', '<a href="/q?a=2">link</a>' ],
	'technical_fragment' => [ 'href="SWQURL000001END', 'src="SWQURL000001END' ],
	'url_value' => [ 'https://example.test/a', 'https://example.test/b' ],
	'response_boundary' => [ 'See docs', 'See https://example.test:invalid' ],
	'unconfirmed' => [ 'Text', 'Texte' ],
] as $why => [ $input, $output ] ) {
	$probe = [ 'payload' => $input, 'map' => [] ];
	$diag = $invoke( 'history_url_diagnosis', 'article', $probe, $output, 'fr' );
	$check( $why === $diag['reason'] && ! str_contains( implode( "\n", $diag['lines'] ), $output ), 'safe evidence for ' . $why );
}
$check( 'swq_openai_markup_drift' === $invoke( 'validate_markup', '<strong>text</strong>', '<i>text</i>' )->get_error_code(), 'pure structural change remains independently blocked' );
$check( is_wp_error( $invoke( 'protect_content', $block( "文档 https://example.test:invalid/path" ) ) ), 'inline invalid port in prose is not a code template' );
$check( ! str_contains( $message, 'host.test' ) && str_contains( $message, 'SHA-256' ), 'no raw URI path or credentials in preflight diagnostics' );
// F02. These examples are text, not live HTML attributes. Exercise both
// the raw signature and the full protected Code Block Pro restoration path.
$fragments = [
	[ '搜索 href="docs/start.html" 的示例', 'start', 'removed' ],
	[ "示例 src='../images/p.png'", 'images', 'overwritten' ],
	[ '日志 href="/" 原文', '/', '/redirect' ],
	[ '参考 href=/account/ 登录', 'account', 'other' ],
	[ '示例 href="#chapter"', 'chapter', 'other' ],
	[ '示例 srcset="one.png 1x, /two.png 2x"', 'two', 'new' ],
	[ '示例 srcset="one.png 1x, /two.png 2x"', '2x', '3x' ],
	[ '示例 &lt;a href="/keep"&gt;文字&lt;/a&gt;', 'keep', 'changed' ],
	[ '示例 &lt;img src=&quot;img/icon.svg&quot;&gt;', 'icon', 'other' ],
	[ '示例 &lt;img srcset=&#34;old 1x, main 2x&#34;&gt;', 'main', 'extra' ],
	[ '示例 href=\"../relative\"', 'relative', 'new' ],
	[ '示例 href="local/path"', 'href', 'src' ],
	[ '示例 href="local/path"', 'path"', 'path' ],
	[ '示例 href="local/path"', 'local/path', '' ],
	[ '示例 &lt;a href="/ok"&gt;文字&lt;/a&gt;', '&lt;a ', '&lt;b ' ],
	[ '示例 data-href = "docs/item"', 'item', 'other' ],
];
foreach ( $fragments as $i => [ $src, $old, $new ] ) {
	$bad = str_replace( $old, $new, $src );
	$check( is_wp_error( $invoke( 'validate_exact_urls', $src, $bad ) ), "reject changed literal $i" );
	$article = $block( "操作说明\n$src\n结束说明" );
	$p = $invoke( 'protect_content', $article, false, 'ja' );
	$good = strtr( $p['payload'], [ '操作说明' => '手順', '结束说明' => '終わり' ] );
	$check( str_contains( $good, $src ) && $invoke( 'history_url_candidate_valid', $article, $p, $good, 'ja' ), "translatable context $i" );
	$check( ! $invoke( 'history_url_candidate_valid', $article, $p, str_replace( $src, $bad, $good ), 'ja' ), "no restore after literal damage $i" );
}
foreach ( [
	'示例 href="?tag=partner&sub=42"' => 'partner',
	'示例 src="item.php?aff_id=19&amp;x=1"' => 'aff_id=19&amp;',
	'示例 &lt;a href=&quot;/file?p=42&amp;ref=aff&quot;&gt;' => 'ref=aff',
] as $source => $parameter ) {
	$check( is_wp_error( $invoke( 'validate_exact_urls', $source, str_replace( $parameter, '', $source ) ) ), 'query and affiliate parameters immutable' );
	$article = $block( "操作说明\n$source\n结束说明" );
	$p = $invoke( 'protect_content', $article, false, 'ja' );
	$good = strtr( $p['payload'], [ '操作说明' => '手順', '结束说明' => '終わり' ] );
	$check( $invoke( 'history_url_candidate_valid', $article, $p, $good, 'ja' ), 'query survives exact restoration' );
	$check( str_contains( $invoke( 'restore_checked_urls', $good, $p['map'] ), $source ), 'raw entity delimiters unchanged' );
	$bad = preg_replace( '/SWQURL\d{6}END/', '', $good, 1, $count );
	$check( 1 === $count && ! $invoke( 'history_url_candidate_valid', $article, $p, $bad, 'ja' ), 'missing query token still rejected' );
}
foreach ( $attrs as $attr ) {
	$example = '示例 ' . $attr . ' = "../asset"';
	$check( is_wp_error( $invoke( 'validate_exact_urls', $example, str_replace( 'asset', 'other', $example ) ) ), "literal $attr" );
}
$example = 'href="/relative"';
$anchor = 'SWQSTRUCT000001END';
$check( is_wp_error( $invoke( 'validate_exact_urls', $example . $anchor, $anchor . $example ) ), 'example cannot cross a structural anchor' );
foreach ( [ 'srcset=one.png 1x, two.png 2x', "href=\"../file\nother text\"", 'src="local' . $anchor . 'next"' ] as $unsafe ) {
	$check( 'example_boundary' === $invoke( 'url_inventory', $unsafe )['issues'][0]['reason'], 'unsafe example blocked locally' );
}
$paths = [ '/', '/archives/', '../img/main.png', './manual', 'assets/icon.svg' ];
$p = $invoke( 'protect_content', $block( "说明\n" . implode( "\n", $paths ) . "\n结束" ) );
$check( $paths === array_values( $p['plain_regions'][0]['fixed_lines'] ), 'standalone technical paths stay fixed' );
$bad = str_replace( array_key_first( $p['plain_regions'][0]['fixed_lines'] ), '/other', $p['payload'] );
$check( is_wp_error( $invoke( 'validate_plaintext_regions', $bad, $p['plain_regions'] ) ), 'standalone path mutation blocked' );

echo "PASS scoped URL inventory and negative cases\n";
