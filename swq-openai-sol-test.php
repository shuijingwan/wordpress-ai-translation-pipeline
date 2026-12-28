<?php
declare( strict_types=1 );

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	const SOL_URL = 'https://openai-api.shuijingwanwq.com:8443/v1/chat/completions';
	const GLM_URL = 'https://open.bigmodel.cn/api/paas/v4/chat/completions';
	const DEEPSEEK_URL = 'https://api.deepseek.com/v1/chat/completions';
	$GLOBALS['test_filters'] = [];

	function add_filter( $tag, $callback, $priority = 10, $accepted = 1 ): void {
		$GLOBALS['test_filters'][ $tag ][ $priority ][] = [ $callback, $accepted ];
	}
	function remove_filter( $tag, $callback, $priority = 10 ): void {
		foreach ( $GLOBALS['test_filters'][ $tag ][ $priority ] ?? [] as $index => $entry ) {
			if ( $entry[0] === $callback ) {
				unset( $GLOBALS['test_filters'][ $tag ][ $priority ][ $index ] );
			}
		}
	}
	function apply_filters( $tag, $value, ...$args ) {
		$priorities = $GLOBALS['test_filters'][ $tag ] ?? [];
		ksort( $priorities );
		foreach ( $priorities as $entries ) {
			foreach ( $entries as [ $callback, $accepted ] ) {
				$value = $callback( ...array_slice( [ $value, ...$args ], 0, $accepted ) );
			}
		}
		return $value;
	}
	function add_action( ...$unused ): void {}
	function register_activation_hook( ...$unused ): void {}
	function wp_json_encode( $value, int $flags = 0 ) { return json_encode( $value, $flags ); }
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function sanitize_text_field( $value ): string {
		// Model WordPress's relevant save-time text sanitization, including
		// percent-encoded octets removed from title and meta values.
		$clean = trim( preg_replace( '/%[a-f0-9]{2}/i', '', strip_tags( (string) $value ) ) );
		return apply_filters( 'sanitize_text_field', $clean, $value );
	}
	function wp_slash( $value ) { return addslashes( $value ); }
	function wp_unslash( $value ) { return stripslashes( $value ); }
	function get_post_type( $id ) { return 'post'; }
	function has_filter( $tag ) { return ! empty( $GLOBALS['test_filters'][ $tag ] ); }
	function sanitize_meta( $key, $value, $type, $subtype ) {
		return apply_filters( 'sanitize_post_meta_' . $key, $value, $key, $type, $subtype );
	}
	function sanitize_key( $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $value ) ); }
	function absint( $value ): int { return abs( (int) $value ); }
	function __( $text, $domain = null ): string { return (string) $text; }
	function wp_strip_all_tags( $text ): string { return strip_tags( $text ); }
	function get_option( $name, $default = false ) { return 'slytranslate_model_slug' === $name ? 'glm-5.3' : $default; }
	function get_post_status( $id ): string { return 'publish'; }
	function current_user_can( ...$unused ): bool { return true; }
	function get_post_field( ...$unused ): string { return ''; }
	function shortcode_exists( string $tag ): bool { return 'gallery' === $tag; }
	function wp_ai_client_prompt( string $prompt ): OfflineSolBuilder { return new OfflineSolBuilder( $prompt ); }

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string { return $this->code; }
		public function get_error_message(): string { return $this->message; }
		public function get_error_codes(): array { return [ $this->code ]; }
		public function get_error_messages( $code = '' ): array { return [ $this->message ]; }
		public function get_error_data( $code = '' ) { return $this->data; }
		public function add_data( $data, $code = '' ): void { $this->data = $data; }
	}

	// Top-level Gutenberg AST fixture, as in the existing Paragraph Run tests.
	function parse_blocks( string $content ): array {
		preg_match_all( '~<!--\s+wp:([A-Za-z0-9_/-]+)(?:\s+(\{.*?\}))?\s+-->(.*?)<!--\s+/wp:\1\s+-->~su', $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE );
		$blocks = [];
		$cursor = 0;
		foreach ( $matches as $match ) {
			$offset = $match[0][1];
			if ( $offset > $cursor ) {
				$blocks[] = [ 'blockName' => null, 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => substr( $content, $cursor, $offset - $cursor ) ];
			}
			$name = str_contains( $match[1][0], '/' ) ? $match[1][0] : 'core/' . $match[1][0];
			$blocks[] = [
				'blockName' => $name,
				'attrs' => '' === ( $match[2][0] ?? '' ) ? [] : json_decode( $match[2][0], true ),
				'innerBlocks' => [],
				'innerHTML' => $match[3][0],
			];
			$cursor = $offset + strlen( $match[0][0] );
		}
		if ( $cursor < strlen( $content ) ) {
			$blocks[] = [ 'blockName' => null, 'attrs' => [], 'innerBlocks' => [], 'innerHTML' => substr( $content, $cursor ) ];
		}
		return $blocks;
	}

	function check_sol( bool $condition, string $name ): void {
		if ( ! $condition ) { fwrite( STDERR, "FAIL: $name\n" ); exit( 1 ); }
		echo "PASS: $name\n";
	}
	function invoke_sol( string $method, ...$args ) {
		return ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, $method ) )->invoke( null, ...$args );
	}
	function sol_args( string $model = 'gpt-6.2-sol', string $text = 'Translate this.' ): array {
		return [
			'method' => 'POST', 'timeout' => 30, 'redirection' => 5,
			'body' => json_encode( [
				'model' => $model, 'messages' => [ [ 'role' => 'user', 'content' => $text ] ],
				'max_tokens' => 131072, 'max_completion_tokens' => 999999, 'thinking' => [ 'type' => 'disabled' ],
				'reasoning_effort' => 'none', 'chat_template_kwargs' => [ 'enable_thinking' => false ],
				'do_sample' => true, 'temperature' => 0, 'top_p' => 0.9, 'logprobs' => true, 'top_logprobs' => 3,
				'frequency_penalty' => 0, 'presence_penalty' => 0, 'stream' => true, 'stream_options' => [ 'include_usage' => true ],
				'n' => 2, 'tools' => [ [ 'type' => 'function' ] ], 'web_search_options' => [], 'response_format' => [ 'type' => 'json_object' ],
			] ),
		];
	}
	function sol_response( $content = 'Final translation.', $finish = 'stop', $model = 'gpt-6.2-sol', $refusal = null, int $tokens = 100, int $status = 200 ): array {
		return [
			'response' => [ 'code' => $status ],
			'body' => json_encode( [
				'object' => 'chat.completion', 'model' => $model,
				'choices' => [ [ 'index' => 0, 'finish_reason' => $finish, 'message' => [
					'role' => 'assistant', 'content' => $content, 'refusal' => $refusal,
					'reasoning_content' => 'Thinking is never a translation.',
				] ] ],
				'usage' => [ 'completion_tokens' => $tokens ],
			] ),
		];
	}

	/**
	 * Offline AI Client boundary. The actual SlyTranslate runtime builds prompts,
	 * sets model preference and installs/removes its real request/response filters.
	 */
	final class OfflineSolBuilder {
		public static string $mode = 'success';
		public static array $sent = [];
		public static array $blocked = [];
		public static int $calls = 0;
		private string $model = '';
		private int $budget = 0;
		private float $temperature = 0;
		public function __construct( private string $prompt ) {}
		public function using_model_preference( string $model ): self { $this->model = $model; return $this; }
		public function using_temperature( float $temperature ): self { $this->temperature = $temperature; return $this; }
		public function using_max_tokens( int $budget ): self { $this->budget = $budget; return $this; }

		public function generate_text() {
			self::$calls++;
			check_sol( 'gpt-6.2-sol' === $this->model || 'glm-5.3' === $this->model, 'runtime passes selected model slug to AI Client' );
			if ( ! preg_match( '~\n\nZH:\n\n(.*?)\n\nEN:$~s', $this->prompt, $matches ) ) {
				throw new RuntimeException( 'Expected actual SlyTranslate bilingual prompt frame.' );
			}
			$source = $matches[1];
			$is_body = str_contains( $source, 'SWQTRANSLATIONTAILGUARDEND' );
			$mode = $is_body ? self::$mode : ( str_starts_with( self::$mode, 'field-' ) ? substr( self::$mode, 6 ) : 'success' );
			$url = 'glm-5.3' === $this->model ? GLM_URL : SOL_URL;
			if ( 'success' === $mode && $is_body ) {
				$models_url = str_replace( 'chat/completions', 'models', $url );
				check_sol( false === apply_filters( 'pre_http_request', false, [ 'method' => 'GET' ], $models_url ), 'model discovery is not counted as article generation' );
			}
			$body = [
				'model' => $this->model, 'messages' => [ [ 'role' => 'user', 'content' => $this->prompt ] ],
				'max_tokens' => $this->budget, 'temperature' => $this->temperature,
			];
			$args = [ 'method' => 'POST', 'timeout' => 30, 'redirection' => 5, 'body' => json_encode( $body ) ];

			// Fixture models a canonical connector trying another provider first.
			if ( in_array( $mode, [ 'wrong-provider-first', 'wrong-protocol-first', 'wrong-port-first', 'glm-first' ], true ) ) {
				$wrong_url = match ( $mode ) {
					'wrong-protocol-first' => 'https://api.anthropic.com/v1/messages',
					'wrong-port-first' => str_replace( ':8443', '', SOL_URL ),
					'glm-first' => GLM_URL,
					default => DEEPSEEK_URL,
				};
				$this->attempt( $args, $wrong_url, 'success', $source, $is_body );
				return $this->attempt( $args, $url, 'success', $source, $is_body );
			}
			if ( 'wrong-model' === $mode ) {
				$body['model'] = 'deepseek-chat';
				$args['body'] = json_encode( $body );
			}
			if ( 'cache-only' === $mode ) {
				return 'Cached translation never came from HTTP.';
			}

			$result = $this->attempt( $args, $url, $mode, $source, $is_body );
			if ( 'retry' === $mode || 'fallback-after-error' === $mode ) {
				return $this->attempt( $args, DEEPSEEK_URL, 'success', $source, $is_body );
			}
			if ( 'retry-same' === $mode ) {
				return $this->attempt( $args, $url, 'success', $source, $is_body );
			}
			if ( 'ignored-fallback' === $mode ) {
				$this->attempt( $args, DEEPSEEK_URL, 'success', $source, $is_body );
			}
			if ( 'changed-after-response' === $mode ) {
				return 'Unverified replacement text.';
			}
			return $result;
		}

		private function attempt( array $args, string $url, string $mode, string $source, bool $is_body ) {
			$args = apply_filters( 'http_request_args', $args, $url );
			if ( 'late-tamper' === $mode ) {
				$body = json_decode( $args['body'], true );
				$body['temperature'] = 0.2;
				$args['body'] = json_encode( $body );
			}
			$preempt = apply_filters( 'pre_http_request', 'preempted' === $mode ? sol_response() : false, $args, $url );
			if ( false !== $preempt ) {
				self::$blocked[] = [ $url, $preempt ];
				return $preempt;
			}
			self::$sent[] = [ 'url' => $url, 'body' => json_decode( $args['body'], true ), 'is_body' => $is_body ];
			if ( 'timeout' === $mode || 'fallback-after-error' === $mode ) {
				return new WP_Error( 'http_request_failed', 'Offline timeout' );
			}

			$content = strtr( $source, [
				'技术文章' => 'Technical article', '文章摘要' => 'Article summary', '访问链接' => 'Visit the link',
				'普通段落' => 'Ordinary paragraph', '中文说明' => 'English description', '示例图片' => 'Example image',
			] );
			if ( $is_body ) {
				$content = str_replace( "</p>\n<p>Ordinary paragraph", ' Ordinary paragraph', $content );
			}
			switch ( $mode ) {
				case 'duplicate-token':
					$content = str_replace( 'SWQTRANSLATIONTAILGUARDEND', 'SWQBLOCK000001END SWQTRANSLATIONTAILGUARDEND', $content );
					break;
				case 'damaged-token':
					$content = str_replace( 'SWQINLINE000001END', 'SWQINLINE999999END', $content );
					break;
				case 'missing-tail':
					$content = str_replace( 'SWQTRANSLATIONTAILGUARDEND', '', $content );
					break;
				case 'misplaced-tail':
					$content .= 'Extra text after the tail.';
					break;
				case 'markup':
					$content = str_replace( [ '<h2>', '</h2>' ], [ '<h3>', '</h3>' ], $content );
					break;
				case 'invalid-paragraph':
					$content = str_replace( 'Ordinary paragraph', '<ul><li>Ordinary paragraph</li></ul>', $content );
					break;
				case 'shortcode':
					$content = str_replace( 'ids="1,2"', 'ids="3,4"', $content );
					break;
				case 'url-injection':
					$content = $is_body ? str_replace( 'ref=affiliate', 'ref=affiliate&amp;utm_source=chatgpt.com', $content ) : preg_replace( '/SWQURL\d{6}END/', 'https://example.test/docs?ref=affiliate&amp;utm_source=chatgpt.com', $content, 1 );
					break;
				case 'url-removal':
					$content = str_replace( '?ref=affiliate&amp;utm_source=existing', '', $content );
					break;
				case 'plaintext-url':
					$content = preg_replace( '/(SWQPLAINSTART\d{6}END[^<]*?)SWQURL\d{6}END/s', '$1https://example.test/plain?tag=other', $content, 1 );
					break;
				case 'visible-url':
					$content = preg_replace( '/SWQURL\d{6}END/', 'https://example.test/visible?tag=other', $content, 1 );
					break;
				case 'reasoning-only':
					$content = '';
					break;
			}
			$response = sol_response(
				'' === $content ? null : '<slytranslate-output>' . $content . '</slytranslate-output>',
				'length' === $mode ? 'length' : ( 'content-filter' === $mode ? 'content_filter' : 'stop' ),
				'response-model' === $mode ? 'glm-5.3' : $this->model,
				'refusal' === $mode ? 'I cannot translate.' : null,
				'budget-exhausted' === $mode ? json_decode( $args['body'], true )['max_completion_tokens'] : 100,
				'http-error' === $mode ? 503 : ( 'http-429' === $mode ? 429 : 200 )
			);
			if ( 'malformed' === $mode ) {
				$response['body'] = '{broken';
			}
			$response = apply_filters( 'http_response', $response, $args, $url );
			return is_wp_error( $response ) ? $response : json_decode( $response['body'], true )['choices'][0]['message']['content'];
		}
	}
}

