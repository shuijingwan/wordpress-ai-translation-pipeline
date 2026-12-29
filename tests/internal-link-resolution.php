<?php
/** Offline tests. An optional snapshot + result directory replays all real candidates in memory. */
declare( strict_types=1 );
require dirname( __DIR__ ) . '/tools/internal-link-preview.php';

function link_check( bool $ok, string $label ): void {
	if ( ! $ok ) { throw new RuntimeException( "FAIL $label" ); }
	echo "PASS $label\n";
}

function link_candidates( array $rows ): array {
	return array_filter( $rows, static fn( $r ) => 'candidates' === $r['category'] );
}

/** Independently verify the approved byte changes, including protected positions. */
function link_simulation( SWQ_Internal_Links $core, int $id, string $lang, string $zh, string $html ): int {
	$original = SWQ_Link_Reader::read( $zh );
	$before = SWQ_Link_Reader::read( $html );
	$rows = $core->compare( $id, $lang, $original, $before );
	[ , $modified ] = $core->plan( $id, $lang, $zh, $html, $rows );
	$changes = [];
	foreach ( link_candidates( $rows ) as $row ) {
		$b = $row['b'];
		$changes[ $b['offset'] ] = [ $b['href'], $core->url( $row['target'] ) ];
	}
	if ( ! $changes ) { return 0; }
	$after = SWQ_Link_Reader::read( $modified );
	if ( count( $before ) !== count( $after ) ) { throw new RuntimeException( "Link count changed $id" ); }
	$restored = $modified;
	foreach ( array_reverse( $before, true ) as $n => $b ) {
		$a = $after[$n];
		$change = $changes[ $b['offset'] ] ?? null;
		if ( $a['text'] !== $b['text'] || $a['position'] !== $b['position'] || $a['href'] !== ( $change[1] ?? $b['href'] ) ) {
			throw new RuntimeException( "Visible text, target or position changed $id" );
		}
		if ( $change ) {
			$restored = substr_replace( $restored, $change[0], $a['href_byte'], strlen( $change[1] ) );
		}
	}
	$parser = new WP_Block_Parser();
	$shape = static function ( array $blocks ) use ( &$shape ): array {
		return array_map( static fn( $b ) => [ $b['blockName'], $b['attrs'], $shape( $b['innerBlocks'] ) ], $blocks );
	};
	$again = $core->compare( $id, $lang, $original, $after );
	if ( $restored !== $html || $shape( $parser->parse( $html ) ) !== $shape( $parser->parse( $modified ) )
		|| link_candidates( $again ) ) {
		throw new RuntimeException( "Byte, block or idempotence failure $id" );
	}
	// Zero new candidates alone can conceal lost links and false language lists.
	// Compare every association, including unchanged guards and source-only deficits.
	$associations = static function ( array $result, array $expected ): array {
		$items = [];
		foreach ( $result as $r ) {
			$items[] = [
				$r['a']['offset'] ?? null, $r['b']['position'] ?? null,
				isset( $expected[ $r['b']['offset'] ?? -1 ] ) ? 'already_localized' : $r['reason'],
			];
		}
		sort( $items );
		return $items;
	};
	if ( $associations( $rows, $changes ) !== $associations( $again, [] ) ) {
		throw new RuntimeException( "Changed source association, guard or deficit $id" );
	}
	return count( $changes );
}

