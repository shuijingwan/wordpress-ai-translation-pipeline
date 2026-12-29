<?php
/** Shared article link policy. No hooks, persistence, WordPress bootstrap or model calls. */
declare( strict_types=1 );

/** The same bookmark technique as the independent blog sanitizer. No save filter. */
final class SWQ_Link_Reader extends WP_HTML_Tag_Processor {
	private const CODE = [ 'CODE', 'PRE', 'KBD', 'SAMP', 'LISTING', 'PLAINTEXT', 'TEMPLATE', 'NOSCRIPT', 'XMP' ];
	private const BLOCKS = [ 'core/paragraph', 'core/list', 'core/list-item', 'core/group', 'core/columns', 'core/column', 'core/quote' ];

	public static function plain( string $text ): string {
		return trim( preg_replace( '/[\s\p{Z}]+/u', ' ', $text ) );
	}

	private function span(): WP_HTML_Span {
		if ( ! $this->set_bookmark( 'token' ) ) { throw new RuntimeException( 'HTML token unavailable' ); }
		$span = $this->bookmarks['token'];
		$this->release_bookmark( 'token' );
		return $span;
	}

	private function attributes(): string {
		if ( $this->has_class( 'keep-original-link' ) ) { return 'keep_original'; }
		if ( null !== $this->get_attribute( 'data-id' ) || null !== $this->get_attribute( 'data-type' ) ) { return 'bound_id'; }
		if ( preg_match( '/\b(?:sponsored|alternate|ugc)\b/i', (string) $this->get_attribute( 'rel' ) )
			|| array_diff( $this->get_attribute_names_with_prefix( '' ), [ 'href','title','target','rel','class','id','aria-label' ] ) ) {
			return 'special_attribute';
		}
		if ( preg_match( '/(?:lang(?:uage)?[-_]|pll-|wpml-|affiliate|sponsored|download)/i', (string) $this->get_attribute( 'class' ) ) ) { return 'special_class'; }
		return '';
	}

