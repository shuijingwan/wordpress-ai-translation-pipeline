<?php
/** Offline only. Same parser and validator fixtures as p9-history-diagnostics-test.php.
 * php tests/url-multiline-examples.php [marked local WP fixture with SlyTranslate]
 * Output columns: case, block, language, damage, outcome, full error, client error,
 * mock calls, substitutions, assertion, restored client result, diagnosis.
 * No wp-load.php, HTTP, database, mail or queue. */
namespace SlyTranslate {
	final class TranslationRuntime {
		public static array $change = [];
		public static int $calls = 0;
		public static int $replacements = 0;

		public static function should_skip_html_tag_validation(): bool { return false; }
		public static function normalize_requested_model_slug( $model ) { return $model; }
		public static function with_model_slug_override( $args, $callback ) { return $callback(); }

		public static function translate_text_raw( $text, $to, $from, $prompt ) {
			// Exercise the real request/response guards in memory. Never call an HTTP client.
			++self::$calls;
			$plugin = \SWQ_AI_Translation_Pipeline::class;
			$url = ( new \ReflectionClass( $plugin ) )->getConstant( 'OPENAI_CHAT_ENDPOINT' );
			$args = $plugin::tune_model_request( [
				'method' => 'POST', 'body' => json_encode( [
					'model' => 'gpt-6.2-sol', 'messages' => [ [ 'role' => 'user', 'content' => $text ] ],
				] ),
			], $url );
			$guard = $plugin::guard_full_article_request( false, $args, $url );
			if ( false !== $guard ) { return $guard; }

			$output = strtr( $text, \prose( $to ) );
			if ( self::$change ) {
				$output = str_replace( self::$change[0], self::$change[1], $output, self::$replacements );
			}
			$content = '<slytranslate-output>' . $output . '</slytranslate-output>';
			$response = $plugin::guard_model_response( [
				'response' => [ 'code' => 200 ], 'body' => json_encode( [
					'object' => 'chat.completion', 'model' => 'gpt-6.2-sol',
					'choices' => [ [ 'index' => 0, 'finish_reason' => 'stop', 'message' => [ 'role' => 'assistant', 'content' => $content ] ] ],
					'usage' => [ 'completion_tokens' => 80 ],
				] ),
			], $args, $url );
			return \is_wp_error( $response ) ? $response : $content;
		}
	}
}

namespace {
	use SlyTranslate\TranslationRuntime as Mock;
	if ( PHP_SAPI !== 'cli' || defined( 'ABSPATH' ) ) { exit( 2 ); }
	$root = dirname( __DIR__ );
	$wp = $root . '/tmp/p3-closeout-p0/';
	$sly = $root . '/tmp/p8-fixture/';
	if ( isset( $argv[1] ) ) {
		$path = realpath( $argv[1] );
		if ( ! $path || ! is_file( $path . '/.swq-p0-test-fixture' ) || str_starts_with( $path, '/data/wwwroot/' ) ) { exit( 2 ); }
		$wp = $sly = $path . '/';
	}
	define( 'ABSPATH', $wp );
	function add_filter( ...$args ): void {}
	function do_action( ...$args ): void {}
	function __( $s, $domain = '' ) { return $s; }
	function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function shortcode_exists( $name ) { return false; }
	function apply_filters( $tag, $value, ...$args ) { return $value; }
	foreach ( [ 'class-wp-error', 'html-api/class-wp-html-span', 'class-wp-block-processor', 'class-wp-block-parser-block',
		'class-wp-block-parser-frame', 'class-wp-block-parser', 'formatting', 'http', 'blocks' ] as $file ) {
		require $wp . 'wp-includes/' . $file . '.php';
	}
	require $sly . 'wp-content/plugins/slytranslate/inc/TranslationValidator.php';
	require $root . '/swq-ai-translation-pipeline.php';