namespace SlyTranslate {
	// Only database-dependent preparation and apply are replaced with fixtures.
	class ClientTranslationWorkflowService {
		public static array $units = [];
		public static array $applied = [];
		public static int $prepare_count = 0;
		public static int $existing = 0;
		public static function prepare_single( $input ) {
			self::$prepare_count++;
			return [
				'source_post_id' => $input['source_post_id'], 'source_language' => 'zh', 'target_language' => 'en',
				'existing_translation_id' => self::$existing, 'overwrite' => $input['overwrite'],
				'source_hash' => 'fixture-source-hash', 'units' => self::$units,
			];
		}
		public static function apply_single( $input ) {
			foreach ( $input['translations'] as $unit ) {
				$id = $unit['id'];
				if ( 'title' === $id ) {
					$input['saved'][ $id ] = sanitize_text_field( $unit['translated'] );
				} elseif ( str_starts_with( $id, 'meta:' ) ) {
					$input['saved'][ $id ] = sanitize_meta( substr( $id, 5 ), wp_unslash( sanitize_text_field( $unit['translated'] ) ), 'post', 'post' );
				}
			}
			self::$applied[] = $input;
			return new \WP_Error( 'offline_apply_checkpoint', 'Validated package captured before any database operation.' );
		}
	}
	class TranslationProgressTracker {
		public static function clear_progress( $post_id ): void {}
		public static function clear_cancelled(): void {}
		public static function is_cancelled(): bool { return false; }
		public static function initialize_context( ...$unused ): void {}
		public static function register_phase_units( ...$unused ): void {}
		public static function mark_phase( ...$unused ): void {}
		public static function advance_units( ...$unused ): void {}
		public static function complete_phase( ...$unused ): void {}
		public static function set_progress( ...$unused ): void {}
	}
}