	/** Gutenberg positions count opening and self-closing delimiters, offsets are bytes. */
	public static function read( string $html ): array {
		$r = new self( $html );
		$links = $blocks = $code = $containers = [];
		$index = $paragraph = $ordinal = 0;
		$current = null;
		$text = '';
		$broken = false;
		while ( $r->next_token() ) {
			$type = $r->get_token_type();
			if ( '#text' === $type ) {
				$text .= $r->get_modifiable_text();
				continue;
			}
			if ( '#comment' === $type && ! $code && str_contains( $r->get_modifiable_text(), 'wp:' ) ) {
				$span = $r->span();
				$d = new WP_Block_Processor( substr( $html, $span->start, $span->length ) );
				if ( ! $d->next_delimiter() ) { $broken = true; continue; }
				$name = $d->get_block_type();
				if ( WP_Block_Processor::CLOSER === $d->get_delimiter_type() ) {
					if ( ( array_pop( $blocks )['name'] ?? null ) !== $name ) { $broken = true; }
					continue;
				}
				++$index;
				$attrs = $d->allocate_and_return_parsed_attributes() ?? [];
				$guard = end( $blocks )['guard'] ?? '';
				if ( ! $guard ) {
					if ( preg_match( '~/(?:code|code-block-pro|preformatted|verse)$~', $name ) ) { $guard = 'code'; }
					elseif ( isset( $attrs['id'] ) || isset( $attrs['ref'] ) || isset( $attrs['postId'] ) || isset( $attrs['metadata']['bindings'] ) ) { $guard = 'bound_id'; }
					elseif ( str_contains( (string) ( $attrs['className'] ?? '' ), 'keep-original-link' ) ) { $guard = 'keep_original'; }
					elseif ( ! in_array( $name, self::BLOCKS, true ) || $d->get_last_json_error() ) { $guard = 'other_block'; }
				}
				if ( WP_Block_Processor::OPENER === $d->get_delimiter_type() ) {
					$blocks[] = compact( 'name', 'index', 'guard' );
				} elseif ( in_array( $name, [ 'core/navigation-link','core/navigation-submenu','core/social-link','core/file' ], true ) ) {
					$url = $attrs['url'] ?? $attrs['href'] ?? null;
					if ( is_string( $url ) ) {
						$links[] = [ 'href' => $url, 'block' => $name, 'position' => "$index/$name", 'offset' => $span->start,
							'guard' => $guard ?: 'bound_id', 'text' => (string) ( $attrs['label'] ?? '' ), 'before' => '', 'after' => '' ];
					}
				}
				continue;
			}
			if ( '#tag' !== $type ) { continue; }
			$tag = $r->get_tag();
			$close = $r->is_tag_closer();
			if ( in_array( $tag, self::CODE, true ) ) {
				if ( ! $close ) { $code[] = $tag; }
				elseif ( end( $code ) === $tag ) { array_pop( $code ); }
				if ( null !== $current ) { $links[$current]['guard'] = 'code'; }
			}
			if ( in_array( $tag, [ 'P', 'LI', 'NAV', 'FIGURE', 'TD', 'TH' ], true ) ) {
				if ( $close ) {
					if ( ( array_pop( $containers )['tag'] ?? null ) !== $tag ) { $broken = true; }
				} else {
					++$paragraph;
					$ordinal = 0;
					$guard = end( $containers )['guard'] ?? '';
					if ( $r->has_class( 'keep-original-link' ) ) { $guard = 'keep_original'; }
					if ( preg_match( '/lang(?:uage)?[-_]|pll-|wpml-/i', (string) $r->get_attribute( 'class' ) ) ) { $guard = 'special_class'; }
					if ( ! in_array( $tag, [ 'P','LI' ], true ) ) { $guard = 'other_structure'; }
					$containers[] = compact( 'tag', 'guard' );
				}
				$text .= "\n";
			}
			if ( 'BR' === $tag ) { $text .= "\n"; }
			if ( null !== $current && in_array( $tag, [ 'IMG','VIDEO','SVG','OBJECT','PICTURE','AUDIO' ], true ) ) { $links[$current]['guard'] = 'media'; }
			if ( 'A' !== $tag ) { continue; }
			if ( $close ) {
				if ( null !== $current ) {
					$links[$current]['end'] = strlen( $text );
					$current = null;
				}
				continue;
			}
			if ( null !== $current ) { $broken = true; }
			$href = $r->get_attribute( 'href' );
			if ( ! is_string( $href ) ) { continue; }
			$span = $r->span();
			$block = end( $blocks )['name'] ?? 'classic';
			$number = end( $blocks )['index'] ?? 0;
			$guard = $r->attributes() ?: ( end( $blocks )['guard'] ?? '' );
			$guard = $guard ?: ( end( $containers )['guard'] ?? 'other_structure' );
			if ( $code ) { $guard = 'code'; }
			$raw = substr( $html, $span->start, $span->length );
			if ( 1 !== preg_match_all( '~\shref\s*=~i', $raw ) || preg_match( '~\sclass\s*=.*\sclass\s*=~is', $raw ) ) { $guard = 'ambiguous_html'; }
			// A decoded URL can hide entities. Locate only a literal attribute, never a copy in another value.
			$byte = null;
			if ( preg_match( '~\shref\s*=\s*([\'"]?)([^\'"\s>]+)\1(?=\s|>)~i', $raw, $m, PREG_OFFSET_CAPTURE ) && $m[2][0] === $href ) {
				$byte = $span->start + $m[2][1];
			}
			++$ordinal;
			$links[] = [
				'href' => $href, 'block' => $block, 'position' => "$number/$block/$paragraph/$ordinal",
				'offset' => $span->start, 'href_byte' => $byte, 'length' => $span->length, 'guard' => $guard, 'start' => strlen( $text ),
				'title' => (string) $r->get_attribute( 'title' ), 'aria' => (string) $r->get_attribute( 'aria-label' ),
			];
			$current = array_key_last( $links );
		}
		$broken = $broken || $blocks || $code || $containers || null !== $current || $r->paused_at_incomplete_token();
		foreach ( $links as &$link ) {
			if ( $broken ) { $link['guard'] = 'ambiguous_html'; }
			if ( ! isset( $link['start'] ) ) { continue; }
			$start = $link['start'];
			$end = $link['end'] ?? $start;
			$link['text'] = self::plain( substr( $text, $start, $end - $start ) );
			// Trim split UTF-8 sequences before normalizing either context window.
			$before = substr( $text, max( 0, $start - 240 ), min( 240, $start ) );
			$after = substr( $text, $end, 240 );
			$link['before'] = self::plain( preg_replace( '/^[\x80-\xbf]+/', '', $before ) );
			$link['after'] = self::plain( preg_replace( '/(?:[\xc0-\xff]|[\xe0-\xff][\x80-\xbf]|[\xf0-\xff][\x80-\xbf]{2})$/D', '', $after ) );
		}
		return $links;
	}
}

