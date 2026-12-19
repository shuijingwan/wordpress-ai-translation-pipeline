<?php
/**
 * Plugin Name: SWQ Blog Link Sanitizer
 * Description: Remove the chatgpt.com UTM source from blog post hyperlinks on save.
 * Version: 2026.12.19.1
 * Requires at least: 6.9
 */

defined( 'ABSPATH' ) || exit;

// The native block delimiter processor is available from WordPress 6.9.
if ( ! class_exists( 'WP_HTML_Tag_Processor' ) || ! class_exists( 'WP_Block_Processor' ) || ! class_exists( 'WP_HTML_Decoder' ) ) {
	return;
}

/** Read the original token via a bookmark, retaining its exact source spelling. */
final class SWQ_Blog_Link_Tag_Processor extends WP_HTML_Tag_Processor {
	public function source_span(): ?WP_HTML_Span {
		if ( ! $this->set_bookmark( 'swq-link-token' ) ) {
			return null;
		}
		$span = $this->bookmarks['swq-link-token'];
		$this->release_bookmark( 'swq-link-token' );
		return $span;
	}
}

final class SWQ_Blog_Link_Sanitizer {
	private const CODE_BLOCKS = [ 'core/code', 'core/preformatted', 'core/verse', 'kevinbatdorf/code-block-pro', 'syntaxhighlighter/code' ];
	private const CODE_ELEMENTS = [ 'CODE', 'PRE', 'KBD', 'SAMP', 'LISTING', 'PLAINTEXT', 'TEMPLATE', 'NOSCRIPT' ];
	// Core block attributes that are stored in JSON and represent link destinations.
	private const LINK_ATTRIBUTES = [
		'core/file'               => 'href',
		'core/navigation-link'    => 'url',
		'core/navigation-submenu' => 'url',
		'core/social-link'        => 'url',
	];

	public static function filter_post_data( array $data ): array {
		if ( 'post' !== ( $data['post_type'] ?? '' ) || ! is_string( $data['post_content'] ?? null ) ) {
			return $data;
		}
		// Custom REST dispatch overrides include the full-article translation job,
		// which owns the validated body through apply and exact persistence. The
		// normal REST posts controller saves after this dispatch filter returns.
		if ( doing_filter( 'rest_dispatch_request' ) ) {
			return $data;
		}

		$content = wp_unslash( $data['post_content'] );
		$cleaned = self::sanitize_content( $content );
		if ( $cleaned !== $content ) {
			$data['post_content'] = wp_slash( $cleaned );
		}
		return $data;
	}

	/** Scan actual HTML tokens, editing only the affected token's source bytes. */
	public static function sanitize_content( string $content ): string {
		if ( ! str_contains( $content, '<' ) ) {
			return $content;
		}

		$processor = new SWQ_Blog_Link_Tag_Processor( $content );
		$blocks = [];
		$code_elements = [];
		$output = '';
		$cursor = 0;

		while ( $processor->next_token() ) {
			$type = $processor->get_token_type();
			$tag = $processor->get_tag();
			if ( '#tag' === $type && in_array( $tag, self::CODE_ELEMENTS, true ) ) {
				if ( $processor->is_tag_closer() ) {
					if ( end( $code_elements ) === $tag && 'PLAINTEXT' !== $tag ) {
						array_pop( $code_elements );
					}
				} else {
					$code_elements[] = $tag;
				}
				continue;
			}
			if ( [] !== $code_elements ) {
				continue;
			}

			$block = end( $blocks );
			$protected = $block['protected'] ?? false;
			if ( '#comment' === $type ) {
				// Only actual Gutenberg delimiter comments can introduce block attributes.
				if ( ! str_contains( $processor->get_modifiable_text(), 'wp:' ) ) {
					continue;
				}
				$span = $processor->source_span();
				if ( null === $span ) {
					continue;
				}
				$original = substr( $content, $span->start, $span->length );
				$updated = self::process_block_comment( $original, $blocks );
			} elseif ( '#tag' === $type && ! $protected && ! $processor->is_tag_closer() ) {
				$attribute = null;
				if ( in_array( $tag, [ 'A', 'AREA' ], true ) ) {
					$attribute = 'href';
				} elseif ( 'OBJECT' === $tag && isset( $block['file_href'] ) && $processor->has_class( 'wp-block-file__embed' )
					&& $block['file_href'] === $processor->get_attribute( 'data' ) ) {
					// core/file derives this PDF preview from the same href as its download link.
					$attribute = 'data';
				}
				$decoded = null === $attribute ? null : $processor->get_attribute( $attribute );
				if ( ! is_string( $decoded ) ) {
					continue;
				}
				$span = $processor->source_span();
				if ( null === $span ) {
					continue;
				}
				$original = substr( $content, $span->start, $span->length );
				$updated = self::clean_html_attribute( $original, $attribute, $decoded );
			} else {
				continue;
			}

			if ( $updated !== $original ) {
				$output .= substr( $content, $cursor, $span->start - $cursor ) . $updated;
				$cursor = $span->start + $span->length;
			}
		}

		return 0 === $cursor ? $content : $output . substr( $content, $cursor );
	}