	function pipeline( $method, ...$args ) {
		return ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, $method ) )->invoke( null, ...$args );
	}

	function prose( string $to ): array {
		return 'en' === $to
			? [ '以下是操作示例' => 'Here is an example.', '请按照以上说明操作' => 'Follow the instructions above.', '使用' => 'Use ', 'を使い' => 'See ' ]
			: [ '以下是操作示例' => '以下は操作例です。', '请按照以上说明操作' => '上記の手順に従ってください。', '使用' => '利用', 'を使い' => '確認' ];
	}

	function make_article( $kind, $text ) {
		if ( 'paragraph' === $kind ) { return "<!-- wp:paragraph -->\n<p>" . $text . "</p>\n<!-- /wp:paragraph -->"; }
		$attrs = serialize_block_attributes( [ 'language' => 'plaintext', 'code' => $text ] );
		return '<!-- wp:kevinbatdorf/code-block-pro ' . $attrs . ' --><pre>' . htmlspecialchars( $text ) . '</pre><!-- /wp:kevinbatdorf/code-block-pro -->';
	}

	function exercise( $name, $frag, $old, $new, $kind, $lang, $damage ) {
		$text = "以下是操作示例\n" . $frag . "\n请按照以上说明操作";
		$source = make_article( $kind, $text );
		$expected = strtr( $text, prose( $lang ) );
		Mock::$calls = Mock::$replacements = 0;
		Mock::$change = $damage ? [ $old, $new ] : [];
		$p = pipeline( 'protect_content', $source, false, $lang );
		$output = pipeline( 'with_translation_model', [ 'model_slug' => 'gpt-6.2-sol' ], static fn() =>
			pipeline( 'translate_full_content', $source, $lang, 'zh', '', 0, '', '' ) );
		// Check the client path independently even when the full-article path rejects.
		$client = pipeline( 'validate_client_content', $source, make_article( $kind, $damage ? str_replace( $old, $new, $expected ) : $expected ), $lang );
		$code = static fn( $v ) => is_wp_error( $v ) ? $v->get_error_code() : 'ok';
		$valid = null;
		$stage = 'unexpected_failure';
		if ( is_wp_error( $p ) && 0 === Mock::$calls && 'swq_url_source_boundary_ambiguous' === $code( $p ) && $code( $p ) === $code( $output ) ) {
			$stage = 'preflight_block';
		} elseif ( ! is_wp_error( $p ) && 1 === Mock::$calls ) {
			if ( is_wp_error( $output ) ) {
				if ( $damage && Mock::$replacements && in_array( $code( $output ), [ 'swq_openai_url_drift', 'swq_openai_markup_drift' ], true ) ) {
					$stage = 'rejected';
				}
			} else {
				$restored = 'paragraph' === $kind ? $output : pipeline( 'extract_plaintext_code_block_pro_text', $output );
				$exact = $restored === ( 'paragraph' === $kind ? make_article( $kind, $expected ) : $expected );
				$valid = pipeline( 'validate_client_content', $source, $output, $lang );
				$changed = str_replace( $old, $new, $expected );
				if ( true === $valid && ! $exact && $damage && Mock::$replacements
					&& $restored === ( 'paragraph' === $kind ? make_article( $kind, $changed ) : $changed ) ) {
					$stage = 'corrupt_output';
				} elseif ( $exact && ! str_contains( $p['payload'], $old ) && in_array( $frag, $p['map'], true )
					&& ! Mock::$replacements && ( true === $valid || 'swq_client_protected_content_drift' === $code( $valid ) ) ) {
					// A fixed line was invisible to the model. Report the independent client
					// decision separately (an English-only block can lose CJK anchors).
					$stage = 'isolated';
				} elseif ( true === $valid && $exact && ! $damage ) {
					$stage = 'intact';
				}
			}
		}
		$ok = $damage ? in_array( $stage, [ 'rejected', 'isolated', 'preflight_block' ], true ) && is_wp_error( $client )
			: ( 'intact' === $stage && true === $client ) || ( 'isolated' === $stage && $code( $client ) === $code( $valid ) );
		$reason = is_wp_error( $output ) ? ( $output->get_error_data()['history_diagnosis']['reason'] ?? null ) : null;
		if ( $damage && str_ends_with( $name, '-lf' ) && 'rejected' === $stage ) {
			$ok = $ok && 'swq_openai_url_drift' === $code( $client ) && 'technical_fragment' === $reason;
		}
		echo json_encode( [ $name, $kind, $lang, $damage, $stage, $code( $output ), $code( $client ), Mock::$calls, Mock::$replacements, $ok, null === $valid ? null : $code( $valid ), $reason ] ) . "\n";
		return $ok;
	}

	$cases = [
		'href-lf' => [ "href\n=\"/buy\"", '/buy', '/wrong' ],
		'srcset-lf' => [ "srcset\n  =\"/a.jpg 1x, /b.jpg 2x\"", '2x', '3x' ],
		'escaped-lf' => [ "&lt;a href\n=\"/buy\"&gt;", '/buy', '/wrong' ],
		'one-line' => [ "href=\"/buy\"", '/buy', '/wrong' ],
		'real-tag' => [ "<a href\n=\"/buy\">guide</a>", '/buy', '/wrong' ],
		'zh-adjacent' => [ '使用href="/buy"', '/buy', '/wrong' ],
		'ja-adjacent' => [ 'を使いhref="/buy"', '/buy', '/wrong' ],
	];
	$failures = 0;
	foreach ( $cases as $name => [ $frag, $old, $new ] ) {
		foreach ( [ 'paragraph', 'plaintext' ] as $kind ) {
			foreach ( [ 'en', 'ja' ] as $lang ) {
				foreach ( [ false, true ] as $damage ) {
					if ( ! exercise( $name, $frag, $old, $new, $kind, $lang, $damage ) ) { ++$failures; }
				}
			}
		}
	}
	// A split assignment keeps its exact source bytes and byte offset. The
	// join must not jump over a blank line, prose or a protected region.
	$literal = "srcset \r\n\t=\"/a.jpg 1x, /b.jpg 2x\"";
	$prefix = '导语 ';
	$inv = pipeline( 'url_inventory', $prefix . $literal );
	if ( [ $literal ] !== ( $inv['operands'] ?? [] ) || [ strlen( $prefix ) ] !== ( $inv['operand_offsets'] ?? [] ) ) {
		++$failures;
	}
	foreach ( [ "href\n\n", "href\nSWQSTRUCT000001END", "hrefSWQHTML000001END\n", "href\n请继续\n", "not_href\n" ] as $left ) {
		if ( ! empty( pipeline( 'url_inventory', $left . '="/buy"' )['operands'] ) ) { ++$failures; }
	}
	$broken = pipeline( 'url_inventory', "href\n=\"broken\n正文\"" );
	if ( 'example_boundary' !== ( $broken['issues'][0]['reason'] ?? '' ) ) { ++$failures; }
	// Check field attribution and redaction before any model call.
	$template = 'http://服务代号.命名空间:端口';
	foreach ( [
		[ $template, '无链接', 'title', 'invalid_authority' ],
		[ '标题', $template, 'content', 'invalid_authority' ],
		[ '标题', "href\n=\"/private\n后文\"", 'content', 'example_boundary' ],
	] as [ $title, $body, $field, $why ] ) {
		$check = pipeline( 'preflight_article', [
			'source_post_id' => 0, 'target_language' => 'ja', 'units' => [
				[ 'field' => 'title', 'id' => 'title', 'source' => $title ],
				[ 'field' => 'content', 'id' => 'content', 'source' => make_article( 'paragraph', $body ) ],
			],
		], true );
		if ( ! is_wp_error( $check ) || 'swq_url_source_boundary_ambiguous' !== $check->get_error_code() ) {
			++$failures;
			continue;
		}
		$message = $check->get_error_message();
		$location = 'title' === $field ? 'title' : '1 core/paragraph';
		if ( ! str_contains( $message, $why ) || ! str_contains( $message, $location )
			|| str_contains( $message, $template ) || str_contains( $message, '/private' ) ) { ++$failures; }
	}
	if ( $failures ) { fwrite( STDERR, "Failed checks: $failures\n" ); }
	exit( $failures ? 1 : 0 );
}
