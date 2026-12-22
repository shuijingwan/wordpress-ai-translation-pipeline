<?php
/** Local-only scan and candidate construction for the fixed P6 source inventory.
 * Usage: php tools/p6-structure-audit.php <disposable-wordpress> <private-audit-dir> detect|finalize|editor
 * All edits are byte-range patches to the exported source, never production writes.
 */
if ( PHP_SAPI !== 'cli' || $argc !== 4 ) { throw new RuntimeException( 'Use a disposable WordPress fixture, inventory directory and detect/finalize.' ); }
umask( 0077 );
$fixture = realpath( $argv[1] );
$work = realpath( $argv[2] );
$local_tmp = realpath( __DIR__ . '/../tmp' );
if ( ! $fixture || ! $work || ! str_starts_with( $fixture, $local_tmp . '/' ) || ! str_starts_with( $work, $local_tmp . '/' ) || ! is_file( $fixture . '/.swq-p0-test-fixture' ) ) { throw new RuntimeException( 'Only explicitly marked local fixtures and private audit directories are accepted.' ); }
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/'; $_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => static fn() => new WP_Error( 'offline_audit' ), 'accepted_args' => 0 ];
require $fixture . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! WP_HTTP_BLOCK_EXTERNAL ) { throw new RuntimeException( 'Refusing non-isolated WordPress.' ); }
add_filter( 'pre_http_request', static fn() => new WP_Error( 'offline_audit' ), PHP_INT_MAX );
add_filter( 'pre_wp_mail', '__return_true', PHP_INT_MAX );
wp_set_current_user( 1 );

final class P6_Structure_Audit {
	private string $url_pattern;
	private ReflectionProperty $html_start;
	private ReflectionProperty $html_length;
	private array $methods = [];
	private const BLOCK_CODE = 'kevinbatdorf/code-block-pro';
	private const PROTECTED_TAGS = [ 'A', 'CODE', 'PRE', 'KBD', 'SAMP', 'SCRIPT', 'STYLE', 'TEXTAREA', 'BUTTON', 'SVG', 'MATH', 'NOSCRIPT' ];
	private const VOID_TAGS = [ 'AREA', 'BASE', 'BR', 'COL', 'EMBED', 'HR', 'IMG', 'INPUT', 'LINK', 'META', 'PARAM', 'SOURCE', 'TRACK', 'WBR' ];