	private static function process_block_comment( string $comment, array &$blocks ): string {
		$delimiter = new WP_Block_Processor( $comment );
		if ( ! $delimiter->next_delimiter() ) {
			return $comment;
		}
		$name = $delimiter->get_block_type();
		$type = $delimiter->get_delimiter_type();
		if ( WP_Block_Processor::CLOSER === $type ) {
			// Recover conservatively from mismatched nested delimiters.
			for ( $i = count( $blocks ) - 1; $i >= 0; --$i ) {
				if ( $blocks[ $i ]['name'] === $name ) {
					array_splice( $blocks, $i );
					break;
				}
			}
			return $comment;
		}

		$parent = end( $blocks );
		$frame = [ 'name' => $name, 'protected' => ( $parent['protected'] ?? false ) || in_array( $name, self::CODE_BLOCKS, true ) ];
		$attribute = self::LINK_ATTRIBUTES[ $name ] ?? null;
		if ( ! $frame['protected'] && null !== $attribute ) {
			$attrs = $delimiter->allocate_and_return_parsed_attributes();
			if ( is_string( $attrs[ $attribute ] ?? null ) ) {
				$cleaned = self::clean_json_attribute( $comment, $attribute, $attrs[ $attribute ] );
				if ( 'core/file' === $name && $cleaned !== $comment ) {
					$frame['file_href'] = $attrs[ $attribute ];
				}
				$comment = $cleaned;
			}
		}
		if ( WP_Block_Processor::OPENER === $type ) {
			$blocks[] = $frame;
		}
		return $comment;
	}

	/** Locate the first attribute confirmed by the HTML API, without re-escaping its URL. */
	private static function clean_html_attribute( string $tag, string $attribute, string $decoded ): string {
		// WordPress set_attribute('href', ...) calls esc_url(), which can normalize
		// URLs and entities. Only replace the value span of the already parsed tag.
		if ( ! preg_match( '~^<[^\s/>]+~', $tag, $opening ) ) {
			return $tag;
		}
		$pattern = <<<'REGEX'
~\G[\t\n\f\r ]*([^\t\n\f\r />=]+)(?:[\t\n\f\r ]*=[\t\n\f\r ]*(?:"([^"]*)"|'([^']*)'|([^\t\n\f\r >]+)))?~
REGEX;
		$offset = strlen( $opening[0] );
		while ( preg_match( $pattern, $tag, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL, $offset ) ) {
			$offset += strlen( $match[0][0] );
			if ( strtolower( $match[1][0] ) !== $attribute ) {
				continue;
			}
			$value = $match[2][0] !== null ? $match[2] : ( $match[3][0] !== null ? $match[3] : $match[4] );
			if ( null === $value[0] || WP_HTML_Decoder::decode_attribute( $value[0] ) !== $decoded ) {
				return $tag;
			}
			$cleaned = self::clean_url( $value[0], false );
			if ( $cleaned === $value[0] ) {
				return $tag;
			}
			return substr_replace( $tag, $cleaned, $value[1], strlen( $value[0] ) );
		}
		return $tag;
	}