namespace {
	require __DIR__ . '/sources/slytranslate-installed/slytranslate.php';
	require __DIR__ . '/swq-ai-translation-pipeline.php';

	function run_sol_job( string $model = 'gpt-6.2-sol', bool $translate_title = true ) {

		OfflineSolBuilder::$sent = OfflineSolBuilder::$blocked = SlyTranslate\ClientTranslationWorkflowService::$applied = [];
		OfflineSolBuilder::$calls = 0;
		return SWQ_AI_Translation_Pipeline::translate_article( [ 'model_slug' => $model, 'post_id' => 123, 'target_language' => 'en', 'translate_title' => $translate_title ] );
	}

	// Parameter compatibility and isolation.
	$args = apply_filters( 'http_request_args', sol_args(), SOL_URL );
	$body = json_decode( $args['body'], true );
	check_sol( [ 'model', 'messages', 'reasoning_effort', 'max_completion_tokens', 'stream' ] === array_keys( $body ), 'only supported text completion parameters remain' );
	check_sol( 'gpt-6.2-sol' === $body['model'] && 'xhigh' === $body['reasoning_effort'] && false === $body['stream'], 'Sol Extra High uses exact model and nonstreaming response' );
	check_sol( 128000 === $body['max_completion_tokens'] && 600 === $args['timeout'] && 0 === $args['redirection'], 'Sol allows full shared reasoning/output budget and no redirects' );
	$long = sol_args( 'gpt-6.2-sol', str_repeat( '文', 150000 ) );
	$long['timeout'] = 900;
	$long['body'] = json_decode( $long['body'], true );
	$long = apply_filters( 'http_request_args', $long, SOL_URL );
	check_sol( 128000 === json_decode( $long['body'], true )['max_completion_tokens'] && 900 === $long['timeout'], 'Sol never exceeds official 128000 limit and preserves longer timeout' );