	public function __construct() {
		$method = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'validate_exact_urls' );
		$source = implode( '', array_slice( file( $method->getFileName() ), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
		if ( ! preg_match( "~\\\$pattern = <<<'REGEX'\\R(.*?)\\RREGEX;~s", $source, $m ) ) { throw new RuntimeException( 'Could not locate the installed strict URL extractor.' ); }
		$this->url_pattern = $m[1];
		$this->html_start = new ReflectionProperty( WP_HTML_Tag_Processor::class, 'token_starts_at' );
		$this->html_length = new ReflectionProperty( WP_HTML_Tag_Processor::class, 'token_length' );
	}
	public function invoke( string $name, ...$args ) {
		$this->methods[$name] ??= new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, $name );
		return $this->methods[$name]->invoke( null, ...$args );
	}
	private function signature( string $payload ): ?array {
		$value = null;
		$args = [ $payload, $payload, &$value ];
		( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'validate_exact_urls' ) )->invokeArgs( null, $args );
		return $value[0] ?? null;
	}
	private function result_code( $value ) { return is_wp_error( $value ) ? $value->get_error_code() : $value; }
	private function clip( string $value, int $limit = 500 ): string { return mb_strlen( $value ) > $limit ? mb_substr( $value, 0, $limit ) . '…' : $value; }
	private function risk( string $class, string $type, array $block, int $offset, string $original, string $reason, array $extra = [] ): array {
		return [ 'class' => $class, 'type' => $type, 'block_index' => $block['index'], 'block_name' => $block['name'], 'block_path' => $block['path'], 'offset' => $offset, 'length' => strlen( $original ), 'original' => $this->clip( $original ), 'reason' => $reason ] + $extra;
	}

	/** Native delimiter spans preserve every byte of unrelated block serialization. */
	public function blocks( string $body ): array {
		$proc = new WP_Block_Processor( $body );
		$blocks = []; $stack = []; $free = []; $index = 0; $valid = true;
		while ( $proc->next_token() ) {
			$span = $proc->get_span();
			if ( ! $span ) { $valid = false; break; }
			if ( $proc->is_html() ) {
				if ( ! $stack && '' !== trim( substr( $body, $span->start, $span->length ) ) ) { $free[] = [ 'index' => 0, 'name' => 'core/freeform', 'path' => [ 'freeform' ], 'start' => $span->start, 'end' => $span->start + $span->length, 'inner_start' => $span->start, 'inner_end' => $span->start + $span->length, 'children' => 0, 'void' => false ]; }
				continue;
			}
			$name = $proc->get_block_type();
			$type = $proc->get_delimiter_type();
			if ( WP_Block_Processor::CLOSER === $type ) {
				$opened = array_pop( $stack );
				if ( ! $opened || $blocks[$opened]['name'] !== $name ) { $valid = false; break; }
				$blocks[$opened]['inner_end'] = $span->start;
				$blocks[$opened]['end'] = $span->start + $span->length;
				continue;
			}
			++$index;
			if ( $stack ) { ++$blocks[end( $stack )]['children']; }
			$blocks[$index] = [ 'index' => $index, 'name' => $name, 'path' => array_merge( $stack, [ $index ] ), 'start' => $span->start, 'end' => $span->start + $span->length, 'inner_start' => $span->start + $span->length, 'inner_end' => $span->start + $span->length, 'children' => 0, 'void' => WP_Block_Processor::VOID === $type ];
			if ( WP_Block_Processor::OPENER === $type ) { $stack[] = $index; }
		}
		$names = [];
		$flatten = static function ( array $items ) use ( &$flatten, &$names ): void { foreach ( $items as $item ) { if ( null !== $item['blockName'] ) { $names[] = $item['blockName']; } $flatten( $item['innerBlocks'] ); } };
		$flatten( parse_blocks( $body ) );
		return [ 'valid' => $valid && ! $stack && $names === array_column( $blocks, 'name' ), 'blocks' => array_values( $blocks ), 'freeform' => $free, 'names' => $names ];
	}

	/** Use actual HTML tokens for text membership and exact byte positions. */
	private function text_nodes( string $html ): array {
		$proc = new WP_HTML_Tag_Processor( $html );
		$stack = []; $nodes = []; $anchors = []; $valid = true;
		while ( $proc->next_token() ) {
			$type = $proc->get_token_type();
			$at = (int) $this->html_start->getValue( $proc );
			$length = (int) $this->html_length->getValue( $proc );
			if ( '#tag' === $type ) {
				$tag = $proc->get_tag();
				if ( $proc->is_tag_closer() ) {
					$opened = array_pop( $stack );
					if ( ! $opened || $opened['tag'] !== $tag ) { $valid = false; }
					if ( 'A' === $tag && $opened && 'A' === $opened['tag'] ) { $anchors[] = [ 'href' => $opened['href'], 'text' => $opened['text'], 'start' => $opened['start'], 'length' => $at + $length - $opened['start'] ]; }
				} elseif ( ! in_array( $tag, self::VOID_TAGS, true ) ) {
					$stack[] = [ 'tag' => $tag, 'href' => 'A' === $tag ? $proc->get_attribute( 'href' ) : null, 'text' => '', 'start' => $at ];
				}
			} elseif ( '#text' === $type ) {
				$raw = substr( $html, $at, $length );
				foreach ( $stack as &$element ) { if ( 'A' === $element['tag'] ) { $element['text'] .= $proc->get_modifiable_text(); } } unset( $element );
				if ( ! array_intersect( array_column( $stack, 'tag' ), self::PROTECTED_TAGS ) ) { $nodes[] = [ 'start' => $at, 'raw' => $raw ]; }
			}
		}
		return [ 'valid' => $valid && ! $stack, 'nodes' => $nodes, 'anchors' => $anchors ];
	}

	/** Find actual visible URI candidates. Non-ASCII path suffixes and ambiguous
	 * ASCII punctuation are review items, never truncated by a Han regex. */
	private function urls_in_text( string $text, array $block, int $base, bool $automatable, string $payload ): array {
		$risks = []; $covered = [];
		preg_match_all( $this->url_pattern, $text, $strict, PREG_OFFSET_CAPTURE );
		preg_match_all( '~(?<![A-Za-z0-9_:/])(?:https?|ftp)://|(?<![A-Za-z0-9_./:-])www\.|(?<![A-Za-z0-9_:/])//(?=[a-z0-9\[])~i', $text, $starts, PREG_OFFSET_CAPTURE );
		foreach ( $starts[0] as [ $prefix, $at ] ) {
			if ( array_filter( $covered, static fn( $span ) => $at >= $span[0] && $at < $span[1] ) ) { continue; }
			$rest = substr( $text, $at );
			preg_match( '~\A[A-Za-z0-9\-._\x7e:/?#\[\]@!$&\x27()*+,;=%]+~', $rest, $m );
			$raw = $m[0] ?? $prefix;
			// HTML space entities are displayed delimiters, not query bytes.
			$raw = preg_replace( '~(?:&nbsp;|&#160;|&#x[aA]0;)$~i', '', $raw );
			$previous = $at > 0 ? substr( $text, 0, $at ) : '';
			$quote = mb_substr( $previous, -1 );
			if ( '(' === $quote && str_ends_with( $raw, ')' ) && substr_count( $raw, ')' ) === substr_count( $raw, '(' ) + 1 ) { $raw = substr( $raw, 0, -1 ); }
			if ( '[' === $quote && str_ends_with( $raw, ']' ) && substr_count( $raw, ']' ) === substr_count( $raw, '[' ) + 1 ) { $raw = substr( $raw, 0, -1 ); }
			if ( "'" === $quote && str_ends_with( $raw, "'" ) ) { $raw = substr( $raw, 0, -1 ); }
			$covered[] = [ $at, $at + strlen( $raw ) ];
			$next = substr( $rest, strlen( $raw ) );
			$decoded = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$synthetic = str_starts_with( $decoded, '//' ) ? 'https:' . $decoded : ( str_starts_with( strtolower( $decoded ), 'www.' ) ? 'https://' . $decoded : $decoded );
			$parts = wp_parse_url( $synthetic );
			$valid_url = is_array( $parts ) && ! empty( $parts['host'] ) && ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) && filter_var( $synthetic, FILTER_VALIDATE_URL ) && ! preg_match( '/%(?![0-9A-Fa-f]{2})/', $decoded );
			$host = $parts['host'] ?? '';
			$protocol_relative_comment = str_starts_with( $raw, '//' ) && ! str_contains( $host, '.' ) && 'localhost' !== $host && ! str_starts_with( $host, '[' );
			if ( ! $valid_url || $protocol_relative_comment ) {
				// Keep malformed or code-like candidates only where there is actual strict URL evidence.
				if ( $protocol_relative_comment || array_filter( $strict[0], static fn( $x ) => $x[1] === $at ) ) { $risks[] = $this->risk( 'B', $protocol_relative_comment ? 'protocol_relative_or_comment' : 'ambiguous_uri', $block, $base + $at, $raw . $this->clip( $next, 45 ), 'URI 形式或代码注释含义需要人工核实。' ); }
				continue;
			}
			$clear_end = '' === $next || preg_match( '~\A(?:\s|[、。，；！？：）》】」』<>"\x27]|&nbsp;|&#160;|&#x[aA]0;)~u', $next );
			if ( '“' === $quote && str_starts_with( $next, '”' ) || '‘' === $quote && str_starts_with( $next, '’' ) ) { $clear_end = true; }
			if ( '(' === $quote && str_starts_with( $next, ')' ) || '[' === $quote && str_starts_with( $next, ']' ) ) { $clear_end = true; }
			$ambiguous_tail = preg_match( '/[.,;!?:)]\z/', $raw ) && ! ( str_ends_with( $raw, ')' ) && substr_count( $raw, '(' ) === substr_count( $raw, ')' ) );
			if ( ! $clear_end || $ambiguous_tail || str_contains( $decoded, ' ' ) ) {
				$risks[] = $this->risk( 'B', 'ambiguous_url_boundary', $block, $base + $at, $raw . $this->clip( $next, 45 ), '地址与相邻字符的边界或国际化路径意图不明确，不能截断。' );
				continue;
			}
			if ( ! str_contains( $payload, $raw ) ) { continue; } // Already protected by the actual pipeline.
			$exact = (bool) array_filter( $strict[0], static fn( $x ) => $x[0] === $raw && $x[1] === $at );
			$class = $exact ? 'A2' : 'A1';
			$type = $exact ? 'bare_url_prevention' : 'strict_url_boundary';
			$reason = $exact ? '原严格提取完整，此处为模型可见裸 URL，边界明确，预防译文邻接漂移。' : '地址完整字节及分隔符明确，现有严格提取的起止边界不同。';
			if ( ! $automatable || '=' === $quote ) { $class = 'B'; $reason .= ' 该区块、赋值或 HTML 上下文需人工确认。'; }
			$extra = in_array( $class, [ 'A1', 'A2' ], true ) ? [ 'patch' => [ 'offset' => $base + $at, 'before' => $raw, 'after' => '<code>' . $raw . '</code>' ] ] : [];
			$risks[] = $this->risk( $class, $type, $block, $base + $at, $raw, $reason, $extra );
		}
		foreach ( $strict[0] as [ $value, $at ] ) {
			if ( array_filter( $covered, static fn( $span ) => $at < $span[1] && $at + strlen( $value ) > $span[0] ) || ! str_contains( $payload, $value ) ) { continue; }
			if ( str_starts_with( $value, '//' ) ) { $risks[] = $this->risk( 'B', 'protocol_relative_or_comment', $block, $base + $at, $value, '严格提取匹配到协议相对形式，可能实际上是代码注释。' ); }
			elseif ( ! preg_match( '~\A(?:mailto|tel):~i', $value ) ) { $risks[] = $this->risk( 'C', 'other_strict_url_like_text', $block, $base + $at, $value, '严格提取匹配到相对路径、无协议域名或技术参数，实际用途需核实。' ); }
		}
		return $risks;
	}

	/** A complete escaped code example must have explicit line-aligned bounds.
	 * Never infer program boundaries from a guessed brace or a code keyword. */
	private function code_example( string $html ): ?array {
		if ( ! preg_match( '~\A\s*<p>(.*?)</p>\s*\z~s', $html, $m, PREG_OFFSET_CAPTURE ) ) { return null; }
		$inner = $m[1][0]; $inner_at = $m[1][1];
		if ( preg_match( '~<(?!br\s*/?>)~i', $inner ) ) { return null; }
		preg_match_all( '~<br\s*/?>(?:[ \t]*\r?\n)?~i', $inner, $separators, PREG_OFFSET_CAPTURE );
		$lines = []; $at = 0;
		foreach ( $separators[0] as [ $sep, $pos ] ) { $lines[] = [ 'raw' => substr( $inner, $at, $pos - $at ), 'start' => $at, 'end' => $pos, 'next' => $pos + strlen( $sep ) ]; $at = $pos + strlen( $sep ); }
		$lines[] = [ 'raw' => substr( $inner, $at ), 'start' => $at, 'end' => strlen( $inner ), 'next' => strlen( $inner ) ];
		$matches = [];
		foreach ( $lines as $i => $line ) {
			$plain = trim( html_entity_decode( $line['raw'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$language = null; $close = null;
			if ( preg_match( '~\A<\?php(?:\s|$)~i', $plain ) ) { $language = 'php'; $close = '~\?>\s*\z~'; }
			elseif ( preg_match( '~\A(?:<!DOCTYPE\s+html\b|<html\b)~i', $plain ) ) { $language = 'html'; $close = '~</html>\s*\z~i'; }
			elseif ( preg_match( '~\A<(script|style)\b~i', $plain, $tag ) ) { $language = 'html'; $close = '~</' . strtolower( $tag[1] ) . '>\s*\z~i'; }
			if ( ! $language ) { continue; }
			for ( $j = $i; $j < count( $lines ); ++$j ) {
				if ( ! preg_match( $close, html_entity_decode( $lines[$j]['raw'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) ) { continue; }
				$code = implode( "\n", array_map( static fn( $l ) => html_entity_decode( $l['raw'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ), array_slice( $lines, $i, $j - $i + 1 ) ) );
				if ( 'php' === $language ) {
					$php_tokens = token_get_all( $code );
					$counts = array_count_values( array_map( static fn( $t ) => is_array( $t ) ? $t[0] : -1, $php_tokens ) );
					if ( 1 !== ( $counts[T_OPEN_TAG] ?? 0 ) || 1 !== ( $counts[T_CLOSE_TAG] ?? 0 ) ) { break; }
				}
				if ( preg_match( '~\[/?[a-zA-Z][\w-]*(?:\s+[^\]]*)?\]~', $code ) ) { break; } // Possible functional shortcode.
				$before = $i ? substr( $inner, 0, $lines[$i - 1]['end'] ) : '';
				$after = $j + 1 < count( $lines ) ? substr( $inner, $lines[$j]['next'] ) : '';
				$matches[] = [ 'language' => $language, 'code' => $code, 'prefix' => $before, 'suffix' => $after, 'code_start' => $inner_at + $line['start'], 'code_end' => $inner_at + $lines[$j]['end'] ];
				break;
			}
		}
		if ( 1 !== count( $matches ) ) { return null; }
		$example = $matches[0];
		// Keep composite candidates limited to a single exact bounded example;
		// independently risky surrounding URLs can still be considered separately.
		if ( preg_match( '~(?:https?|ftp)://|(?<!\w)//|www\.~i', $example['prefix'] . $example['suffix'] ) ) { return null; }
		if ( '' === trim( $example['code'] ) || strlen( $example['code'] ) > 30000 ) { return null; }
		return $example;
	}

	public function detect( array $post ): array {
		$body = $post['post_content'] ?? '';
		$structure = $this->blocks( $body );
		$protected = $this->invoke( 'protect_content', $body, false, 'ja' );
		$payload = is_wp_error( $protected ) ? $body : $protected['payload'];
		$risks = [];
		$doc = [ 'index' => 0, 'name' => 'document', 'path' => [] ];
		if ( ! $structure['valid'] ) { $risks[] = $this->risk( 'C', 'unbalanced_gutenberg', $doc, 0, '', '原生区块解析与精确分隔符结构不一致。' ); }
		if ( is_wp_error( $protected ) ) {
			$code = (string) $protected->get_error_code();
			$details = [];
			if ( 'swq_full_article_token_collision' === $code ) {
				$reflection = new ReflectionClass( SWQ_AI_Translation_Pipeline::class );
				preg_match_all( $reflection->getConstant( 'PROTECTED_TOKEN_REGEX' ), $body, $collisions, PREG_OFFSET_CAPTURE );
				$guard = $reflection->getConstant( 'TRANSLATION_TAIL_GUARD' );
				preg_match_all( '/' . preg_quote( $guard, '/' ) . '/', $body, $guards, PREG_OFFSET_CAPTURE );
				foreach ( array_merge( $collisions[0], $guards[0] ) as [ $value, $at ] ) {
					$locations = array_filter( $structure['blocks'], static fn( $b ) => $at >= $b['start'] && $at < $b['end'] );
					$location = end( $locations );
					$details[] = [ 'token' => $value, 'offset' => $at, 'block_index' => $location['index'] ?? 0 ];
				}
			}
			$risks[] = $this->risk( $details ? 'B' : 'C', 'existing_protection_failure', $doc, 0, '', $code . ( $details ? ' 原文实际包含流水线保留标记，修改可能改变技术示例语义。' : '' ), [ 'actual_collisions' => $details ] );
		}
		$eligible = $structure['valid'] && ! is_wp_error( $protected ) && 'publish' === ( $post['post_status'] ?? '' ) && 'post' === ( $post['post_type'] ?? '' ) && [ 'zh' ] === ( $post['language'] ?? [] ) && empty( $post['existing_targets'] ) && empty( $post['password_protected'] );
		$children = [];
		foreach ( $structure['blocks'] as $block ) {
			if ( count( $block['path'] ) > 1 ) { $children[ $block['path'][ count( $block['path'] ) - 2 ] ][] = $block; }
		}
		foreach ( array_merge( $structure['blocks'], $structure['freeform'] ) as $block ) {
			if ( $block['void'] || in_array( $block['name'], [ self::BLOCK_CODE, 'core/code', 'core/preformatted', 'syntaxhighlighter/code', 'core/image', 'core/gallery', 'core/video', 'core/audio', 'core/file', 'core/embed', 'core/shortcode' ], true ) ) { continue; }
			$html = substr( $body, $block['inner_start'], $block['inner_end'] - $block['inner_start'] );
			// Nested list/quote blocks can own visible text outside their children.
			// Retain absolute byte offsets and scan that text once, as review-only.
			foreach ( $children[ $block['index'] ] ?? [] as $child ) {
				$length = $child['end'] - $child['start'];
				$html = substr_replace( $html, str_repeat( ' ', $length ), $child['start'] - $block['inner_start'], $length );
			}
			if ( '' === trim( $html ) ) { continue; }
			$raw = substr( $body, $block['start'], $block['end'] - $block['start'] );
			$paragraph = 'core/paragraph' === $block['name'] && ! $block['children'];
			$shortcode_like = preg_match( '~\[/?[a-zA-Z][\w-]*(?:\s+[^\]]*)?\]~', $html );
			$example = $paragraph ? $this->code_example( $html ) : null;
			if ( $example ) {
				$class = $eligible && ! $shortcode_like ? 'A1' : 'B';
				$request_id = hash( 'sha256', serialize( [ $post['ID'], $block['index'], $example['language'], $example['code'] ] ) );
				$risks[] = $this->risk( $class, 'complete_unprotected_code', $block, $block['start'], $example['code'], '完整转义代码示例，语言及行边界可定位；须通过实际 Code Block Pro 生成及严格验证。', [ 'code_request' => $example + [ 'id' => $request_id, 'before_block' => $raw, 'block_offset' => $block['start'] ] ] );
				continue;
			}
			$nodes = $this->text_nodes( $html );
			$code_syntax = '~&lt;\?php|&lt;/?(?:script|style|html)\b|(?:^|<p>|<br\s*/?>)\s*(?:\$[a-zA-Z_]\w*(?:\s*=|\[)|function\s+\w+\s*\(|(?:var|let|const)\s+\w+\s*=|(?:sudo\s+)?(?:curl|wget|apt-get|yum|docker|kubectl|npm|git|service|systemctl|chmod|chown|mysql|make)\s+[^<\r\n]+|SELECT\s+[^<]{1,150}\bFROM\b|(?:CREATE\s+TABLE|INSERT\s+INTO|UPDATE\s+\w+\s+SET)\b|[.#][A-Za-z_][\w.-]*\s*\{)|(?:\bfunction\s*\([^)]*\)\s*\{|\)\s*\{[^<]*;)~imu';
			$unprotected_text = implode( "\n", array_column( $nodes['nodes'], 'raw' ) );
			// Code assignments, escaped markup, stack traces and shell command
			// arguments are not ordinary prose URLs. Do not split them into tokens.
			$technical_context = '~&lt;/?[a-z][a-z0-9-]*(?:\s|&gt;|/)|(?:^|[：:]\s*)(?:[a-z_][\w.-]*\s*=|"[\w.-]+"\s*:\s*"|(?:sudo\s+)?(?:sed|ab|awk|ssh|scp|rsync|grep|tar|php|python3?|bash|sh)\s+(?:-|[./\x7e]|[\x27"]))|\b[a-z_]\w*\s*\(\s*[\x27"]https?://|\b(?:Uncaught\s+\w+|fatal:\s|stack trace:|Exception:)~imu';
			$comment_like = preg_match( '~(?:^|[;{}]\s*)\s*//\s*[\p{Han}a-zA-Z_$]~imu', $unprotected_text );
			$code_like = $paragraph && ( preg_match( $code_syntax, $unprotected_text ) || $comment_like || preg_match( $technical_context, $unprotected_text ) );
			if ( $code_like ) {
				$risks[] = $this->risk( 'B', 'code_boundary_review', $block, $block['inner_start'], $html, '普通段落含编程或命令示例，但尚未证明完整代码与说明文字的分界。' );
			}
			if ( $paragraph && preg_match( '~\[img\]https?://[^\r\n<]+?\[/img\]~i', $html, $ubb, PREG_OFFSET_CAPTURE ) && str_contains( $payload, $ubb[0][0] ) ) {
				$risks[] = $this->risk( 'B', 'unprotected_ubb_example', $block, $block['inner_start'] + $ubb[0][1], $ubb[0][0], 'UBB 示例可能被严格 URL 匹配吞入结束标记，须确认是展示示例还是实际功能。' );
			}
			foreach ( $nodes['anchors'] as $anchor ) {
				if ( is_string( $anchor['href'] ) && str_contains( $anchor['href'], '://' ) && str_starts_with( $anchor['text'], $anchor['href'] ) && preg_match( '/\p{Han}/u', substr( $anchor['text'], strlen( $anchor['href'] ) ) ) ) {
					$risks[] = $this->risk( 'B', 'anchor_label_boundary', $block, $block['inner_start'] + $anchor['start'], substr( $html, $anchor['start'], $anchor['length'] ), '超链接的可见地址附带中文，需确认链接范围及原有点击语义。' );
				}
			}
			foreach ( $nodes['nodes'] as $node ) {
				// A whole paragraph containing code, shortcode-like syntax or unsupported
				// nesting is review-only. This avoids editing program string literals.
				$command_context = preg_match( '~(?:^|[：:]\s*)(?:sudo\s+)?(?:curl|wget|git\s+clone|docker\s+run|npm\s+install|pip\s+install|composer\s+require|echo)\s+~i', trim( html_entity_decode( $node['raw'], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
				$allow = $eligible && $paragraph && $nodes['valid'] && ! $shortcode_like && ! $code_like && ! $command_context;
				$risks = array_merge( $risks, $this->urls_in_text( $node['raw'], $block, $block['inner_start'] + $node['start'], $allow, $payload ) );
			}
		}
		return [ 'ID' => $post['ID'], 'source_identity' => $post['source_identity'] ?? null, 'body_sha256' => $post['body_sha256'] ?? null, 'block_count' => count( $structure['names'] ), 'block_counts' => array_count_values( $structure['names'] ), 'parser_valid' => $structure['valid'], 'protection' => $this->result_code( is_wp_error( $protected ) ? $protected : true ), 'risks' => $risks ];
	}

	public function apply_patches( string $body, array $patches ): string {
		usort( $patches, static fn( $a, $b ) => $b['offset'] <=> $a['offset'] );
		$limit = strlen( $body );
		foreach ( $patches as $patch ) {
			$start = $patch['offset']; $length = strlen( $patch['before'] );
			if ( $start < 0 || $start + $length > $limit || substr( $body, $start, $length ) !== $patch['before'] ) { throw new RuntimeException( 'Overlapping or stale source patch.' ); }
			$body = substr_replace( $body, $patch['after'], $start, $length );
			$limit = $start;
		}
		return $body;
	}
	private function raw_tags( string $body ): array {
		$processor = new WP_HTML_Tag_Processor( $body ); $tags = [];
		while ( $processor->next_token() ) {
			if ( '#tag' !== $processor->get_token_type() || ! in_array( $processor->get_tag(), [ 'A', 'IMG', 'IFRAME', 'VIDEO', 'AUDIO', 'SOURCE', 'OBJECT', 'EMBED', 'SCRIPT' ], true ) ) { continue; }
			$tags[] = substr( $body, $this->html_start->getValue( $processor ), $this->html_length->getValue( $processor ) );
		}
		return $tags;
	}
	public function verify_candidate( string $source, string $candidate, array $patches ): array {
		$before = $this->invoke( 'protect_content', $source, false, 'ja' );
		$fixed = $this->invoke( 'protect_content', $candidate, false, 'ja' );
		if ( is_wp_error( $before ) || is_wp_error( $fixed ) ) { return [ 'passed' => false, 'protection' => $this->result_code( is_wp_error( $fixed ) ? $fixed : $before ) ]; }
		$regex = ( new ReflectionClass( SWQ_AI_Translation_Pipeline::class ) )->getConstant( 'PROTECTED_TOKEN_REGEX' );
		preg_match_all( $regex, $fixed['payload'], $tokens );
		$checks = [ 'tokens' => $this->result_code( $this->invoke( 'validate_protected_tokens', $fixed['payload'], $tokens[0], $fixed['payload'], $fixed['map'], $fixed['payload'] ) ), 'paragraphs' => $this->result_code( $this->invoke( 'validate_paragraph_runs', $fixed['payload'], $fixed['paragraph_runs'] ) ), 'plaintext' => $this->result_code( $this->invoke( 'validate_plaintext_regions', $fixed['payload'], $fixed['plain_regions'] ) ), 'markup' => $this->result_code( $this->invoke( 'validate_markup', $fixed['payload'], $fixed['payload'] ) ), 'urls' => $this->result_code( $this->invoke( 'validate_exact_urls', $fixed['payload'], $fixed['payload'] ) ) ];
		$restored = $this->invoke( 'restore_paragraph_runs', $fixed['payload'], $fixed['paragraph_runs'] );
		if ( ! is_wp_error( $restored ) ) { $restored = $this->invoke( 'restore_translatable_regions', $restored, $fixed['plain_regions'], $fixed['alt_regions'] ); }
		if ( is_wp_error( $restored ) ) { return [ 'passed' => false, 'restoration' => $restored->get_error_code(), 'strict' => $checks ]; }
		$restored = str_replace( array_keys( $fixed['map'] ), array_values( $fixed['map'] ), $restored );
		$checks['restored_structure'] = $this->invoke( 'paragraph_run_block_signature', $candidate ) === $this->invoke( 'paragraph_run_block_signature', $restored );
		$checks['restored_exact_urls'] = $this->invoke( 'validate_exact_urls', $candidate, $restored ) === true;
		$checks['no_internal_tokens'] = ! preg_match( $regex, $restored );
		$checks['native_block_parse'] = $this->blocks( $candidate )['valid'];
		$checks['links_and_media_byte_exact'] = $this->raw_tags( $source ) === $this->raw_tags( $candidate );
		preg_match_all( '~\[/?[A-Za-z][\w-]*(?:\s+[^\]\r\n]*)?\]~u', $source, $s1 );
		preg_match_all( '~\[/?[A-Za-z][\w-]*(?:\s+[^\]\r\n]*)?\]~u', $candidate, $s2 );
		$checks['shortcode_like_text_exact'] = $s1[0] === $s2[0];
		$old_counts = array_count_values( array_values( $before['map'] ) );
		$new_counts = array_count_values( array_values( $fixed['map'] ) );
		$checks['previous_protected_content_exact'] = true;
		foreach ( $old_counts as $value => $count ) { if ( ( $new_counts[$value] ?? 0 ) < $count ) { $checks['previous_protected_content_exact'] = false; break; } }
		$expected_additions = array_count_values( array_column( $patches, 'protected_value' ) );
		foreach ( $expected_additions as $value => $count ) { if ( ( $new_counts[$value] ?? 0 ) < ( $old_counts[$value] ?? 0 ) + $count ) { $checks['new_content_protected'] = false; break; } }
		$checks['new_content_protected'] ??= true;
		$checks['unrelated_bytes_exact'] = $this->apply_patches( $source, $patches ) === $candidate;
		return [ 'passed' => ! array_filter( $checks, static fn( $v ) => true !== $v ), 'strict' => $checks, 'original_protected_count' => count( $before['map'] ), 'new_protected_count' => count( $fixed['map'] ), 'model_visible_urls_before' => count( $this->signature( $before['payload'] )[0] ?? [] ), 'model_visible_urls_after' => count( $this->signature( $fixed['payload'] )[0] ?? [] ) ];
	}

	public function code_patch( array $request, array $rendered ): ?array {
		if ( empty( $rendered['valid'] ) || ! is_string( $rendered['serialized'] ?? null ) || $rendered['id'] !== $request['id'] ) { return null; }
		$serialized = $rendered['serialized'];
		$parsed = parse_blocks( $serialized );
		if ( 1 !== count( $parsed ) || self::BLOCK_CODE !== $parsed[0]['blockName'] || $request['language'] !== ( $parsed[0]['attrs']['language'] ?? null ) ) { return null; }
		$code = html_entity_decode( $parsed[0]['attrs']['code'] ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$visible = $this->invoke( 'extract_pre_element_text', $serialized );
		$copy = preg_match( '~<textarea\b[^>]*>(.*?)</textarea\s*>~isu', $serialized, $m ) ? html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : null;
		if ( $code !== $request['code'] || $copy !== $code || $visible !== $code ) { return null; }
		$parts = [];
		foreach ( [ $request['prefix'], $serialized, $request['suffix'] ] as $i => $part ) {
			if ( 1 === $i ) { $parts[] = $part; continue; }
			if ( '' === trim( $part ) ) { continue; }
			$html = '<p>' . $part . '</p>';
			$parts[] = serialize_block( [ 'blockName' => 'core/paragraph', 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => $html, 'innerContent' => [ $html ] ] );
		}
		return [ 'offset' => $request['block_offset'], 'before' => $request['before_block'], 'after' => implode( "\n\n", $parts ), 'protected_value' => $serialized ];
	}
}

$audit = new P6_Structure_Audit();
$read_json = static fn( string $line ): array => json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
$emit = static function ( $file, array $value ): void { fwrite( $file, json_encode( $value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" ); };
$mode = $argv[3];
if ( 'editor' === $mode ) {
	$plan = fopen( $work . '/final-plan.jsonl', 'rb' );
	$out = fopen( $work . '/editor-validation-requests.jsonl', 'wb' );
	while ( $line = fgets( $plan ) ) {
		$record = $read_json( $line );
		if ( empty( $record['candidate'] ) ) { continue; }
		$source = file_get_contents( $work . '/candidates/' . $record['ID'] . '.before.html' );
		$blocks = array_column( $audit->blocks( $source )['blocks'], null, 'index' );
		$groups = [];
		foreach ( $record['risks'] as $risk ) {
			if ( in_array( $risk['class'], [ 'A1', 'A2' ], true ) ) { $groups[ $risk['block_index'] ][] = $risk; }
		}
		foreach ( $groups as $index => $risks ) {
			$block = $blocks[$index];
			$before = substr( $source, $block['start'], $block['end'] - $block['start'] );
			$patches = array_column( $risks, 'patch' );
			foreach ( $patches as &$patch ) { $patch['offset'] -= $block['start']; } unset( $patch );
			$after = $audit->apply_patches( $before, $patches );
			$emit( $out, [ 'ID' => $record['ID'], 'block_index' => $index, 'before' => $before, 'after' => $after, 'code_conversion' => in_array( 'complete_unprotected_code', array_column( $risks, 'type' ), true ) ] );
		}
	}
	fclose( $plan ); fclose( $out ); exit;
}
$input = fopen( $work . '/source-snapshot.jsonl', 'rb' );
$header = $read_json( fgets( $input ) );
if ( 'header' !== $header['kind'] ) { throw new RuntimeException( 'Invalid inventory header.' ); }
$out = fopen( $work . ( 'detect' === $mode ? '/detected.jsonl' : '/final-plan.jsonl' ), 'wb' );
$emit( $out, $header );
$requests = 'detect' === $mode ? fopen( $work . '/code-render-requests.jsonl', 'wb' ) : null;
$detected = 'finalize' === $mode ? fopen( $work . '/detected.jsonl', 'rb' ) : null;
$rendered = [];
if ( $detected ) {
	fgets( $detected );
	if ( is_file( $work . '/code-render-results.jsonl' ) ) { $r = fopen( $work . '/code-render-results.jsonl', 'rb' ); while ( $line = fgets( $r ) ) { $v = $read_json( $line ); $rendered[$v['id']] = $v; } fclose( $r ); }
	if ( ! is_dir( $work . '/candidates' ) ) { mkdir( $work . '/candidates', 0700 ); }
}
if ( ! in_array( $mode, [ 'detect', 'finalize' ], true ) ) { throw new RuntimeException( 'Unknown mode.' ); }
$count = 0;
while ( $line = fgets( $input ) ) {
	$post = $read_json( $line );
	if ( 'footer' === $post['kind'] ) { if ( $count !== $header['remaining'] || $count !== $post['exported'] ) { throw new RuntimeException( 'Incomplete source inventory.' ); } $emit( $out, [ 'kind' => 'footer', 'scanned' => $count ] ); break; }
	if ( $post['ID'] !== $header['pending_ids'][$count] || ( isset( $post['post_content'] ) && hash( 'sha256', $post['post_content'] ) !== $post['body_sha256'] ) ) { throw new RuntimeException( 'Inventory ordering or body identity failed.' ); }
	++$count;
	if ( 'detect' === $mode ) {
		try { $record = $audit->detect( $post ); }
		catch ( Throwable $e ) { $record = [ 'ID' => $post['ID'], 'source_identity' => $post['source_identity'] ?? null, 'body_sha256' => $post['body_sha256'] ?? null, 'risks' => [ [ 'class' => 'C', 'type' => 'scan_exception', 'block_index' => 0, 'block_name' => 'document', 'block_path' => [], 'original' => '', 'reason' => get_class( $e ) ] ] ]; }
		foreach ( $record['risks'] as $risk ) { if ( 'A1' === $risk['class'] && isset( $risk['code_request'] ) ) { $emit( $requests, array_intersect_key( $risk['code_request'], array_flip( [ 'id', 'language', 'code' ] ) ) ); } }
	} else {
		$record = $read_json( fgets( $detected ) );
		if ( $record['ID'] !== $post['ID'] || $record['body_sha256'] !== $post['body_sha256'] ) { throw new RuntimeException( 'Detection inventory identity mismatch.' ); }
		$patches = [];
		foreach ( $record['risks'] as &$risk ) {
			if ( ! in_array( $risk['class'], [ 'A1', 'A2' ], true ) ) { continue; }
			if ( isset( $risk['code_request'] ) ) {
				$patch = $audit->code_patch( $risk['code_request'], $rendered[$risk['code_request']['id']] ?? [] );
				if ( ! $patch ) { $risk['class'] = 'B'; $risk['reason'] .= ' 实际 Code Block Pro 序列化或保真验证未通过。'; continue; }
				$risk['patch'] = $patch;
			} else { $risk['patch']['protected_value'] = $risk['patch']['after']; }
			$patches[] = $risk['patch'];
		} unset( $risk );
		$record['candidate'] = null;
		if ( $patches ) {
			try {
				$candidate = $audit->apply_patches( $post['post_content'], $patches );
				$validation = $audit->verify_candidate( $post['post_content'], $candidate, $patches );
				$again_post = $post; $again_post['post_content'] = $candidate;
				$again = $audit->detect( $again_post );
				$validation['idempotent'] = ! array_filter( $again['risks'], static fn( $risk ) => in_array( $risk['class'], [ 'A1', 'A2' ], true ) );
				$validation['passed'] = $validation['passed'] && $validation['idempotent'];
			} catch ( Throwable $e ) { $validation = [ 'passed' => false, 'exception' => get_class( $e ) ]; }
			if ( $validation['passed'] ) {
				$id = $post['ID'];
				file_put_contents( $work . '/candidates/' . $id . '.before.html', $post['post_content'] );
				file_put_contents( $work . '/candidates/' . $id . '.after.html', $candidate );
				$record['candidate'] = [ 'before_sha256' => $post['body_sha256'], 'after_sha256' => hash( 'sha256', $candidate ), 'patches' => $patches, 'validation' => $validation ];
			} else {
				$record['rejected_validation'] = $validation;
				foreach ( $record['risks'] as &$risk ) { if ( in_array( $risk['class'], [ 'A1', 'A2' ], true ) ) { $risk['class'] = 'B'; $risk['reason'] .= ' 集中候选的完整离线验证未通过。'; } } unset( $risk );
			}
		}
	}
	$record['kind'] = 'article';
	$record['title'] = $post['post_title'] ?? '';
	$record['date'] = $post['post_date'] ?? '';
	$record['modified'] = $post['post_modified'] ?? '';
	$record['url'] = rtrim( $header['domains']['zh'], '/' ) . '/' . str_replace( '-', '/', substr( $record['date'], 0, 10 ) ) . '/' . $post['ID'] . '/';
	$record['edit_url'] = 'https://admin.shuijingwanwq.com/wp-admin/post.php?post=' . $post['ID'] . '&action=edit';
	$record['translation_groups'] = $post['translation_groups'] ?? [];
	$emit( $out, $record );
	if ( 0 === $count % 100 || $count === $header['remaining'] ) { fwrite( STDERR, "$mode $count / {$header['remaining']}\n" ); }
}
fclose( $input ); fclose( $out );
if ( $requests ) { fclose( $requests ); }
if ( $detected ) { fclose( $detected ); }