/** Only published, verified article pairs use compare() and plan(). */
final class SWQ_Internal_Links {
	private array $maps = [];
	private array $urls = [];
	private array $by_url = [];
	private string $source;

	public function __construct( private array $site, private array $posts ) {
		$this->source = $site['source'];
		if ( '/%year%/%monthnum%/%day%/%post_id%/' !== $site['structure'] || 3 !== $site['mode']
			|| ( $site['domains'][ $this->source ] ?? null ) !== $site['home']
			|| count( array_unique( $site['domains'] ) ) !== count( $site['domains'] ) ) {
			throw new InvalidArgumentException( 'Unsupported permalink or language configuration' );
		}
		foreach ( $site['domains'] as $lang => $domain ) {
			if ( ! preg_match( '~^https://[a-z0-9.-]+$~D', $domain ) || ! preg_match( '/^[a-z][a-z0-9_-]*$/D', $lang ) ) {
				throw new InvalidArgumentException( 'Unexpected language origin' );
			}
		}
		$members = [];
		foreach ( $posts as $id => $post ) {
			foreach ( $post['groups'] as $term => $_ ) { $members[$term][] = $id; }
			if ( $post['id'] !== $id || $id < 1 || count( $post['langs'] ) !== 1 ) { continue; }
			$lang = $post['langs'][0];
			if ( ! isset( $site['domains'][$lang] ) || ! $this->published( $id ) ) { continue; }
			$date = explode( '-', substr( $post['date'], 0, 10 ) );
			if ( count( $date ) !== 3 || ! checkdate( (int) $date[1], (int) $date[2], (int) $date[0] ) ) { continue; }
			$url = $site['domains'][$lang] . '/' . implode( '/', $date ) . "/$id/";
			// An index alone can be stale. Require agreement with post_date and the active structure.
			if ( array_values( array_unique( $post['urls'] ) ) === [ $url ] ) {
				$this->urls[$id] = $url;
				$this->by_url[$url] = $id;
			}
		}
		// Offline equivalent of the membership checks in SWQ_Multilingual_Relations::group().
		// Calling the live implementation would acquire a lock and invalidate caches.
		foreach ( $members as $term => $ids ) {
			$map = $posts[ $ids[0] ]['groups'][$term];
			if ( ! is_array( $map ) || count( $map ) !== count( $ids ) || $term < 1 ) { continue; }
			foreach ( $ids as $id ) {
				$p = $posts[$id];
				$lang = $p['langs'][0] ?? '';
				if ( $p['id'] !== $id || ! isset( $site['domains'][$lang] ) || [ $lang ] !== $p['langs']
					|| [ $term => $map ] !== $p['groups'] || ! is_int( $map[$lang] ?? null ) || $map[$lang] !== $id ) {
					continue 2;
				}
			}
			ksort( $map );
			foreach ( $ids as $id ) { $this->maps[$id] = $map; }
		}
	}