	/** Locate a top-level JSON string, preserving its existing escapes and adjacent attributes. */
	private static function clean_json_attribute( string $comment, string $attribute, string $decoded ): string {
		$pattern = <<<'REGEX'
~"(?:[^"\\]++|\\.)*"|[{}\[\]:,]~s
REGEX;
		if ( false === preg_match_all( $pattern, $comment, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $comment;
		}
		$tokens = $matches[0];
		$depth = 0;
		$value = null;
		foreach ( $tokens as $i => [ $token, $offset ] ) {
			if ( '{' === $token || '[' === $token ) {
				++$depth;
			} elseif ( '}' === $token || ']' === $token ) {
				--$depth;
			} elseif ( 1 === $depth && '"' === $token[0] && $attribute === json_decode( $token )
				&& ':' === ( $tokens[ $i + 1 ][0] ?? '' ) ) {
				$value = $tokens[ $i + 2 ] ?? null;
			}
		}
		if ( null === $value || '"' !== $value[0][0] || json_decode( $value[0] ) !== $decoded ) {
			return $comment;
		}
		$raw = substr( $value[0], 1, -1 );
		$cleaned = self::clean_url( $raw, true );
		return substr_replace( $comment, $cleaned, $value[1] + 1, strlen( $raw ) );
	}

	/**
	 * Split on actual URL delimiters in HTML or JSON source. Character references
	 * and JSON escapes are recognized before splitting, percent escapes afterward.
	 * Kept fields, separators and fragments retain their original source bytes.
	 */
	private static function clean_url( string $raw, bool $json ): string {
		$decode = static fn( string $part ): string => $json
			? (string) json_decode( '"' . $part . '"' )
			: WP_HTML_Decoder::decode_attribute( $part );
		$pattern = $json ? '~[?&#]|\\\\(?:u[0-9a-fA-F]{4}|.)~s' : '~[?&#]~';
		if ( false === preg_match_all( $pattern, $raw, $matches, PREG_OFFSET_CAPTURE ) ) {
			return $raw;
		}
		$query = null;
		$fragment = strlen( $raw );
		$separators = [];
		$skip_until = 0;
		foreach ( $matches[0] as [ $symbol, $at ] ) {
			if ( $at < $skip_until ) {
				continue;
			}
			$length = strlen( $symbol );
			if ( ! $json && '&' === $symbol ) {
				$reference = WP_HTML_Decoder::read_character_reference( 'attribute', $raw, $at, $reference_length );
				if ( null !== $reference ) {
					$symbol = $reference;
					$length = $reference_length;
					$skip_until = $at + $length;
				}
			} elseif ( $json && '\\' === $symbol[0] ) {
				$symbol = $decode( $symbol );
			}
			if ( '#' === $symbol ) {
				$fragment = $at;
				break;
			}
			if ( '?' === $symbol && null === $query ) {
				$query = $at;
				$separators[] = [ $at, $length ];
			} elseif ( '&' === $symbol && null !== $query ) {
				$separators[] = [ $at, $length ];
			}
		}
		if ( null === $query ) {
			return $raw;
		}
		$prefix = $decode( substr( $raw, 0, $query ) );
		$prefix = ltrim( str_replace( [ "\t", "\r", "\n" ], '', $prefix ), "\x00..\x20" );
		if ( preg_match( '~^([a-z][a-z0-9+.-]*):~i', $prefix, $scheme ) && ! in_array( strtolower( $scheme[1] ), [ 'http', 'https' ], true ) ) {
			return $raw;
		}

		$kept = [];
		$removed = false;
		foreach ( $separators as $i => [ $at, $length ] ) {
			$end = $separators[ $i + 1 ][0] ?? $fragment;
			$field = substr( $raw, $at + $length, $end - $at - $length );
			$pair = explode( '=', $decode( $field ), 2 );
			if ( 2 === count( $pair ) && 'utm_source' === urldecode( $pair[0] ) && 'chatgpt.com' === urldecode( $pair[1] ) ) {
				$removed = true;
				continue;
			}
			$kept[] = ( [] === $kept ? '' : substr( $raw, $at, $length ) ) . $field;
		}
		if ( ! $removed ) {
			return $raw;
		}
		// A query-only relative URL must keep the empty query marker. An empty
		// href or a fragment-only href would inherit the current page's query,
		// and some Gutenberg blocks would drop their link wrapper on reload.
		$query_string = [] === $kept && '' !== $prefix ? '' : substr( $raw, $query, $separators[0][1] ) . implode( '', $kept );
		return substr( $raw, 0, $query ) . $query_string . substr( $raw, $fragment );
	}
}

add_filter( 'wp_insert_post_data', [ SWQ_Blog_Link_Sanitizer::class, 'filter_post_data' ], PHP_INT_MAX );