$site = [ 'structure' => '/%year%/%monthnum%/%day%/%post_id%/', 'mode' => 3, 'source' => 'zh', 'home' => 'https://zh.test' ];
$posts = [];
foreach ( [ 10,20 ] as $group ) {
	$map = [ 'zh' => $group, 'en' => $group + 1, 'ja' => $group + 2, 'fr' => $group + 3 ];
	foreach ( $map as $language => $id ) {
		$site['domains'][$language] = "https://$language.test";
		$posts[$id] = [
			'id' => $id, 'title' => 'A &amp; B', 'date' => '2026-01-01 13:00:00', 'status' => 'publish', 'locked' => false,
			'langs' => [ $language ], 'groups' => [ $group => $map ], 'urls' => [ "https://$language.test/2026/01/01/$id/" ],
		];
	}
}
$core = new SWQ_Internal_Links( $site, $posts );
$url = $core->url( 20 );
$anchor = "<a href='$url'>A&nbsp;&amp; <b>B</b></a>";
$other = "<a href='$url'>Voir aussi</a>";
$para = static fn( $s ) => "<!-- wp:paragraph --><p>$s</p><!-- /wp:paragraph -->";
$compare = static fn( $a, $b, $c = null ) => ( $c ?? $core )->compare( 13, 'fr', SWQ_Link_Reader::read( $a ), SWQ_Link_Reader::read( $b ) );
$first = $compare( $para( $anchor ), $para( $other ) )[0];
link_check( 'candidates' === $first['category'] && 23 === $first['target'], 'fourth language, original entities and whitespace, translated title irrelevant' );
link_check( 'candidates' === $compare( $para( $other ), $para( $other ) )[0]['category'], 'descriptive link' );
$encoded = $para( str_replace( 'https:', 'https&#58;', $anchor ) );
link_check( 'ambiguous_html' === $compare( $para( $anchor ), $encoded )[0]['reason'], 'encoded href preserved, no guessed byte range' );
$attributes = $para( "<a title='$url' HREF \n= '$url'>Link</a>" );
link_check( 1 === link_simulation( $core, 13, 'fr', $attributes, $attributes ), 'identical URL in title remains byte-exact' );
foreach ( [ 'stale' => 0, 'title' => strpos( $attributes, $url ) ] as $case => $offset ) {
	$bad = $compare( $attributes, $attributes );
	$bad[0]['b']['href_byte'] = $offset;
	$blocked = false;
	try { $core->plan( 13, 'fr', $attributes, $attributes, $bad ); }
	catch ( RuntimeException $e ) { $blocked = true; }
	link_check( $blocked, "reject $case byte offset even with an identical URL elsewhere" );
}
$mixed = $para( $anchor . str_replace( $url, $url . '?x=1', $other ) );
link_check( [ 'candidates', 'protected' ] === array_column( $compare( $mixed, $mixed ), 'category' ), 'plain and query occurrences' );
foreach ( [ '原文（中文）', '请参阅原始中文文章', 'Chinese original', '中国語の原文を読む' ] as $label ) {
	$explicit = $para( "<a href='$url'>$label</a>" );
	link_check( 'explicit_language' === $compare( $explicit, $para( $other ) )[0]['reason'], "explicit source $label" );
	link_check( 'explicit_language' === $compare( $para( $anchor ), $explicit )[0]['reason'], "explicit target $label" );
	link_check( 'explicit_language' === $compare( $para( "{$label}：$anchor" ), $para( $other ) )[0]['reason'], "explicit prefix $label" );
}
foreach ( [ '原文（简体中文）', 'Read in Chinese', 'Chinese version', 'Chinese edition', 'View the Chinese version', '中国語版', '中国語版を読む' ] as $label ) {
	$explicit = $para( "<a href='$url'>$label</a>" );
	link_check( 'explicit_language' === $compare( $explicit, $para( $other ) )[0]['reason']
		&& 'explicit_language' === $compare( $para( $other ), $explicit )[0]['reason'], "F03 both sides $label" );
}
foreach ( [ "title='Chinese original' aria-label='Details'", "title='Details' aria-label='Read in Chinese'" ] as $attrs ) {
	$explicit = $para( "<a href='$url' $attrs>Details</a>" );
	link_check( 'explicit_language' === $compare( $explicit, $para( $other ) )[0]['reason']
		&& 'explicit_language' === $compare( $para( $other ), $explicit )[0]['reason'], "F03 independent $attrs" );
}
$topic = $para( "<a href='$url'>Orchid Atlas Chinese Version Interface Design</a>" );
link_check( 'candidates' === $compare( $para( $other ), $topic )[0]['category'], 'F03 English project name' );
$topic = $para( "<a href='$url'>Orchid Atlas 中文版界面设计</a>" );
link_check( 'candidates' === $compare( $topic, $para( $other ) )[0]['category'], 'language in article title' );
$title = $para( "<a href='$url'>Orchid Atlas 英文站的界面测试</a>" );
link_check( 'candidates' === $compare( $title, $para( "<a href='$url'>previous post</a>" ) )[0]['category'], 'language as a topic and lowercase post are ordinary prose' );
foreach ( [ 'curl -I ', '[ERROR] ', '网址示例：', 'href="', 'POST ' ] as $prefix ) {
	link_check( 'technical' === $compare( $para( $prefix . $anchor ), $para( $other ) )[0]['reason'], "technical context $prefix" );
}
link_check( 'explicit_language' === $compare( $para( "<a href='$url'>日语</a>" ), $para( $other ) )[0]['reason'], 'source language label' );
link_check( 'keep_original' === $compare( $para( $anchor ), $para( "<a class='keep-original-link' href='$url'>X</a>" ) )[0]['reason'], 'translation protection' );
$double = $para( $anchor ) . $para( $other );
link_check( [ 'candidates', 'candidates' ] === array_column( $compare( $double, $double ), 'category' ), 'each repeated occurrence' );
link_check( ! link_candidates( $compare( $double, $para( $anchor ) ) ), 'unbalanced repeats' );
link_check( 'missing' === $compare( $para( $anchor ), '' )[0]['category'], 'missing translation link, no insertion' );
link_check( 'no_source_link' === $compare( '', $para( $anchor ) )[0]['reason'], 'translation-only link' );
$already = $para( str_replace( $url, $core->url( 23 ), $other ) );
link_check( [ 'protected' ] === array_column( $compare( $para( $anchor ), $already ), 'category' ), 'already localized is not missing' );
$query = $para( str_replace( $url, $url . '?x=1&amp;y=2', $other ) );
$fragment = $para( str_replace( $url, $url . '#part', $other ) );
$variants = $para( $anchor ) . $query . $fragment;
$check_rows = $compare( $variants, $already );
$missing = array_values( array_filter( $check_rows, static fn( $r ) => 'missing' === $r['category'] ) );
link_check( [ "$url?x=1&y=2", "$url#part" ] === array_column( array_column( $missing, 'a' ), 'href' ), 'F01 one localization cannot cancel query or fragment' );
link_check( 2 === count( array_filter( $compare( $query . $fragment, $already ), static fn( $r ) => 'missing' === $r['category'] ) ), 'F01 no plain original to consume' );
link_check( 1 === link_simulation( $core, 13, 'fr', $variants, $variants ), 'F01 exact query and fragment stay protected after replay' );
link_check( 1 === count( array_filter( $compare( $double, $already ), static fn( $r ) => 'missing' === $r['category'] ) ), 'F01 only one duplicate is satisfied' );
foreach ( [ $already . $para( $other ), $para( $anchor ) . $already ] as $partial ) {
	$partial_rows = $compare( $double, $partial );
	link_check( 1 === count( link_candidates( $partial_rows ) ) && count( $partial_rows ) === 2, 'F02 either duplicate may be localized first' );
	foreach ( $partial_rows as $r ) {
		link_check( $r['a']['position'] === $r['b']['position'], 'F02 original and translated slots agree' );
	}
	link_check( 1 === link_simulation( $core, 13, 'fr', $double, $partial ), 'F02 finish partial localization once' );
}
$keep = $para( str_replace( '<a ', '<a class="keep-original-link" ', $anchor ) );
$kept = $compare( $para( $anchor ) . $keep, $already . $para( $other ) );
link_check( [ 'keep_original', 'already_localized' ] === array_column( $kept, 'reason' ), 'F02 source-only keep stays on second occurrence' );
$gap = $para( 'gap' );
$shifted = $compare( $double, $already . $gap . $para( $other ) );
link_check( ! link_candidates( $shifted ) && in_array( 'alignment', array_column( $shifted, 'reason' ), true ), 'F02 uncertain remaining position requires review' );
$drift = $compare( $double . $query, $para( $anchor ) . $gap . $already );
$deficit = array_values( array_filter( $drift, static fn( $r ) => 'missing' === $r['category'] ) );
link_check( 2 === count( array_filter( $drift, static fn( $r ) => 'alignment' === $r['reason'] ) )
	&& 1 === count( $deficit ) && "$url?x=1&y=2" === $deficit[0]['a']['href'], 'F02 shifted localized slot requires review, only query is absent' );