	/** Each source URL brings in its entire group, including parallel versions.
	 * Repair additionally pins the current post and checks non-source language URLs.
	 * A path ID is only a lookup hint.
	 */
	public static function live( array $a, array $b, ?int $repair_id = null ): self {
		$pll = get_option( 'polylang' );
		$site = [
			'home' => get_option( 'home' ), 'structure' => get_option( 'permalink_structure' ),
			'source' => pll_default_language(), 'domains' => $pll['domains'] ?? [], 'mode' => $pll['force_lang'] ?? null,
		];
		$ids = $repair_id ? [ $repair_id => true ] : [];
		foreach ( array_merge( $a, $b ) as $link ) {
			if ( preg_match( '~^(https://[^/]+)/\d{4}/\d\d/\d\d/([1-9]\d*)/(?:[?#]|$)~D', $link['href'], $m )
				&& ( $repair_id ? in_array( $m[1], $site['domains'], true ) : $m[1] === $site['home'] ) ) {
				$ids[(int) $m[2]] = true;
			}
		}
		$posts = [];
		foreach ( $ids as $hint => $_ ) {
			if ( isset( $posts[$hint] ) ) { continue; }
			try {
				$posts += self::members( $hint, (bool) $repair_id );
			} catch ( RuntimeException $e ) {
				if ( $repair_id ) { throw $e; }
				// Unverifiable reference. No partial members or guessed destinations.
			}
		}
		return new self( $site, $posts );
	}