	foreach ( [
		[ 'gpt-6.2-sol-preview', SOL_URL ], [ 'gpt-6.2-astra', SOL_URL ], [ 'deepseek-chat', SOL_URL ],
		[ 'glm-5.3', SOL_URL ], [ 'gpt-6.2-sol', GLM_URL ], [ 'gpt-6.2-sol', DEEPSEEK_URL ],
		[ 'gpt-6.2-sol', str_replace( ':8443', '', SOL_URL ) ], [ 'gpt-6.2-sol', str_replace( 'https:', 'http:', SOL_URL ) ],
		[ 'gpt-6.2-sol', SOL_URL . '?x=1' ], [ 'gpt-6.2-sol', str_replace( 'chat/completions', 'models', SOL_URL ) ],
	] as [ $model, $url ] ) {
		$original = sol_args( $model );
		check_sol( $original === apply_filters( 'http_request_args', $original, $url ), "$model / $url untouched" );
		$response = sol_response( '', 'length' );
		check_sol( $response === apply_filters( 'http_response', $response, $original, $url ), 'unrelated response untouched' );
	}
	$get = sol_args();
	$get['method'] = 'GET';
	check_sol( $get === apply_filters( 'http_request_args', $get, SOL_URL ), 'GET untouched' );
	check_sol( is_wp_error( run_sol_job( 'gpt-6.2-sol-preview' ) ), 'other explicit models enter shared workflow; empty fixture fails before generation' );

