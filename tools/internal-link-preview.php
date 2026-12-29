<?php
/** Offline only. php tools/internal-link-preview.php WP SNAPSHOT NEW_DIR [--lang=en,ja] [--post=ID] */
declare( strict_types=1 );
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
require __DIR__ . '/internal-link-offline.php';

function link_snapshot( string $path ): array {
	$file = realpath( $path );
	if ( ! $file || ! is_file( $file ) || str_starts_with( $file, '/data/wwwroot/' ) ) { throw new RuntimeException( 'Local inventory required' ); }
	$f = fopen( $file, 'rb' );
	$site = json_decode( fgets( $f ), true, 512, JSON_THROW_ON_ERROR );
	if ( 'site' !== $site['kind'] ) { throw new RuntimeException( 'Missing site header' ); }
	$posts = [];
	$public = 0;
	// Keep only metadata and file positions. A multi-hundred MB dump need not fit into RAM.
	while ( ! feof( $f ) ) {
		$offset = ftell( $f );
		$line = fgets( $f );
		if ( false === $line ) { break; }
		$p = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
		if ( ( $p['kind'] ?? '' ) === 'end' ) {
			if ( $p['count'] !== count( $posts ) || $p['public'] !== $public || false !== fgets( $f ) ) { break; }
			return [ $site, $posts, static function ( int $id ) use ( $posts, $f ): string {
				if ( 0 !== fseek( $f, $posts[$id]['offset'] ) ) { throw new RuntimeException( 'Snapshot seek failed' ); }
				$row = json_decode( fgets( $f ), true, 512, JSON_THROW_ON_ERROR );
				if ( $row['id'] !== $id ) { throw new RuntimeException( 'Snapshot changed' ); }
				return $row['body'];
			}, $p['utc'] ];
		}
		if ( isset( $posts[ $p['id'] ] ) || ( 'publish' === $p['status'] && ! $p['locked'] ) !== isset( $p['body'] ) ) { break; }
		$public += (int) isset( $p['body'] );
		unset( $p['body'] );
		$posts[ $p['id'] ] = $p + compact( 'offset' );
	}
	throw new RuntimeException( 'Incomplete or inconsistent inventory' );
}

function link_safe_text( string $value, int $length = 160, bool $tail = false ): string {
	$value = SWQ_Link_Reader::plain( $value );
	$value = preg_replace( '~(?:https?:)?//\S+|www\.\S+|[?#]\S*|\S*@\S+|(?:[a-z]:[\\\\/]|/(?:home|root|Users|data)/)\S+~iu', '[…]', $value );
	$value = preg_replace( '~\b(?:\d{1,3}\.){3}\d{1,3}\b|\d{7,}|[a-zA-Z0-9_+/-]{24,}={0,2}~', '[…]', $value );
	// Keep adjacent prose readable when a technical example includes a parameter.
	$value = preg_replace( '~[a-z_][a-z0-9_]{0,24}=\S+~i', '[…]', $value );
	if ( preg_match( '/(?:password|passwd|secret|cookie|authorization|bearer|nonce|api[-_ ]?key|private[-_ ]?key|sk-|ghp_|密码|密钥|验证码|令牌|[a-z0-9_]+=.{3})/iu', $value ) ) {
		return '[已隐去]';
	}
	if ( iconv_strlen( $value, 'UTF-8' ) <= $length ) { return $value; }
	return $tail ? '…' . iconv_substr( $value, -$length, $length, 'UTF-8' ) : iconv_substr( $value, 0, $length, 'UTF-8' ) . '…';
}

/** Only disclose site origins and plain dated article paths. Never echo arbitrary URL components. */
function link_safe_url( string $url, array $site ): string {
	$base = substr( $url, 0, strcspn( $url, '?#' ) );
	$safe = '[其他地址]';
	foreach ( $site['domains'] as $origin ) {
		if ( str_starts_with( $base, "$origin/" ) ) {
			$safe = preg_match( '~^/(?:\d{4}/\d\d/\d\d/\d+/?)?$~D', substr( $base, strlen( $origin ) ) ) ? $base : "$origin/[…]";
			break;
		}
	}
	return $safe . ( str_contains( $url, '?' ) ? '?[…]' : '' ) . ( str_contains( $url, '#' ) ? '#[…]' : '' );
}