	private static function members( int $hint, bool $repair ): array {
		global $wpdb;
		$map = SWQ_Multilingual_Relations::group( 'post', $hint );
		if ( is_wp_error( $map ) ) {
			if ( $repair && get_post( $hint ) ) { throw new RuntimeException( 'relationship' ); }
			return [];
		}
		// Repair is inside an existing serializable transaction. Translation only reads.
		$lock = $repair ? ' FOR UPDATE' : '';
		$term = $wpdb->get_var( $wpdb->prepare( "SELECT r.term_taxonomy_id FROM $wpdb->term_relationships r
			JOIN $wpdb->term_taxonomy t USING(term_taxonomy_id) WHERE object_id=%d AND taxonomy='post_translations'$lock", $hint ) );
		if ( $wpdb->last_error || ( ! $term && count( $map ) > 1 ) ) { throw new RuntimeException( 'term_read' ); }
		if ( $term ) {
			$members = $wpdb->get_col( $wpdb->prepare( "SELECT object_id FROM $wpdb->term_relationships WHERE term_taxonomy_id=%d$lock", $term ) );
			if ( $wpdb->last_error || count( $members ) !== count( $map ) || array_diff( $members, $map ) ) {
				throw new RuntimeException( 'group_members' );
			}
		}
		$posts = [];
		foreach ( $map as $code => $member ) {
			$post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID=%d$lock", $member ) );
			if ( ! $post || 'post' !== $post->post_type || pll_get_post( $member, $code ) !== $member ) {
				throw new RuntimeException( 'member' );
			}
			$urls = $wpdb->get_col( $wpdb->prepare( "SELECT permalink FROM {$wpdb->prefix}yoast_indexable
				WHERE object_type='post' AND object_sub_type='post' AND object_id=%d$lock", $member ) );
			if ( $wpdb->last_error ) { throw new RuntimeException( 'permalink_read' ); }
			$url = get_permalink( new WP_Post( $post ) );
			$posts[$member] = [
				'id' => $member, 'langs' => [ $code ], 'groups' => $term ? [ $term => $map ] : [],
				'date' => $post->post_date, 'status' => $post->post_status, 'locked' => '' !== $post->post_password,
				'urls' => array_values( array_unique( $urls ) ) === [ $url ] ? [ $url ] : [],
			];
		}
		return $posts;
	}

	private function published( int $id ): bool {
		return 'publish' === ( $this->posts[$id]['status'] ?? '' ) && false === $this->posts[$id]['locked'];
	}

	public function url( int $id ): ?string {
		return $this->urls[$id] ?? null;
	}

	public function group( int $id ): array {
		return $this->maps[$id] ?? [];
	}

	public function source_id( int $current, string $language ): ?int {
		return ( $this->maps[$current][$language] ?? null ) === $current ? ( $this->maps[$current][$this->source] ?? null ) : null;
	}

	/** Build a content-free approval record and the exact result, using byte offsets from compare(). */
	public function plan( int $id, string $lang, string $source, string $html, array $rows ): array {
		$src = $this->source_id( $id, $lang );
		if ( ! $src || ! $this->url( $src ) || ! $this->url( $id ) ) { throw new RuntimeException( "Unverified article $id" ); }
		[ $changes, $result ] = $this->rewrite( $html, $rows );
		return [ [
			'id' => $id, 'language' => $lang, 'source' => $src, 'group' => $this->maps[$id],
			'source_url' => $this->url( $src ), 'url' => $this->url( $id ),
			'source_sha' => hash( 'sha256', $source ), 'before' => hash( 'sha256', $html ),
			'after' => hash( 'sha256', $result ), 'changes' => $changes,
		], $result ];
	}

	private function rewrite( string $html, array $rows ): array {
		$changes = [];
		foreach ( $rows as $row ) {
			if ( 'candidates' !== $row['category'] ) { continue; }
			$b = $row['b'];
			if ( substr( $html, $b['href_byte'], strlen( $b['href'] ) ) !== $b['href'] ) {
				throw new RuntimeException( 'Stale link offset' );
			}
			$changes[] = [
				'position' => $b['position'], 'source_byte' => $row['a']['offset'], 'byte' => $b['href_byte'],
				'ref' => $row['ref'], 'target' => $row['target'], 'group' => $this->maps[ $row['ref'] ],
				'old' => $b['href'], 'new' => $this->url( $row['target'] ),
			];
		}
		usort( $changes, static fn( $a, $b ) => $b['byte'] <=> $a['byte'] );
		$result = $html;
		foreach ( $changes as $change ) {
			$result = substr_replace( $result, $change['new'], $change['byte'], strlen( $change['old'] ) );
		}
		if ( $changes ) {
			// Locate the modified attributes again, independently of the original offsets.
			// Reversing just those hrefs must restore every byte, including block comments.
			$undo = $result;
			$pending = array_column( $changes, null, 'position' );
			foreach ( array_reverse( SWQ_Link_Reader::read( $result ) ) as $link ) {
				$key = $link['position'];
				if ( ! isset( $pending[$key] ) ) { continue; }
				$change = $pending[$key];
				if ( $link['guard'] || ! isset( $link['href_byte'] ) || $link['href'] !== $change['new'] ) {
					throw new RuntimeException( 'Unexpected localized href' );
				}
				$undo = substr_replace( $undo, $change['old'], $link['href_byte'], strlen( $change['new'] ) );
				unset( $pending[$key] );
			}
			if ( $pending || $undo !== $html ) { throw new RuntimeException( 'Link round trip failed' ); }
		}
		return [ $changes, $result ];
	}

	/** The adapter owns current draft/overwrite identity. Only references require public URLs. */
	public static function translate( int $source_id, string $language, string $source, string $html ) {
		if ( 'zh' !== pll_default_language() || ! defined( 'WPSEO_VERSION' ) ) {
			return [ $html, [ 'unsupported_site' => 1 ] ];
		}
		$a = SWQ_Link_Reader::read( $source );
		$b = SWQ_Link_Reader::read( $html );
		$core = SWQ_Multilingual_Relations::locked( static function () use ( $source_id, $source, $a, $b ) {
			global $wpdb;
			$group = SWQ_Multilingual_Relations::group( 'post', $source_id );
			if ( is_wp_error( $group ) ) { return $group; }
			// A long request can still have the pre-model WP_Post in its local cache.
			$current = $wpdb->get_var( $wpdb->prepare( "SELECT post_content FROM $wpdb->posts WHERE ID=%d AND post_type='post'", $source_id ) );
			if ( ( $group['zh'] ?? null ) !== $source_id || $current !== $source ) {
				return new WP_Error( 'stale_source', 'The prepared Chinese article changed before localization.' );
			}
			try {
				return self::live( $a, $b );
			} catch ( InvalidArgumentException $e ) {
				return null;
			}
		} );
		if ( is_wp_error( $core ) ) { return $core; }
		if ( ! $core ) { return [ $html, [ 'unsupported_site' => 1 ] ]; }
		$rows = $core->align( $language, $a, $b, true );
		[ , $result ] = $core->rewrite( $html, $rows );
		return [ $result, array_count_values( array_column( $rows, 'reason' ) ) ];
	}

	/** Keep the numeric hint strictly separate from a verified identity. */
	private function reference( string $href, string $language ): array {
		$base = substr( $href, 0, strcspn( $href, '?#' ) );
		$standard = preg_match( '~^' . preg_quote( $this->site['home'], '~' ) . '/\d{4}/\d\d/\d\d/([1-9]\d*)/$~D', $base, $m );
		$id = $this->by_url[$base] ?? null;
		$ref = $standard ? $id : null;
		$target = $this->maps[$ref ?? 0][$language] ?? null;
		$state = null;
		if ( $standard ) {
			if ( ! $ref ) { $state = 'unverified_url'; }
			elseif ( ! isset( $this->maps[$ref] ) && $this->posts[$ref]['groups'] ) { $state = 'invalid_group'; }
			elseif ( ! $target ) { $state = 'no_translation'; }
			elseif ( ! $this->published( $target ) ) { $state = 'not_public'; }
			elseif ( ! $this->url( $target ) ) { $state = 'target_url'; }
			else { $state = 'ready'; }
		}
		return [
			'standard' => (bool) $standard, 'hint' => $m[1] ?? null, 'linked' => $id,
			'ref' => $ref, 'target' => $target, 'state' => $state,
		];
	}

	private function guard( array $link, array $info, array $parallel ): string {
		$href = $link['href'];
		if ( isset( $parallel[ $info['linked'] ?? 0 ] ) ) { return 'parallel_languages'; }
		if ( strpbrk( $href, '?#' ) !== false ) { return 'query_or_fragment'; }
		if ( ! $info['standard'] ) {
			if ( $info['linked'] ) { return 'other_language'; }
			if ( 'media' === $link['guard'] || preg_match( '~[/]uploads/|\.(?:png|gif|webp|jpe?g|pdf|zip|mp[34])$~i', $href ) ) { return 'media'; }
			$host = parse_url( $href, PHP_URL_HOST );
			if ( ! $host ) { return 'relative_or_scheme'; }
			if ( ! in_array( strtolower( $host ), array_map( static fn( $url ) => substr( $url, 8 ), $this->site['domains'] ), true ) ) { return 'external'; }
			return preg_match( '~/\d{4}/\d\d/\d\d/\d+~', $href ) ? 'noncanonical' : 'not_article';
		}
		if ( $link['guard'] ) { return $link['guard']; }
		if ( ! isset( $link['href_byte'] ) ) { return 'ambiguous_html'; }
		$text = $link['text'];
		if ( '' === $text ) { return 'no_text'; }
		if ( preg_match( '~(?:https?:)?//|www\.~i', $text ) || str_contains( $text, parse_url( $href, PHP_URL_PATH ) ) ) { return 'visible_url'; }
		// A title discussing a language is not necessarily a language selector.
		foreach ( [ $text, trim( $link['title'] ), trim( $link['aria'] ), $link['before'] ] as $label ) {
			if ( preg_match( '/(?:原文\s*[（(]\s*(?:[简繁]体中文|中文|英文|日文|[\p{Han}]{1,4}[语語])\s*[）)]|原始(?:中文|英文|日文|[\p{Han}]{1,4}语)文章|[\p{Han}]{1,4}語の原文(?:を読む)?|\b(?:Chinese|English|Japanese) original)[\s:：]*$/iu', $label )
				|| preg_match( '/(?:[简繁]体中文|中文|英文|日文|[\p{Han}]{1,4}语版|原文|语言版本|切换语言)(?:版|原文|页面|链接|网站|版本)?[：:（( ]*$/u', $label )
				|| preg_match( '/^(?:read in (?:Chinese|English|Japanese)|(?:(?:view|read) (?:the )?)?(?:Chinese|English|Japanese) (?:version|edition)|[\p{Han}]{1,4}語版(?:を読む)?)[\s:：]*$/iu', $label )
				|| preg_match( '/^[\p{Han}]{1,3}语$/u', $label )
				|| preg_match( '/(?:查看|阅读|访问|切换至?)(?:中文|英文|日文|原文|[\p{Han}]{1,4}语版)/u', $label ) ) { return 'explicit_language'; }
		}
		if ( preg_match( '/^[（( ]*(?:中文|英文|日文|原文)[版）)]/u', $link['after'] ) ) { return 'explicit_language'; }
		if ( preg_match( '/^\d+$|(?:^|[：: ])(?:go get |curl -|wget -|(?:GET|POST|HEAD) \/|HTTP\/\d|ERROR:|DEBUG:)|(?:href|src)\s*=|(?:网址|URL|请求地址)示例/u', $text )
			|| preg_match( '/(?:\b(?:curl|wget)(?:\s+-\S+)*|\b(?:GET|POST|HEAD)|\b(?:ERROR|DEBUG|INFO)[:\]]|(?:href|src)\s*=[\x27"]?|(?:网址|URL|请求地址)示例[：: ])\s*$/u', $link['before'] ) ) {
			return 'technical';
		}
		return '';
	}

	/** Compare two ordered token inventories. Only ordinary aligned occurrences can be localized. */
	public function compare( int $current, string $language, array $original, array $translated ): array {
		$source = $this->source_id( $current, $language );
		$valid = $source && $this->url( $source ) && $this->url( $current ) && $language !== $this->source;
		return $this->align( $language, $original, $translated, $valid );
	}

	private function align( string $language, array $original, array $translated, bool $valid ): array {
		$left = $right = $refs = $versions = $parallel = $counts = [];
		foreach ( [ $original, $translated ] as $side => $links ) {
			foreach ( $links as $i => $link ) {
				$key = $link['href'];
				if ( $side ) { $right[$key][] = $i; } else { $left[$key][] = $i; }
				$info = $refs[$key] ??= $this->reference( $key, $language );
				$id = $info['linked'];
				if ( $id ) { $counts[$side][$id] = 1 + ( $counts[$side][$id] ?? 0 ); }
				$group = $this->maps[$id ?? 0][$this->source] ?? null;
				if ( $group ) { $versions[$side][$group][$id][$i] = true; }
			}
		}
		// Consume an already-localized occurrence once, before detecting language lists.
		// Only a plain canonical source may claim its exact canonical translation.
		$localized = $uncertain = [];
		foreach ( $left as $key => $indices ) {
			$info = $refs[$key];
			$ref = $info['ref'];
			if ( ! $valid || 'ready' !== $info['state'] || $key !== $this->url( $ref )
				|| count( $versions[0][$ref] ) !== 1 ) { continue; }
			$target = $info['target'];
			$converted = $right[ $this->url( $target ) ] ?? [];
			if ( ! $converted || count( $converted ) + count( $right[$key] ?? [] ) > count( $indices ) ) { continue; }
			$positions = [];
			foreach ( $indices as $n => $i ) { $positions[ $original[$i]['position'] ] = $n; }
			foreach ( $converted as $j ) {
				if ( array_key_exists( $j, $localized ) ) { continue; }
				$b = $translated[$j];
				$n = count( $indices ) === 1 ? 0 : ( $positions[ $b['position'] ] ?? null );
				$a = null !== $n && isset( $left[$key][$n] ) ? $original[ $left[$key][$n] ] : null;
				unset( $versions[1][$ref][$target][$j] );
				if ( ! $a || $a['block'] !== $b['block'] || $this->guard( $a, $info, [] ) || $this->guard( $b, $info, [] ) ) {
					// The target exists, but its source slot is unknown. Report uncertainty
					// instead of inventing a language selector or a missing occurrence.
					$localized[$j] = null;
					$uncertain[$key] = 1 + ( $uncertain[$key] ?? 0 );
					continue;
				}
				$localized[$j] = $a;
				unset( $left[$key][$n] );
			}
			if ( empty( $versions[1][$ref][$target] ) ) { unset( $versions[1][$ref][$target] ); }
			$left[$key] = array_values( $left[$key] );
		}
		foreach ( $versions as $groups ) {
			foreach ( $groups as $group => $ids ) {
				if ( count( $ids ) > 1 ) { $parallel += $ids + [ $group => true ]; }
			}
		}
		$rows = [];
		foreach ( $refs as $key => $info ) {
			$l = $left[$key] ?? [];
			$r = $right[$key] ?? [];
			// Repeated identities require stable positions even across query variants.
			$repeat = max( $counts[0][ $info['linked'] ?? 0 ] ?? count( $l ), $counts[1][ $info['linked'] ?? 0 ] ?? count( $r ) ) > 1;
			$paired = count( $l ) === count( $r );
			// With a deficit, ordinal pairing would shift every later duplicate.
			$remaining = [];
			if ( ! $paired ) {
				foreach ( $l as $i ) { $remaining[ $original[$i]['position'] ] = $original[$i]; }
			}
			foreach ( $r as $n => $index ) {
				$b = $translated[$index];
				$a = $localized[$index] ?? ( $paired ? $original[ $l[$n] ] : ( $remaining[ $b['position'] ] ?? null ) );
				unset( $remaining[ $b['position'] ] );
				$guard = $this->guard( $b, $info, $parallel ) ?: ( $a ? $this->guard( $a, $info, $parallel ) : '' );
				if ( isset( $localized[$index] ) ) { $category = 'protected'; $reason = 'already_localized'; }
				elseif ( array_key_exists( $index, $localized ) ) { $category = 'review'; $reason = 'alignment'; }
				elseif ( $info['standard'] && ! $valid ) { $category = 'unverified'; $reason = 'source_identity'; }
				elseif ( in_array( $guard, [ 'ambiguous_html','noncanonical','no_text','other_structure','other_block' ], true ) ) { $category = 'review'; $reason = $guard; }
				elseif ( $guard ) { $category = 'protected'; $reason = $guard; }
				elseif ( in_array( $info['state'], [ 'unverified_url','invalid_group','target_url' ], true ) ) { $category = 'unverified'; $reason = $info['state']; }
				elseif ( 'ready' !== $info['state'] ) { $category = 'unavailable'; $reason = $info['state']; }
				elseif ( ! $paired || ! $a || $a['block'] !== $b['block'] || ( $repeat && $a['position'] !== $b['position'] ) ) {
					$category = 'review'; $reason = $l ? 'alignment' : 'no_source_link';
				}
				else { $category = 'candidates'; $reason = 'ordinary'; }
				$rows[] = $info + compact( 'a', 'b', 'category', 'reason', 'repeat' );
			}
			$deficit = count( $l ) - count( $r ) - ( $uncertain[$key] ?? 0 );
			if ( $info['standard'] && $valid && $deficit > 0 ) {
				// A count alone cannot locate an ambiguous omission.
				$missing = count( $remaining ) === $deficit ? $remaining : array_fill( 0, $deficit, null );
				foreach ( $missing as $a ) {
					$rows[] = $info + [ 'a' => $a, 'b' => null, 'category' => 'missing', 'reason' => $repeat ? 'count_deficit' : 'missing_link', 'repeat' => $repeat ];
				}
			}
		}
		return $rows;
	}
}