	foreach ( [
		'truncated' => sol_response( 'Partial', 'length' ),
		'filtered' => sol_response( 'Partial', 'content_filter' ),
		'tool call' => sol_response( 'Partial', 'tool_calls' ),
		'missing finish' => sol_response( 'Partial', null ),
		'wrong model' => sol_response( 'Final', 'stop', 'deepseek-chat' ),
		'missing model' => sol_response( 'Final', 'stop', null ),
		'explicit refusal with content' => sol_response( 'Partial', 'stop', 'gpt-6.2-sol', 'Refused.' ),
		'reasoning only' => sol_response( null ),
		'blank' => sol_response( '  ' ),
		'non-string content' => sol_response( [ 'text' => 'Final' ] ),
		'exhausted budget' => sol_response( 'Partial', 'stop', 'gpt-6.2-sol', null, $body['max_completion_tokens'] ),
		'HTTP 503' => sol_response( 'Final', 'stop', 'gpt-6.2-sol', null, 100, 503 ),
		'malformed JSON' => [ 'response' => [ 'code' => 200 ], 'body' => '{' ],
		'error in 200' => [ 'response' => [ 'code' => 200 ], 'body' => '{"error":{"message":"failure"}}' ],
	] as $name => $response ) {
		check_sol( is_wp_error( apply_filters( 'http_response', $response, $args, SOL_URL ) ), "$name rejected" );
	}
	$response = sol_response();
	check_sol( $response === apply_filters( 'http_response', $response, $args, SOL_URL ), 'complete Sol response accepted unchanged' );
	foreach ( [
		'multiple choices' => static function ( array &$json ): void { $json['choices'][] = $json['choices'][0]; },
		'invalid object' => static function ( array &$json ): void { $json['object'] = 'chat.completion.chunk'; },
		'invalid role' => static function ( array &$json ): void { $json['choices'][0]['message']['role'] = 'tool'; },
		'invalid index' => static function ( array &$json ): void { $json['choices'][0]['index'] = 1; },
		'invalid usage' => static function ( array &$json ): void { $json['usage']['completion_tokens'] = -1; },
		'tool payload with stop' => static function ( array &$json ): void { $json['choices'][0]['message']['tool_calls'] = [ [ 'type' => 'function' ] ]; },
		'error payload with choice' => static function ( array &$json ): void { $json['error'] = [ 'message' => 'failure' ]; },
	] as $name => $mutate ) {
		$invalid = $response;
		$json = json_decode( $response['body'], true );
		$mutate( $json );
		$invalid['body'] = json_encode( $json );
		check_sol( is_wp_error( apply_filters( 'http_response', $invalid, $args, SOL_URL ) ), "$name rejected" );
	}
	$timeout = new WP_Error( 'http_request_failed', 'Offline timeout' );
	check_sol( $timeout === apply_filters( 'http_response', $timeout, $args, SOL_URL ), 'transport error preserved' );

	$source = '<!-- wp:heading --><h2>技术文章</h2><!-- /wp:heading -->'
		. "\n\n<!-- wp:paragraph --><p>访问链接 <a href=\"https://example.test/docs?ref=affiliate&amp;utm_source=existing\">Documentation</a> <code>wp_remote_post()</code></p><!-- /wp:paragraph -->"
		. "\n\n<!-- wp:paragraph --><p>普通段落 with https://example.test/visible?tag=original</p><!-- /wp:paragraph -->"
		. "\n\n<!-- wp:preformatted --><pre class=\"wp-block-preformatted\">中文说明\nhttps://example.test/plain?tag=original</pre><!-- /wp:preformatted -->"
		. "\n\n<!-- wp:image --><figure><img src=\"https://example.test/image.png?size=large\" alt=\"示例图片\" class=\"wp-image-42\" /></figure><!-- /wp:image -->"
		. "\n\n<!-- wp:shortcode -->[gallery ids=\"1,2\"]<!-- /wp:shortcode -->"
		. "\n\n<!-- wp:code --><pre><code>curl --retry 0 https://example.test/code?tag=keep</code></pre><!-- /wp:code -->"
		. "\n\n" . str_repeat( '<p>Technical documentation preserves commands and links.</p>', 1900 );
	SlyTranslate\ClientTranslationWorkflowService::$units = [
		[ 'id' => 'content', 'field' => 'content', 'source' => $source ],
		[ 'id' => 'title', 'field' => 'title', 'source' => '技术文章' ],
		[ 'id' => 'excerpt', 'field' => 'excerpt', 'source' => '文章摘要' ],
	];
	$protected = invoke_sol( 'protect_content', $source );
	check_sol( is_array( $protected ) && 1 === count( $protected['paragraph_runs'] ) && 1 === count( $protected['plain_regions'] ) && 1 === count( $protected['alt_regions'] ), 'fixture exercises Paragraph Run, Plaintext and image alt' );