$short = $compare( $double . $para( $anchor ), $already . $gap . $para( $anchor ) );
$deficit = array_values( array_filter( $short, static fn( $r ) => 'missing' === $r['category'] ) );
link_check( 1 === count( $deficit ) && $deficit[0]['a']['text'] === 'Voir aussi', 'F02 missing middle duplicate does not shift last one' );
$extra = $compare( $para( $anchor ), $para( $anchor ) . $already );
link_check( [ 'parallel_languages' ] === array_unique( array_column( $extra, 'reason' ) ), 'F02 added language option is not a substitution' );
$parallel = $para( $anchor . str_replace( $url, $core->url( 21 ), $other ) . str_replace( $url, $core->url( 22 ), $other ) );
link_check( [ 'parallel_languages' ] === array_unique( array_column( $compare( $parallel, $parallel ), 'reason' ) ), 'protect all parallel versions' );

foreach ( [
	'keep_original' => str_replace( '<a ', '<a class="x keep-original-link y" ', $anchor ),
	'explicit_language' => "查看中文原文：$anchor",
	'visible_url' => "<a href='$url'>$url</a>",
	'code' => "<code>$anchor</code>", 'media' => "<a href='$url'><img src='x'></a>",
	'technical' => "GET $anchor", 'bound_id' => str_replace( '<a ', '<a data-id="20" data-type="post" ', $anchor ),
	'query_or_fragment' => str_replace( $url, $url . '?a=1&amp;b=2', $anchor ),
	'no_text' => "<a href='$url'></a>", 'ambiguous_html' => "<a href='$url' href='/2'>X</a>",
] as $reason => $input ) {
	$rows = $compare( $para( $input ), $para( 'query_or_fragment' === $reason ? $input : $other ) );
	link_check( $rows[0]['reason'] === $reason && ! link_candidates( $rows ), $reason );
}
foreach ( [ 'hreflang="zh"', 'download', 'rel="nofollow sponsored"', 'onclick="x()"', 'lang="zh"' ] as $attr ) {
	$x = $para( "<a $attr href='$url'>X</a>" );
	link_check( 'special_attribute' === $compare( $x, $x )[0]['reason'], $attr );
}
foreach ( [ 'code','preformatted','kevinbatdorf/code-block-pro' ] as $block ) {
	$x = "<!-- wp:$block --><p>$anchor</p><!-- /wp:$block -->";
	link_check( 'code' === $compare( $x, $x )[0]['reason'], $block );
}
foreach ( [ 'pre','kbd','samp','nav','figure','template' ] as $tag ) {
	$x = "<$tag><p>$anchor</p></$tag>";
	link_check( ! link_candidates( $compare( $x, $x ) ), $tag );
}
$bound = '<!-- wp:navigation-link {"id":20,"url":"' . $url . '"} /-->';
link_check( 'bound_id' === $compare( $bound, $bound )[0]['reason'], 'structured block only' );
foreach ( [ '#fragment','?tag=1','https://external.test/2026/01/01/20/','https://zh.test.evil.test/2026/01/01/20/', '/2026/01/01/20/', 'https://zh.test/', 'https://zh.test/category/x/', 'https://zh.test/tag/x/', 'https://zh.test/series/x/', 'https://zh.test/wp-json/', 'https://zh.test/wp-admin/', 'https://zh.test/a.zip', 'https://zh.test/2026/01/02/20/' ] as $i => $dest ) {
	$x = $para( str_replace( $url, str_contains( '?#', $dest[0] ) ? $url . $dest : $dest, $anchor ) );
	link_check( ! link_candidates( $compare( $x, $x ) ), "special URL $i" );
}
foreach ( [
	[ 23,'status','draft','not_public' ], [ 23,'locked',true,'not_public' ], [ 23,'urls',[],'target_url' ],
	[ 20,'date','2026-02-01','unverified_url' ], [ 23,'langs',['en'],'invalid_group' ],
	[ 23,'groups',[],'invalid_group' ], [ 23,'groups',[ 99 => $map ],'invalid_group' ],
	[ 20,'groups',[ 20 => $map, 99 => $map ],'invalid_group' ], [ 13,'groups',[],'source_identity' ],
	[ 10,'locked',true,'source_identity' ], [ 13,'urls',[],'source_identity' ],
] as [ $member, $field, $value, $reason ] ) {
	$bad = $posts;
	$bad[$member][$field] = $value;
	$rows = $compare( $para( $anchor ), $para( $other ), new SWQ_Internal_Links( $site, $bad ) );
	link_check( $reason === $rows[0]['reason'] && ! link_candidates( $rows ), "$member $field $reason" );
}
$absent = $posts;
unset( $absent[23] );
foreach ( [ 20,21,22 ] as $id ) { unset( $absent[$id]['groups'][20]['fr'] ); }
link_check( 'unavailable' === $compare( $para( $anchor ), $para( $other ), new SWQ_Internal_Links( $site, $absent ) )[0]['category'], 'unpublished language' );
link_check( ! str_contains( link_safe_text( 'x@y.test https://example.test/?t=PRIVATE#PRIVATE' ) . link_safe_url( "$url?token=PRIVATE#PRIVATE", $site ), 'PRIVATE' ), 'redact URLs and context' );
link_check( '参考 […] 文章' === link_safe_text( '参考 parameter=PRIVATE 文章' ), 'mask standalone assignments without losing prose' );
$list = '<!-- wp:list --><ul><!-- wp:list-item --><li>' . $anchor . '</li><!-- /wp:list-item --></ul><!-- /wp:list -->';
$protected = $para( "<code>$anchor</code>" ) . $para( str_replace( '<a ', '<a class="keep-original-link" ', $anchor ) );
link_check( 1 === link_simulation( $core, 13, 'fr', $list . $protected, $list . $protected ), 'mixed repeats, code, list, author class, byte stability, second run' );

if ( isset( $argv[2], $argv[3] ) ) {
	[ $site, $posts, $body ] = link_snapshot( $argv[2] );
	$core = new SWQ_Internal_Links( $site, $posts );
	$expected = [];
	foreach ( file( $argv[3] . '/all.jsonl' ) as $line ) {
		$r = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
		if ( $r['candidate'] ) { $expected[ $r['current_id'] ][] = $r['language']; }
	}
	foreach ( $expected as $id => $langs ) {
		$lang = $langs[0];
		$n = link_simulation( $core, $id, $lang, $body( $core->source_id( $id, $lang ) ), $body( $id ) );
		if ( count( $langs ) !== $n ) { throw new RuntimeException( "Candidate count mismatch $id" ); }
	}
	link_check( ! empty( $expected ), "real bytes, blocks, associations, guards, deficits and idempotence, posts=" . count( $expected ) . ' links=' . array_sum( array_map( 'count', $expected ) ) );
}