function link_evidence( ?array $link, array $site, bool $article ): ?array {
	if ( ! $link ) { return null; }
	$row = [ 'position' => $link['position'], 'byte' => $link['offset'], 'href' => link_safe_url( $link['href'], $site ) ];
	if ( ! $article ) { return $row; }
	$row['text'] = $link['text'] === $link['href'] ? $row['href'] : link_safe_text( $link['text'] );
	$row['before'] = link_safe_text( $link['before'], 52, true );
	$row['after'] = link_safe_text( $link['after'], 52 );
	return $row;
}

function link_risk( array $row ): string {
	return match ( $row['category'] ) {
		'missing' => '译文没有对应 href，勿推测插入位置',
		'unverified' => '缺少一致的文章、关系或永久链接证据，勿按数字推断',
		'unavailable' => '保留可用原址，目标公开后重新判定',
		'review' => '地址、结构或对应位置不明确，人工核对',
		'candidates' => '核对上下文及作者语言意图',
		default => '保留原址',
	};
}

function link_preview( array $args ): void {
	if ( count( $args ) < 4 ) { throw new InvalidArgumentException( 'Provide WP, snapshot and a new local output directory' ); }
	$options = [];
	foreach ( array_slice( $args, 4 ) as $arg ) {
		if ( ! preg_match( '/^--(lang|post)=([a-z0-9,_-]+)$/D', $arg, $m ) || isset( $options[$m[1]] ) ) {
			throw new InvalidArgumentException( 'Only --lang and --post are supported' );
		}
		$options[$m[1]] = explode( ',', $m[2] );
	}
	[ $site, $posts, $body, $end ] = link_snapshot( $args[2] );
	$core = new SWQ_Internal_Links( $site, $posts );
	$available = array_diff( array_keys( $site['domains'] ), [ $site['source'] ] );
	$langs = $options['lang'] ?? $available;
	if ( array_diff( $langs, $available ) || ( isset( $options['post'] ) && array_diff( $options['post'], array_keys( $posts ) ) ) ) {
		throw new InvalidArgumentException( 'Unknown language or post' );
	}
	$dir = $args[3];
	$parent = realpath( dirname( $dir ) );
	if ( ! $parent || str_starts_with( $parent . '/', '/data/wwwroot/' ) || file_exists( $dir ) || ! mkdir( $dir, 0700 ) ) {
		throw new RuntimeException( 'Use a new local output directory' );
	}
	$names = [ 'candidates','protected','unavailable','unverified','missing','review' ];
	foreach ( array_merge( $names, [ 'all','articles' ] ) as $name ) { $handles[$name] = fopen( "$dir/$name.jsonl", 'xb' ); }
	$write = static function ( string $name, array $row ) use ( $handles ): void {
		$json = json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
		if ( fwrite( $handles[$name], $json ) !== strlen( $json ) ) { throw new RuntimeException( 'Output incomplete' ); }
	};
	$stats = $sets = $plan = [];
	foreach ( $posts as $id => $post ) {
		if ( 'publish' !== $post['status'] || $post['locked'] ) { continue; }
		foreach ( array_intersect( $post['langs'], $langs ) as $lang ) {
			$source = $core->source_id( $id, $lang );
			if ( isset( $options['post'] ) && ! array_intersect( [ $source, $id ], $options['post'] ) ) { continue; }
			$stats[$lang] ??= [ 'posts' => 0, 'invalid_articles' => 0, 'links' => 0, 'standard' => 0, 'classes' => array_fill_keys( $names, 0 ), 'states' => [], 'reasons' => [], 'all_reasons' => [] ];
			$s = &$stats[$lang];
			++$s['posts'];
			$meta = [
				'language' => $lang, 'source_id' => $source, 'current_id' => $id,
				'source_group' => $source ? array_key_first( $post['groups'] ) : null,
				'source_title' => link_safe_text( $posts[$source ?? 0]['title'] ?? '' ), 'source_url' => $core->url( $source ?? 0 ),
				'current_title' => link_safe_text( $post['title'] ), 'current_url' => $core->url( $id ),
			];
			$zh = $meta['source_url'] ? $body( $source ) : '';
			$html = $body( $id );
			$original = SWQ_Link_Reader::read( $zh );
			$translated = SWQ_Link_Reader::read( $html );
			$invalid = ! $meta['source_url'] || ! $meta['current_url'];
			$s['invalid_articles'] += (int) $invalid;
			$s['links'] += count( $translated );
			$write( 'articles', $meta + [ 'links' => count( $translated ), 'issue' => $invalid ? ( $source ? 'permalink' : 'source_group' ) : null ] );
			$rows = $core->compare( $id, $lang, $original, $translated );
			if ( in_array( 'candidates', array_column( $rows, 'category' ), true ) ) {
				[ $plan[$id] ] = $core->plan( $id, $lang, $zh, $html, $rows );
			}
			foreach ( $rows as $row ) {
				$category = $row['category'];
				$reason = $row['reason'];
				$article = $row['standard'] || $row['linked'] || 'review' === $category;
				$candidate = 'candidates' === $category;
				$detail = $meta + [
					'original' => link_evidence( $row['a'], $site, $article ), 'current' => link_evidence( $row['b'], $site, $article ),
					'standard' => $row['standard'], 'linked_id' => $row['linked'], 'ref_id' => $row['ref'], 'ref_title' => link_safe_text( $posts[ $row['ref'] ?? 0 ]['title'] ?? '' ),
					'ref_group' => $row['ref'] && 'invalid_group' !== $row['state'] ? array_key_first( $posts[ $row['ref'] ]['groups'] ) : null,
					'target_id' => $row['target'], 'target_state' => $row['state'], 'target_url' => $core->url( $row['target'] ?? 0 ),
					'proposed_url' => $candidate ? $core->url( $row['target'] ) : null,
					'candidate' => $candidate,
					'category' => $category, 'reason' => $reason, 'repeat' => $row['repeat'],
					'risk' => link_risk( $row ),
				];
				$write( 'all', $detail );
				$write( $category, $detail );
				if ( $row['b'] ) { $s['all_reasons'][$reason] = 1 + ( $s['all_reasons'][$reason] ?? 0 ); }
				if ( ! $row['standard'] ) { continue; }
				++$s['classes'][$category];
				$s['reasons'][$reason] = 1 + ( $s['reasons'][$reason] ?? 0 );
				if ( ! $row['b'] ) { continue; }
				++$s['standard'];
				$s['states'][ $row['state'] ] = 1 + ( $s['states'][ $row['state'] ] ?? 0 );
				$sets[$lang]['articles'][$id] = true;
				if ( $row['ref'] ) { $sets[$lang]['references'][ $row['ref'] ] = true; }
				if ( $candidate ) {
					$sets[$lang]['candidate_posts'][$id] = true;
					$sets[$lang]['candidate_targets'][ $row['target'] ] = true;
				}
			}
		}
	}
	if ( ! $stats ) { throw new RuntimeException( 'No matching public translations' ); }
	$md = "# 站内文章链接只读预览\n\n快照 UTC {$site['utc']} 至 $end 。标准口径为译文中中文域名的年月日和 ID 完整路径，包含参数、片段及身份异常。缺链单列。目标按已验证的文章 ID 去重。\n";
	foreach ( $stats as $lang => &$stat ) {
		$stat['unique'] = array_map( 'count', $sets[$lang] ?? [] );
		$stat['B'] = $stat['classes']['candidates'];
		$md .= "\n## $lang\n\n扫描 {$stat['posts']} 篇，共 {$stat['links']} 处链接，其中标准中文路径 {$stat['standard']} 处。方案 B 候选 {$stat['B']} 处。\n\n";
		foreach ( [ 'unique' => '去重统计', 'states' => '标准路径目标状态', 'reasons' => '标准路径判定及额外缺链', 'all_reasons' => '译文所有链接主因' ] as $key => $label ) {
			$md .= "### $label\n\n";
			foreach ( $stat[$key] as $name => $n ) { $md .= "- $name × $n\n"; }
			$md .= "\n";
		}
	}
	$json = json_encode( $plan, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n";
	if ( file_put_contents( "$dir/plan.json", $json ) !== strlen( $json ) ) { throw new RuntimeException( 'Incomplete plan' ); }
	$md .= "清单 plan.json 的 SHA-256 为 " . hash( 'sha256', $json ) . "\n";
	file_put_contents( "$dir/summary.md", $md );
	file_put_contents( "$dir/stats.json", json_encode( [ 'utc' => $site['utc'], 'end' => $end, 'stats' => $stats ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR ) . "\n" );
}

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ) === __FILE__ ) { link_preview( $argv ); }