	foreach ( [
		'wrong-provider-first' => 'swq_full_article_second_request_blocked',
		'wrong-protocol-first' => 'swq_full_article_second_request_blocked',
		'wrong-port-first' => 'swq_full_article_second_request_blocked',
		'glm-first' => 'swq_full_article_second_request_blocked',
		'wrong-model' => 'swq_full_article_request_model_mismatch',
		'late-tamper' => 'swq_openai_request_invalid',
		'preempted' => 'swq_openai_request_preempted',
		'cache-only' => 'swq_openai_unverified_translation',
		'retry' => 'swq_full_article_second_request_blocked',
		'retry-same' => 'swq_full_article_second_request_blocked',
		'fallback-after-error' => 'swq_full_article_second_request_blocked',
		'ignored-fallback' => 'swq_openai_unverified_translation',
		'changed-after-response' => 'swq_openai_unverified_translation',
		'response-model' => 'swq_openai_response_model_mismatch',
		'reasoning-only' => 'swq_openai_final_content_missing',
		'refusal' => 'swq_openai_refusal',
		'length' => 'swq_openai_output_truncated',
		'content-filter' => 'swq_openai_response_incomplete',
		'budget-exhausted' => 'swq_openai_output_truncated',
		'timeout' => 'http_request_failed',
		'http-error' => 'swq_openai_http_error',
		'http-429' => 'translation_provider_rate_limited',
		'malformed' => 'swq_openai_response_invalid',
		'missing-tail' => 'swq_openai_tail_guard_invalid',
		'misplaced-tail' => 'swq_openai_tail_guard_invalid',
		'duplicate-token' => 'swq_full_article_token_validation_failed',
		'damaged-token' => 'swq_full_article_token_validation_failed',
		'markup' => 'swq_openai_markup_drift',
		'invalid-paragraph' => 'swq_full_article_paragraph_run_block_element',
		'shortcode' => 'swq_openai_markup_drift',
		'url-injection' => 'swq_openai_url_drift',
		'url-removal' => 'swq_openai_url_drift',
		'plaintext-url' => 'swq_openai_url_drift',
		'visible-url' => 'swq_openai_url_drift',
		'field-wrong-provider-first' => 'swq_field_translation_failed',
		'field-refusal' => 'swq_field_translation_failed',
		'field-response-model' => 'swq_field_translation_failed',
		'field-cache-only' => 'swq_field_translation_failed',
		'success' => 'offline_apply_checkpoint',
	] as $mode => $expected_error ) {
		OfflineSolBuilder::$mode = $mode;
		$result = run_sol_job();
		$applied = SlyTranslate\ClientTranslationWorkflowService::$applied;
		$body_requests = array_values( array_filter( OfflineSolBuilder::$sent, static fn( array $request ): bool => $request['is_body'] ) );
		$error_code = is_wp_error( $result ) ? $result->get_error_code() : 'unexpected success';
		check_sol( $expected_error === $error_code, "$mode returns expected error or offline checkpoint ($error_code)" );
		if ( in_array( $mode, [ 'url-injection', 'url-removal' ], true ) ) {
			check_sol( 'link_attribute' === ( $result->get_error_data()['history_diagnosis']['reason'] ?? '' ), "$mode identifies real link attribute damage before generic markup drift" );
		}
		$blocked_before_send = str_starts_with( $mode, 'field-' ) || in_array( $mode, [
			'wrong-provider-first', 'wrong-protocol-first', 'wrong-port-first', 'glm-first', 'wrong-model', 'late-tamper', 'preempted', 'cache-only',
		], true );
		check_sol( ( $blocked_before_send ? 0 : 1 ) === count( $body_requests ), "$mode sends the expected zero or one article completion" );
		check_sol( [] === array_filter( OfflineSolBuilder::$sent, static fn( array $request ): bool => SOL_URL !== $request['url'] || 'gpt-6.2-sol' !== $request['body']['model'] ), "$mode never sends a mismatched provider/model" );
		if ( 'success' === $mode ) {
			check_sol( 'offline_apply_checkpoint' === $error_code && 1 === count( $applied ), 'fully validated Sol article reaches apply' );
			check_sol( 3 === count( OfflineSolBuilder::$sent ) && 1 === count( $body_requests ), 'title/excerpt are independent requests and the long article has exactly one request' );
			$package = array_column( $applied[0]['translations'], 'translated', 'id' );
			check_sol( 'Technical article' === $package['title'] && 'Article summary' === $package['excerpt'], 'title and excerpt translated by the selected model' );
			check_sol( 'draft' === $applied[0]['post_status'] && 'fixture-source-hash' === $applied[0]['source_hash'], 'draft and stale-source policies preserved' );
			$expected = strtr( $source, [
				'技术文章' => 'Technical article', '访问链接' => 'Visit the link', '普通段落' => 'Ordinary paragraph',
				'中文说明' => 'English description', '示例图片' => 'Example image',
			] );
			$expected = str_replace( '</p><!-- /wp:paragraph -->' . "\n\n" . '<!-- wp:paragraph --><p>Ordinary paragraph', ' Ordinary paragraph', $expected );
			$expected = str_replace( '<!-- wp:paragraph --><p>', "<!-- wp:paragraph -->\n<p>", $expected );
			$expected = str_replace( '</p><!-- /wp:paragraph -->', "</p>\n<!-- /wp:paragraph -->", $expected );
			check_sol( $expected === $package['content'], 'complete body restored with exact code, links, affiliate parameters, shortcode, Plaintext, alt and paragraph reflow' );
			check_sol( ! preg_match( '/SWQ[A-Z]+\d*END/', $package['content'] ) && str_contains( $body_requests[0]['body']['messages'][0]['content'], 'SWQPARARUNSTART' ), 'actual prompt uses protected payload and no internal tokens reach apply' );
			check_sol( 128000 === $body_requests[0]['body']['max_completion_tokens'] && 'xhigh' === $body_requests[0]['body']['reasoning_effort'], 'real runtime path tunes whole article budget and reasoning effort' );
		} else {
			check_sol( [] === $applied, "$mode never reaches apply" );
			if ( str_starts_with( $mode, 'field-' ) ) {
				check_sol( [] === $body_requests, "$mode fails before sending the body" );
			}
			if ( in_array( $mode, [ 'wrong-provider-first', 'wrong-protocol-first', 'wrong-port-first', 'glm-first', 'field-wrong-provider-first' ], true ) ) {
				check_sol( 'swq_full_article_request_provider_mismatch' === OfflineSolBuilder::$blocked[0][1]->get_error_code(), "$mode blocks the wrong provider before its first send" );
			}
		}
		check_sol( false === ( new ReflectionProperty( SWQ_AI_Translation_Pipeline::class, 'state' ) )->getValue()['active']
			&& 'glm-5.3' === SlyTranslate\TranslationRuntime::get_requested_model_slug(), "$mode restores job and runtime state" );
	}

	// Direct URL guard coverage for original tracking parameters and relative links.
	foreach ( [
		[ '<a href="/redirect?ref=1&amp;utm_source=chatgpt.com">中文</a>', '<a href="/redirect?ref=1&amp;utm_source=chatgpt.com">English</a>', true ],
		[ 'https://example.test/?ref=1&ref=2', 'https://example.test/?ref=2&ref=1', false ],
		[ '[中文](/go?tag=1)', '[English](/go?tag=2)', false ],
		[ 'Visit https://example.test/?tag=1', 'Visit https://example.test/?tag=1 and https://example.test/?x=2', false ],
		[ 'https://example.test/a https://example.test/a', 'https://example.test/a', false ],
		[ 'example.test/path?ref=1', 'example.test/path?ref=2', false ],
		[ '/redirect?tag=1', '/redirect?tag=2', false ],
		[ 'docs?tag=1', 'docs?tag=2', false ],
		[ '[中文](docs(example)?tag=1)', '[English](docs(example)?tag=2)', false ],
	] as [ $original, $translated, $valid ] ) {
		check_sol( $valid === ( true === invoke_sol( 'validate_exact_urls', $original, $translated ) ), 'exact URL signature checks duplicates, query order, relative links and existing utm' );
	}

	// The Code Block Pro renderer regenerates several serialized copies of its
	// logical Plaintext. A newly generated codeHTML copy is not an injected URL.
	$units = SlyTranslate\ClientTranslationWorkflowService::$units;
	$code_text = "中文说明\nhttps://example.test/code-pro?ref=affiliate&tag=123";
	$machine_text = 'https://example.test/machine?tag=keep';
	$code_block = static function ( string $code, string $code_html ): string {
		$attributes = json_encode(
			[ 'language' => 'plaintext', 'code' => $code, 'codeHTML' => $code_html, 'theme' => 'light-plus' ],
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		return '<!-- wp:kevinbatdorf/code-block-pro ' . $attributes . ' -->'
			. '<pre class="shiki"><code>' . htmlspecialchars( $code, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . '</code></pre>'
			. '<!-- /wp:kevinbatdorf/code-block-pro -->';
	};
	$machine = $code_block( $machine_text, '' );
	SlyTranslate\ClientTranslationWorkflowService::$units = [
		[ 'id' => 'content', 'field' => 'content', 'source' => '<!-- wp:heading --><h2>技术文章</h2><!-- /wp:heading -->' . "\n\n" . $code_block( $code_text, '' ) . "\n\n" . $machine ],
	];
	OfflineSolBuilder::$mode = 'success';
	$result = run_sol_job();
	check_sol( 'offline_apply_checkpoint' === $result->get_error_code(), 'translatable Code Block Pro Plaintext with a query string reaches apply' );
	$restored_code = SlyTranslate\ClientTranslationWorkflowService::$applied[0]['translations'][0]['translated'];
	check_sol( "English description\nhttps://example.test/code-pro?ref=affiliate&tag=123" === invoke_sol( 'extract_plaintext_code_block_pro_text', $restored_code )
		&& str_contains( $restored_code, 'https://example.test/code-pro?ref=affiliate&amp;tag=123' )
		&& str_contains( $restored_code, $machine ), 'logical and rendered URLs are preserved while machine-only Plaintext is restored byte-for-byte' );
	SlyTranslate\ClientTranslationWorkflowService::$units = $units;

	OfflineSolBuilder::$mode = 'success';
	SlyTranslate\ClientTranslationWorkflowService::$existing = 456;
	$result = run_sol_job( ' GPT-6.2-SOL ', false );
	$applied = SlyTranslate\ClientTranslationWorkflowService::$applied;
	check_sol( 'offline_apply_checkpoint' === $result->get_error_code() && 'publish' === $applied[0]['post_status'], 'overwrite preserves existing post status' );
	check_sol( '技术文章' === array_column( $applied[0]['translations'], 'translated', 'id' )['title'] && 2 === count( OfflineSolBuilder::$sent ), 'disabled title translation preserves title and avoids a request' );
	SlyTranslate\ClientTranslationWorkflowService::$units[2]['source'] .= ' https://example.test/docs?ref=affiliate&amp;utm_source=existing';
	OfflineSolBuilder::$mode = 'field-url-injection';
	$result = run_sol_job();
	check_sol( 'swq_field_translation_failed' === $result->get_error_code() && str_contains( $result->get_error_message(), 'swq_openai_url_drift' )
		&& [] === SlyTranslate\ClientTranslationWorkflowService::$applied, 'independent excerpt rejects a changed URL before apply' );
	SlyTranslate\ClientTranslationWorkflowService::$units[2]['source'] = '文章摘要';
	OfflineSolBuilder::$mode = 'success';
	SlyTranslate\ClientTranslationWorkflowService::$units[1]['source'] .= ' https://example.test/?tag=a%2Fb';
	foreach ( [ true, false ] as $translate_title ) {
		$result = run_sol_job( 'gpt-6.2-sol', $translate_title );
		$saved = SlyTranslate\ClientTranslationWorkflowService::$applied[0]['saved']['title'] ?? '';
		check_sol( 'offline_apply_checkpoint' === $result->get_error_code() && str_ends_with( $saved, ' https://example.test/?tag=a%2Fb' ),
			'encoded URLs survive native title cleaning with and without translation' );
	}
	$drift = static fn( $text ) => str_replace( '%2F', '/', $text );
	add_filter( 'sanitize_text_field', $drift );
	try {
		$result = run_sol_job();
		check_sol( 'swq_field_translation_failed' === $result->get_error_code() && str_contains( $result->get_error_message(), 'swq_openai_url_drift' )
			&& [] === SlyTranslate\ClientTranslationWorkflowService::$applied
			&& [] === array_filter( OfflineSolBuilder::$sent, static fn( array $request ): bool => $request['is_body'] ), 'a sanitizer changing a URL still blocks before the body request and apply' );
	} finally {
		remove_filter( 'sanitize_text_field', $drift );
	}
	SlyTranslate\ClientTranslationWorkflowService::$units[1]['source'] = '技术文章';
	SlyTranslate\ClientTranslationWorkflowService::$units[] = [ 'id' => 'meta:description', 'field' => 'meta', 'source' => '文章摘要 https://example.test/?tag=a%2Fb' ];
	$result = run_sol_job();
	$saved = SlyTranslate\ClientTranslationWorkflowService::$applied[0]['saved']['meta:description'] ?? '';
	check_sol( 'offline_apply_checkpoint' === $result->get_error_code() && str_ends_with( $saved, ' https://example.test/?tag=a%2Fb' ), 'encoded string meta survives native cleaning' );
	array_pop( SlyTranslate\ClientTranslationWorkflowService::$units );
	$result = run_sol_job( 'glm-5.3' );
	$glm_requests = OfflineSolBuilder::$sent;
	check_sol( 'offline_apply_checkpoint' === $result->get_error_code() && 3 === count( $glm_requests )
		&& [] === array_filter( $glm_requests, static fn( array $request ): bool => GLM_URL !== $request['url'] || 'glm-5.3' !== $request['body']['model'] ),
		'GLM still processes both independent fields and one article after OpenAI jobs' );
	check_sol( 65536 === $glm_requests[0]['body']['max_tokens'] && 131072 === $glm_requests[2]['body']['max_tokens']
		&& [ 'type' => 'enabled' ] === $glm_requests[2]['body']['thinking'] && false === $glm_requests[2]['body']['do_sample']
		&& ! isset( $glm_requests[2]['body']['max_completion_tokens'] ), 'mixed-model process retains GLM-specific budget and tuning' );
	SlyTranslate\ClientTranslationWorkflowService::$units[] = [ 'id' => 'other-content', 'field' => 'content', 'source' => 'Other content' ];
	$result = run_sol_job();
	check_sol( 'swq_full_article_content_unit_count_invalid' === $result->get_error_code() && [] === OfflineSolBuilder::$sent, 'multiple article units fail before any generation' );

	echo "ALL OPENAI SOL TESTS PASSED\n";
}
