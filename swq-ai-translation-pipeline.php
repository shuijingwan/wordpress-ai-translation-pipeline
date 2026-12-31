<?php
/**
 * Plugin Name: SWQ AI Translation Pipeline
 * Description: Multi-provider full-article translation pipeline for SlyTranslate, supporting GLM-5.3 and GPT-6.2 Sol Extra High with protected content, validation, exact post-content persistence, and Polylang media synchronization.
 * Version: 2026.12.31.5
 */

defined( 'ABSPATH' ) || exit;

// SlyTranslate detects native WP-Cron scheduling using DISABLE_WP_CRON.
// Sites with a dedicated CLI runner may disable browser spawning independently.
if ( defined( 'SWQ_EXTERNAL_CRON_ONLY' ) && SWQ_EXTERNAL_CRON_ONLY ) {
	remove_action( 'init', 'wp_cron' );
}

final class SWQ_AI_Translation_Pipeline {

	private const MODEL_MARKER = 'glm-5.3';
	private const OPENAI_MODEL = 'gpt-6.2-sol';
	private const OPENAI_CHAT_ENDPOINT = 'https://openai-api.shuijingwanwq.com:8443/v1/chat/completions';
	private const OPENAI_MAX_COMPLETION_TOKENS = 128000;
	private const OPENAI_REASONING_EFFORT = 'xhigh';
	private const URL_RULE = 'Copy all original URLs and their query strings exactly, including existing affiliate and tracking parameters. Never add, remove, rewrite or reorder URL parameters. Never inject utm_source=chatgpt.com or any other new tracking parameter.';
	private const URL_TOKEN_RULE = 'SWQURL tokens each represent one exact original URI or technical literal; copy every token unchanged, once, in the same order and textual context. Preserve the surrounding punctuation and keep the URI separate from adjoining prose.';
	private const NORMAL_MIN_OUTPUT_TOKENS = 65536;
	private const FULL_ARTICLE_MAX_OUTPUT_TOKENS = 131072;
	private const FULL_ARTICLE_TIMEOUT = 600;
	private const FULL_ARTICLE_RUNAWAY_OUTPUT_RATIO = 6.0;
	private const TRACE_FILE = '/tmp/swq-glm53-execution-trace.jsonl';
	private const PROMPT_POLICY_VERSION = '2026-12-22-v17';
	private const TRANSLATION_TAIL_GUARD = 'SWQTRANSLATIONTAILGUARDEND';
	private const PROTECTED_TOKEN_REGEX = '/SWQ(?:BLOCK|INLINE|URL|HTML|STRUCT|PARARUNSTART|PARARUNSTOP|PLAINSTART|PLAINSTOP|ALTSTART|ALTSTOP)\d{6}END/';
	private const PROTECTED_TOKEN_LIKE_REGEX = '/SWQ(?:BLOCK|INLINE|URL|HTML|STRUCT|PARARUNSTART|PARARUNSTOP|PLAINSTART|PLAINSTOP|ALTSTART|ALTSTOP)\d+END/';

	private static array $state = [
		'active'          => false,
		'post_id'         => 0,
		'request_count'   => 0,
		'request_model'   => '',
		'payload_chars'   => 0,
		'protected_count' => 0,
		'max_tokens'      => 0,
	];
	private static string $selected_model = self::MODEL_MARKER;
	private static bool $featured_media_creation = false;
	private static array $featured_media_errors = [];
	private static array $featured_media_text = [];
	private static string $queue_option = '';
	private static ?array $history_receipts = null;
	private static ?array $connection_worker = null;
	private static ?array $transport = null;
	private static array $translation_context = [];
	private static bool $native_meta_translation = false;

	public static function boot(): void {
		add_filter( 'http_request_args', [ self::class, 'tune_model_request' ], PHP_INT_MAX - 10, 2 );
		// Run before SlyTranslate's priority-1 reasoning-only content promotion.
		add_filter( 'http_response', [ self::class, 'guard_model_response' ], 0, 3 );
		add_filter( 'pre_http_request', [ self::class, 'guard_full_article_request' ], PHP_INT_MAX, 3 );
		add_filter( 'wp_register_ability_args', [ self::class, 'register_translation_ability' ], 20, 2 );
		add_filter( 'rest_endpoints', [ self::class, 'register_translation_routes' ], 20 );
		add_filter( 'slytranslate_default_model_slug', static fn() => self::OPENAI_MODEL, 20 );
		add_filter( 'plugins_loaded', [ self::class, 'replace_native_handlers' ], PHP_INT_MAX );
	}

	public static function tune_model_request( array $args, string $url ): array {
		if ( self::OPENAI_CHAT_ENDPOINT === $url ) {
			return self::tune_openai_request( $args );
		}
		if ( 'POST' !== strtoupper( (string) ( $args['method'] ?? 'POST' ) ) || ! self::is_zhipu_chat_endpoint( $url ) ) {
			return $args;
		}

		$body = self::decode_request_body( $args['body'] ?? '' );
		if ( [] === $body ) {
			return $args;
		}

		$model = strtolower( trim( (string) ( $body['model'] ?? '' ) ) );
		if ( ! self::is_glm53_model( $model ) ) {
			return $args;
		}

		self::trace_event(
			'http_request_args_before',
			[
				'active'             => self::$state['active'],
				'model'              => $model,
				'max_tokens'         => isset( $body['max_tokens'] ) ? (int) $body['max_tokens'] : null,
				'timeout'            => isset( $args['timeout'] ) ? (int) $args['timeout'] : null,
				'message_text_chars' => self::request_message_text_chars( $body ),
			]
		);

		// GLM-5.3 always thinks; remove legacy template overrides on every request.
		$body['thinking'] = [ 'type' => 'enabled' ];
		$body['reasoning_effort'] = 'high';
		$body['stream'] = false;
		unset( $body['chat_template_kwargs'] );
		// The Chat Completions API explicitly supports greedy sampling for translation.
		$body['do_sample'] = false;
		$current_max_tokens = isset( $body['max_tokens'] ) ? (int) $body['max_tokens'] : 0;

		if ( self::$state['active'] ) {
			$body['max_tokens'] = self::FULL_ARTICLE_MAX_OUTPUT_TOKENS;
			self::$state['max_tokens'] = self::FULL_ARTICLE_MAX_OUTPUT_TOKENS;
		} else {
			// Thinking and final text share the output budget; use the documented
			// 64K default for fields and the 128K maximum for whole articles.
			$body['max_tokens'] = min( self::FULL_ARTICLE_MAX_OUTPUT_TOKENS, max( self::NORMAL_MIN_OUTPUT_TOKENS, $current_max_tokens ) );
		}
		// HTTP client timeout (seconds), not a model request-body parameter.
		$args['timeout'] = max( (int) ( $args['timeout'] ?? 0 ), self::FULL_ARTICLE_TIMEOUT );

		$encoded = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( is_string( $encoded ) ) {
			$args['body'] = $encoded;
		}

		self::trace_event(
			'http_request_args_after',
			[
				'active'             => self::$state['active'],
				'model'              => $model,
				'max_tokens'         => isset( $body['max_tokens'] ) ? (int) $body['max_tokens'] : null,
				'timeout'            => isset( $args['timeout'] ) ? (int) $args['timeout'] : null,
				'message_text_chars' => self::request_message_text_chars( $body ),
			]
		);


		return $args;
	}

	private static function tune_openai_request( array $args ): array {
		$body = self::decode_request_body( $args['body'] ?? '' );
		if ( 'POST' !== strtoupper( (string) ( $args['method'] ?? 'GET' ) )
			|| ! is_string( $body['model'] ?? null ) || ! self::is_openai_model( $body['model'] ) ) {
			return $args;
		}

		$budget = self::OPENAI_MAX_COMPLETION_TOKENS;
		// Send only the parameters needed for a single, plain-text completion.
		// This also removes SDK sampling options and provider-specific extensions.
		$body = [
			'model'                 => self::OPENAI_MODEL,
			'messages'              => $body['messages'] ?? [],
			'reasoning_effort'      => self::OPENAI_REASONING_EFFORT,
			'max_completion_tokens' => $budget,
			'stream'                => false,
		];
		$encoded = wp_json_encode( $body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( is_string( $encoded ) ) {
			$args['body'] = $encoded;
		}
		$args['timeout'] = max( (int) ( $args['timeout'] ?? 0 ), self::FULL_ARTICLE_TIMEOUT );
		$args['redirection'] = 0;
		self::trace_event( 'openai_request_tuned', [ 'model' => self::OPENAI_MODEL, 'max_completion_tokens' => $budget ] );
		return $args;
	}


	/**
	 * Reject incomplete answers before any runtime can promote reasoning_content
	 * to article text. Only a completed final answer may reach existing validators.
	 */
	public static function guard_model_response( $response, array $parsed_args, string $url ) {
		if ( self::OPENAI_CHAT_ENDPOINT === $url ) {
			return self::record_history_response( $response, $parsed_args );
		}
		if ( ! is_array( $response )
			|| ! self::is_zhipu_chat_endpoint( $url )
			|| 'POST' !== strtoupper( (string) ( $parsed_args['method'] ?? 'GET' ) ) ) {
			return $response;
		}

		$request_body = self::decode_request_body( $parsed_args['body'] ?? '' );
		if ( ! self::is_glm53_model( (string) ( $request_body['model'] ?? '' ) ) ) {
			return $response;
		}

		$status = (int) ( $response['response']['code'] ?? 0 );
		if ( $status < 200 || $status >= 300 ) {
			return $response;
		}

		$decoded = self::decode_request_body( $response['body'] ?? '' );
		$choice = $decoded['choices'][0] ?? null;
		if ( ! is_array( $choice ) ) {
			return new WP_Error( 'swq_glm53_response_invalid', 'GLM-5.3 returned no valid completion choice.' );
		}

		$finish_reason = $choice['finish_reason'] ?? null;
		$completion_tokens = (int) ( $decoded['usage']['completion_tokens'] ?? 0 );
		$max_tokens = (int) ( $request_body['max_tokens'] ?? 0 );
		self::trace_event(
			'glm53_response_checked',
			[
				'finish_reason'     => $finish_reason,
				'completion_tokens' => $completion_tokens,
				'max_tokens'        => $max_tokens,
			]
		);

		if ( 'length' === $finish_reason || ( $max_tokens > 0 && $completion_tokens >= $max_tokens ) ) {
			return new WP_Error(
				'swq_glm53_output_truncated',
				'GLM-5.3 exhausted the shared thinking/final-answer output budget. Translation was rejected; no partial result may be saved.'
			);
		}
		if ( 'stop' !== $finish_reason ) {
			return new WP_Error( 'swq_glm53_response_incomplete', 'GLM-5.3 did not finish with stop. Translation was rejected as incomplete.' );
		}

		$content = $choice['message']['content'] ?? null;
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return new WP_Error( 'swq_glm53_final_content_missing', 'GLM-5.3 returned no final answer. Thinking content cannot be used as a translation.' );
		}

		return $response;
	}

	/** Independent automatic term work uses the same request identity and durable receipts. */
	public static function with_automatic_receipts( array $scope, callable $callback ) {
		$previous = self::$history_receipts;
		$context = self::$translation_context;
		self::$history_receipts = $scope;
		self::$translation_context = [ 'automatic_source_id' => $scope['source_id'], 'target_language' => $scope['target'], 'object_kind' => $scope['object_kind'] ?? 'post' ];
		try { return $callback(); } finally { self::$history_receipts = $previous; self::$translation_context = $context; }
	}

	/** A term is a shared object even when several new articles request its translation. */
	public static function with_automatic_term_identity( int $term_id, callable $callback ) {
		if ( 'swq_ml_auto_api_' !== ( self::$history_receipts['receipt_prefix'] ?? '' ) ) { return $callback(); }
		$scope = self::$history_receipts;
		$scope['source_id'] = $term_id;
		$scope['plan'] = hash( 'sha256', 'automatic-term:' . $term_id );
		$scope['object_kind'] = 'term';
		return self::with_automatic_receipts( $scope, $callback );
	}

	/** Non-autoloaded durable receipts retain only response body/status, never authorization headers. */
	private static function history_receipt_key( array $args ): string {
		$scope = self::$history_receipts;
		return ( $scope['receipt_prefix'] ?? 'swq_ml_history_api_' ) . hash( 'sha256', serialize( [ $scope['plan'], $scope['source_id'], $scope['target'], $args['body'] ?? '' ] ) );
	}

	/** Compare bytes in MySQL, not cached options. A stale reader must never own a send. */
	private static function receipt_read( string $key ) {
		global $wpdb;
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
		if ( null === $value && ! $wpdb->last_error ) { return null; }
		$row = is_string( $value ) ? maybe_unserialize( $value ) : null;
		return is_array( $row ) && $row && serialize( $row ) === $value ? $row : self::receipt_error();
	}

	private static function receipt_error(): WP_Error {
		return new WP_Error( 'swq_history_api_receipt_failed', 'The model receipt could not be persisted or verified. Inspect it before continuing.' );
	}

	private static function receipt_sql( string $key, ?array $before, array $after ): string {
		global $wpdb;
		$sql = null === $before
			? $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $key, serialize( $after ) )
			: $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND BINARY option_value = %s", serialize( $after ), $key, serialize( $before ) );
		return $sql;
	}

	private static function receipt_write( string $key, ?array $before, array $after ): bool {
		global $wpdb;
		if ( 1 !== $wpdb->query( self::receipt_sql( $key, $before, $after ) ) ) { return false; }
		wp_cache_delete( $key, 'options' );
		if ( null === $before ) { wp_cache_delete( 'notoptions', 'options' ); }
		return self::receipt_read( $key ) === $after;
	}

	private static function receipt_matches( array $row, array $scope ): bool {
		return ( $row['plan'] ?? '' ) === $scope['plan'] && ( $row['post_id'] ?? 0 ) === $scope['source_id']
			&& ( $row['target'] ?? '' ) === $scope['target'] && ( $row['model'] ?? '' ) === self::OPENAI_MODEL
			&& ( $row['reasoning_effort'] ?? '' ) === self::OPENAI_REASONING_EFFORT && ( $row['stream'] ?? null ) === false
			&& ( $row['max_completion_tokens'] ?? 0 ) === self::OPENAI_MAX_COMPLETION_TOKENS;
	}

	/** A delivery id and the prepared overwrite plan can both change across recovery. */
	private static function attempt_key( array $scope ): string {
		return 'swq_ml_attempt_' . hash( 'sha256', serialize( [
			$scope['connection_task'] ?? $scope['plan'], $scope['source_id'], $scope['target'],
		] ) );
	}

	/** Old rows have no reverse key. Inspect the original insertion order, never the supplied CLI order.
	 * One read on adoption, or when explicitly reconstructing a pre-upgrade approval. */
	private static function article_rows( array $scope, string $prefix ): ?array {
		global $wpdb;
		// Pre-index schemas can have a different field order. Do not confuse other
		// articles in a long history plan with this item, or require a fixed JSON shape.
		$source = serialize( 'post_id' ) . serialize( $scope['source_id'] );
		$target = serialize( 'target' ) . serialize( $scope['target'] );
		$records = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_name,option_value FROM {$wpdb->options} WHERE option_name LIKE %s AND BINARY option_value LIKE %s AND BINARY option_value LIKE %s ORDER BY option_id",
			$wpdb->esc_like( $prefix ) . '%', '%' . $wpdb->esc_like( $source ) . '%', '%' . $wpdb->esc_like( $target ) . '%'
		), ARRAY_N );
		if ( $wpdb->last_error || ! is_array( $records ) ) { return null; }
		$rows = [];
		foreach ( $records as [ $name, $bytes ] ) {
			$row = @unserialize( $bytes, [ 'allowed_classes' => false ] );
			if ( ! is_array( $row ) || serialize( $row ) !== $bytes || empty( $row['plan'] ) || ! isset( $row['status'] )
				|| ! preg_match( '/^' . $prefix . '[a-f0-9]{64}$/D', $name ) ) { return null; }
			if ( 'post' !== ( $row['object_kind'] ?? 'post' ) ) { continue; }
			if ( $row['plan'] !== $scope['plan'] ) {
				// V1 overwrite plans describe prepared bytes. A different plan alone
				// cannot disown an unresolved legacy send with no task attribution.
				if ( 'swq_ml_overwrite_api_' === $prefix && 'sent' === $row['status']
					&& ( empty( $row['owner']['task'] ) || $row['owner']['task'] === ( $scope['connection_task'] ?? null ) ) ) { return null; }
				continue;
			}
			if ( ! self::receipt_matches( $row, $scope ) ) { return null; }
			$rows[$name] = $row;
		}
		return $rows;
	}

	private static function attempt_pointer( string $key, array $row ): array {
		return [ 'receipt' => $key, 'attempt' => $row['attempt'], 'request_sha256' => $row['request_sha256'],
			'plan' => $row['plan'], 'owner' => $row['owner'] ];
	}

	private static function article_settled( array $scope ): bool {
		$index = self::attempt_key( $scope );
		$pointer = self::receipt_read( $index );
		// An all-cache replay never enters reserve_article(). A stale but internally
		// consistent pointer must not hide a later unconfirmed unit at save time.
		if ( empty( self::$connection_worker['reserved'] ) ) {
			$existing = self::article_rows( $scope, $scope['receipt_prefix'] ?? 'swq_ml_history_api_' );
			if ( null === $existing ) { return false; }
			foreach ( $existing as $row ) {
				if ( 'received' !== $row['status'] || ( null === $pointer && ( $row['owner']['index'] ?? '' ) === $index ) ) { return false; }
			}
			if ( null === $pointer ) { return true; }
		}
		if ( ! is_array( $pointer ) || empty( $pointer['receipt'] ) ) { return false; }
		$row = self::receipt_read( $pointer['receipt'] );
		return ( empty( self::$connection_worker['reserved'] ) || self::$connection_worker['reserved'] === $pointer )
			&& is_array( $row ) && 'received' === ( $row['status'] ?? null ) && ( $row['owner']['index'] ?? '' ) === $index
			&& isset( $row['plan'], $row['attempt'], $row['request_sha256'], $row['response']['response']['code'], $row['received_at'] )
			&& self::attempt_pointer( $pointer['receipt'], $row ) === $pointer;
	}

	/** Snapshot the inputs before taking any locks. Recheck every byte on the writer in reserve_article(). */
	private static function reservation_inputs( array $scope, string $key, ?array $before, string $index ): ?array {
		$worker = self::$connection_worker;
		$guard = $worker['guard'];
		$task_key = $scope['connection_task'] ?? 'swq_ml_history_run_' . $scope['target'];
		$task = self::receipt_read( $task_key );
		$job = self::receipt_read( self::$queue_option );
		if ( ! is_array( $task ) || ! is_array( $job ) || self::worker_identity( $job ) !== $worker['job_sha256'] ) { return null; }
		$entry = isset( $scope['connection_task'] ) ? ( $task['targets'][$scope['target']] ?? [] ) : $task;
		if ( ! isset( $scope['connection_task'] ) && ( ( $job['user_id'] ?? null ) !== $task['actor'] || get_current_user_id() !== $task['actor'] ) ) { return null; }
		// Reconcile a paused history item as well. reserve_article stops it before any write.
		$paused = ! isset( $scope['connection_task'] ) && 'paused' === ( $entry['status'] ?? '' );
		if ( ( $entry['job_id'] ?? '' ) !== $worker['job'] || ( ! $paused && ! in_array( $entry['status'], [ 'queued', 'running' ], true ) ) ) { return null; }
		$pointer = self::receipt_read( $index );
		$rows = [ $task_key => $task, self::$queue_option => $job, $key => $before, $index => $pointer ];
		// Reconcile once on entry, even with an index. A partial restore could
		// point to a real earlier 200 while a newer sent row is still outstanding.
		if ( empty( $worker['reserved'] ) ) {
			$existing = self::article_rows( $scope, $scope['receipt_prefix'] ?? 'swq_ml_history_api_' );
			if ( null === $existing ) { return null; }
			foreach ( $existing as $name => $old ) {
				if ( $name === $key && $before !== $old ) { return null; }
				if ( null === $pointer && ( $old['owner']['index'] ?? '' ) === $index ) { return null; }
				if ( 'received' !== $old['status'] && ( 'sent' !== $old['status'] || $name !== $key || ! $guard || $before !== $old
					|| ( null !== $pointer && ( ! is_array( $pointer ) || ( $pointer['receipt'] ?? '' ) !== $name ) ) ) ) { return null; }
				$rows[$name] = $old;
			}
		} elseif ( $pointer !== $worker['reserved'] ) {
			return null;
		}
		if ( null !== $pointer ) {
			if ( ! is_array( $pointer ) || empty( $pointer['receipt'] ) ) { return null; }
			$name = $pointer['receipt'];
			$last = self::receipt_read( $name );
			if ( ! is_array( $last ) || ( $last['owner']['index'] ?? '' ) !== $index || ! isset( $last['attempt'], $last['request_sha256'], $last['plan'] )
				|| $pointer !== self::attempt_pointer( $name, $last )
				|| ( 'received' === $last['status'] ? ! isset( $last['response']['response']['code'], $last['received_at'] )
					: ( 'sent' !== $last['status'] || $name !== $key || ! $guard || $before !== $last ) ) ) { return null; }
			if ( $name === $key && $last !== $before ) { return null; }
			$rows[$name] = $last;
		}
		if ( $guard ) {
			if ( $guard['receipt'] !== $key || ( isset( $before['owner'] ) && ( ( $before['owner']['index'] ?? '' ) !== $index
				|| ( $before['owner']['unit'] ?? '' ) !== $worker['unit'] ) ) || $guard['prior'] !== $worker['seen'] || $guard['source_hash'] !== $worker['source_hash'] ) { return null; }
			foreach ( $guard['prior'] as [ $name, $hash ] ) {
				$row = self::receipt_read( $name );
				if ( ! is_array( $row ) || hash( 'sha256', serialize( $row ) ) !== $hash ) { return null; }
				$rows[$name] = $row;
			}
			if ( ! empty( $guard['accepted_uncertainty'] ) ) {
				$original = 'slytranslate_queue_job_' . $guard['job'];
				$rows[$original] = self::receipt_read( $original );
				if ( hash( 'sha256', serialize( $rows[$original] ) ) !== $guard['job_sha256'] ) { return null; }
				if ( isset( $guard['rejected_job'] ) ) {
					$rejected = 'slytranslate_queue_job_' . $guard['rejected_job'];
					$rows[$rejected] = self::receipt_read( $rejected );
					if ( hash( 'sha256', serialize( $rows[$rejected] ) ) !== $guard['rejected_job_sha256'] ) { return null; }
				}
				if ( isset( $scope['connection_task'] ) ) {
					if ( ( $entry['connection_review'] ?? null ) !== $guard ) { return null; }
				} else {
					if ( ! self::history_approval_matches( $task, $guard ) ) { return null; }
					$rows[self::review_key( $scope )] = $guard;
				}
			} elseif ( ( $job['swq_connect_retry'] ?? null ) !== $guard ) { return null; }
		}
		ksort( $rows );
		return $rows;
	}

	/** Lock and compare on this connection only, including the gap for an absent option. */
	private static function locked_receipt_matches( mysqli $db, string $name, ?array $expected ): bool {
		global $wpdb;
		$sql = $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", $name );
		$result = $db->query( $wpdb->remove_placeholder_escape( $sql ) );
		return $result && $result->fetch_row() === ( null === $expected ? null : [ serialize( $expected ) ] );
	}

	/** No wpdb auto-reconnect, cache lookups, coordinator callbacks or HTTP while holding InnoDB locks.
	 * A failed SET TRANSACTION must never lead to START/ROLLBACK on a caller's transaction. */
	private static function reserve_article( string $key, ?array $before, array &$next, bool &$local ): bool {
		global $wpdb;
		$scope = self::$history_receipts;
		$index = self::attempt_key( $scope );
		$rows = self::reservation_inputs( $scope, $key, $before, $index );
		if ( ! $rows ) { return false; }
		// Only a fresh unit with reconciled predecessors can be a local refusal.
		// From the first attempted write onward, a missing row proves nothing.
		$local = null === $before && empty( self::$connection_worker['guard'] );
		$task = $rows[$scope['connection_task'] ?? 'swq_ml_history_run_' . $scope['target']];
		if ( 'paused' === ( $task['status'] ?? '' ) ) { return false; }
		$next['owner'] = [ 'index' => $index, 'task' => $scope['connection_task'] ?? $scope['plan'],
			'job' => self::$connection_worker['job'], 'unit' => self::$connection_worker['unit'] ];
		$pointer = self::attempt_pointer( $key, $next );
		$writes = [];
		foreach ( [ $index => $pointer, $key => $next ] as $name => $value ) {
			$sql = self::receipt_sql( $name, $rows[$name], $value );
			if ( apply_filters( 'query', $sql ) !== $wpdb->remove_placeholder_escape( $sql ) ) { return false; }
			$writes[] = $wpdb->remove_placeholder_escape( $sql );
		}
		$db = $wpdb->dbh;
		if ( ! $db instanceof mysqli || '1' !== $wpdb->get_var( 'SELECT /* swq reservation */ @@session.autocommit' ) || $db !== $wpdb->dbh ) { return false; }
		$tables = [ $wpdb->options, $wpdb->posts, $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships ];
		$engines = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND ENGINE='InnoDB' AND TABLE_NAME IN (%s,%s,%s,%s,%s)", $tables ) );
		if ( 5 !== (int) $engines || $db !== $wpdb->dbh ) { return false; }
		$active = false;
		try {
			if ( ! $db->query( 'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ' ) || ! $db->begin_transaction() ) { return false; }
			$active = true;
			foreach ( $rows as $name => $expected ) {
				if ( ! self::locked_receipt_matches( $db, $name, $expected ) ) { return false; }
			}
			if ( ! SWQ_Multilingual_Relations::lock_connection_inputs( $db, $scope, $task, self::$connection_worker ) ) { return false; }
			$local = false;
			foreach ( $writes as $sql ) {
				if ( ! $db->query( $sql ) || 1 !== $db->affected_rows ) { return false; }
			}
			// affected_rows alone does not prove that a trigger or coercion stored
			// the requested bytes. Roll both writes back while that is still possible.
			foreach ( [ $index => $pointer, $key => $next ] as $name => $value ) {
				if ( ! self::locked_receipt_matches( $db, $name, $value ) ) { return false; }
			}
			if ( ! $db->commit() ) { return false; }
			$active = false;
		} catch ( Throwable $e ) {
			return false;
		} finally {
			if ( $active ) {
				try { if ( ! $db->rollback() ) { $db->close(); } }
				catch ( Throwable $e ) { try { $db->close(); } catch ( Throwable $ignored ) {} }
			}
		}
		wp_cache_delete( $index, 'options' );
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		if ( self::receipt_read( $index ) !== $pointer || self::receipt_read( $key ) !== $next || $wpdb->dbh !== $db ) { return false; }
		self::$connection_worker['reserved'] = $pointer;
		return true;
	}

	/** Ownership changes before transport. A crash after this point leaves an unconfirmed attempt. */
	private static function begin_attempt( string $key, ?array $before, array $next, string $digest, string $event ) {
		$next['status'] = 'sent';
		$next['sent_at'] = gmdate( 'c' );
		$next['request_sha256'] = $digest;
		$next['attempt'] = wp_generate_uuid4();
		if ( ! empty( self::$connection_worker['in_units'] ) && 'post' === ( self::$history_receipts['object_kind'] ?? 'post' ) ) {
			$local = false;
			if ( ! self::reserve_article( $key, $before, $next, $local ) ) {
				self::trace_event( 'history_api_reservation_denied', [
					'receipt' => $key, 'index' => self::attempt_key( self::$history_receipts ),
					'job' => self::$connection_worker['job'], 'unit' => self::$connection_worker['unit'],
				] );
				if ( $local ) {
					self::$connection_worker['not_reserved'] = new WP_Error( 'swq_article_not_reserved', 'The current unit was refused locally before reservation or transport.' );
					return self::$connection_worker['not_reserved'];
				}
				return new WP_Error( 'swq_history_api_unconfirmed', 'Cannot verify the current article reservation. Inspect the task, attempt index and original receipts before resuming.' );
			}
		} elseif ( ! self::receipt_write( $key, $before, $next ) ) { return self::receipt_error(); }
		// Install these actions only in a process that owns a durable model attempt.
		add_action( 'http_api_curl', [ self::class, 'observe_history_curl' ], PHP_INT_MAX, 3 );
		add_action( 'requests-curl.after_send', [ self::class, 'observe_history_curl_result' ], 0, 0 );
		add_action( 'http_api_debug', [ self::class, 'record_history_failure' ], 0, 5 );
		self::$transport = [ 'key' => $key, 'row' => $next ];
		self::trace_event( $event, [ 'receipt' => $key, 'model' => self::OPENAI_MODEL, 'reasoning_effort' => self::OPENAI_REASONING_EFFORT, 'max_completion_tokens' => self::OPENAI_MAX_COMPLETION_TOKENS, 'stream' => false ] );
		return false;
	}

	/** Re-read the owning article even during a nested automatic term request. */
	public static function queued_source_error(): ?WP_Error {
		$scope = self::$history_receipts;
		if ( isset( $scope['article_hash'] ) && ! SWQ_Multilingual_Relations::queued_source_current( $scope['article_id'], $scope['article_hash'] ) ) {
			return new WP_Error( empty( $scope['receipt_prefix'] ) ? 'history_source_changed' : 'swq_auto_source_changed', 'The queued source changed or lost publication eligibility.' );
		}
		return null;
	}

	private static function overwrite_changed(): bool {
		return ! empty( self::$history_receipts['overwrite_key'] ) && ! SWQ_Multilingual_Relations::overwrite_current( self::$history_receipts );
	}

	/** Called inside the relation lock after term resolution. Never wait for a model under row locks. */
	public static function save_queued_overwrite( int $source, int $target, array $data, callable $save ) {
		global $wpdb;
		if ( empty( self::$history_receipts['overwrite_key'] ) ) { return $save(); }
		// SET TRANSACTION fails inside an existing transaction. Never implicitly commit a caller's work.
		$failure = new WP_Error( 'swq_overwrite_transaction', 'Cannot confirm the queued overwrite transaction.' );
		if ( false === $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' ) || false === $wpdb->query( 'START TRANSACTION' ) ) { return $failure; }
		$committed = false;
		try {
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID IN (%d,%d) ORDER BY ID FOR UPDATE", $source, $target ) );
			if ( 2 !== count( $rows ) || self::overwrite_changed() ) {
				return new WP_Error( 'swq_auto_source_changed', 'The source or target changed before saving.' );
			}
			$result = $save();
			if ( is_wp_error( $result ) ) { return $result; }
			// The native adapter does not return wp_update_post() failures. Read the
			// actual fields while both rows are still locked, including a blank excerpt.
			if ( ! empty( self::$history_receipts['automatic_update'] ) ) {
				wp_cache_delete( $target, 'posts' );
				$post = get_post( $target );
				if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password
					|| $post->post_content !== ( $data['post_content'] ?? null ) || $post->post_excerpt !== ( $data['post_excerpt'] ?? null )
					|| $post->post_title !== sanitize_text_field( $data['post_title'] ?? '' ) ) {
					return new WP_Error( 'swq_overwrite_readback', 'The native save differs from the approved overwrite.' );
				}
			}
			if ( $target !== (int) $result || false === $wpdb->query( 'COMMIT' ) ) { return $failure; }
			$committed = true;
			return $result;
		} finally {
			if ( ! $committed ) {
				$wpdb->query( 'ROLLBACK' );
				clean_post_cache( $target );
			}
		}
	}

	private static function history_request_receipt( $preempt, array $args ) {
		if ( ! self::$history_receipts || false !== $preempt ) { return $preempt; }
		$error = self::queued_source_error();
		if ( $error ) { return $error; }
		if ( self::overwrite_changed() ) { return new WP_Error( 'swq_auto_source_changed', 'The overwrite input changed before transport.' ); }
		$key = self::history_receipt_key( $args );
		if ( ! empty( self::$state['active'] ) ) { self::$state['receipt_key'] = $key; }
		$digest = hash( 'sha256', $args['body'] );
		$receipt = self::receipt_read( $key );
		if ( is_wp_error( $receipt ) ) { return $receipt; }
		if ( $receipt && ( ! self::receipt_matches( $receipt, self::$history_receipts ) || ( $receipt['request_sha256'] ?? $digest ) !== $digest ) ) {
			return new WP_Error( 'swq_history_api_identity', 'The stored request receipt does not match the task identity.' );
		}
		// The first pass of a markup recovery may only read exact, completed
		// originals, including the title and excerpt. Never send on a cache miss.
		if ( ! empty( self::$history_receipts['markup_replay'] )
			&& ( 'received' !== ( $receipt['status'] ?? '' ) || 'post' !== ( $receipt['object_kind'] ?? '' )
				|| ( $receipt['request_sha256'] ?? '' ) !== $digest || 200 !== ( $receipt['response']['response']['code'] ?? 0 ) ) ) {
			return new WP_Error( 'swq_history_api_identity', 'Markup recovery requires the original confirmed response.' );
		}
		$guard = self::$connection_worker['guard'] ?? null;
		if ( $guard ) {
			// A changed prompt must not turn a recovery into a fresh paid request.
			$index = count( self::$connection_worker['seen'] );
			$prior = $guard['prior'][$index] ?? null;
			if ( ! $receipt || ( $prior && ( $prior !== [ $key, hash( 'sha256', serialize( $receipt ) ) ] || 'received' !== $receipt['status'] ) )
				|| ( ! $prior && ( $key !== $guard['receipt'] || $digest !== $guard['request_sha256'] ) ) ) {
				return new WP_Error( 'swq_history_api_identity', 'Recovery requires the original ordered requests and verified responses.' );
			}
			if ( ! $prior ) {
				if ( 'sent' === $receipt['status'] ) { return self::consume_retry( $guard, $receipt ); }
				// A worker can be interrupted after persisting a response but before saving the post.
				// Only resume from a successful response belonging to the admitted attempt.
				if ( 'received' !== $receipt['status']
					|| 200 !== ( $receipt['response']['response']['code'] ?? 0 )
					|| ( ! empty( $guard['accepted_uncertainty'] ) && ( $receipt['review']['review_sha256'] ?? '' ) !== hash( 'sha256', serialize( $guard ) ) ) ) {
					return new WP_Error( 'swq_history_api_identity', 'The recovered response does not match its approval.' );
				}
				self::$connection_worker['guard'] = null;
			}
		}
		if ( $receipt ) {
			if ( 'received' !== $receipt['status'] ) { return new WP_Error( 'swq_history_api_unconfirmed', 'A prior identical request has no verified response; review its receipt before any replay.' ); }
			$body = self::decode_request_body( $receipt['response']['body'] ?? '' );
			if ( ! empty( self::$history_receipts['retry_confirmed'] ) && 429 === (int) ( $receipt['response']['response']['code'] ?? 0 ) && empty( $body['usage'] ) && empty( $body['choices'] ) && ! isset( $receipt['prior_rejection'] ) && ! isset( $receipt['review'] ) && ! $guard ) {
				$next = $receipt;
				$next['prior_rejection'] = [ 'sent_at' => $receipt['sent_at'], 'received_at' => $receipt['received_at'], 'response' => $receipt['response'] ];
				unset( $next['response'], $next['received_at'] );
				return self::begin_attempt( $key, $receipt, $next, $digest, 'history_api_confirmed_rate_limit_retry' );
			}
			self::trace_event( 'history_api_response_reused', [ 'receipt' => $key ] );
			self::remember_response( $key, $receipt );
			return self::guard_openai_response( $receipt['response'], $args, false );
		}
		$receipt = [ 'model' => self::OPENAI_MODEL, 'reasoning_effort' => self::OPENAI_REASONING_EFFORT, 'max_completion_tokens' => self::OPENAI_MAX_COMPLETION_TOKENS, 'stream' => false, 'plan' => self::$history_receipts['plan'], 'post_id' => self::$history_receipts['source_id'], 'target' => self::$history_receipts['target'] ];
		if ( ! empty( self::$history_receipts['receipt_prefix'] ) ) { $receipt['object_kind'] = self::$history_receipts['object_kind'] ?? 'post'; }
		return self::begin_attempt( $key, null, $receipt, $digest, 'history_api_request_sent' );
	}

	private static function remember_response( string $key, array $receipt ): void {
		if ( null !== self::$connection_worker ) {
			self::$connection_worker['seen'][] = [ $key, hash( 'sha256', serialize( $receipt ) ) ];
		}
	}

	private static function owns_transport( array $args, string $url ): bool {
		return self::$transport && self::$history_receipts && self::OPENAI_CHAT_ENDPOINT === $url
			&& 'POST' === strtoupper( $args['method'] ?? '' ) && self::$transport['key'] === self::history_receipt_key( $args );
	}

	private static function record_history_response( $response, array $args ) {
		if ( self::$history_receipts && is_array( $response ) && 'POST' === strtoupper( $args['method'] ?? '' ) ) {
			if ( ! self::owns_transport( $args, self::OPENAI_CHAT_ENDPOINT ) ) { return self::receipt_error(); }
			$key = self::$transport['key'];
			$before = self::$transport['row'];
			self::$transport = null;
			$receipt = $before;
			$receipt['status'] = 'received'; $receipt['received_at'] = gmdate( 'c' );
			$receipt['response'] = [ 'body' => (string) ( $response['body'] ?? '' ), 'response' => $response['response'] ?? [], 'headers' => [], 'cookies' => [], 'filename' => null ];
			if ( ! self::receipt_write( $key, $before, $receipt ) ) {
				self::guard_openai_response( $response, $args );
				return self::receipt_error();
			}
			self::remember_response( $key, $receipt );
		}
		return self::guard_openai_response( $response, $args );
	}

	/** Keep only this request's handle until Requests reports its first curl_exec result. */
	public static function observe_history_curl( $handle, array $args, string $url ): void {
		if ( ! self::owns_transport( $args, $url ) || ! $handle instanceof CurlHandle ) { return; }
		if ( isset( self::$transport['handle'] ) ) {
			throw new WpOrg\Requests\Exception( 'Repeated model transport blocked.', 'swq_history_duplicate_transport' );
		}
		self::$transport['handle'] = $handle;
		$direct = ! ( new WP_HTTP_Proxy() )->is_enabled();
		foreach ( [ 'https_proxy', 'HTTPS_PROXY', 'all_proxy', 'ALL_PROXY', 'http_proxy', 'HTTP_PROXY' ] as $name ) {
			if ( getenv( $name ) ) { $direct = false; }
		}
		self::$transport['direct'] = $direct && ! empty( $args['sslverify'] ) && ! empty( $args['blocking'] ) && 0 === ( $args['redirection'] ?? null );
	}

	public static function observe_history_curl_result(): void {
		$handle = self::$transport['handle'] ?? null;
		if ( ! $handle || isset( self::$transport['first'] ) ) { return; }
		$errno = curl_errno( $handle );
		self::$transport['first'] = $errno;
		// Requests otherwise executes the POST again on decoding or write failure.
		if ( CURLE_WRITE_ERROR === $errno || CURLE_BAD_CONTENT_ENCODING === $errno ) {
			throw new WpOrg\Requests\Exception( 'Model transfer interrupted; replay blocked.', 'swq_history_transfer_interrupted' );
		}
	}

	private static function connection_failed_before_send( ?int $errno, ?int $first, bool $direct, string $url, array $metrics, WP_Error $error ): bool {
		return $direct && self::OPENAI_CHAT_ENDPOINT === $url
			&& in_array( $errno, [ 6, 7 ], true ) && $errno === $first
			&& 'http_request_failed' === $error->get_error_code() && str_starts_with( $error->get_error_message(), 'cURL error ' . $errno . ':' )
			&& 11 === count( $metrics ) && ! array_filter( $metrics, static fn( $v ) => 0 !== $v && 0.0 !== $v );
	}

	private static function transport_diagnosis( array $attempt, WP_Error $error ): array {
		$handle = $attempt['handle'] ?? null;
		$errno = $handle ? curl_errno( $handle ) : null;
		$info = $handle ? curl_getinfo( $handle ) : [];
		$metrics = [
			'http_code' => $info['http_code'] ?? null, 'redirect_count' => $info['redirect_count'] ?? null,
			'connects' => $handle ? curl_getinfo( $handle, CURLINFO_NUM_CONNECTS ) : null,
			'proxy_code' => $handle ? curl_getinfo( $handle, CURLINFO_HTTP_CONNECTCODE ) : null,
			'request_size' => $info['request_size'] ?? null, 'header_size' => $info['header_size'] ?? null,
			'upload' => $info['size_upload'] ?? null, 'download' => $info['size_download'] ?? null,
			'connect_time' => $info['connect_time'] ?? null, 'pretransfer_time' => $info['pretransfer_time'] ?? null,
			'starttransfer_time' => $info['starttransfer_time'] ?? null,
		];
		preg_match( '/^cURL error ([0-9]{1,3}):/', $error->get_error_message(), $reported );
		$proven = self::connection_failed_before_send( $errno, $attempt['first'] ?? null, $attempt['direct'] ?? false, $info['url'] ?? '', $metrics, $error );
		return [
			'attempt' => $attempt['row']['attempt'], 'sent_at' => $attempt['row']['sent_at'], 'failed_at' => gmdate( 'c' ),
			'classification' => $proven ? 'not_submitted' : 'uncertain', 'errno' => $errno, 'first_errno' => $attempt['first'] ?? null,
			'reported_errno' => isset( $reported[1] ) ? (int) $reported[1] : null, 'direct' => $attempt['direct'] ?? false, 'metrics' => $metrics,
		];
	}

	/** WP_Http returns WP_Error before the http_response filter runs. Never persist raw errors or headers. */
	public static function record_history_failure( $response, $context, $class, array $args, string $url ): void {
		if ( 'response' !== $context || ! is_wp_error( $response ) || ! self::owns_transport( $args, $url ) ) { return; }
		$attempt = self::$transport;
		self::$transport = null;
		$key = $attempt['key'];
		$next = $attempt['row'];
		if ( 'WpOrg\Requests\Requests' !== $class ) { $attempt['direct'] = false; }
		$failure = self::transport_diagnosis( $attempt, $response );
		$next['failures'][] = $failure;
		$saved = self::receipt_write( $key, $attempt['row'], $next );
		self::trace_event( 'history_api_transport_failed', [ 'receipt' => $key, 'errno' => $failure['errno'], 'classification' => $failure['classification'], 'saved' => $saved ] );
		if ( ! $saved || empty( self::$connection_worker['in_units'] ) || isset( $next['review'] ) ) { return; }
		$proof = [
			'receipt' => $key, 'request_sha256' => $next['request_sha256'], 'receipt_sha256' => hash( 'sha256', serialize( $next ) ),
			'prior' => self::$connection_worker['seen'],
		];
		if ( ! empty( self::$history_receipts['connection_task'] ) ) {
			self::$connection_worker['failure'] = $proof + [ 'plan' => $next['plan'], 'classification' => $failure['classification'] ];
		}
		if ( 'not_submitted' === $failure['classification'] && count( $next['failures'] ) <= 2 ) {
			self::$connection_worker['defer'] = $proof + [ 'not_before' => time() + ( 1 === count( $next['failures'] ) ? 60 : 180 ) ];
		}
	}

	private static function review_key( array $scope ): string {
		return 'swq_ml_history_review_' . hash( 'sha256', serialize( [ $scope['plan'], $scope['source_id'], $scope['target'] ] ) );
	}

	/** Check both the coordinator's snapshot and the current, uncached source before any retry. */
	private static function retry_scope_valid( array $scope, string $source_hash, string $job_id, string $status ): bool {
		global $wpdb;
		if ( isset( $scope['connection_task'] ) ) {
			return 'running' === $status && SWQ_Multilingual_Relations::auto_connection_current( $scope, $source_hash, $job_id );
		}
		$id = $scope['source_id'];
		$run = self::receipt_read( 'swq_ml_history_run_' . $scope['target'] );
		if ( ! is_array( $run ) || $status !== $run['status'] || $scope['plan'] !== $run['plan'] || $scope['target'] !== $run['target']
			|| $job_id !== $run['job_id'] || $id !== ( $run['ids'][$run['cursor']] ?? null ) || $run['source_hash'] !== $source_hash
			|| isset( $run['published'][$id] ) || pll_get_post( $id, $scope['target'] ) ) { return false; }
		$group = SWQ_Multilingual_Relations::group( 'post', $id );
		$expected = $run['source_group'] ?? [];
		if ( ! is_array( $group ) || ! $group || array_diff_assoc( $group, $expected ) || array_diff_assoc( $expected, $group ) ) { return false; }
		$source = $wpdb->get_row( $wpdb->prepare( "SELECT ID,post_status,post_title,post_excerpt,post_content,post_date,post_date_gmt FROM {$wpdb->posts} WHERE ID=%d AND post_type='post' AND post_status='publish' AND post_password=''", $id ), ARRAY_N );
		if ( ! $source ) { return false; }
		$source[0] = (int) $source[0];
		return hash_equals( $source_hash, hash( 'sha256', serialize( $source ) ) );
	}

	private static function history_approval_matches( array $run, array $review ): bool {
		return ( $review['actor'] ?? null ) === $run['actor'] && ( $review['source_group'] ?? null ) === $run['source_group'] && ( $review['cursor'] ?? null ) === $run['cursor']
			&& $review['plan'] === $run['plan'] && $review['target'] === $run['target']
			&& $review['source_id'] === ( $run['ids'][$run['cursor']] ?? null ) && $review['source_hash'] === $run['source_hash'];
	}

	public static function history_retry_current( array $run, array $group, string $hash ): bool {
		$scope = [ 'plan' => $run['plan'], 'target' => $run['target'], 'source_id' => $run['ids'][$run['cursor']] ];
		$review = self::receipt_read( self::review_key( $scope ) );
		return null === $review || ( is_array( $review ) && self::history_approval_matches( $run, $review )
			&& $group === $review['source_group'] && $hash === $review['source_hash'] );
	}

	/** CLI only. No change to the original sent row or the blocked plan. */
	public static function review_history_connection( array $options ) {
		$denied = new WP_Error( 'swq_history_review_denied', 'Review refused. Verify the original blocked job, source, request and prior responses.' );
		if ( PHP_SAPI !== 'cli' || ! current_user_can( 'manage_options' ) || ! current_user_can( 'publish_posts' )
			|| true !== ( $options['accept-possible-charge'] ?? false ) || ! class_exists( 'SWQ_Multilingual_Relations' ) ) { return $denied; }
		foreach ( [ 'plan', 'source-hash', 'job-sha256', 'request-sha256', 'receipt-sha256', 'evidence-sha256' ] as $field ) {
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $options[$field] ?? '' ) ) { return $denied; }
		}
		$scope = [ 'target' => $options['target'] ?? '', 'source_id' => (int) ( $options['source'] ?? 0 ), 'plan' => $options['plan'] ];
		$job_id = $options['job'] ?? '';
		$key = $options['receipt'] ?? '';
		if ( ! preg_match( '/^[a-z0-9_-]+$/D', $scope['target'] ) || $scope['source_id'] < 1 || ! preg_match( '/^[a-z0-9]+$/D', $job_id )
			|| ! preg_match( '/^swq_ml_history_api_[a-f0-9]{64}$/D', $key ) ) { return $denied; }
		return SWQ_Multilingual_Relations::locked( static function () use ( $scope, $job_id, $key, $options, $denied ) {
			if ( ! self::retry_scope_valid( $scope, $options['source-hash'], $job_id, 'blocked' ) ) { return $denied; }
			$job = self::receipt_read( 'slytranslate_queue_job_' . $job_id );
			$run = self::receipt_read( 'swq_ml_history_run_' . $scope['target'] );
			$row = self::receipt_read( $key );
			if ( ! is_array( $job ) || ! is_array( $run ) || ! is_array( $row ) || ! self::receipt_matches( $row, $scope )
				|| $options['job-sha256'] !== hash( 'sha256', serialize( $job ) ) || $options['receipt-sha256'] !== hash( 'sha256', serialize( $row ) )
				|| 'history_native_item_failed' !== ( $run['error']['code'] ?? '' ) || $scope['source_id'] !== ( $run['error']['source_id'] ?? 0 )
				|| ( $job['user_id'] ?? null ) !== $run['actor']
				|| 'completed' !== $job['status'] || $job_id !== $job['id'] || $job['post_ids'] !== [ $scope['source_id'] ] || $job['target_language'] !== $scope['target']
				|| $job['options']['history_plan'] !== $scope['plan'] || self::OPENAI_MODEL !== $job['options']['model_slug']
				|| [ 1, 1, 1, 0, 0 ] !== [ $job['total'], $job['processed'], $job['failed'], $job['succeeded'], $job['skipped'] ]
				|| 1 !== count( $job['results'] ) || $job['results'][0]['source_post_id'] !== $scope['source_id'] || ! empty( $job['results'][0]['translated_post_id'] )
				|| 'prompt_network_error' !== ( $job['results'][0]['error_code'] ?? '' ) || 'sent' !== $row['status']
				|| array_keys( $row ) !== [ 'status', 'model', 'reasoning_effort', 'max_completion_tokens', 'stream', 'plan', 'post_id', 'target', 'sent_at' ] ) { return $denied; }
			$endpoint = wp_parse_url( self::OPENAI_CHAT_ENDPOINT );
			$error = $job['results'][0]['error'] ?? '';
			if ( ! str_contains( $error, 'cURL error 7: Failed to connect to ' . $endpoint['host'] . ' port ' . $endpoint['port'] . ':' ) ) { return $denied; }
			$prior = [];
			foreach ( ( '' === ( $options['prior'] ?? '' ) ? [] : explode( ',', $options['prior'] ) ) as $name ) {
				if ( ! preg_match( '/^swq_ml_history_api_[a-f0-9]{64}$/D', $name ) ) { return $denied; }
				$previous = self::receipt_read( $name );
				if ( ! is_array( $previous ) || ! self::receipt_matches( $previous, $scope ) || 'received' !== $previous['status']
					|| 200 !== (int) ( $previous['response']['response']['code'] ?? 0 ) ) { return $denied; }
				$prior[] = [ $name, hash( 'sha256', serialize( $previous ) ) ];
			}
			$rows = self::article_rows( $scope, 'swq_ml_history_api_' );
			if ( ! $rows || array_keys( $rows ) !== array_merge( array_column( $prior, 0 ), [ $key ] ) ) { return $denied; }
			$review = [
				'receipt' => $key, 'receipt_sha256' => $options['receipt-sha256'], 'request_sha256' => $options['request-sha256'], 'prior' => $prior,
				'source_hash' => $options['source-hash'], 'job' => $job_id, 'job_sha256' => $options['job-sha256'],
				'evidence_sha256' => $options['evidence-sha256'], 'error_sha256' => hash( 'sha256', $error ), 'errno' => 7,
				'source_group' => $run['source_group'], 'cursor' => $run['cursor'], 'plan' => $run['plan'], 'actor' => $run['actor'], 'source_id' => $scope['source_id'], 'target' => $scope['target'],
				'approved_at' => gmdate( 'c' ), 'approved_by' => get_current_user_id(), 'accepted_uncertainty' => true,
			];
			if ( ! self::receipt_write( self::review_key( $scope ), null, $review ) ) { return $denied; }
			self::trace_event( 'history_api_review_approved', [ 'receipt' => $key, 'post_id' => $scope['source_id'], 'target_language' => $scope['target'] ] );
			return [ 'status' => 'approved', 'receipt' => $key, 'review_sha256' => hash( 'sha256', serialize( $review ) ) ];
		} );
	}

	/** Read-only. New jobs pin the failing request and the ordered prefix at the HTTP hook.
	 * Pre-upgrade first publications require the operator's exact receipt keys as well. */
	public static function auto_connection_proof( array $job, array $options ) {
		$denied = new WP_Error( 'swq_auto_review_denied', 'Check the failed request, original native job and ordered successful receipts.' );
		$result = $job['results'][0];
		$proof = $result['connection_failure'] ?? null;
		$first = empty( $job['options']['overwrite'] );
		$prefix = $first ? 'swq_ml_auto_api_' : 'swq_ml_overwrite_api_';
		$plan = $first ? hash( 'sha256', $job['options']['auto_task'] ) : ( $proof['plan'] ?? '' );
		$scope = [ 'plan' => $plan, 'source_id' => $job['post_ids'][0], 'target' => $job['target_language'] ];
		$name = $options['receipt'] ?? $proof['receipt'] ?? '';
		if ( self::OPENAI_MODEL !== $job['options']['model_slug'] || ! preg_match( '/^[a-f0-9]{64}$/D', $plan )
			|| ! preg_match( '/^' . $prefix . '[a-f0-9]{64}$/D', $name ) ) { return $denied; }
		$row = self::receipt_read( $name );
		if ( ! is_array( $row ) || ! self::receipt_matches( $row, $scope ) || 'post' !== ( $row['object_kind'] ?? '' )
			|| 'sent' !== ( $row['status'] ?? '' ) || isset( $row['response'] ) || isset( $row['review'] ) || isset( $row['received_at'] )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', $row['request_sha256'] ?? '' ) || empty( $row['attempt'] )
			|| empty( $row['failures'] ) || ! is_array( $row['failures'] ) ) { return $denied; }
		$failure = end( $row['failures'] );
		// Do not infer eligibility from a network error string or a lone sent reservation.
		$errno = $failure['errno'] ?? null;
		$classification = $failure['classification'] ?? '';
		$metrics = $failure['metrics'] ?? [];
		if ( ( $failure['attempt'] ?? '' ) !== $row['attempt'] || ( $failure['sent_at'] ?? '' ) !== $row['sent_at']
			|| empty( $failure['failed_at'] ) || true !== ( $failure['direct'] ?? false )
			|| ! in_array( $errno, [ 6, 7, 28 ], true ) || $errno !== ( $failure['first_errno'] ?? null )
			|| $errno !== ( $failure['reported_errno'] ?? null ) || ! in_array( $classification, [ 'uncertain', 'not_submitted' ], true )
			|| 0 !== ( $metrics['http_code'] ?? null ) || 0 !== ( $metrics['redirect_count'] ?? null )
			|| 0 !== ( $metrics['proxy_code'] ?? null ) || 0 !== ( $metrics['header_size'] ?? null )
			|| ! in_array( $metrics['download'] ?? null, [ 0, 0.0 ], true ) ) { return $denied; }
		if ( null === $proof ) {
			// No old overwrite task can prove the prepared plan with just an option name.
			$endpoint = wp_parse_url( self::OPENAI_CHAT_ENDPOINT );
			if ( ! $first || ! isset( $options['prior'] ) || 7 !== $errno || 'uncertain' !== $classification || 0 !== ( $metrics['request_size'] ?? null )
				|| ! in_array( $metrics['upload'] ?? null, [ 0, 0.0 ], true ) || 'prompt_network_error' !== ( $result['error_code'] ?? '' )
				|| ! str_contains( $result['error'] ?? '', 'cURL error 7: Failed to connect to ' . $endpoint['host'] . ' port ' . $endpoint['port'] . ':' )
				|| strtotime( $row['sent_at'] ) < $job['created_at'] ) { return $denied; }
		}
		$names = isset( $options['prior'] ) ? ( '' === $options['prior'] ? [] : explode( ',', $options['prior'] ) ) : array_column( $proof['prior'] ?? [], 0 );
		$prior = [];
		foreach ( $names as $previous ) {
			if ( ! preg_match( '/^' . $prefix . '[a-f0-9]{64}$/D', $previous ) ) { return $denied; }
			$r = self::receipt_read( $previous );
			if ( ! is_array( $r ) || ! self::receipt_matches( $r, $scope ) || 'post' !== ( $r['object_kind'] ?? '' )
				|| 'received' !== $r['status'] || 200 !== ( $r['response']['response']['code'] ?? null )
				|| empty( $r['response']['body'] ) || empty( $r['request_sha256'] ) ) { return $denied; }
			$prior[] = [ $previous, hash( 'sha256', serialize( $r ) ) ];
		}
		$checked = [
			'receipt' => $name, 'request_sha256' => $row['request_sha256'], 'receipt_sha256' => hash( 'sha256', serialize( $row ) ),
			'prior' => $prior, 'plan' => $plan, 'classification' => $failure['classification'],
		];
		if ( null === $proof ) {
			$rows = self::article_rows( $scope, $prefix );
			if ( ! $rows || array_keys( $rows ) !== array_merge( $names, [ $name ] ) || $rows[$name] !== $row ) { return $denied; }
		}
		if ( null !== $proof && $proof !== $checked ) { return $denied; }
		return $checked + [ 'errno' => $errno, 'attempt' => $row['attempt'], 'sent_at' => $row['sent_at'], 'failed_at' => $failure['failed_at'],
			'metrics' => array_intersect_key( $metrics, array_flip( [ 'http_code', 'connects', 'request_size', 'upload', 'download' ] ) ),
			'job' => $job['id'], 'job_sha256' => hash( 'sha256', serialize( $job ) ) ];
	}

	/** Immutable job fields only. The existing item mutex protects the scheduled delivery. */
	private static function worker_identity( array $job ): string {
		unset( $job['swq_connect_retry'] );
		return hash( 'sha256', serialize( $job ) );
	}

	private static function start_connection_worker( array $job ) {
		$scope = self::$history_receipts;
		$auto = isset( $scope['connection_task'] );
		if ( $auto ) {
			$identity = $scope['connection_identity'];
			$guard = $job['swq_connect_retry'] ?? $scope['connection_review'];
		} else {
			$run = self::receipt_read( 'swq_ml_history_run_' . $scope['target'] );
			if ( ! is_array( $run ) || $job['id'] !== $run['job_id'] || ( $job['user_id'] ?? null ) !== $run['actor']
				|| get_current_user_id() !== $run['actor'] ) { return self::receipt_error(); }
			$identity = $run['source_hash'];
			$guard = $job['swq_connect_retry'] ?? self::receipt_read( self::review_key( $scope ) );
		}
		if ( is_wp_error( $guard ) || $job['post_ids'] !== [ $scope['source_id'] ] ) { return self::receipt_error(); }
		if ( ! $auto && isset( $guard['accepted_uncertainty'] ) && ! self::history_approval_matches( $run, $guard ) ) { return self::receipt_error(); }
		if ( $auto && isset( $guard['accepted_uncertainty'] ) ) {
			$preview = $guard;
			unset( $preview['review_sha256'], $preview['evidence_sha256'], $preview['accepted_uncertainty'], $preview['approved_by'], $preview['approved_at'] );
			if ( empty( $scope['retry_confirmed'] ) || empty( $guard['approved_by'] ) || empty( $guard['evidence_sha256'] )
				|| ( $guard['review_sha256'] ?? '' ) !== hash( 'sha256', serialize( $preview ) )
				|| $guard['task'] !== $scope['connection_task'] || $guard['target'] !== $scope['target'] || $guard['source_id'] !== $scope['source_id'] ) {
				return self::receipt_error();
			}
		}
		if ( null !== $guard && ( empty( $guard['receipt'] ) || ! is_array( $guard['prior'] ?? null ) || self::OPENAI_MODEL !== $job['options']['model_slug']
			|| ( $guard['source_hash'] ?? null ) !== $identity || ! self::retry_scope_valid( $scope, $identity, $job['id'], 'running' ) ) ) {
			return self::receipt_error();
		}
		$group = SWQ_Multilingual_Relations::group( 'post', $scope['source_id'] );
		if ( is_wp_error( $group ) || ( ! $auto && $group !== $run['source_group'] ) ) { return self::receipt_error(); }
		self::$connection_worker = [ 'group' => $group, 'job' => $job['id'], 'job_sha256' => self::worker_identity( $job ), 'source_hash' => $identity, 'guard' => $guard, 'seen' => [] ];
		return true;
	}

	private static function consume_retry( array $guard, array $row ) {
		$worker = self::$connection_worker;
		$scope = self::$history_receipts;
		$denied = new WP_Error( 'swq_history_api_unconfirmed', 'No valid unused recovery for this request.' );
		$job = self::receipt_read( self::$queue_option );
		if ( ! is_array( $job ) || self::worker_identity( $job ) !== $worker['job_sha256'] || isset( $row['response'] ) || isset( $row['review'] )
			|| hash( 'sha256', serialize( $row ) ) !== $guard['receipt_sha256'] || ! self::retry_scope_valid( $scope, $guard['source_hash'], $worker['job'], 'running' ) ) { return $denied; }
		// Do not consume when a previously replayed unit changed during this worker.
		foreach ( $guard['prior'] as [ $name, $digest ] ) {
			$previous = self::receipt_read( $name );
			if ( ! is_array( $previous ) || 200 !== ( $previous['response']['response']['code'] ?? null )
				|| hash( 'sha256', serialize( $previous ) ) !== $digest ) { return $denied; }
		}
		$next = $row;
		if ( ! empty( $guard['accepted_uncertainty'] ) ) {
			$original = self::receipt_read( 'slytranslate_queue_job_' . $guard['job'] );
			$automatic = isset( $scope['connection_task'] );
			$approved = $automatic ? $scope['connection_review'] : self::receipt_read( self::review_key( $scope ) );
			if ( empty( $scope['retry_confirmed'] ) || empty( $worker['in_units'] )
				|| ( ! $automatic && ( empty( self::$state['payload_chars'] ) || self::$state['post_id'] !== $scope['source_id'] ) )
				|| $guard !== $approved || ! is_array( $original ) || $worker['job'] === $guard['job']
				|| ( ! $automatic && ( $original['user_id'] ?? null ) !== $guard['actor'] )
				|| hash( 'sha256', serialize( $original ) ) !== $guard['job_sha256'] || $original['options'] !== $job['options'] ) { return $denied; }
			// This CAS is the sole consumption record. Never reset it, including after a crash.
			$next['review'] = [ 'original' => $row, 'review_sha256' => hash( 'sha256', serialize( $guard ) ), 'consumed_at' => gmdate( 'c' ), 'job' => $worker['job'] ];
			if ( $automatic ) {
				$next['review'] += array_intersect_key( $guard, array_flip( [ 'task', 'event', 'evidence_sha256', 'approved_at', 'approved_by', 'job_sha256' ] ) );
			}
			$event = 'history_api_review_consumed';
		} else {
			if ( empty( $row['failures'] ) || ! is_array( $row['failures'] ) ) { return $denied; }
			$last = end( $row['failures'] );
			if ( $guard !== ( $job['swq_connect_retry'] ?? null ) || $guard['job'] !== $worker['job'] || $guard['job_sha256'] !== $worker['job_sha256']
				|| time() < $guard['not_before'] || count( $row['failures'] ) > 2 || 'not_submitted' !== ( $last['classification'] ?? '' )
				|| $last['attempt'] !== $row['attempt'] ) { return $denied; }
			$event = 'history_api_connection_retry';
		}
		$result = self::begin_attempt( $guard['receipt'], $row, $next, $guard['request_sha256'], $event );
		if ( false === $result ) { self::$connection_worker['guard'] = null; }
		return $result;
	}

	/** Keep the same native job unfinished. Its ordinary WP-Cron event and history tick handle recovery. */
	private static function defer_connection( array &$job ): bool {
		$worker = self::$connection_worker;
		$retry = $worker['defer'] ?? null;
		if ( ! $retry || self::worker_identity( $job ) !== $worker['job_sha256']
			|| ! self::retry_scope_valid( self::$history_receipts, $worker['source_hash'], $worker['job'], 'running' ) ) { return false; }
		$args = [ $job['id'], self::$history_receipts['source_id'] ];
		$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
		$job['swq_connect_retry'] = $retry + array_intersect_key( $worker, array_flip( [ 'job', 'job_sha256', 'source_hash' ] ) );
		update_option( self::$queue_option, $job, false );
		if ( self::fresh_queue_job( self::$queue_option ) !== $job || ( ! wp_next_scheduled( $hook, $args ) && true !== wp_schedule_single_event( $retry['not_before'], $hook, $args, true ) ) ) { return false; }
		self::trace_event( 'history_api_connection_deferred', [ 'receipt' => $retry['receipt'], 'not_before' => $retry['not_before'], 'post_id' => $args[1], 'target_language' => $job['target_language'] ] );
		return true;
	}

	private static function guard_openai_response( $response, array $args, bool $record_usage = true ) {
		$request = self::decode_request_body( $args['body'] ?? '' );
		if ( 'POST' !== strtoupper( (string) ( $args['method'] ?? 'GET' ) )
			|| ! is_string( $request['model'] ?? null ) || ! self::is_openai_model( $request['model'] )
			|| is_wp_error( $response ) ) {
			return $response;
		}
		if ( ! is_array( $response ) ) {
			return new WP_Error( 'swq_openai_response_invalid', 'GPT-6.2 Sol returned an invalid HTTP response.' );
		}
		$status = (int) ( $response['response']['code'] ?? 0 );
		if ( $status < 200 || $status >= 300 ) {
			return new WP_Error( 'swq_openai_http_error', sprintf( 'GPT-6.2 Sol returned HTTP %d.', $status ) );
		}
		$decoded = is_string( $response['body'] ?? null ) ? self::decode_request_body( $response['body'] ) : [];
		if ( isset( $decoded['error'] ) || 'chat.completion' !== ( $decoded['object'] ?? null )
			|| ! is_array( $decoded['choices'] ?? null )
			|| 1 !== count( $decoded['choices'] ) || ! is_array( $decoded['choices'][0] ?? null ) ) {
			return new WP_Error( 'swq_openai_response_invalid', 'GPT-6.2 Sol returned no single valid completion choice.' );
		}
		if ( self::OPENAI_MODEL !== ( $decoded['model'] ?? null ) ) {
			return new WP_Error( 'swq_openai_response_model_mismatch', 'The response did not identify GPT-6.2 Sol as its model.' );
		}
		if ( $record_usage ) { self::record_openai_usage( $decoded ); }
		$choice = $decoded['choices'][0];
		$message = $choice['message'] ?? null;
		$finish = $choice['finish_reason'] ?? null;
		$budget = (int) ( $request['max_completion_tokens'] ?? 0 );
		$used = $decoded['usage']['completion_tokens'] ?? 0;
		if ( 0 !== ( $choice['index'] ?? null ) || ! is_int( $used ) || $used < 0 ) {
			return new WP_Error( 'swq_openai_response_invalid', 'GPT-6.2 Sol returned invalid completion metadata.' );
		}
		if ( 'length' === $finish || ( $budget > 0 && $used >= $budget ) ) {
			return new WP_Error( 'swq_openai_output_truncated', 'GPT-6.2 Sol exhausted its completion budget.' );
		}
		if ( 'stop' !== $finish || ! is_array( $message ) || 'assistant' !== ( $message['role'] ?? null )
			|| [] !== ( $message['tool_calls'] ?? [] ) || null !== ( $message['function_call'] ?? null ) ) {
			return new WP_Error( 'swq_openai_response_incomplete', 'GPT-6.2 Sol did not return a completed text answer.' );
		}
		if ( null !== ( $message['refusal'] ?? null ) && '' !== $message['refusal'] ) {
			return new WP_Error( 'swq_openai_refusal', 'GPT-6.2 Sol refused the translation.' );
		}
		$content = $message['content'] ?? null;
		if ( ! is_string( $content ) || '' === trim( $content ) ) {
			return new WP_Error( 'swq_openai_final_content_missing', 'GPT-6.2 Sol returned no final translation text.' );
		}
		if ( self::$state['active'] && self::OPENAI_MODEL === self::$selected_model
			&& 1 === self::$state['request_count'] && ! empty( self::$state['request_allowed'] ) ) {
			self::$state['verified_content'] = $content;
		}
		self::trace_event( 'openai_response_checked', [ 'model' => self::OPENAI_MODEL, 'finish_reason' => $finish, 'completion_tokens' => $used ] );
		return $response;
	}

	public static function guard_full_article_request( $preempt, array $parsed_args, string $url ) {
		if (
			self::is_zhipu_chat_endpoint( $url )
			&& 'POST' === strtoupper( (string) ( $parsed_args['method'] ?? 'GET' ) )
		) {
			$trace_body = self::decode_request_body( $parsed_args['body'] ?? '' );
			self::trace_event(
				'pre_http_request_seen',
				[
					'active'             => self::$state['active'],
					'preempt_type'       => self::value_type( $preempt ),
					'model'              => (string) ( $trace_body['model'] ?? '' ),
					'max_tokens'         => isset( $trace_body['max_tokens'] ) ? (int) $trace_body['max_tokens'] : null,
					'message_text_chars' => self::request_message_text_chars( $trace_body ),
				]
			);
		}

		// Model discovery may perform GET/HEAD requests. During a raw translation
		// all generation attempts (including other connector protocols) must pass
		// this guard before any provider sees the article.
		$method = strtoupper( (string) ( $parsed_args['method'] ?? 'GET' ) );
		if ( ( ! self::$state['active'] && ! self::$native_meta_translation ) || in_array( $method, [ 'GET', 'HEAD' ], true ) ) {
			return $preempt;
		}

		$body = self::decode_request_body( $parsed_args['body'] ?? '' );
		$model = is_string( $body['model'] ?? null ) ? strtolower( trim( $body['model'] ) ) : '';
		if ( self::$state['active'] ) {
			self::$state['request_count']++;
			self::$state['request_model'] = $model;
			self::trace_event( 'full_article_request_counted', [ 'request_count' => self::$state['request_count'] ] );
			if ( self::$state['request_count'] > 1 ) {
				return new WP_Error( 'swq_full_article_second_request_blocked', 'Each raw translation allows exactly one model request. A retry or fallback request was blocked.' );
			}
		}

		if ( self::$selected_model !== $model && ( self::is_glm53_model( self::$selected_model ) || self::is_openai_model( self::$selected_model ) || '' !== $model ) ) {
			return new WP_Error(
				'swq_full_article_request_model_mismatch',
				sprintf(
					'Translation requires %s, but the actual request used "%s".',
					self::$selected_model,
					'' !== $model ? $model : 'unknown'
				)
			);
		}

		$openai = self::OPENAI_MODEL === self::$selected_model;
		if ( 'POST' !== $method || ( $openai && self::OPENAI_CHAT_ENDPOINT !== $url ) || ( self::is_glm53_model( self::$selected_model ) && ! self::is_zhipu_chat_endpoint( $url ) ) ) {
			return new WP_Error(
				'swq_full_article_request_provider_mismatch',
				'The actual translation endpoint does not match the selected model provider.'
			);
		}
		if ( $openai ) {
			$budget = $body['max_completion_tokens'] ?? null;
			if ( self::OPENAI_MODEL !== ( $body['model'] ?? null ) || self::OPENAI_REASONING_EFFORT !== ( $body['reasoning_effort'] ?? null )
				|| false !== ( $body['stream'] ?? null ) || self::OPENAI_MAX_COMPLETION_TOKENS !== $budget
				|| 0 !== ( $parsed_args['redirection'] ?? null ) || ! is_array( $body['messages'] ?? null )
				|| (float) ( $parsed_args['timeout'] ?? 0 ) < self::FULL_ARTICLE_TIMEOUT
				|| self::request_message_text_chars( $body ) < 1
				|| array_diff( array_keys( $body ), [ 'model', 'messages', 'reasoning_effort', 'max_completion_tokens', 'stream' ] ) ) {
				return new WP_Error( 'swq_openai_request_invalid', 'GPT-6.2 Sol request parameters were invalid after HTTP filters.' );
			}
			if ( false !== $preempt ) {
				return is_wp_error( $preempt ) ? $preempt : new WP_Error( 'swq_openai_request_preempted', 'GPT-6.2 Sol request was preempted before transport.' );
			}
			if ( self::$state['active'] ) {
				self::$state['max_tokens'] = $budget;
			}
		}
		if ( self::$state['active'] ) {
			self::$state['request_allowed'] = true;
		}

		return $openai ? self::history_request_receipt( $preempt, $parsed_args ) : $preempt;
	}


	private static function with_translation_model( array $input, callable $callback ) {
		$model = SlyTranslate\TranslationRuntime::normalize_requested_model_slug( $input['model_slug'] ?? '' );
		if ( '' === $model ) {
			$model = (string) ( SlyTranslate\TranslationRuntime::get_runtime_context()['model_slug'] ?? '' );
		}
		if ( '' === $model ) {
			$model = self::OPENAI_MODEL;
		}
		$previous = self::$selected_model;
		$model = self::is_openai_model( $model ) ? self::OPENAI_MODEL : $model;
		self::$selected_model = strtolower( trim( $model ) );
		try {
			return SlyTranslate\TranslationRuntime::with_model_slug_override( [ 'model_slug' => $model ], $callback );
		} finally {
			self::$selected_model = $previous;
		}
	}

	public static function translate_article( $input ) {
		$input = is_array( $input ) ? $input : [];
		$post_id = absint( $input['post_id'] ?? 0 );
		if ( $post_id < 1 ) {
			return new WP_Error( 'invalid_post_id', 'A valid source post ID is required.' );
		}
		if ( function_exists( 'PLL' ) && ! class_exists( 'SWQ_Multilingual_Relations' ) ) {
			return new WP_Error( 'swq_multilingual_dependency_missing', 'Install the matching multilingual relations MU plugin before translating articles.' );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'forbidden', 'You are not allowed to translate this content item.', [ 'status' => 403 ] );
		}
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			unset( $input['additional_prompt'] );
		}
		if ( '' === self::$queue_option && class_exists( 'SWQ_Multilingual_Relations' )
			&& ( SWQ_Multilingual_Relations::ordinary_queue_required( sanitize_key( $input['target_language'] ?? '' ) )
				|| ( ! empty( $input['overwrite'] ) && SWQ_Multilingual_Relations::auto_configured() ) ) ) {
			$input['post_ids'] = [ $post_id ];
			$input['background'] = true;
			$submission = self::translate_bulk( $input );
			if ( is_wp_error( $submission ) ) { return $submission; }
			return [ 'source_post_id' => $post_id, 'target_language' => sanitize_key( $input['target_language'] ), 'queued' => true ] + $submission['tasks'][$post_id];
		}
		ignore_user_abort( true );
		// A whole job can contain multiple long model requests. HTTP timeouts remain bounded.
		set_time_limit( 0 );
		if ( '' === self::$queue_option ) {
			SlyTranslate\TranslationProgressTracker::clear_cancelled();
		}
		$previous_context = self::$translation_context;
		self::$translation_context = [ 'post_id' => $post_id, 'target_language' => sanitize_key( $input['target_language'] ?? '' ) ];
		if ( 'swq_ml_auto_api_' === ( self::$history_receipts['receipt_prefix'] ?? '' ) ) { self::$translation_context['operation'] = 'automatic_post'; }
		$previous_receipts = self::$history_receipts;
		self::trace_event( 'article_entry', self::$translation_context );
		try {
			return self::with_translation_model( $input, static fn() => self::run_full_article_job( $input ) );
		} finally {
			self::$history_receipts = $previous_receipts;
			SlyTranslate\TranslationProgressTracker::clear_progress( $post_id );
			self::$translation_context = $previous_context;
		}
	}

	/** Single field entry used by taxonomy and media workflows as well as editor text. */
	public static function translate_auxiliary( string $text, string $to, string $from, string $field, string $hint = '', array $input = [] ) {
		if ( '' === trim( $text ) ) {
			return $text;
		}
		return self::with_translation_model( $input, static fn() => self::translate_field_value( $text, $to, $from, $field, $field, 0, $hint ) );
	}

	/** Translate a bounded batch of independent taxonomy fields through the same verified transport. */
	public static function translate_term_units( array $units, string $to, string $from, array $input = [] ) {
		if ( ! $units || count( $units ) > 256 || $to === $from || '' === $to || '' === $from ) {
			return new WP_Error( 'swq_term_batch_invalid', 'Provide 1–256 unique taxonomy fields and different languages.' );
		}
		$sources = [];
		foreach ( $units as $unit ) {
			$id = $unit['id'] ?? null;
			$text = $unit['text'] ?? null;
			$field = $unit['field'] ?? null;
			if ( ! is_string( $id ) || ! preg_match( '/^[1-9][0-9]*:(?:name|description)$/D', $id ) || isset( $sources[$id] ) || ! is_string( $text ) || '' === trim( $text ) || ! in_array( $field, [ 'name', 'description' ], true ) || ! str_ends_with( $id, ':' . $field ) ) {
				return new WP_Error( 'swq_term_batch_invalid', 'Invalid or duplicate taxonomy field identity.' );
			}
			$sources[$id] = $unit;
		}
		$protected_units = $sources;
		$url_maps = [];
		$next_url = 0;
		foreach ( $sources as $id => $unit ) {
			$url_maps[$id] = [];
			$protected_units[$id]['text'] = self::protect_urls( $unit['text'], $url_maps[$id], $next_url );
			if ( is_wp_error( $protected_units[$id]['text'] ) ) { return $protected_units[$id]['text']; }
			$next_url += count( $url_maps[$id] );
		}
		$payload = wp_json_encode( array_values( $protected_units ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( ! is_string( $payload ) ) {
			return new WP_Error( 'swq_term_batch_invalid', 'The taxonomy fields could not be encoded.' );
		}
		$prompt = self::build_field_prompt( '', 'taxonomy JSON batch', $to ) . "\n\n" . self::URL_RULE . "\n" .
			'The input is one JSON array of independent taxonomy fields. Return exactly one JSON array of objects with the original string id and translated string text, no other keys. Each id must occur exactly once; keep the input order and all ids unchanged. Translate every text value independently. A name is a concise taxonomy label; a description is natural prose. Preserve product names, identifiers and URLs; legitimate unchanged names and target-language Han characters are allowed. Use the normal target-language name for each concept without introducing extra qualifiers or reconciling distinct names. Do not combine or omit entries. The JSON structure is mandatory; do not use Markdown fences.';
		if ( $next_url ) { $prompt .= "\n" . self::URL_TOKEN_RULE; }
		$previous_context = self::$translation_context;
		self::$translation_context = [ 'taxonomy_batch' => hash( 'sha256', $payload ), 'target_language' => $to, 'unit_count' => count( $sources ) ];
		try {
			return self::with_translation_model( $input, static function () use ( $payload, $to, $from, $prompt, $sources, $protected_units, $url_maps ) {
				$raw = self::translate_raw( $payload, $to, $from, $prompt );
				if ( is_wp_error( $raw ) ) {
					return $raw;
				}
				$rows = json_decode( self::unwrap_model_output( (string) $raw ), true );
				if ( ! is_array( $rows ) || ! array_is_list( $rows ) ) {
					return new WP_Error( 'swq_term_batch_response', 'The model response is not a JSON list.' );
				}
				$results = [];
				foreach ( $rows as $row ) {
					$id = $row['id'] ?? null;
					$text = $row['text'] ?? null;
					if ( ! is_array( $row ) || count( $row ) !== 2 || ! is_string( $id ) || ! isset( $sources[$id] ) || isset( $results[$id] ) || ! is_string( $text ) ) {
						return new WP_Error( 'swq_term_batch_response', 'The model response contains an unknown, malformed or duplicate identity.' );
					}
					$results[$id] = $text;
				}
				$valid = [];
				$errors = [];
				$rejected = [];
				foreach ( $sources as $id => $unit ) {
					if ( ! isset( $results[$id] ) ) {
						$errors[$id] = 'swq_term_batch_missing_id';
						continue;
					}
					$text = $results[$id];
					$protected_check = self::validate_exact_urls( $protected_units[$id]['text'], $text );
					if ( is_wp_error( $protected_check ) ) {
						$errors[$id] = $protected_check->get_error_code();
						$rejected[$id] = $text;
						continue;
					}
					$restored = self::restore_checked_urls( $text, $url_maps[$id] );
					if ( is_wp_error( $restored ) ) {
						$errors[$id] = $restored->get_error_code();
						$rejected[$id] = $text;
						continue;
					}
					$text = $restored;
					if ( 'name' === $unit['field'] && ( preg_match( '/[\r\n]/', $text ) || self::char_length( $text ) > 200 ) ) {
						$errors[$id] = 'swq_term_batch_invalid_name';
						$rejected[$id] = $text;
						continue;
					}
					$validated = self::validate_field_value( $unit['text'], $text, $to, 'taxonomy_' . $unit['field'], $id, 0 );
					if ( is_wp_error( $validated ) ) {
						$code = $validated->get_error_code();
						if ( 'swq_field_translation_failed' === $code && preg_match( '/\breason=([a-z0-9_]+)\./D', $validated->get_error_message(), $match ) ) {
							$code = $match[1];
						}
						$errors[$id] = $code;
						$rejected[$id] = $text;
					} else {
						$valid[$id] = $validated;
					}
				}
				return [ 'translations' => $valid, 'errors' => $errors, 'rejected' => $rejected ];
			} );
		} finally {
			self::$translation_context = $previous_context;
		}
	}

	private static function translation_callbacks(): array {
		return [
			'ai-translate/translate-content'      => 'translate_article',
			'ai-translate/translate-content-bulk' => 'translate_bulk',
			'ai-translate/translate-text'         => 'translate_editor_text',
			'ai-translate/translate-blocks'       => 'translate_editor_blocks',
			'ai-translate/prepare-client-translation' => 'prepare_client_translation',
			'ai-translate/prepare-client-translation-bulk' => 'prepare_client_translation_bulk',
			'ai-translate/apply-client-translation' => 'apply_client_translation',
			'ai-translate/apply-client-translation-bulk' => 'apply_client_translation_bulk',
			'ai-translate/cancel-translation' => 'cancel_translation',
		];
	}

	public static function register_translation_ability( array $args, string $name ): array {
		$callbacks = self::translation_callbacks();
		if ( isset( $callbacks[$name] ) ) {
			$args['execute_callback'] = [ self::class, $callbacks[$name] ];
			if ( isset( $args['input_schema']['properties']['post_status'] ) ) {
				$args['input_schema']['properties']['post_status']['description'] = 'New translations are drafts; overwrites retain the current target status.';
			}
			if ( 'ai-translate/translate-content' === $name ) {
				$schema = &$args['output_schema'];
				$schema['properties']['queued'] = [ 'type' => 'boolean' ];
				$schema['properties']['task_key'] = [ 'type' => 'string' ];
				$schema['properties']['job_id'] = [ 'type' => 'string' ];
				$schema['properties']['status'] = [ 'type' => 'string' ];
				$schema['required'] = [ 'source_post_id' ];
				$schema['anyOf'] = [
					[ 'required' => [ 'translated_post_id' ] ],
					[ 'required' => [ 'queued', 'task_key', 'target_language' ] ],
				];
				unset( $schema );
			}
			if ( 'ai-translate/translate-content-bulk' === $name ) {
				$args['output_schema']['properties']['tasks'] = [ 'type' => 'object', 'description' => 'Per-source business tasks. Read the task key in the shared coordinator until a native job is dispatched.' ];
				$args['output_schema']['properties']['job_id']['description'] = 'Native job identifier if dispatched. Empty while waiting for a coordinator boundary.';
			}
			if ( in_array( $name, [ 'ai-translate/translate-content-bulk', 'ai-translate/apply-client-translation-bulk' ], true ) ) {
				$args['output_schema']['properties']['results']['items']['properties']['error']['type'] = [ 'string', 'null' ];
			}
		}
		return $args;
	}

	public static function register_translation_routes( array $endpoints ): array {
		foreach ( self::translation_callbacks() as $name => $method ) {
			$route = '/ai-translate/v1/' . $name . '/run';
			foreach ( $endpoints[$route] ?? [] as $index => $endpoint ) {
				if ( is_array( $endpoint ) && isset( $endpoint['callback'] ) ) {
					$endpoints[$route][$index]['callback'] = static fn( WP_REST_Request $request ) => self::$method( self::get_rest_input( $request ) );
				}
			}
		}
		return $endpoints;
	}

	public static function replace_native_handlers(): void {
		if ( ! class_exists( 'SlyTranslate\\TranslationQueue' ) ) {
			return;
		}
		// 1.11.4 has no worker callback filter. Keep its enqueue, schedule, status
		// and cancel APIs and replace only the action that executes one post.
		$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
		remove_action( $hook, [ SlyTranslate\TranslationQueue::class, 'process_queued_translation' ], 10 );
		add_action( $hook, [ self::class, 'process_queued_translation' ], 10, 2 );
		remove_action( 'transition_post_status', [ SlyTranslate\AutoPublishTranslationService::class, 'handle_transition_post_status' ], 10 );
		add_action( 'transition_post_status', [ self::class, 'handle_auto_publish' ], 10, 3 );
		remove_action( 'admin_post_slytranslate_single', [ SlyTranslate\ListTableTranslation::class, 'handle_single_translate' ] );
		add_action( 'admin_post_slytranslate_single', [ self::class, 'handle_single_translate' ] );
		add_action( 'current_screen', [ self::class, 'replace_legacy_bulk_handler' ], 20 );
		// Polylang provides a creation-only media hook, after its own copy hooks.
		remove_action( 'pll_translate_media', [ SlyTranslate\MediaTranslationService::class, 'handle_pll_translate_media' ], 10 );
		add_action( 'pll_translate_media', [ self::class, 'translate_new_media_text' ], 20, 3 );
	}

	public static function handle_auto_publish( $new, $old, $post ): void {
		if ( 'publish' !== $new || 'publish' === $old || ! $post instanceof WP_Post || '1' !== get_option( 'slytranslate_new_post', '0' ) ) {
			return;
		}
		if ( class_exists( 'SWQ_Multilingual_Relations' ) && SWQ_Multilingual_Relations::auto_configured() ) { return; }
		$previous_user = get_current_user_id();
		// A scheduled WordPress publication runs without a browser session. The
		// source author is the natural actor; never silently use an administrator.
		if ( ! $previous_user ) {
			wp_set_current_user( (int) $post->post_author );
		}
		try {
			if ( get_current_user_id() && current_user_can( 'edit_post', $post->ID ) ) {
				SlyTranslate\AutoPublishTranslationService::handle_transition_post_status( $new, $old, $post );
			}
		} finally {
			if ( $previous_user !== get_current_user_id() ) {
				wp_set_current_user( $previous_user );
			}
		}
	}

	public static function translate_editor_text( $input ) {
		return self::translate_editor_value( $input, 'text' );
	}

	public static function translate_editor_blocks( $input ) {
		return self::translate_editor_value( $input, 'content' );
	}

	private static function translate_editor_value( $input, string $field ) {
		$input = is_array( $input ) ? $input : [];
		$text = $input[$field] ?? '';
		$from = sanitize_key( $input['source_language'] ?? '' );
		$to = sanitize_key( $input['target_language'] ?? '' );
		if ( ! is_string( $text ) || '' === trim( $text ) || '' === $from || '' === $to ) {
			return new WP_Error( 'swq_translation_invalid_input', 'Source text and both languages are required.' );
		}
		SlyTranslate\TranslationProgressTracker::clear_cancelled();
		$hint = mb_substr( sanitize_textarea_field( $input['additional_prompt'] ?? '' ), 0, 2000 );
		$result = 'content' === $field
			? self::with_translation_model( $input, static fn() => self::translate_full_content( $text, $to, $from, $hint, 0, '', '' ) )
			: self::translate_auxiliary( $text, $to, $from, 'text', $hint, $input );
		return is_wp_error( $result ) ? $result : [ 'translated_' . $field => $result, 'source_language' => $from, 'target_language' => $to ];
	}

	public static function translate_bulk( $input ) {
		$input = is_array( $input ) ? $input : [];
		$to = sanitize_key( $input['target_language'] ?? '' );
		if ( '' === $to ) {
			return new WP_Error( 'missing_target_language', 'Target language is required.' );
		}
		$ids = SlyTranslate\TranslationQueryService::resolve_bulk_source_post_ids( $input );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			unset( $input['additional_prompt'] );
		}
		$summary = [ 'results' => [], 'total' => count( $ids ), 'succeeded' => 0, 'failed' => 0, 'skipped' => 0 ];
		$managed = class_exists( 'SWQ_Multilingual_Relations' ) && ( SWQ_Multilingual_Relations::ordinary_queue_required( $to )
			|| ( ( ! empty( $input['overwrite'] ) || ! empty( $input['background'] ) ) && SWQ_Multilingual_Relations::auto_configured() ) );
		if ( $managed || ! empty( $input['background'] ) ) {
			return self::with_translation_model( $input, static function () use ( $ids, $to, $input, $summary, $managed ) {
				$input['model_slug'] = self::$selected_model;
				$options = array_intersect_key( $input, array_flip( [ 'post_status', 'overwrite', 'translate_title', 'additional_prompt', 'source_language', 'model_slug' ] ) );
				if ( $managed || ! empty( $options['overwrite'] ) ) {
					if ( ! class_exists( 'SWQ_Multilingual_Relations' ) ) { return new WP_Error( 'swq_multilingual_dependency_missing', 'The shared coordinator is required.' ); }
					$tasks = [];
					foreach ( $ids as $id ) {
						$task = SWQ_Multilingual_Relations::submit_ordinary( $id, $to, $options );
						if ( is_wp_error( $task ) ) {
							$task->add_data( [ 'submitted' => $tasks, 'source_post_id' => $id ] );
							return $task;
						}
						$tasks[$id] = $task;
					}
					return $summary + [ 'queued' => true, 'tasks' => $tasks, 'job_id' => count( $tasks ) === 1 ? reset( $tasks )['job_id'] : '' ];
				}
				$queued = self::enqueue_coordinated( $ids, $to, $options );
				return is_wp_error( $queued ) ? $queued : $summary + [ 'queued' => true, 'job_id' => $queued['job_id'] ];
			} );
		}
		foreach ( $ids as $id ) {
			$input['post_id'] = $id;
			self::add_bulk_result( $summary, $id, self::translate_article( $input ) );
		}
		return $summary;
	}

	/** Native dispatch belongs to the coordinator. Public inputs cannot supply
	 * a history plan or task pointer to bypass ordinary admission. */
	public static function enqueue_coordinated( array $ids, string $target, array $options ) {
		return self::with_translation_model( $options, static function () use ( $ids, $target, $options ) {
			$options['model_slug'] = self::$selected_model;
			$job = SlyTranslate\TranslationQueue::enqueue_bulk( $ids, $target, $options );
			return is_wp_error( $job ) ? $job : $job + [ 'queued' => true ];
		} );
	}

	private static function add_bulk_result( array &$summary, int $post_id, $result ): void {
		$error = is_wp_error( $result );
		$skip = $error && in_array( $result->get_error_code(), [ 'translation_exists', 'same_language' ], true );
		$status = $skip ? 'skipped' : ( $error ? 'failed' : 'success' );
		++$summary[ $skip ? 'skipped' : ( $error ? 'failed' : 'succeeded' ) ];
		$id = $error ? 0 : absint( $result['translated_post_id'] );
		$summary['results'][] = [
			'source_post_id' => $post_id, 'translated_post_id' => $id,
			'status' => $status, 'error' => $error ? $result->get_error_message() : null,
			'edit_link' => $id ? (string) get_edit_post_link( $id, 'raw' ) : '',
		];
		if ( $error && ( ! empty( $summary['options']['history_plan'] ) || ! empty( $summary['options']['auto_task'] ) ) ) {
			// Preserve the actual WP_Error code before the native result loses it.
			$last = array_key_last( $summary['results'] );
			$summary['results'][ $last ]['error_code'] = (string) $result->get_error_code();
			if ( isset( self::$connection_worker['failure'] ) ) {
				$summary['results'][ $last ]['connection_failure'] = self::$connection_worker['failure'];
			}
			$diagnosis = $result->get_error_data();
			if ( in_array( $result->get_error_code(), [ 'swq_openai_url_drift', 'swq_url_source_boundary_ambiguous' ], true ) && is_array( $diagnosis['history_diagnosis'] ?? null ) ) {
				$summary['results'][ $last ]['history_diagnosis'] = $diagnosis['history_diagnosis'];
			}
		}
		if ( $id && self::$history_receipts ) {
			$last = array_key_last( $summary['results'] );
			$summary['results'][$last]['body_sha256'] = hash( 'sha256', (string) get_post_field( 'post_content', $id, 'raw' ) );
			$summary['results'][$last]['title_sha256'] = hash( 'sha256', (string) get_post_field( 'post_title', $id, 'raw' ) );
			$summary['results'][$last]['excerpt_sha256'] = hash( 'sha256', (string) get_post_field( 'post_excerpt', $id, 'raw' ) );
			$summary['results'][$last]['featured_image_sync'] = $result['featured_image_sync'] ?? [];
		}
	}

	private static function fresh_queue_job( string $key ): ?array {
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$job = get_option( $key );
		return is_array( $job ) ? $job : null;
	}

	private static function queue_result_lock( string $key ): string {
		global $wpdb;
		return 'swq_job_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':' . $key ), 0, 48 );
	}

	public static function cancel_translation( $input ) {
		global $wpdb;
		$input = is_array( $input ) ? $input : [];
		$job_id = sanitize_key( $input['job_id'] ?? '' );
		if ( '' === $job_id ) {
			return SlyTranslate\AI_Translate::execute_cancel_translation( $input );
		}
		$lock = self::queue_result_lock( 'slytranslate_queue_job_' . $job_id );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new WP_Error( 'swq_queue_busy', 'Queue status is being updated. Retry cancellation.' );
		}
		try {
			self::fresh_queue_job( 'slytranslate_queue_job_' . $job_id );
			return SlyTranslate\AI_Translate::execute_cancel_translation( $input );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	private static function translation_cancelled(): bool {
		if ( '' !== self::$queue_option ) {
			return 'cancelled' === ( self::fresh_queue_job( self::$queue_option )['status'] ?? 'cancelled' );
		}
		return SlyTranslate\TranslationProgressTracker::is_cancelled();
	}

	public static function process_queued_translation( $job_id, $post_id ): void {
		global $wpdb;
		$post_id = absint( $post_id );
		$key = 'slytranslate_queue_job_' . sanitize_key( (string) $job_id );
		$job = self::fresh_queue_job( $key );
		if ( ! $job || ! in_array( $post_id, $job['post_ids'], true ) || in_array( $job['status'], [ 'completed', 'cancelled' ], true ) ) {
			return;
		}
		// Deduplicate delivery of the same queue item. Different posts may run in parallel.
		$lock = 'swq_item_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':' . $key . ':' . $post_id ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
			return;
		}
		$previous_user = get_current_user_id();
		try {
			$job = self::fresh_queue_job( $key );
			if ( ! $job || in_array( $job['status'], [ 'completed', 'cancelled' ], true ) || in_array( $post_id, array_column( $job['results'], 'source_post_id' ), true ) ) {
				return;
			}
			wp_set_current_user( absint( $job['user_id'] ?? 0 ) );
			$input = (array) $job['options'];
			$scope = class_exists( 'SWQ_Multilingual_Relations' ) ? ( ! empty( $input['auto_task'] ) ? SWQ_Multilingual_Relations::auto_worker_scope( $job['target_language'], (string) $job_id, $post_id, (string) $input['auto_task'] ) : SWQ_Multilingual_Relations::history_worker_scope( $job['target_language'], (string) $job_id, $post_id, (string) ( $input['history_plan'] ?? '' ) ) ) : null;
			if ( is_wp_error( $scope ) ) { return; }
			self::$history_receipts = $scope;
			if ( $scope && empty( $scope['allowed'] ) && empty( $scope['stale'] ) ) { return; }
			$input['post_id'] = $post_id;
			$input['target_language'] = $job['target_language'];
			self::$queue_option = $key;
			try {
				$history_job = $scope && empty( $scope['receipt_prefix'] ) && ! empty( $input['history_plan'] );
				$managed = $history_job || ( isset( $scope['connection_task'] ) && self::OPENAI_MODEL === $input['model_slug'] );
				if ( ! $managed && ( isset( $job['swq_connect_retry'] ) || isset( $scope['connection_review'] ) ) ) { return; }
				if ( $managed && time() < ( $job['swq_connect_retry']['not_before'] ?? 0 ) ) { return; }
				$result = ! empty( $scope['stale'] )
					? new WP_Error( $history_job ? 'history_source_changed' : 'swq_auto_source_changed', 'The queued source or target changed.' )
					: ( $managed ? self::start_connection_worker( $job ) : true );
				if ( ! is_wp_error( $result ) ) {
					$result = self::translate_article( $input );
					if ( is_wp_error( $result ) ) { $result = self::queued_source_error() ?? $result; }
				}
			} catch ( Throwable $exception ) {
				$result = new WP_Error( 'swq_queue_translation_exception', 'The queued translation raised an exception. Review the translation log.' );
				self::trace_event( 'queue_translation_exception', [ 'post_id' => $post_id, 'type' => get_class( $exception ) ] );
			}
			// The provider wraps local refusals as network errors. Restore the known
			// pre-write result for the native job, without granting a transport retry.
			if ( is_wp_error( $result ) && ! empty( self::$connection_worker['not_reserved'] ) ) {
				$result = self::$connection_worker['not_reserved'];
			}
			// Leave the same job resumable when pause wins before the next unit.
			if ( $history_job && is_wp_error( $result ) && ( ! empty( self::$connection_worker['guard'] ) || ! empty( self::$connection_worker['not_reserved'] ) ) ) {
				$run = self::receipt_read( 'swq_ml_history_run_' . $scope['target'] );
				if ( is_array( $run ) && 'paused' === $run['status'] && $run['job_id'] === $job_id ) { return; }
			}
			// Serialize the short result update without holding a global lock during AI calls.
			$job_lock = self::queue_result_lock( $key );
			if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $job_lock ) ) ) {
				throw new RuntimeException( 'Cannot record the queued translation result. Inspect the existing target before retrying.' );
			}
			try {
				$original = $job;
				$job = self::fresh_queue_job( $key );
				if ( ! $job || ( ! empty( $input['auto_task'] ) && $job !== $original ) || in_array( $post_id, array_column( $job['results'], 'source_post_id' ), true ) ) {
					return;
				}
				if ( is_wp_error( $result ) && self::defer_connection( $job ) ) { return; }
				self::add_bulk_result( $job, $post_id, $result );
				++$job['processed'];
				if ( 'cancelled' !== $job['status'] ) {
					$job['status'] = $job['processed'] >= $job['total'] ? 'completed' : 'running';
				}
				update_option( $key, $job, false );
				if ( self::fresh_queue_job( $key ) !== $job ) {
					throw new RuntimeException( 'The queued translation result could not be verified.' );
				}
			} finally {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $job_lock ) );
			}
		} finally {
			self::$queue_option = '';
			self::$connection_worker = null;
			self::$transport = null;
			$history = self::$history_receipts;
			self::$history_receipts = null;
			wp_set_current_user( $previous_user );
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( ! empty( $history['allowed'] ) || ! empty( $history['stale'] ) ) { SWQ_Multilingual_Relations::history_tick( $history['coordinator'] ?? $history['target'] ); }
	}

	public static function handle_single_translate(): void {
		$post_id = absint( wp_unslash( $_GET['post_id'] ?? 0 ) );
		$lang = sanitize_key( wp_unslash( $_GET['lang'] ?? '' ) );
		if ( ! $post_id || ! $lang ) {
			wp_die( 'Invalid request.' );
		}
		check_admin_referer( 'slytranslate_single_' . $post_id . '_' . $lang );
		$post = get_post( $post_id );
		if ( ! $post || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( 'You are not allowed to translate this content item.' );
		}
		$result = self::translate_article( [ 'post_id' => $post_id, 'target_language' => $lang ] );
		$redirect = add_query_arg( 'slytranslate_notice_nonce', wp_create_nonce( 'slytranslate_notice' ), admin_url( 'edit.php?post_type=' . rawurlencode( $post->post_type ) ) );
		$redirect = is_wp_error( $result ) ? add_query_arg( 'slytranslate_error', rawurlencode( $result->get_error_message() ), $redirect ) : add_query_arg( 'slytranslate_done', '1', $redirect );
		wp_safe_redirect( $redirect );
		exit;
	}

	public static function replace_legacy_bulk_handler( $screen ): void {
		$hook = 'handle_bulk_actions-edit-' . $screen->post_type;
		if ( remove_filter( $hook, [ SlyTranslate\ListTableTranslation::class, 'handle_bulk_translate' ], 10 ) ) {
			add_filter( $hook, [ self::class, 'handle_legacy_bulk_translate' ], 10, 3 );
		}
	}

	public static function handle_legacy_bulk_translate( string $redirect, string $action, array $ids ): string {
		if ( ! str_starts_with( $action, 'slytranslate_to_' ) || ! apply_filters( 'slytranslate_legacy_bulk_actions_enabled', false ) ) {
			return $redirect;
		}
		$result = self::translate_bulk( [ 'post_ids' => $ids, 'target_language' => substr( $action, strlen( 'slytranslate_to_' ) ) ] );
		return add_query_arg( [
			'slytranslate_bulk_ok' => is_wp_error( $result ) ? 0 : $result['succeeded'],
			'slytranslate_bulk_skipped' => is_wp_error( $result ) ? 0 : $result['skipped'],
			'slytranslate_bulk_errors' => is_wp_error( $result ) ? count( $ids ) : $result['failed'],
			'slytranslate_notice_nonce' => wp_create_nonce( 'slytranslate_bulk_notice' ),
		], $redirect );
	}

	public static function translate_new_media_text( $source_id, $target_id, $to ): void {
		$source_id = absint( $source_id );
		$target_id = absint( $target_id );
		$source = get_post( $source_id );
		$target = get_post( $target_id );
		$from = (string) pll_get_post_language( $source_id );
		if ( ! $source || ! $target || 'attachment' !== $source->post_type || 'attachment' !== $target->post_type || $source_id === $target_id || ! $from || $from === $to || $to !== pll_get_post_language( $target_id ) ) {
			return;
		}
		$fields = [ 'post_title' => 'media_title', 'post_excerpt' => 'media_caption', 'post_content' => 'media_description' ];
		$source_values = array_intersect_key( (array) $source, $fields );
		$target_values = array_intersect_key( (array) $target, $fields );
		$key = '_wp_attachment_image_alt';
		$source_values[$key] = (string) get_post_meta( $source_id, $key, true );
		$target_values[$key] = (string) get_post_meta( $target_id, $key, true );
		$translations = self::$featured_media_creation ? self::$featured_media_text : [];
		// Share verified inline alt or successful translations of identical plain text.
		// Rich descriptions retain their own formatting; edited fields stay independent.
		if ( ! self::$featured_media_creation ) {
			$fields[$key] = 'media_alt';
		}
		$update = [ 'ID' => $target_id ];
		foreach ( $fields as $field => $label ) {
			$value = (string) $source_values[$field];
			// Only translate newly copied source values; preserve editor/integration values.
			if ( '' === trim( $value ) || $value !== (string) $target_values[$field] ) {
				continue;
			}
			$shareable = self::shareable_media_text( $value );
			$result = $shareable && isset( $translations[$value] ) ? $translations[$value] : self::translate_auxiliary( $value, $to, $from, $label );
			if ( is_wp_error( $result ) ) {
				if ( $shareable ) {
					$translations[$value] = $result; // Report each affected field without repeating a failed request.
				}
				self::record_media_error( $target_id, $label, $result );
				continue;
			}
			if ( $shareable && self::shareable_media_text( $result ) ) {
				$translations[$value] = $result;
			}
			if ( $key === $field ) {
				update_post_meta( $target_id, $key, wp_slash( $result ) );
			} else {
				$update[$field] = $result;
			}
		}
		if ( count( $update ) > 1 ) {
			$saved = wp_update_post( wp_slash( $update ), true );
			if ( is_wp_error( $saved ) ) {
				self::record_media_error( $target_id, 'media_text_save', $saved );
			}
		}
		if ( self::$featured_media_creation ) {
			self::$featured_media_text = $translations;
		}
	}

	private static function shareable_media_text( string $text ): bool {
		return '' !== trim( $text ) && $text === strip_tags( $text ) && ! preg_match( '/[\r\n]/', $text );
	}

	private static function record_media_error( int $id, string $field, WP_Error $error ): void {
		self::trace_event( 'media_translation_failed', [ 'attachment_id' => $id, 'field' => $field, 'error' => $error->get_error_code() ] );
		if ( self::$featured_media_creation ) {
			self::$featured_media_errors[] = $field . ' (' . $error->get_error_code() . ')';
		}
	}

	private static function validate_target_language( string $source, string $translated, string $to ) {
		if ( 'ja' !== self::target_language_base( $to ) ) {
			return true;
		}
		// A substantial unchanged prose segment without Japanese kana is a
		// conservative passthrough signal. Kanji-only labels and machine tokens
		// are valid Japanese, so character presence alone is never a failure.
		$plain = static function ( string $text ): string {
			$text = preg_replace( '~SWQPLAINSTART(\d{6})END.*?SWQPLAINSTOP\1END~s', ' ', $text );
			$text = preg_replace( self::PROTECTED_TOKEN_REGEX, ' ', $text );
			$text = preg_replace( '~<(pre|code)\\b[^>]*>.*?</\\1>~isu', ' ', $text );
			$text = preg_replace( '~https?://[^\\s<>]+~u', ' ', wp_strip_all_tags( $text ) );
			return trim( preg_replace( '/\\s+/u', ' ', $text ) );
		};
		$original = $plain( $source );
		$output = $plain( $translated );
		if ( $original === $output && preg_match_all( '/\\p{Han}/u', $output ) >= 24 && ! preg_match( '/[\\p{Hiragana}\\p{Katakana}]/u', $output ) ) {
			return new WP_Error( 'swq_translation_language_passthrough', 'Substantial source-language prose was returned unchanged without Japanese kana.' );
		}
		return true;
	}

	private static function record_openai_usage( array $response ): void {
		$usage = $response['usage'] ?? null;
		if ( ! is_array( $usage ) || ! is_int( $usage['prompt_tokens'] ?? null ) || ! is_int( $usage['completion_tokens'] ?? null ) ) {
			self::trace_event( 'openai_usage_unavailable', [ 'model' => self::OPENAI_MODEL ] );
			return;
		}
		$input = (int) $usage['prompt_tokens'];
		$output = (int) ( $usage['completion_tokens'] ?? 0 );
		$cached = max( 0, min( $input, (int) ( $usage['prompt_tokens_details']['cached_tokens'] ?? 0 ) ) );
		$cache_write = max( 0, min( $input - $cached, (int) ( $usage['prompt_tokens_details']['cache_write_tokens'] ?? 0 ) ) );
		$reasoning = (int) ( $usage['completion_tokens_details']['reasoning_tokens'] ?? 0 );
		// Official standard USD rates, including long-context multipliers.
		$input_multiplier = $input > 272000 ? 2 : 1;
		$output_multiplier = $input > 272000 ? 1.5 : 1;
		$record = self::$translation_context + [
			'model' => self::OPENAI_MODEL, 'reasoning_effort' => self::OPENAI_REASONING_EFFORT,
			'input_tokens' => $input, 'cached_input_tokens' => $cached, 'cache_write_tokens' => $cache_write, 'output_tokens' => $output,
			'service_tier' => $response['service_tier'] ?? null,
			'reasoning_tokens' => $reasoning, 'total_tokens' => (int) ( $usage['total_tokens'] ?? $input + $output ),
			'estimated_usd' => round( ( ( ( $input - $cached - $cache_write ) * 2 + $cached * 0.10 + $cache_write * 2.50 ) * $input_multiplier + $output * 10 * $output_multiplier ) / 1000000, 8 ),
		];
		self::trace_event( 'openai_usage', $record );
		error_log( '[SWQ OpenAI usage] ' . wp_json_encode( $record ) );
	}

	private static function run_full_article_job( array $input ) {
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		self::trace_event( 'job_started', [ 'post_id' => $post_id ] );
		$target_language = isset( $input['target_language'] ) && is_string( $input['target_language'] )
			? sanitize_key( $input['target_language'] )
			: '';
		$source_language = isset( $input['source_language'] ) && is_string( $input['source_language'] )
			? sanitize_key( $input['source_language'] )
			: '';
		$post_status = isset( $input['post_status'] ) && is_string( $input['post_status'] )
			? sanitize_key( $input['post_status'] )
			: '';
		$overwrite = ! empty( $input['overwrite'] );
		$translate_title = ! array_key_exists( 'translate_title', $input ) || ! empty( $input['translate_title'] );
		$additional_prompt = isset( $input['additional_prompt'] ) && is_string( $input['additional_prompt'] )
			? mb_substr( sanitize_textarea_field( $input['additional_prompt'] ), 0, 2000 )
			: '';

		if ( $post_id < 1 ) {
			return new WP_Error( 'invalid_post_id', 'A valid source post ID is required.' );
		}
		if ( '' === $target_language ) {
			return new WP_Error( 'missing_target_language', 'Target language is required.' );
		}

		if (
			class_exists( 'SlyTranslate\\TranslationProgressTracker' )
			&& method_exists( 'SlyTranslate\\TranslationProgressTracker', 'clear_progress' )
		) {
			SlyTranslate\TranslationProgressTracker::clear_progress( $post_id );
			SlyTranslate\TranslationProgressTracker::initialize_context( $post_id );
		}

		$prepare_input = [
			'source_post_id'  => $post_id,
			'target_language' => $target_language,
			'overwrite'       => $overwrite,
			'post_status'     => $post_status,
		];
		if ( '' !== $source_language ) {
			$prepare_input['source_language'] = $source_language;
		}

		$prepared = self::prepare_complete( $prepare_input );
		if ( is_wp_error( $prepared ) ) {
			self::trace_event( 'prepare_failed', [ 'error_code' => $prepared->get_error_code() ] );
			return $prepared;
		}
		if ( ! is_array( $prepared ) || empty( $prepared['units'] ) || ! is_array( $prepared['units'] ) ) {
			return new WP_Error( 'swq_full_article_prepare_invalid', 'SlyTranslate returned no translation units.' );
		}

		$existing_id = absint( $prepared['existing_translation_id'] ?? 0 );
		if ( $overwrite && ! $existing_id ) {
			return new WP_Error( 'swq_overwrite_target_missing', 'An overwrite requires an existing linked target.' );
		}
		if ( $existing_id && $overwrite && ! current_user_can( 'edit_post', $existing_id ) ) {
			return new WP_Error( 'forbidden_post', 'The current user cannot edit the target translation.' );
		}
		if ( function_exists( 'pll_languages_list' ) && ! in_array( $target_language, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ) {
			return new WP_Error( 'invalid_target_language', 'The requested target language is not registered.' );
		}

		$unit_summary = [];
		foreach ( $prepared['units'] as $trace_unit ) {
			if ( ! is_array( $trace_unit ) ) {
				continue;
			}
			$phase = in_array( $trace_unit['field'], [ 'title', 'content', 'excerpt' ], true ) ? $trace_unit['field'] : 'meta';
			SlyTranslate\TranslationProgressTracker::register_phase_units( $phase, self::char_length( (string) $trace_unit['source'] ) );
			$unit_summary[] = [
				'id'           => (string) ( $trace_unit['id'] ?? '' ),
				'field'        => (string) ( $trace_unit['field'] ?? '' ),
				'source_chars' => self::char_length( (string) ( $trace_unit['source'] ?? '' ) ),
			];
		}
		SlyTranslate\TranslationProgressTracker::register_phase_units( 'saving', 1 );
		self::trace_event( 'prepare_succeeded', [ 'units' => $unit_summary ] );

		$resolved_source_language = sanitize_key(
			(string) ( $prepared['source_language'] ?? $source_language )
		);

		if ( '' === $resolved_source_language ) {
			return new WP_Error( 'swq_translation_source_language_missing', 'SlyTranslate did not resolve the source language.' );
		}
		$article_title = '';
		$article_excerpt = '';
		foreach ( $prepared['units'] as $unit ) {
			if ( ! is_array( $unit ) ) {
				continue;
			}
			$field = (string) ( $unit['field'] ?? '' );
			$source = (string) ( $unit['source'] ?? '' );
			if ( 'title' === $field ) {
				$article_title = $source;
			} elseif ( 'excerpt' === $field ) {
				$article_excerpt = $source;
			}
		}

		$translations                = [];
		$non_content_units           = [];
		$content_units               = [];
		$validated_translated_content = '';

		foreach ( $prepared['units'] as $unit ) {
			if ( ! is_array( $unit ) ) {
				continue;
			}

			if ( 'content' === (string) ( $unit['field'] ?? '' ) ) {
				$content_units[] = $unit;
			} else {
				$non_content_units[] = $unit;
			}
		}
		if ( count( $content_units ) > 1 || ( [] === $content_units && '' !== trim( (string) get_post_field( 'post_content', $post_id, 'raw' ) ) ) ) {
			return new WP_Error( 'swq_full_article_content_unit_count_invalid', 'The protected pipeline requires exactly one full article content unit.' );
		}
		$preflight = self::preflight_article( $prepared, $translate_title );
		if ( is_wp_error( $preflight ) ) { return $preflight; }
		$prepared['swq_protected_meta'] = $preflight['meta'];
		// An ordinary queued overwrite has no history plan. Bind its receipts
		// to the actual prepared source, including bytes hidden behind tokens.
		if ( $overwrite && '' !== self::$queue_option && ( ! self::$history_receipts || 'swq_ml_ordinary_api_' === ( self::$history_receipts['receipt_prefix'] ?? '' ) ) ) {
			self::$history_receipts = [
				'receipt_prefix' => 'swq_ml_overwrite_api_',
				'plan' => hash( 'sha256', serialize( [ $existing_id, $prepared['source_hash'], $prepared['units'], $prepared['swq_structured_meta'], self::PROMPT_POLICY_VERSION ] ) ),
				'source_id' => $post_id,
				'target' => $target_language,
			] + ( self::$history_receipts ?? [] );
		}

		/*
		 * Translate short fields before the expensive full-article request.
		 * apply_single() indexes translations by unit id, so unit order is not
		 * significant when the translated package is persisted.
		 */
		$ordered_units = array_merge( $non_content_units, $content_units );
		$adapter_fields = [];

		if ( null !== self::$connection_worker ) { self::$connection_worker['in_units'] = true; }
		foreach ( $ordered_units as $unit ) {
			if ( self::translation_cancelled() ) {
				return new WP_Error( 'translation_cancelled', 'Translation cancelled before saving.' );
			}
			$id = isset( $unit['id'] ) && is_string( $unit['id'] ) ? $unit['id'] : '';
			if ( '' === $id ) {
				continue;
			}

			$field  = (string) ( $unit['field'] ?? '' );
			$source = (string) ( $unit['source'] ?? '' );
			$phase = in_array( $field, [ 'title', 'content', 'excerpt' ], true ) ? $field : 'meta';
			if ( null !== self::$connection_worker ) { self::$connection_worker['unit'] = $id; }
			SlyTranslate\TranslationProgressTracker::mark_phase( $phase );

			self::trace_event(
				'unit_started',
				[
					'id'           => $id,
					'field'        => $field,
					'source_chars'  => self::char_length( $source ),
					'target_language' => $target_language,
					'prompt_policy'   => self::PROMPT_POLICY_VERSION,
				]
			);

			if ( 'content' === $field ) {
				$translate_body = static fn( string $instructions ) => self::translate_full_content(
					$source, $target_language, $resolved_source_language, $instructions,
					$post_id, $article_title, $article_excerpt, $preflight['content']
				);
				$translated = $translate_body( $additional_prompt );
				if ( ! empty( self::$history_receipts['markup_replay'] ) ) {
					if ( ! is_wp_error( $translated ) ) {
						return new WP_Error( 'swq_history_api_identity', 'The confirmed markup failure could not be reproduced.' );
					}
					$diagnosis = $translated->get_error_data();
					$hint = is_array( $diagnosis ) ? ( $diagnosis['table_row_hint'] ?? '' ) : '';
					if ( 'swq_openai_markup_drift' === $translated->get_error_code() && '' !== $hint ) {
						// The first pass was receipt-only. One deterministic new body
						// identity, subject to the same claim, validation and reuse rules.
						unset( self::$history_receipts['markup_replay'] );
						self::trace_event( 'table_row_recovery', [ 'post_id' => $post_id, 'target_language' => $target_language ] );
						$translated = $translate_body( trim( $additional_prompt . "\n" . $hint ) );
					}
				}
			} elseif ( 'title' === $field && ! $translate_title ) {
				$translated = $source;
			} elseif ( '' === trim( $source ) ) {
				$translated = $source;
			} else {
				$translated = self::translate_field_value(
					$source,
					$target_language,
					$resolved_source_language,
					$field,
					$id,
					$post_id,
					$additional_prompt,
					$preflight['fields'][$id]
				);
			}

			self::trace_event(
				'unit_finished',
				[
					'id'           => $id,
					'field'        => $field,
					'result_type'  => self::value_type( $translated ),
					'error_code'   => is_wp_error( $translated ) ? $translated->get_error_code() : null,
					'output_chars' => is_string( $translated ) ? self::char_length( $translated ) : null,
				]
			);

			if ( is_wp_error( $translated ) ) {
				return $translated;
			}
			// Verify native text sanitization before the full article request, even for skipped titles.
			if ( in_array( $field, [ 'title', 'meta' ], true ) ) {
				$urls = self::prepare_adapter_text( $source, (string) $translated, $id, $adapter_fields, $post_id );
				if ( is_wp_error( $urls ) ) {
					return self::wrap_field_error( $urls, $post_id, $field, $id, $source, (string) $translated );
				}
			}

			if ( 'content' === $field ) {
				$validated_translated_content = (string) $translated;
			}

			SlyTranslate\TranslationProgressTracker::advance_units( $phase, max( 32, self::char_length( $source ) ) );
			$translations[] = [
				'id'         => $id,
				'translated' => (string) $translated,
			];
		}

		if ( self::translation_cancelled() ) {
			return new WP_Error( 'translation_cancelled', 'Translation cancelled before saving.' );
		}
		if ( null !== self::$connection_worker ) {
			self::$connection_worker['in_units'] = false;
			$scope = self::$history_receipts;
			if ( ! self::article_settled( $scope ) ) {
				return new WP_Error( 'swq_history_api_unconfirmed', 'The article reservation is not settled. Inspect the index and model receipts.' );
			}
			if ( self::$connection_worker['group'] !== SWQ_Multilingual_Relations::group( 'post', $scope['source_id'] ) ) {
				return new WP_Error( 'swq_history_api_identity', 'The language group changed before saving.' );
			}
			if ( ! empty( self::$connection_worker['guard'] ) ) {
				return new WP_Error( 'swq_history_api_identity', 'The expected recovery unit was not reached before saving.' );
			}
		}
		SlyTranslate\TranslationProgressTracker::mark_phase( 'saving' );
		$result = self::apply_validated_package( $prepared, $translations, $validated_translated_content, $adapter_fields );
		if ( ! is_wp_error( $result ) ) {
			SlyTranslate\TranslationProgressTracker::complete_phase( 'saving' );
			SlyTranslate\TranslationProgressTracker::set_progress( 'done' );
		}
		return $result;
	}

	/** Extend the native prepare protocol where its short scalar-only meta units omit configured data. */
	private static function prepare_complete( array $input ) {
		$prepared = SlyTranslate\ClientTranslationWorkflowService::prepare_single( $input );
		if ( is_wp_error( $prepared ) ) { return $prepared; }
		// Check deployment before spending a model request. Never accept a source
		// body or a list of allowed replacements from the caller.
		if ( function_exists( 'PLL' ) && 'zh' === $prepared['source_language'] && 'post' === get_post_type( $prepared['source_post_id'] ) ) {
			$source = array_column( $prepared['units'], 'source', 'id' )['content'] ?? '';
			$home = get_option( 'polylang' )['domains']['zh'] ?? '';
			if ( $home && false !== stripos( $source, 'href' ) && preg_match( '~' . preg_quote( $home, '~' ) . '/\d{4}/\d\d/\d\d/\d+/~', $source ) ) {
				$file = __DIR__ . '/swq-internal-links/resolution.php';
				if ( ! is_readable( $file ) || ! class_exists( 'WP_HTML_Tag_Processor' ) || ! class_exists( 'WP_Block_Processor' ) ) {
					return new WP_Error( 'swq_link_dependency', 'The shared article link resolver or WordPress HTML API is missing.' );
				}
				if ( ! class_exists( 'SWQ_Internal_Links', false ) ) { require_once $file; }
				$prepared['swq_link_source'] = $source;
			}
		}
		return self::complete_meta_units( $prepared );
	}

	private static function complete_meta_units( array $prepared ) {
		if ( ! function_exists( 'get_post_meta' ) || ! class_exists( 'SlyTranslate\\MetaTranslationService' ) ) {
			return $prepared;
		}
		$post_id = absint( $prepared['source_post_id'] );
		$all = get_post_meta( $post_id );
		$config = SlyTranslate\MetaTranslationService::get_effective_meta_key_config( $post_id, $all, $prepared['source_language'], $prepared['target_language'] );
		$units = $prepared['units'];
		$extended = [];
		foreach ( $config['clear'] as $key ) {
			if ( '_thumbnail_id' !== $key && ( isset( $all[$key] ) || ( ! empty( $prepared['existing_translation_id'] ) && metadata_exists( 'post', $prepared['existing_translation_id'], $key ) ) ) ) {
				$extended[$key] = '';
			}
		}
		$structured = [];
		foreach ( $config['translate'] as $key ) {
			if ( ! isset( $all[$key] ) || isset( $extended[$key] ) || '_thumbnail_id' === $key ) {
				continue;
			}
			$value = maybe_unserialize( reset( $all[$key] ) );
			if ( is_object( $value ) ) {
				return new WP_Error( 'swq_meta_unsupported_object', 'The configured translatable metadata contains an unsupported object.', [ 'meta_key' => $key ] );
			}
			if ( is_array( $value ) ) {
				$structured[$key] = $value;
			} elseif ( is_string( $value ) && '' !== trim( $value ) && ! in_array( 'meta:' . $key, array_column( $units, 'id' ), true ) ) {
				$units[] = [ 'id' => 'meta:' . $key, 'field' => 'meta', 'meta_key' => $key, 'source' => $value, 'format' => 'plain_text', 'lookup_keys' => [] ];
			}
		}
		// Native client preparation can expose a serialized array as a string.
		// Keep structure and nontranslatable subkeys under the native meta service.
		$prepared['units'] = array_values( array_filter( $units, static function ( array $unit ) use ( $structured, $extended ): bool {
			$key = $unit['meta_key'] ?? '';
			return '' === $key || ( '_thumbnail_id' !== $key && ! array_key_exists( $key, $structured ) && ! array_key_exists( $key, $extended ) );
		} ) );
		$prepared['swq_structured_meta'] = $structured;
		$prepared['swq_clear_meta'] = $extended;
		return $prepared;
	}

	public static function prepare_client_translation( $input ) {
		$prepared = self::prepare_complete( is_array( $input ) ? $input : [] );
		if ( ! is_wp_error( $prepared ) ) {
			unset( $prepared['swq_structured_meta'], $prepared['swq_clear_meta'], $prepared['swq_link_source'] );
		}
		return $prepared;
	}

	public static function prepare_client_translation_bulk( $input ) {
		$result = SlyTranslate\ClientTranslationWorkflowService::prepare_bulk( is_array( $input ) ? $input : [] );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		foreach ( $result['packages'] as &$package ) {
			if ( empty( $package['source_hash'] ) ) {
				continue;
			}
			$complete = self::complete_meta_units( $package );
			if ( is_wp_error( $complete ) ) {
				$package = [ 'source_post_id' => $package['source_post_id'], 'error' => $complete->get_error_code(), 'units' => [] ];
				continue;
			}
			$package = $complete;
			unset( $package['swq_structured_meta'], $package['swq_clear_meta'] );
			// Keep SlyTranslate 1.11.4's existing bulk package size limit.
			$length = array_sum( array_map( 'strlen', array_column( $package['units'], 'source' ) ) );
			if ( $length > 100000 ) {
				$package = [ 'source_post_id' => $package['source_post_id'], 'too_large_for_bulk_prepare' => true, 'total_chars' => $length, 'units' => [] ];
			}
		}
		unset( $package );
		return $result;
	}

	private static function validate_structured_meta( $source, $translated ) {
		if ( is_array( $source ) && is_array( $translated ) && array_keys( $source ) === array_keys( $translated ) ) {
			foreach ( $source as $key => $value ) {
				$valid = self::validate_structured_meta( $value, $translated[$key] );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
			}
			return true;
		}
		if ( is_string( $source ) && is_string( $translated ) ) {
			return self::validate_exact_urls( $source, $translated );
		}
		return $source === $translated ? true : new WP_Error( 'swq_meta_structure_drift', 'A structured metadata value changed type or machine data.' );
	}

	/** Preserve leaf URI values while leaving the native per-key/subkey selection
	 * untouched. Each leaf's token identity is checked before any restoration. */
	private static function preflight_article( array $prepared, bool $translate_title ) {
		$result = [ 'content' => null, 'fields' => [], 'meta' => [] ];
		$issues = [];
		$content = '';
		$target = $prepared['target_language'];
		foreach ( $prepared['units'] as $unit ) {
			$field = $unit['field'];
			$source = (string) $unit['source'];
			if ( 'title' === $field && ! $translate_title ) { continue; }
			$urls = [];
			if ( 'content' === $field ) {
				$content = $source;
				$checked = self::protect_content( $content, false, $target, true );
				$result['content'] = $checked;
			} else {
				$checked = self::protect_urls( $source, $urls );
				$result['fields'][$unit['id']] = [ 'value' => $checked, 'urls' => $urls ];
			}
			if ( is_wp_error( $checked ) ) {
				if ( 'swq_url_source_boundary_ambiguous' !== $checked->get_error_code() ) { return $checked; }
				foreach ( $checked->get_error_data()['url_issues'] as $issue ) {
					$issues[] = $issue + [ 'field' => $field, 'unit' => $unit['id'] ];
				}
			}
		}
		foreach ( $prepared['swq_structured_meta'] ?? [] as $key => $value ) {
			$urls = [];
			$checked = self::protect_structured_meta_urls( $value, $urls );
			if ( is_wp_error( $checked ) ) {
				if ( 'swq_url_source_boundary_ambiguous' !== $checked->get_error_code() ) { return $checked; }
				foreach ( $checked->get_error_data()['url_issues'] as $issue ) {
					$issues[] = $issue + [ 'field' => 'meta', 'unit' => $key ];
				}
			}
			$result['meta'][$key] = [ 'value' => $checked, 'urls' => $urls ];
		}
		if ( ! $issues ) { return $result; }
		$id = (int) $prepared['source_post_id'];
		if ( '' === $content ) { $content = (string) get_post_field( 'post_content', $id, 'raw' ); }
		$diagnosis = self::source_url_diagnosis( $content, $issues, $target, $id );
		return new WP_Error( 'swq_url_source_boundary_ambiguous', implode( "\n", $diagnosis['lines'] ), [
			'url_issues' => $issues, 'history_diagnosis' => $diagnosis,
		] );
	}

	private static function protect_structured_meta_urls( array $value, array &$map ) {
		$error = null;
		$issues = [];
		array_walk_recursive( $value, static function ( &$leaf, $key ) use ( &$map, &$error, &$issues ): void {
			if ( ! is_string( $leaf ) || $error ) { return; }
			$checked = self::protect_urls( $leaf, $map, count( $map ) );
			if ( ! is_wp_error( $checked ) ) {
				$leaf = $checked;
			} elseif ( 'swq_url_source_boundary_ambiguous' === $checked->get_error_code() ) {
				foreach ( $checked->get_error_data()['url_issues'] as $issue ) {
					$issues[] = $issue + [ 'leaf' => $key ];
				}
			} else {
				$error = $checked;
			}
		} );
		if ( $error ) { return $error; }
		return $issues ? new WP_Error( 'swq_url_source_boundary_ambiguous', 'Ambiguous metadata URI.', [ 'url_issues' => $issues ] ) : $value;
	}

	private static function translate_extended_meta( array $prepared ) {
		$meta = $prepared['swq_clear_meta'] ?? [];
		$to = $prepared['target_language'];
		$from = $prepared['source_language'];
		foreach ( $prepared['swq_structured_meta'] ?? [] as $key => $value ) {
			$url_map = $prepared['swq_protected_meta'][$key]['urls'] ?? [];
			$protected = $prepared['swq_protected_meta'][$key]['value'] ?? self::protect_structured_meta_urls( $value, $url_map );
			if ( is_wp_error( $protected ) ) { return $protected; }
			$prompt = self::build_field_prompt( '', 'meta', $to ) . "\n" . self::URL_RULE;
			if ( $url_map ) { $prompt .= "\n" . self::URL_TOKEN_RULE; }
			// Reuse the native per-key and ACF subkey specifications. The common
			// HTTP guard enforces the exact selected model and Sol's xhigh on every
			// native field/chunk, including any native retry.
			self::$native_meta_translation = true;
			try {
				$translated = SlyTranslate\MetaTranslationService::translate_meta_value_for_key( $key, $protected, $to, $from, $prompt );
			} finally {
				self::$native_meta_translation = false;
			}
			if ( is_wp_error( $translated ) ) {
				return $translated;
			}
			$valid = self::validate_structured_meta( $protected, $translated );
			if ( is_wp_error( $valid ) ) { return $valid; }
			$error = null;
			array_walk_recursive( $translated, static function ( &$leaf ) use ( $url_map, &$error ): void {
				if ( ! is_string( $leaf ) || $error ) { return; }
				$leaf_map = array_intersect_key( $url_map, array_flip( self::url_tokens_in_order( $leaf ) ) );
				$restored = self::restore_checked_urls( $leaf, $leaf_map );
				if ( is_wp_error( $restored ) ) { $error = $restored; } else { $leaf = $restored; }
			} );
			if ( $error ) { return $error; }
			$valid = self::validate_structured_meta( $value, $translated );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$meta[$key] = $translated;
		}
		return $meta;
	}

	/** The separate client-provided translation protocol uses the same guarded save path. */
	public static function apply_client_translation( $input ) {
		$input = is_array( $input ) ? $input : [];
		if ( function_exists( 'PLL' ) && ! class_exists( 'SWQ_Multilingual_Relations' ) ) {
			return new WP_Error( 'swq_multilingual_dependency_missing', 'Install the matching multilingual relations MU plugin before applying translations.' );
		}
		$post_id = absint( $input['source_post_id'] ?? 0 );
		$prepared = self::prepare_complete( $input );
		if ( is_wp_error( $prepared ) ) {
			return $prepared;
		}
		if ( empty( $input['source_hash'] ) || $input['source_hash'] !== $prepared['source_hash'] ) {
			return new WP_Error( 'stale_source', 'Prepare a fresh translation package before applying client translations.' );
		}
		$translations = [];
		foreach ( (array) ( $input['translations'] ?? [] ) as $unit ) {
			if ( ! is_array( $unit ) || ! is_string( $unit['id'] ?? null ) || ! is_string( $unit['translated'] ?? null ) || isset( $translations[$unit['id']] ) ) {
				return new WP_Error( 'swq_client_invalid_units', 'Each translation unit must be unique and contain text.' );
			}
			$translations[$unit['id']] = $unit['translated'];
		}
		if ( array_diff( array_column( $prepared['units'], 'id' ), array_keys( $translations ) ) || count( $translations ) !== count( $prepared['units'] ) ) {
			return new WP_Error( 'swq_client_incomplete_units', 'The supplied translations must cover every prepared source unit.' );
		}
		$content = '';
		$adapter_fields = [];
		foreach ( $prepared['units'] as $unit ) {
			$id = $unit['id'];
			$source = (string) $unit['source'];
			$value = $translations[$id];
			if ( 'content' === $unit['field'] ) {
				$validation = self::validate_client_content( $source, $value, $prepared['target_language'] );
				$content = $value;
			} else {
				$validation = self::validate_field_value( $source, $value, $prepared['target_language'], $unit['field'], $id, $post_id );
				if ( ! is_wp_error( $validation ) && in_array( $unit['field'], [ 'title', 'meta' ], true ) ) {
					$validation = self::prepare_adapter_text( $source, $value, $id, $adapter_fields, $post_id );
				}
			}
			if ( is_wp_error( $validation ) ) {
				return $validation;
			}
		}
		return self::with_translation_model( $input, static fn() => self::apply_validated_package( $prepared, array_values( $input['translations'] ), $content, $adapter_fields ) );
	}

	private static function validate_client_content( string $source, string $value, string $to ) {
		$protected_source = self::protect_content( $source, true, $to );
		$protected_value = self::protect_content( $value, true, $to );
		$immutable_source = self::protect_content( $source, false, $to );
		if ( is_wp_error( $immutable_source ) ) {
			return $immutable_source;
		}
		if ( is_wp_error( $protected_source ) || is_wp_error( $protected_value ) ) {
			return is_wp_error( $protected_source ) ? $protected_source : $protected_value;
		}
		if ( self::paragraph_run_block_signature( $source ) !== self::paragraph_run_block_signature( $value ) ) {
			return new WP_Error( 'swq_full_article_gutenberg_structure_drift', 'The client translation changed the Gutenberg structure.' );
		}
		foreach ( $immutable_source['map'] as $token => $original ) {
			if ( ! str_starts_with( $token, 'SWQSTRUCT' ) && ! str_starts_with( $token, 'SWQURL' ) && substr_count( $source, $original ) !== substr_count( $value, $original ) ) {
				return new WP_Error( 'swq_client_protected_content_drift', 'The client translation changed protected code or fixed content.' );
			}
		}
		if ( $protected_source['examples'] !== $protected_value['examples']
			|| array_column( $protected_source['plain_regions'], 'template_shape' ) !== array_column( $protected_value['plain_regions'], 'template_shape' )
			|| self::client_protected_signature( $protected_source ) !== self::client_protected_signature( $protected_value ) ) {
			return new WP_Error( 'swq_client_protected_content_drift', 'The client translation moved, added or removed protected content.' );
		}
		foreach ( $protected_source['alt_regions'] as $index => $region ) {
			$source_tag = self::rebuild_image_alt( $region['original'], 'SWQ-ALT' );
			$target_tag = self::rebuild_image_alt( $protected_value['alt_regions'][$index]['original'], 'SWQ-ALT' );
			if ( is_wp_error( $source_tag ) || is_wp_error( $target_tag ) || $source_tag !== $target_tag ) {
				return new WP_Error( 'swq_client_image_drift', 'The client translation changed a fixed image attribute.' );
			}
		}
		$plain = self::validate_plaintext_regions( $protected_value['payload'], $protected_source['plain_regions'] );
		if ( is_wp_error( $plain ) ) {
			return $plain;
		}
		$markup = self::validate_markup( $protected_source['payload'], $protected_value['payload'] );
		if ( is_wp_error( $markup ) ) {
			return $markup;
		}
		$urls = self::validate_exact_urls( $protected_source['payload'], $protected_value['payload'] );
		if ( is_wp_error( $urls ) ) {
			return $urls;
		}
		if ( self::url_order_signature( $protected_source['payload'], self::url_inventory( $protected_source['payload'] ), $protected_source['map'] ) !==
			self::url_order_signature( $protected_value['payload'], self::url_inventory( $protected_value['payload'] ), $protected_value['map'] ) ) {
			return new WP_Error( 'swq_openai_url_drift', 'URL integrity verification failed. Review the recorded evidence.' );
		}
		return self::validate_translation( $protected_source['payload'], $protected_value['payload'], $to );
	}

	/** Fixed anchors retain their order; inline code may reorder inside one anchor interval. */
	private static function client_protected_signature( array $protected ): array {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $protected['payload'], $matches );
		$signature = [];
		$inline = [];
		foreach ( $matches[0] as $token ) {
			if ( str_starts_with( $token, 'SWQINLINE' ) ) {
				$inline[] = $protected['map'][$token];
				continue;
			}
			sort( $inline, SORT_STRING );
			$signature[] = [ $inline, $token, $protected['map'][$token] ?? '' ];
			$inline = [];
		}
		sort( $inline, SORT_STRING );
		$signature[] = $inline;
		return $signature;
	}

	public static function apply_client_translation_bulk( $input ) {
		$packages = $input['packages'] ?? [];
		if ( ! is_array( $packages ) || ! $packages ) {
			return new WP_Error( 'missing_packages', 'Translation packages are required.' );
		}
		$summary = [ 'results' => [], 'total' => count( $packages ), 'succeeded' => 0, 'failed' => 0, 'skipped' => 0 ];
		foreach ( $packages as $package ) {
			self::add_bulk_result( $summary, absint( $package['source_post_id'] ?? 0 ), self::apply_client_translation( $package ) );
		}
		return $summary;
	}

	/**
	 * PolylangAdapter calls sanitize_text_field() on titles and scalar meta.
	 * Mask only the percent signs of validated URL octets, never tags, text,
	 * separators or whole URLs. Keep these local markers out of model requests.
	 */
	private static function prepare_adapter_text( string $source, string $value, string $id, array &$fields, int $post_id ) {
		$marker = '';
		$masked = $value;
		if ( preg_match( '/%[a-f0-9]{2}/i', $value ) ) {
			$valid = self::validate_exact_urls( $source, $value );
			if ( is_wp_error( $valid ) ) { return $valid; }
			foreach ( array_reverse( self::url_inventory( $value )['urls'] ) as $span ) {
				if ( ! $span['protect'] || ! str_contains( $span['value'], '%' ) ) { continue; }
				if ( '' === $marker ) {
					do { $marker = 'SWQPCT' . bin2hex( random_bytes( 16 ) ) . 'END'; } while ( str_contains( $value, $marker ) );
				}
				$replacement = preg_replace( '/%(?=[a-f0-9]{2})/i', $marker, $span['value'] );
				$masked = substr_replace( $masked, $replacement, $span['offset'], strlen( $span['value'] ) );
			}
		}
		if ( '' === $marker ) {
			return self::validate_exact_urls( $source, sanitize_text_field( $value ) );
		}

		// The adapter slashes post fields itself, but passes meta directly to
		// update_post_meta(), which unslashes it before storage.
		$meta = str_starts_with( $id, 'meta:' );
		$input = $meta ? wp_slash( $masked ) : $masked;
		$hook = 'sanitize_text_field';
		$clean = self::with_adapter_escapes( [ compact( 'input', 'marker', 'hook' ) ], static fn() => sanitize_text_field( $input ) );
		$expected = $meta ? wp_unslash( $clean ) : $clean;
		$valid = self::validate_exact_urls( $source, $expected );
		if ( is_wp_error( $valid ) ) { return $valid; }
		if ( $meta ) {
			$key = substr( $id, 5 );
			$type = get_post_type( $post_id );
			$hook = 'sanitize_post_meta_' . $key;
			$subtype = $hook . '_for_' . $type;
			if ( $type && has_filter( $subtype ) ) { $hook = $subtype; }
		}
		$field = compact( 'input', 'marker', 'expected', 'hook' );
		if ( $meta ) {
			// Exercise the same registered sanitizers before a target exists.
			$stored = self::with_adapter_escapes( [ $field ], static fn() =>
				sanitize_meta( $key, wp_unslash( sanitize_text_field( $input ) ), 'post', $type )
			);
			if ( $stored !== $expected ) {
				return new WP_Error( 'swq_meta_sanitization_drift', 'Metadata sanitization changed the validated text.' );
			}
		}
		$fields[ $id ] = $field;
		return true;
	}

	/**
	 * Restore only the local marker for this field. Core cleans the title first.
	 * Meta passes through both the adapter and sanitize_meta() (some registered
	 * text sanitizers strip octets again). Use the existing subtype hook only
	 * when present, so WordPress never skips a generic key sanitizer.
	 */
	private static function with_adapter_escapes( array $fields, callable $callback ) {
		$hooks = [];
		try {
			foreach ( $fields as $field ) {
				$hook = $field['hook'];
				$priority = 'sanitize_text_field' === $hook ? PHP_INT_MIN : PHP_INT_MAX;
				$restore = static function ( $clean, $raw = null ) use ( $field ) {
					if ( ! is_string( $clean ) || ( 'sanitize_text_field' === $field['hook'] && $raw !== $field['input'] ) ) {
						return $clean;
					}
					return str_replace( $field['marker'], '%', $clean );
				};
				add_filter( $hook, $restore, $priority, 2 );
				$hooks[] = [ $hook, $restore, $priority ];
			}
			return $callback();
		} finally {
			foreach ( $hooks as [ $hook, $restore, $priority ] ) { remove_filter( $hook, $restore, $priority ); }
		}
	}

	/** Retain SlyTranslate's native source-hash, Polylang adapter and persistence API. */
	private static function apply_validated_package( array $prepared, array $translations, string $content, array $adapter_fields ) {
		$existing_id = absint( $prepared['existing_translation_id'] ?? 0 );
		if ( $existing_id && ! current_user_can( 'edit_post', $existing_id ) ) {
			return new WP_Error( 'forbidden_post', 'The current user cannot edit the target translation.' );
		}
		if ( ! $existing_id && function_exists( 'get_post_field' ) && ! in_array( 'title', array_column( $translations, 'id' ), true ) && '' === trim( (string) get_post_field( 'post_title', $prepared['source_post_id'], 'raw' ) ) ) {
			$translations[] = [ 'id' => 'title', 'translated' => '' ];
		}
		// SlyTranslate omits blank excerpts. An omitted overwrite field would leave old text online.
		$clear_excerpt = ! empty( self::$history_receipts['automatic_update'] )
			&& '' === trim( (string) get_post_field( 'post_excerpt', $prepared['source_post_id'], 'raw' ) );
		if ( $clear_excerpt ) { $translations[] = [ 'id' => 'excerpt', 'translated' => '' ]; }
		$apply_input = [
			'source_post_id'  => absint( $prepared['source_post_id'] ),
			'target_language' => (string) $prepared['target_language'],
			'source_language' => (string) $prepared['source_language'],
			'overwrite'       => ! empty( $prepared['overwrite'] ),
			'post_status'     => $existing_id ? (string) get_post_status( $existing_id ) : 'draft',
			'source_hash'     => (string) $prepared['source_hash'],
			'translations'    => $translations,
		];
		$extra_meta = self::translate_extended_meta( $prepared );
		if ( is_wp_error( $extra_meta ) ) {
			return $extra_meta;
		}
		if ( '' !== self::$queue_option && self::translation_cancelled() ) {
			return new WP_Error( 'translation_cancelled', 'Translation cancelled before saving.' );
		}
		// Both entry points have now validated the unmodified model/client output.
		// SlyTranslate merges ACF into its content unit. Mirror that exact input
		// here for the sanitizer, final persistence and readback.
		if ( isset( $prepared['swq_link_source'] ) ) {
			$index = array_search( 'content', array_column( $translations, 'id' ), true );
			if ( false === $index || $translations[$index]['translated'] !== $content ) {
				return new WP_Error( 'swq_link_content', 'The validated content unit is missing or inconsistent.' );
			}
			try {
				$localized = SWQ_Internal_Links::translate( $apply_input['source_post_id'], $apply_input['target_language'], $prepared['swq_link_source'], $content );
			} catch ( RuntimeException $e ) {
				return new WP_Error( 'swq_link_integrity', 'Could not verify localized article links.' );
			}
			if ( is_wp_error( $localized ) ) { return $localized; }
			[ $content, $reasons ] = $localized;
			$apply_input['translations'][$index]['translated'] = $content;
			self::trace_event( 'internal_links', $reasons );
		}
		$acf_values = array_filter( array_column( $translations, 'translated', 'id' ), static fn( $id ) => str_starts_with( $id, 'acf_block:' ), ARRAY_FILTER_USE_KEY );
		if ( $acf_values ) {
			$content = SlyTranslate\AcfBlockTranslator::apply_block_unit_translations( $content, $acf_values );
		}
		// The link sanitizer applies to ordinary editorial saves. The approved
		// translation must keep the exact validated URLs through every entry point.
		$preserve = static fn( $skip, $data ) => $skip || wp_unslash( $data['post_content'] ?? '' ) === $content;
		$metadata = static function ( array $meta, int $source_id, string $target ) use ( $apply_input, $extra_meta ): array {
			if ( $source_id !== $apply_input['source_post_id'] || $target !== $apply_input['target_language'] ) {
				return $meta;
			}
			return array_replace( $meta, array_map( static fn( $value ) => is_array( $value ) ? wp_slash( $value ) : $value, $extra_meta ) );
		};
		$expected_target = static fn( $id, $source_id, $target ) =>
			$source_id === $apply_input['source_post_id'] && $target === $apply_input['target_language'] ? $existing_id : $id;
		if ( $existing_id ) {
			add_filter( 'swq_ml_expected_translation_id', $expected_target, 10, 3 );
		}
		add_filter( 'swq_ml_validated_translation_meta', $metadata, 10, 3 );
		add_filter( 'swq_blog_link_sanitizer_preserve_translation', $preserve, 10, 2 );
		try {
			self::trace_event( 'apply_started', [ 'translation_count' => count( $translations ) ] );
			foreach ( $translations as $index => $unit ) {
				$field = $adapter_fields[ $unit['id'] ] ?? null;
				if ( $field ) {
					$apply_input['translations'][ $index ]['translated'] = $field['input'];
				}
			}
			$error = self::queued_source_error();
			if ( $error ) { return $error; }
			if ( self::overwrite_changed() ) { return new WP_Error( 'swq_auto_source_changed', 'The overwrite input changed before apply.' ); }
			$result = self::with_adapter_escapes( $adapter_fields, static fn() => SlyTranslate\ClientTranslationWorkflowService::apply_single( $apply_input ) );
			// The target now contains our own write. Media processing has a separate identity.
			unset( self::$history_receipts['overwrite_key'] );
			self::trace_event( 'apply_finished', [ 'result_type' => self::value_type( $result ), 'error_code' => is_wp_error( $result ) ? $result->get_error_code() : null ] );
			if ( ! is_wp_error( $result ) ) {
				if ( $existing_id && $existing_id !== (int) $result['translated_post_id'] ) {
					return new WP_Error( 'swq_overwrite_target_changed', 'The saved target differs from the prepared translation.' );
				}
				foreach ( $extra_meta as $key => $expected ) {
					if ( get_post_meta( $result['translated_post_id'], $key, true ) !== $expected ) {
						return new WP_Error( 'swq_meta_persistence_failed', 'The translated metadata did not match the validated value.', [ 'translated_post_id' => $result['translated_post_id'], 'meta_key' => $key ] );
					}
				}
			}
			$result = self::continue_after_apply( $result, $apply_input, $content );
			if ( is_wp_error( $result ) ) { return $result; }
			// The final content save can run post filters again. Check the fresh
			// raw fields before any successful receipt is returned to the queue.
			foreach ( $adapter_fields as $id => $field ) {
				$target = $result['translated_post_id'];
				$stored = 'title' === $id ? get_post_field( 'post_title', $target, 'raw' ) : get_post_meta( $target, substr( $id, 5 ), true );
				if ( $stored !== $field['expected'] ) {
					return new WP_Error( 'swq_text_persistence_failed', 'The saved text differs from the validated sanitized field.', [ 'translated_post_id' => $target, 'unit_id' => $id ] );
				}
			}
			return $result;
		} finally {
			remove_filter( 'swq_ml_expected_translation_id', $expected_target, 10 );
			remove_filter( 'swq_ml_validated_translation_meta', $metadata, 10 );
			remove_filter( 'swq_blog_link_sanitizer_preserve_translation', $preserve, 10 );
		}
	}


	/**
	 * @return array|WP_Error
	 */
	private static function continue_after_apply(
		$apply_result,
		array $apply_input,
		$validated_translated_content
	) {
		if ( is_wp_error( $apply_result ) ) {
			return $apply_result;
		}
		if ( ! is_string( $validated_translated_content ) ) {
			return new WP_Error(
				'swq_full_article_validated_content_missing',
				'The validated full-article content was unavailable after SlyTranslate applied the translation.'
			);
		}

		$translated_post_id = is_array( $apply_result )
			? absint( $apply_result['translated_post_id'] ?? 0 )
			: 0;
		if ( $translated_post_id < 1 ) {
			return new WP_Error(
				'swq_full_article_translated_post_id_missing',
				'SlyTranslate did not return a valid translated post ID.'
			);
		}

		return self::finalize_full_article_result(
			$apply_result,
			$apply_input,
			$translated_post_id,
			$validated_translated_content
		);
	}

	/**
	 * Persist the translated body, then run non-transactional featured-image post-processing.
	 *
	 * Once exact persistence succeeds, the article translation is complete. A featured-image
	 * failure is therefore returned as a warning attached to the successful apply result.
	 *
	 * @return array|WP_Error
	 */
	private static function finalize_full_article_result(
		array $apply_result,
		array $apply_input,
		int $translated_post_id,
		string $validated_translated_content
	) {
		$exact_persist_result = self::persist_exact_post_content(
			$translated_post_id,
			$validated_translated_content
		);
		if ( is_wp_error( $exact_persist_result ) ) {
			return $exact_persist_result;
		}

		$source_post_id       = absint( $apply_input['source_post_id'] ?? 0 );
		$source_attachment_id = (int) get_post_thumbnail_id( $source_post_id );
		$featured_image_result = self::sync_featured_image(
			$source_post_id,
			$translated_post_id,
			(string) ( $apply_input['target_language'] ?? '' ),
			$validated_translated_content,
			(string) get_post_field( 'post_title', $translated_post_id, 'raw' )
		);

		if ( is_wp_error( $featured_image_result ) ) {
			$error_data = $featured_image_result->get_error_data();
			$error_data = is_array( $error_data ) ? $error_data : [];
			$featured_image_result = [
				'status'               => 'sync_warning',
				'source_attachment_id' => $source_attachment_id,
				'target_attachment_id' => absint(
					$error_data['target_attachment_id']
						?? $error_data['created_attachment_id']
						?? 0
				),
				'alt_source'           => '',
				'alt_status'           => '',
				'warning_code'         => $featured_image_result->get_error_code(),
				'warning_message'      => sprintf(
					'The translated article was saved, but featured-image post-processing did not complete: %s',
					$featured_image_result->get_error_message()
				),
			];
			self::trace_event( 'featured_image_sync_warning', $featured_image_result );
		}

		$apply_result['featured_image_sync'] = $featured_image_result;
		return $apply_result;
	}

	private static function sync_featured_image(
		int $source_post_id,
		int $translated_post_id,
		string $target_language,
		string $translated_content = '',
		string $translated_title = ''
	) {
		$source_thumbnail_id = (int) get_post_thumbnail_id( $source_post_id );
		if ( $source_thumbnail_id < 1 ) {
			$result = [
				'status'               => 'no_source_featured_image',
				'source_attachment_id' => 0,
				'target_attachment_id' => 0,
				'alt_source'           => '',
				'alt_status'           => '',
				'warning_code'         => '',
				'warning_message'      => '',
			];
			self::trace_event( 'featured_image_sync_finished', $result );
			return $result;
		}

		$existing_thumbnail_id = (int) get_post_thumbnail_id( $translated_post_id );
		if ( class_exists( 'SWQ_Multilingual_Relations' ) ) {
			$media_group = SWQ_Multilingual_Relations::group( 'post', $source_thumbnail_id );
			if ( is_wp_error( $media_group ) ) {
				return $media_group;
			}
		}
		$known_translation_id     = function_exists( 'pll_get_post' )
			? absint( pll_get_post( $source_thumbnail_id, $target_language ) )
			: 0;
		$uses_source_image_family = $existing_thumbnail_id < 1
			|| $existing_thumbnail_id === $source_thumbnail_id
			|| ( $known_translation_id > 0 && $existing_thumbnail_id === $known_translation_id );

		if ( ! $uses_source_image_family ) {
			$same_file_without_relation = (
				'attachment' === get_post_type( $existing_thumbnail_id )
				&& function_exists( 'pll_get_post_language' )
				&& $target_language === (string) pll_get_post_language( $existing_thumbnail_id, 'slug' )
				&& '' !== (string) get_post_meta( $source_thumbnail_id, '_wp_attached_file', true )
				&& (string) get_post_meta( $source_thumbnail_id, '_wp_attached_file', true )
					=== (string) get_post_meta( $existing_thumbnail_id, '_wp_attached_file', true )
			);
			$result = [
				'status'               => $same_file_without_relation
					? 'existing_same_file_without_translation_relation'
					: 'manual_featured_image_preserved',
				'source_attachment_id' => $source_thumbnail_id,
				'target_attachment_id' => $existing_thumbnail_id,
				'alt_source'           => '',
				'alt_status'           => '',
				'warning_code'         => $same_file_without_relation
					? 'existing_same_file_without_translation_relation'
					: '',
				'warning_message'      => $same_file_without_relation
					? 'The current target-language featured image shares the source file but has no Polylang translation relation; it was preserved for manual review.'
					: '',
			];
			self::trace_event( 'featured_image_sync_finished', $result );
			return $result;
		}

		$source_url                = (string) wp_get_attachment_url( $source_thumbnail_id );
		$attached_file             = (string) get_post_meta( $source_thumbnail_id, '_wp_attached_file', true );
		$attachment_metadata       = wp_get_attachment_metadata( $source_thumbnail_id, true );
		$attachment_metadata       = is_array( $attachment_metadata ) ? $attachment_metadata : [];
		$alt                       = self::find_translated_image_alt_in_content(
			$translated_content,
			$source_thumbnail_id,
			$source_url,
			$attached_file,
			$attachment_metadata
		);
		$alt_source                = '';

		if ( '' !== $alt ) {
			$alt_source = 'content';
		} else {
			$translated_title = self::normalize_translated_title_alt( $translated_title );
			if ( '' !== $translated_title ) {
				$alt        = $translated_title;
				$alt_source = 'title';
			}
		}

		$known_media_text = [];
		// Reuse the already validated inline alt only for its exact original text.
		if ( 'content' === $alt_source && self::shareable_media_text( $alt ) ) {
			$original_alt = self::find_translated_image_alt_in_content(
				(string) get_post_field( 'post_content', $source_post_id, 'raw' ),
				$source_thumbnail_id, $source_url, $attached_file, $attachment_metadata
			);
			if ( self::shareable_media_text( $original_alt ) ) {
				$known_media_text[$original_alt] = $alt;
			}
		}
		$attachment_result = self::create_polylang_media_translation( $source_thumbnail_id, $target_language, $known_media_text );
		if ( is_wp_error( $attachment_result ) ) {
			return $attachment_result;
		}
		$translated_attachment_id = (int) $attachment_result['attachment_id'];

		if ( '' === $alt_source && class_exists( 'SlyTranslate\\TranslationRuntime' ) && ( ! empty( $attachment_result['created'] ) || ! metadata_exists( 'post', $translated_attachment_id, '_wp_attachment_image_alt' ) ) ) {
			$source_alt = (string) get_post_meta( $source_thumbnail_id, '_wp_attachment_image_alt', true );
			$from = (string) pll_get_post_language( $source_thumbnail_id );
			if ( '' !== trim( $source_alt ) && '' !== $from ) {
				$translated_alt = $attachment_result['translated_media_text'][$source_alt] ?? self::translate_auxiliary( $source_alt, $target_language, $from, 'media_alt' );
				if ( ! is_wp_error( $translated_alt ) ) {
					$alt = $translated_alt;
					$alt_source = 'attachment';
				} else {
					$attachment_result['warning_code'] = $translated_alt->get_error_code();
					$attachment_result['warning_message'] = 'The source attachment alt could not be translated.';
				}
			}
		}

		$alt_result = self::persist_translated_attachment_alt(
			$translated_attachment_id,
			$alt,
			$alt_source,
			! empty( $attachment_result['created'] )
		);
		if ( is_wp_error( $alt_result ) ) {
			return $alt_result;
		}

		if ( $translated_attachment_id !== $existing_thumbnail_id ) {
			$updated = set_post_thumbnail( $translated_post_id, $translated_attachment_id );
			if (
				false === $updated
				&& $translated_attachment_id !== (int) get_post_thumbnail_id( $translated_post_id )
			) {
				return new WP_Error(
					'swq_full_article_featured_image_set_failed',
					'Could not set the translated media attachment as the translated post featured image.',
					[
						'translated_post_id' => $translated_post_id,
						'target_attachment_id' => $translated_attachment_id,
					]
				);
			}
		}

		$result = [
			'status'               => $attachment_result['status'],
			'source_attachment_id' => $source_thumbnail_id,
			'target_attachment_id' => $translated_attachment_id,
			'alt_source'           => $alt_result['alt_source'],
			'alt_status'           => $alt_result['status'],
			'warning_code'         => (string) ( $attachment_result['warning_code'] ?? '' ),
			'warning_message'      => (string) ( $attachment_result['warning_message'] ?? '' ),
		];
		self::trace_event( 'featured_image_sync_finished', $result );
		return $result;
	}

	/**
	 * @return array{status:string,alt_source:string}|WP_Error
	 */
	private static function persist_translated_attachment_alt(
		int $translated_attachment_id,
		string $target_alt,
		string $alt_source,
		bool $created
	) {
		$meta_key    = '_wp_attachment_image_alt';
		$current_alt = (string) get_post_meta( $translated_attachment_id, $meta_key, true );

		if ( ! $created && ( '' !== trim( $current_alt ) || metadata_exists( 'post', $translated_attachment_id, $meta_key ) ) ) {
			return [ 'status' => 'existing_alt_preserved', 'alt_source' => '' ];
		}
		if ( '' !== $alt_source ) {
			if ( $current_alt === $target_alt ) {
				return [ 'status' => 'alt_unchanged', 'alt_source' => $alt_source ];
			}
			update_post_meta( $translated_attachment_id, $meta_key, wp_slash( $target_alt ) );
			if ( $target_alt !== (string) get_post_meta( $translated_attachment_id, $meta_key, true ) ) {
				return new WP_Error(
					'swq_featured_image_alt_update_failed',
					'The translated attachment alt text did not match the requested value after update.',
					[ 'target_attachment_id' => $translated_attachment_id ]
				);
			}
			return [
				'status'     => 'alt_updated_from_' . $alt_source,
				'alt_source' => $alt_source,
			];
		}

		if ( $created && '' !== $current_alt ) {
			delete_post_meta( $translated_attachment_id, $meta_key );
			if ( '' !== (string) get_post_meta( $translated_attachment_id, $meta_key, true ) ) {
				return new WP_Error(
					'swq_featured_image_alt_clear_failed',
					'The source-language alt text copied to the new attachment could not be cleared.',
					[ 'target_attachment_id' => $translated_attachment_id ]
				);
			}
			return [ 'status' => 'new_attachment_alt_cleared', 'alt_source' => '' ];
		}

		return [ 'status' => 'no_alt_source_preserved', 'alt_source' => '' ];
	}

	/**
	 * Create or reuse Polylang's target-language attachment record.
	 *
	 * @return array{attachment_id:int,created:bool,status:string}|WP_Error
	 */
	private static function create_polylang_media_translation(
		int $source_attachment_id,
		string $target_language,
		array $known_media_text = []
	) {
		if ( ! class_exists( 'SWQ_Multilingual_Relations' ) ) {
			return self::create_polylang_media_translation_native( $source_attachment_id, $target_language, $known_media_text );
		}
		// Attachments use the same Polylang post-translation groups as articles.
		return SWQ_Multilingual_Relations::locked( static function () use ( $source_attachment_id, $target_language, $known_media_text ) {
			$before = SWQ_Multilingual_Relations::group( 'post', $source_attachment_id );
			if ( is_wp_error( $before ) ) {
				return $before;
			}
			$result = self::create_polylang_media_translation_native( $source_attachment_id, $target_language, $known_media_text );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( isset( $before[$target_language] ) && $before[$target_language] !== (int) $result['attachment_id'] ) {
				return new WP_Error( 'swq_featured_image_translation_relation_invalid', 'The previously linked target attachment changed during synchronization.' );
			}
			$expected = $before + [ $target_language => (int) $result['attachment_id'] ];
			$saved = SWQ_Multilingual_Relations::link( 'post', $expected );
			if ( is_wp_error( $saved ) ) {
				return $saved;
			}
			if ( ! empty( $result['created'] ) ) {
				do_action( 'swq_multilingual_relations_changed', 'post', array_values( $expected ) );
			}
			return $result;
		} );
	}

	private static function create_polylang_media_translation_native(
		int $source_attachment_id,
		string $target_language,
		array $known_media_text = []
	) {
		if ( ! function_exists( 'pll_get_post' ) || ! function_exists( 'PLL' ) ) {
			return new WP_Error(
				'swq_featured_image_polylang_unavailable',
				'Polylang runtime APIs are unavailable for media translation.'
			);
		}
		if ( 'attachment' !== get_post_type( $source_attachment_id ) ) {
			return new WP_Error(
				'swq_featured_image_invalid_source_attachment',
				'The source featured image is not a valid attachment.'
			);
		}

		$polylang = PLL();
		if (
			! is_object( $polylang )
			|| empty( $polylang->model )
			|| empty( $polylang->model->post )
		) {
			return new WP_Error(
				'swq_featured_image_polylang_runtime_invalid',
				'Polylang translated-post runtime is unavailable.'
			);
		}
		if ( empty( $polylang->options['media_support'] ) ) {
			return new WP_Error(
				'swq_featured_image_media_support_disabled',
				'Polylang media translation support is disabled.'
			);
		}
		if (
			'' === $target_language
			|| ! is_object( $polylang->model->get_language( $target_language ) )
		) {
			return new WP_Error(
				'swq_featured_image_invalid_target_language',
				'The requested target language is not registered in Polylang.'
			);
		}

		$existing_id = absint( pll_get_post( $source_attachment_id, $target_language ) );
		if ( $existing_id > 0 ) {
			return self::validate_polylang_media_translation(
				$source_attachment_id,
				$existing_id,
				$target_language,
				false
			);
		}
		if ( ! is_callable( [ $polylang->model->post, 'create_media_translation' ] ) ) {
			return new WP_Error(
				'swq_featured_image_create_method_unavailable',
				'Polylang create_media_translation() is not callable.'
			);
		}

		try {
			self::$featured_media_errors = [];
			self::$featured_media_text = $known_media_text;
			self::$featured_media_creation = true;
			$created_id = absint(
				$polylang->model->post->create_media_translation(
					$source_attachment_id,
					$target_language
				)
			);
		} catch ( Throwable $throwable ) {
			$relation_after_exception = absint(
				pll_get_post( $source_attachment_id, $target_language )
			);
			self::trace_event(
				'featured_image_polylang_create_exception',
				[
					'source_attachment_id'    => $source_attachment_id,
					'target_language'         => $target_language,
					'exception_class'         => get_class( $throwable ),
					'exception_message'       => $throwable->getMessage(),
					'relation_after_exception' => $relation_after_exception,
					'possible_orphan_attachment' => $relation_after_exception < 1,
				]
			);
			if ( $relation_after_exception > 0 ) {
				$recovered = self::validate_polylang_media_translation(
					$source_attachment_id,
					$relation_after_exception,
					$target_language,
					true
				);
				if ( ! is_wp_error( $recovered ) ) {
					$recovered['warning_code'] = 'polylang_exception_relation_recovered';
					$recovered['warning_message'] = sprintf(
						'Polylang raised %1$s while creating the media translation, but the resulting attachment relation was valid: %2$s',
						get_class( $throwable ),
						$throwable->getMessage()
					);
					return $recovered;
				}
			}
			return new WP_Error(
				'swq_featured_image_create_failed',
				'Polylang threw an exception while creating the target-language media attachment. No valid relation was found afterward; an unlinked partial attachment may exist.',
				[
					'exception_class' => get_class( $throwable ),
					'message'         => $throwable->getMessage(),
					'relation_after_exception' => $relation_after_exception,
					'possible_orphan_attachment' => true,
				]
			);
		} finally {
			self::$featured_media_creation = false;
			$translated_media_text = self::$featured_media_text;
			self::$featured_media_text = [];
		}
		if ( $created_id < 1 ) {
			return new WP_Error(
				'swq_featured_image_create_failed',
				'Polylang could not create the target-language media attachment.'
			);
		}

		$verified_id = absint( pll_get_post( $source_attachment_id, $target_language ) );
		if ( $verified_id < 1 || $verified_id !== $created_id ) {
			return new WP_Error(
				'swq_featured_image_translation_relation_missing',
				'Polylang did not expose the created attachment translation relation.',
				[ 'created_attachment_id' => $created_id ]
			);
		}

		$result = self::validate_polylang_media_translation(
			$source_attachment_id,
			$verified_id,
			$target_language,
			true
		);
		if ( ! is_wp_error( $result ) ) {
			$result['translated_media_text'] = $translated_media_text;
		}
		if ( ! is_wp_error( $result ) && self::$featured_media_errors ) {
			$result['warning_code'] = 'swq_media_text_translation_warning';
			$result['warning_message'] = 'Media text requires review: ' . implode( ', ', self::$featured_media_errors );
		}
		return $result;
	}

	/**
	 * @return array{attachment_id:int,created:bool,status:string}|WP_Error
	 */
	private static function validate_polylang_media_translation(
		int $source_attachment_id,
		int $translated_attachment_id,
		string $target_language,
		bool $created
	) {
		if ( 'attachment' !== get_post_type( $translated_attachment_id ) ) {
			return new WP_Error(
				'swq_featured_image_invalid_translated_attachment',
				'Polylang returned a translation that is not an attachment.'
			);
		}
		if (
			! function_exists( 'pll_get_post_language' )
			|| $target_language !== (string) pll_get_post_language( $translated_attachment_id, 'slug' )
		) {
			return new WP_Error(
				'swq_featured_image_translated_language_mismatch',
				'The translated media attachment language does not match the target language.'
			);
		}
		if (
			$translated_attachment_id
			!== absint( pll_get_post( $source_attachment_id, $target_language ) )
		) {
			return new WP_Error(
				'swq_featured_image_translation_relation_invalid',
				'The target attachment is not linked to the source attachment in Polylang.'
			);
		}

		return [
			'attachment_id' => $translated_attachment_id,
			'created'       => $created,
			'status'        => $created ? 'translated_attachment_created' : 'translated_attachment_reused',
		];
	}

	private static function find_translated_image_alt_in_content(
		string $content,
		int $source_attachment_id,
		string $source_url,
		string $attached_file,
		array $attachment_metadata = []
	): string {
		if ( '' === $content ) {
			return '';
		}

		$class_marker = 'wp-image-' . $source_attachment_id;
		$class_matches = [];
		$url_matches   = [];
		$allowed_paths = self::build_source_image_paths(
			$source_url,
			$attached_file,
			$attachment_metadata
		);
		foreach ( self::read_image_attributes_from_content( $content ) as $attributes ) {
			$classes    = preg_split( '/\s+/', trim( $attributes['class'] ?? '' ) );
			if ( in_array( $class_marker, $classes, true ) ) {
				$class_matches[] = $attributes;
			} elseif ( self::image_attributes_match_source( $attributes, $allowed_paths ) ) {
				$url_matches[] = $attributes;
			}
		}

		foreach ( array_merge( $class_matches, $url_matches ) as $attributes ) {
			$alt = self::normalize_image_alt( $attributes['alt'] ?? '' );
			if ( '' !== $alt ) {
				return $alt;
			}
		}
		return '';
	}

	/**
	 * Read image attributes without modifying or serializing the source HTML.
	 *
	 * @return array<int,array<string,string>>
	 */
	private static function read_image_attributes_from_content( string $content ): array {
		$images = [];
		if ( class_exists( 'WP_HTML_Tag_Processor' ) ) {
			$processor = new WP_HTML_Tag_Processor( $content );
			while ( $processor->next_tag( 'IMG' ) ) {
				$attributes = [];
				foreach ( [ 'class', 'src', 'srcset', 'alt' ] as $name ) {
					$value = $processor->get_attribute( $name );
					if ( is_string( $value ) ) {
						$attributes[ $name ] = $value;
					}
				}
				$images[] = $attributes;
			}
			return $images;
		}

		foreach ( self::scan_img_tags( $content ) as $img_tag ) {
			$attributes = [];
			preg_match_all(
				'/\b([a-zA-Z_:][a-zA-Z0-9_:.-]*)\s*=\s*(["\'])(.*?)\2/s',
				$img_tag,
				$matches,
				PREG_SET_ORDER
			);
			foreach ( $matches as $match ) {
				$name = strtolower( $match[1] );
				if ( in_array( $name, [ 'class', 'src', 'srcset', 'alt' ], true ) ) {
					$attributes[ $name ] = html_entity_decode(
						$match[3],
						ENT_QUOTES | ENT_HTML5,
						'UTF-8'
					);
				}
			}
			$images[] = $attributes;
		}
		return $images;
	}

	/**
	 * Compatibility scanner for WordPress versions without WP_HTML_Tag_Processor.
	 *
	 * @return string[]
	 */
	private static function scan_img_tags( string $content ): array {
		$tags   = [];
		$length = strlen( $content );
		$offset = 0;
		while ( $offset < $length && preg_match( '/<img\b/i', $content, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = (int) $match[0][1];
			$quote = '';
			for ( $index = $start + strlen( $match[0][0] ); $index < $length; ++$index ) {
				$character = $content[ $index ];
				if ( '' !== $quote ) {
					if ( $character === $quote ) {
						$quote = '';
					}
					continue;
				}
				if ( '"' === $character || "'" === $character ) {
					$quote = $character;
				} elseif ( '>' === $character ) {
					$tags[] = substr( $content, $start, $index - $start + 1 );
					$offset = $index + 1;
					continue 2;
				}
			}
			break;
		}
		return $tags;
	}

	/**
	 * @param array<string,string> $attributes
	 * @param string[]             $allowed_paths
	 */
	private static function image_attributes_match_source(
		array $attributes,
		array $allowed_paths
	): bool {
		if ( empty( $allowed_paths ) ) {
			return false;
		}

		$urls = [];
		if ( ! empty( $attributes['src'] ) ) {
			$urls[] = $attributes['src'];
		}
		if ( ! empty( $attributes['srcset'] ) ) {
			foreach ( explode( ',', $attributes['srcset'] ) as $srcset_item ) {
				$urls[] = preg_split( '/\s+/', trim( $srcset_item ) )[0] ?? '';
			}
		}
		foreach ( $urls as $url ) {
			$candidate = self::normalize_image_path( $url );
			if ( '' !== $candidate && in_array( $candidate, $allowed_paths, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array<string,mixed> $attachment_metadata
	 * @return string[]
	 */
	private static function build_source_image_paths(
		string $source_url,
		string $attached_file,
		array $attachment_metadata
	): array {
		$base_paths = array_values(
			array_unique(
				array_filter(
					[
						self::normalize_image_path( $source_url ),
						self::normalize_image_path( $attached_file ),
						self::normalize_image_path( (string) ( $attachment_metadata['file'] ?? '' ) ),
					]
				)
			)
		);
		$paths = $base_paths;
		$sizes = isset( $attachment_metadata['sizes'] ) && is_array( $attachment_metadata['sizes'] )
			? $attachment_metadata['sizes']
			: [];
		foreach ( $sizes as $size ) {
			if ( ! is_array( $size ) || empty( $size['file'] ) || ! is_string( $size['file'] ) ) {
				continue;
			}
			foreach ( $base_paths as $base_path ) {
				$paths[] = self::normalize_image_path(
					rtrim( dirname( $base_path ), '/' ) . '/' . ltrim( $size['file'], '/' )
				);
			}
		}
		return array_values( array_unique( array_filter( $paths ) ) );
	}

	private static function normalize_image_path( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		$path = wp_parse_url( $value, PHP_URL_PATH );
		$path = is_string( $path ) && '' !== $path ? $path : strtok( $value, '?#' );
		$path = rawurldecode( (string) $path );
		return '/' . ltrim( $path, '/' );
	}

	private static function normalize_image_alt( string $value ): string {
		return trim( $value );
	}

	private static function normalize_translated_title_alt( string $value ): string {
		return trim( html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Persist the already validated translated post content byte-for-byte.
	 *
	 * SlyTranslate still performs its normal post creation, status, taxonomy,
	 * metadata, language and translation-link workflow first. This final write
	 * only restores the exact validated post_content after WordPress save
	 * filters have run. It prevents KSES or another content_save_pre filter from
	 * removing Code Block Pro attributes such as tabindex/data-* or changing
	 * serialized codeHTML escaping.
	 *
	 * @return true|WP_Error
	 */
	private static function persist_exact_post_content(
		int $translated_post_id,
		string $validated_content
	) {
		global $wpdb;

		if ( $translated_post_id < 1 || ! isset( $wpdb->posts ) ) {
			return new WP_Error(
				'swq_full_article_exact_persist_invalid_target',
				'Could not resolve the translated post table or post ID for exact content persistence.'
			);
		}

		$expected_hash = hash( 'sha256', $validated_content );
		if ( ! empty( self::$history_receipts['automatic_update'] ) ) { wp_cache_delete( $translated_post_id, 'posts' ); }
		$stored_before = (string) get_post_field(
			'post_content',
			$translated_post_id,
			'raw'
		);
		$before_hash = hash( 'sha256', $stored_before );

		self::trace_event(
			'exact_content_persist_started',
			[
				'translated_post_id' => $translated_post_id,
				'expected_chars'     => self::char_length( $validated_content ),
				'expected_hash'      => $expected_hash,
				'before_hash'        => $before_hash,
				'already_identical'  => hash_equals( $expected_hash, $before_hash ),
			]
		);

		if ( ! hash_equals( $expected_hash, $before_hash ) ) {
			// A second unguarded update could clobber an edit made after the adapter committed.
			if ( ! empty( self::$history_receipts['automatic_update'] ) ) {
				return new WP_Error( 'swq_overwrite_readback', 'The published body differs from the validated overwrite.' );
			}
			$preserve = static function ( $data, $postarr ) use ( $translated_post_id, $validated_content ) {
				if ( (int) ( $postarr['ID'] ?? 0 ) === $translated_post_id ) { $data['post_content'] = wp_slash( $validated_content ); }
				return $data;
			};
			add_filter( 'wp_insert_post_data', $preserve, PHP_INT_MAX, 2 );
			try { $updated = wp_update_post( wp_slash( [ 'ID' => $translated_post_id, 'post_content' => $validated_content ] ), true ); }
			finally { remove_filter( 'wp_insert_post_data', $preserve, PHP_INT_MAX ); }
			if ( is_wp_error( $updated ) || ! $updated ) {
				return new WP_Error( 'swq_full_article_exact_persist_database_failed', 'Could not persist the validated translated content using the native WordPress save.' );
			}
		}

		clean_post_cache( $translated_post_id );

		$stored_after = (string) get_post_field(
			'post_content',
			$translated_post_id,
			'raw'
		);
		$after_hash = hash( 'sha256', $stored_after );
		$verified   = hash_equals( $expected_hash, $after_hash );

		self::trace_event(
			'exact_content_persist_finished',
			[
				'translated_post_id' => $translated_post_id,
				'expected_hash'      => $expected_hash,
				'after_hash'         => $after_hash,
				'verified'           => $verified,
			]
		);

		if ( ! $verified ) {
			return new WP_Error(
				'swq_full_article_exact_persist_hash_mismatch',
				'The translated post content changed during the final database round trip.',
				[
					'translated_post_id' => $translated_post_id,
					'expected_hash'      => $expected_hash,
					'stored_hash'        => $after_hash,
				]
			);
		}

		return true;
	}

	/** Scope provider verification to each OpenAI raw call, including independent fields. */
	private static function translate_raw( string $text, string $to, string $from, string $prompt ) {
		if ( self::OPENAI_MODEL !== self::$selected_model ) {
			return SlyTranslate\TranslationRuntime::translate_text_raw( $text, $to, $from, $prompt );
		}

		$previous_state = self::$state;
		$full_article = self::$state['active'];
		if ( ! $full_article ) {
			self::$state = [
				'active' => true, 'request_count' => 0, 'request_model' => '', 'max_tokens' => 0,
			];
		}
		self::$state['verified_content'] = null;
		try {
			$result = SlyTranslate\TranslationRuntime::translate_text_raw( $text, $to, $from, $prompt );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			if ( 1 !== self::$state['request_count'] || empty( self::$state['request_allowed'] )
				|| ! is_string( self::$state['verified_content'] ) || ! is_string( $result )
				|| trim( self::$state['verified_content'] ) !== trim( $result ) ) {
				return new WP_Error( 'swq_openai_unverified_translation', 'The translation did not come from one verified GPT-6.2 Sol response.' );
			}
			return $result;
		} finally {
			self::$transport = null;
			unset( self::$state['verified_content'] );
			if ( ! $full_article ) {
				self::$state = $previous_state;
			}
		}
	}

	private static function translate_field_value(
		string $source,
		string $to,
		string $from,
		string $field,
		string $unit_id,
		int $post_id,
		string $additional_prompt,
		?array $protection = null
	) {
		$prompt = self::build_field_prompt( $additional_prompt, $field, $to );
		if ( 'meta' === $field && preg_match( '/(?:title|description|metadesc|excerpt)$/i', $unit_id ) ) {
			$prompt .= "\nThis is an SEO title or description. Use concise, natural phrasing and preserve the original search intent and technical facts. Keep template variables and product names exactly.";
		}
		$prompt .= "\n" . self::URL_RULE;
		$url_map = $protection['urls'] ?? [];
		$protected_field = $protection['value'] ?? self::protect_urls( $source, $url_map );
		if ( is_wp_error( $protected_field ) ) { return self::wrap_field_error( $protected_field, $post_id, $field, $unit_id, $source, '' ); }
		if ( $url_map ) { $prompt .= "\n" . self::URL_TOKEN_RULE; }
		self::trace_event(
			'field_raw_started',
			[
				'field'        => $field,
				'unit_id'      => $unit_id,
				'source_chars' => self::char_length( $source ),
			]
		);

		try {
			$result = self::translate_raw(
				$protected_field,
				$to,
				$from,
				$prompt
			);
		} catch ( Throwable $throwable ) {
			$result = new WP_Error( 'swq_field_translation_exception', $throwable->getMessage() );
		}

		self::trace_event(
			'field_raw_finished',
			[
				'field'        => $field,
				'unit_id'      => $unit_id,
				'result_type'  => self::value_type( $result ),
				'error_code'   => is_wp_error( $result ) ? $result->get_error_code() : null,
				'output_chars' => is_string( $result ) ? self::char_length( $result ) : null,
			]
		);

		if ( is_wp_error( $result ) ) {
			return self::wrap_field_error( $result, $post_id, $field, $unit_id, $source, '' );
		}

		$value = self::unwrap_model_output( (string) $result );
		$urls = self::validate_exact_urls( $protected_field, $value );
		if ( is_wp_error( $urls ) ) { return self::wrap_field_error( $urls, $post_id, $field, $unit_id, $source, $value ); }
		$restored = self::restore_checked_urls( $value, $url_map );
		if ( is_wp_error( $restored ) ) { return self::wrap_field_error( $restored, $post_id, $field, $unit_id, $source, $value ); }
		return self::validate_field_value( $source, $restored, $to, $field, $unit_id, $post_id );
	}

	private static function validate_field_value( string $source, string $translated, string $to, string $field, string $unit_id, int $post_id ) {
		if ( '' === trim( $translated ) ) {
			return self::wrap_field_error(
				new WP_Error( 'invalid_translation_empty', 'The translated field is empty.' ),
				$post_id,
				$field,
				$unit_id,
				$source,
				$translated
			);
		}
		$urls = self::validate_exact_urls( $source, $translated );
		if ( is_wp_error( $urls ) ) {
			return self::wrap_field_error( $urls, $post_id, $field, $unit_id, $source, $translated );
		}
		$language = self::validate_target_language( $source, $translated, $to );
		if ( is_wp_error( $language ) ) {
			return self::wrap_field_error( $language, $post_id, $field, $unit_id, $source, $translated );
		}

		if ( ! class_exists( 'SlyTranslate\TranslationValidator' ) ) {
			return self::wrap_field_error(
				new WP_Error( 'validator_unavailable', 'SlyTranslate TranslationValidator is unavailable.' ),
				$post_id,
				$field,
				$unit_id,
				$source,
				$translated
			);
		}

		$validation = SlyTranslate\TranslationValidator::validate( $source, $translated, $to );
		if ( is_wp_error( $validation ) ) {
			$error_code = (string) $validation->get_error_code();

			if ( 'invalid_translation_low_information' === $error_code && self::validate_unspaced_field_words( $source, $translated, $to ) ) {
				self::trace_event( 'field_word_segmentation_validated', [ 'field' => $field, 'unit_id' => $unit_id ] );
				return $translated;
			}

			if ( self::is_field_assistant_false_positive( $error_code, $source, $translated ) ) {
				self::trace_event(
					'field_assistant_validation_false_positive_bypassed',
					[
						'field'  => $field,
						'unit_id' => $unit_id,
						'signals' => self::broad_assistant_false_positive_signals( $source, $translated ),
					]
				);
				return $translated;
			}

			if ( str_contains( $error_code, 'runaway' ) ) {
				$source_length     = max( 1, self::char_length( $source ) );
				$translated_length = self::char_length( $translated );

				if ( $translated_length <= $source_length * self::FULL_ARTICLE_RUNAWAY_OUTPUT_RATIO ) {
					return $translated;
				}
			}

			return self::wrap_field_error(
				$validation,
				$post_id,
				$field,
				$unit_id,
				$source,
				$translated
			);
		}

		return $translated;
	}

	/** Native word-count checks use letter runs; ICU can identify actual word boundaries in unspaced scripts. */
	private static function validate_unspaced_field_words( string $source, string $translated, string $to ): bool {
		if ( ! class_exists( 'IntlBreakIterator' ) || ! preg_match( '/^[\p{L}\p{M}\p{N}\p{P}\p{Zs}]+$/uD', $translated )
			|| ! preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]/u', $translated ) ) {
			return false;
		}
		$words = IntlBreakIterator::createWordInstance( str_replace( '-', '_', $to ) );
		if ( ! $words || ! $words->setText( $translated ) ) {
			return false;
		}
		$script = '[\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}]';
		$words->first();
		while ( IntlBreakIterator::DONE !== ( $boundary = $words->next() ) && $boundary < strlen( $translated ) ) {
			$before = substr( $translated, 0, $boundary );
			$after  = substr( $translated, $boundary );
			if ( ! preg_match( '/' . $script . '\p{M}*$/uD', $before ) || ! preg_match( '/^' . $script . '/u', $after ) ) {
				continue;
			}
			// Split at one real word boundary inside unspaced text for validation only.
			// Keep the original output, numbers and punctuation entirely intact.
			return ! is_wp_error( SlyTranslate\TranslationValidator::validate( $source, $before . ' ' . $after, $to ) );
		}
		return false;
	}

	/**
	 * The generic validator treats any new occurrence of the words "critical"
	 * or "mandatory" as prompt leakage. That is too broad for ordinary prose
	 * (for example, "critical warnings" or "mandatory revisions"). Keep the
	 * field-level exception narrower than the full-article compatibility path:
	 * only standalone ordinary-word signals are bypassed, and only when no
	 * strong prompt marker or directive-like use is present.
	 */
	private static function is_field_assistant_false_positive( string $error_code, string $source, string $translated ): bool {
		if ( 'invalid_translation_assistant_reply' !== $error_code ) {
			return false;
		}

		$strong_markers = self::strong_prompt_leakage_markers( $source, $translated );
		if ( ! empty( $strong_markers ) ) {
			return false;
		}

		if ( 1 === preg_match( '/\b(?:critical|mandatory)\s*:/iu', $translated )
			|| 1 === preg_match( '/\b(?:critical|mandatory)\s+(?:output|instruction|instructions|rule|rules|translation|format|return|apply|keep|obey)\b/iu', $translated )
			|| 1 === preg_match( '/\breturn\s+only\b/iu', $translated ) ) {
			return false;
		}

		$signals = self::broad_assistant_false_positive_signals( $source, $translated );
		$ordinary_word_signals = [
			'ordinary_critical_word',
			'ordinary_mandatory_word',
		];

		return ! empty( $signals ) && empty( array_diff( $signals, $ordinary_word_signals ) );
	}

	private static function wrap_field_error(
		WP_Error $error,
		int $post_id,
		string $field,
		string $unit_id,
		string $source,
		string $translated
	): WP_Error {
		$summary_file = '/tmp/swq-glm53-field-error-summary.json';
		$summary = [
			'post_id'          => $post_id,
			'field'            => $field,
			'unit_id'          => $unit_id,
			'source_chars'     => self::char_length( $source ),
			'output_chars'     => self::char_length( $translated ),
			'error_code'       => (string) $error->get_error_code(),
			'error_message'    => $error->get_error_message(),
			'source_excerpt'   => self::char_slice( $source, 0, 500 ),
			'output_excerpt'   => self::char_slice( $translated, 0, 500 ),
		];

		$summary_json = wp_json_encode(
			$summary,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
		);

		if ( is_string( $summary_json ) ) {
			@file_put_contents( $summary_file, $summary_json . "\n", LOCK_EX );
			@chmod( $summary_file, 0600 );
		}

		return new WP_Error(
			'swq_field_translation_failed',
			sprintf(
				'Field translation failed: field=%s, unit_id=%s, reason=%s. Diagnostic: %s',
				'' !== $field ? $field : '(unknown)',
				'' !== $unit_id ? $unit_id : '(unknown)',
				(string) $error->get_error_code(),
				$summary_file
			),
			$error->get_error_data()
		);
	}

	private static function translate_full_content(
		string $content,
		string $to,
		string $from,
		string $additional_prompt,
		int $post_id,
		string $article_title,
		string $article_excerpt,
		?array $prepared_protection = null
	) {
		$protected = $prepared_protection ?? self::protect_content( $content, false, $to );
		if ( is_wp_error( $protected ) ) {
			return $protected;
		}

		$payload          = $protected['payload'];
		$model_payload    = $payload . "\n" . self::TRANSLATION_TAIL_GUARD;
		$map              = $protected['map'];
		$plain_regions    = $protected['plain_regions'];
		$alt_regions      = $protected['alt_regions'];
		$paragraph_runs   = $protected['paragraph_runs'];
		$prompt_parts = [];

		if ( '' !== trim( $additional_prompt ) ) {
			$prompt_parts[] = "OPTIONAL ARTICLE-SPECIFIC INSTRUCTIONS:\n" . trim( $additional_prompt );
		}
		if ( '' !== trim( $article_title ) ) {
			$prompt_parts[] = "Article title for context only:\n" . trim( $article_title );
		}
		if ( '' !== trim( $article_excerpt ) ) {
			$prompt_parts[] = "Article summary for context only:\n" . trim( $article_excerpt );
		}

		$prompt_parts[] = self::build_content_prompt( $to );

		$full_prompt = implode( "\n\n", $prompt_parts );
		$full_prompt .= "\n" . self::URL_RULE;
		foreach ( $plain_regions as $region ) {
			if ( ! empty( $region['fixed_lines'] ) ) {
				$full_prompt .= "\nKeep each SWQBLOCK inside a Plaintext region on its own line, in place. Translate the surrounding natural language.";
				break;
			}
		}
		$has_examples = (bool) array_filter( array_column( $plain_regions, 'example_layout' ) );
		if ( $has_examples ) {
			$full_prompt .= "\nInside Plaintext, SWQHTML tokens stand for literal examples. Copy each token once on the same line in the same order. Translate the surrounding prose and labels. Keep the colon after each label.";
		}
		if ( self::url_tokens_in_order( $payload ) ) { $full_prompt .= "\n" . self::URL_TOKEN_RULE; }
		self::$state = [
			'active'          => true,
			'post_id'         => $post_id,
			'request_count'   => 0,
			'request_model'   => '',
			'payload_chars'   => self::char_length( $model_payload ),
			'protected_count' => count( $map ),
			'max_tokens'      => 0,
		];

		error_log(
			sprintf(
				'[SWQ %s Full Article] start post_id=%d payload_chars=%d protected_tokens=%d',
				strtoupper( self::$selected_model ),
				$post_id,
				self::$state['payload_chars'],
				self::$state['protected_count']
			)
		);

		self::trace_event(
			'content_raw_started',
			[
				'payload_chars'   => self::char_length( $model_payload ),
				'protected_count' => count( $map ),
				'translation_tail_guard_expected' => true,
				'target_language' => $to,
				'prompt_policy'   => self::PROMPT_POLICY_VERSION,
			]
		);

		try {
			$result = self::translate_raw( $model_payload, $to, $from, $full_prompt );
		} catch ( Throwable $throwable ) {
			$result = new WP_Error( 'swq_full_article_exception', $throwable->getMessage() );
		} finally {
			self::$state['active'] = false;
		}

		$state = self::$state;
		self::trace_event(
			'content_raw_finished',
			[
				'result_type'   => self::value_type( $result ),
				'error_code'    => is_wp_error( $result ) ? $result->get_error_code() : null,
				'output_chars'  => is_string( $result ) ? self::char_length( $result ) : null,
				'request_count' => $state['request_count'],
				'model'         => $state['request_model'],
			]
		);

		if ( is_wp_error( $result ) ) {
			error_log(
				sprintf(
					'[SWQ %s Full Article] failed post_id=%d requests=%d model=%s error=%s',
					strtoupper( self::$selected_model ),
					$post_id,
					$state['request_count'],
					$state['request_model'],
					$result->get_error_code()
				)
			);
			return $result;
		}

		if ( 1 !== $state['request_count'] ) {
			return new WP_Error(
				'swq_full_article_request_count_invalid',
				sprintf( 'Full-article translation expected exactly one model request, but observed %d.', $state['request_count'] )
			);
		}
		if ( empty( $state['request_allowed'] ) ) {
			return new WP_Error( 'swq_full_article_request_not_allowed', 'The selected model request was never allowed.' );
		}

		$raw_model_response = (string) $result;
		$translated_payload = self::unwrap_model_output( $raw_model_response );
		$tail_guard         = self::remove_translation_tail_guard( $translated_payload );
		$translated_payload = $tail_guard['translated'];
		self::log_translation_tail_guard( $tail_guard );
		if ( self::OPENAI_MODEL === self::$selected_model && 'present' !== $tail_guard['translation_tail_guard_status'] ) {
			return new WP_Error( 'swq_openai_tail_guard_invalid', 'GPT-6.2 Sol did not return the complete translation tail marker.' );
		}

		preg_match_all( self::PROTECTED_TOKEN_REGEX, $payload, $source_token_matches );
		$expected_tokens = isset( $source_token_matches[0] ) && is_array( $source_token_matches[0] )
			? $source_token_matches[0]
			: [];
		if ( ! self::url_token_sequence_valid( $payload, $translated_payload ) ) {
			return self::history_url_response_error( $content, $protected, $translated_payload, $to, $state, $raw_model_response );
		}

		// In tutorials about the token syntax, inferring a missing or malformed
		// token could silently rewrite an example. Require an exact inventory.
		if ( $has_examples && ! self::protected_token_sequence_is_strictly_valid( $translated_payload, $expected_tokens ) ) {
			return self::plaintext_structure_error( 'swq_full_article_plaintext_boundary_drift', 'The model changed a protected example anchor.' );
		}

		// Apply only unambiguous token repairs that pass the full strict validation.
		$translated_payload = self::normalize_unique_protected_tokens( $translated_payload, $expected_tokens );
		$translated_payload = self::recover_uniquely_located_missing_token(
			$translated_payload,
			$payload,
			$expected_tokens
		);
		$translated_payload = self::repair_uniquely_misnumbered_adjacent_token(
			$translated_payload,
			$expected_tokens
		);
		$token_validation   = self::validate_protected_tokens(
			$translated_payload,
			$expected_tokens,
			$payload,
			$map,
			$raw_model_response
		);
		if ( is_wp_error( $token_validation ) ) {
			$tail_repair = self::repair_missing_struct_token_tail(
				$translated_payload,
				$expected_tokens,
				$map
			);

			if ( ! $tail_repair['attempted'] ) {
				self::log_protected_token_tail_repair( $tail_repair, 'not_run' );
				return $token_validation;
			}

			$repaired_validation = self::validate_protected_tokens(
				$tail_repair['translated'],
				$expected_tokens,
				$payload,
				$map,
				$raw_model_response
			);
			$revalidation_status = is_wp_error( $repaired_validation ) ? 'failed' : 'passed';
			self::log_protected_token_tail_repair( $tail_repair, $revalidation_status );

			if ( is_wp_error( $repaired_validation ) ) {
				return $repaired_validation;
			}

			$translated_payload = $tail_repair['translated'];
		}

		$paragraph_run_validation = self::validate_paragraph_runs(
			$translated_payload,
			$paragraph_runs
		);
		if ( is_wp_error( $paragraph_run_validation ) ) {
			return $paragraph_run_validation;
		}

		$plaintext_validation = self::validate_plaintext_regions(
			$translated_payload,
			$plain_regions
		);
		if ( is_wp_error( $plaintext_validation ) ) {
			return $plaintext_validation;
		}

		// Diagnose changed link attributes before the broader tag comparison.
		// Every provider preserves the model-visible URLs, including Plaintext values.
		$url_signatures = null;
		$urls = self::validate_exact_urls( $payload, $translated_payload, $url_signatures, $map );
		if ( is_wp_error( $urls ) ) {
			return self::history_url_response_error( $content, $protected, $translated_payload, $to, $state, $raw_model_response );
		}

		$markup = self::validate_markup( $payload, $translated_payload, ! empty( self::$history_receipts['markup_replay'] ) );
		if ( is_wp_error( $markup ) ) {
			return $markup;
		}

		$translation_validation = self::validate_translation( $payload, $translated_payload, $to );
		if ( is_wp_error( $translation_validation ) ) {
			return $translation_validation;
		}

		$restored_urls = self::restore_checked_urls( $translated_payload, $map );
		if ( is_wp_error( $restored_urls ) ) {
			return self::history_url_response_error( $content, $protected, $translated_payload, $to, $state, $raw_model_response );
		}
		$restored_paragraph_runs = self::restore_paragraph_runs(
			$restored_urls,
			$paragraph_runs
		);
		if ( is_wp_error( $restored_paragraph_runs ) ) {
			return $restored_paragraph_runs;
		}

		$restored_regions = self::restore_translatable_regions(
			$restored_paragraph_runs,
			$plain_regions,
			$alt_regions
		);
		if ( is_wp_error( $restored_regions ) ) {
			return $restored_regions;
		}

		$restored = self::expand_article_map( $restored_regions, $map, $protected['examples'] ?? [] );
		if ( null === $restored && str_contains( $restored_regions, self::TRANSLATION_TAIL_GUARD ) ) {
			return new WP_Error( 'swq_full_article_tail_guard_cleanup_failed', 'The internal translation tail guard remained after cleanup.' );
		}
		if ( null === $restored ) {
			return new WP_Error( 'swq_full_article_restore_failed', 'One or more protected tokens remained after restoration.' );
		}

		$source_signature   = self::paragraph_run_block_signature( $content );
		$restored_signature = self::paragraph_run_block_signature( $restored );
		if ( $source_signature !== $restored_signature ) {
			$diagnostic = self::paragraph_run_structure_drift_diagnostic(
				$content,
				$restored,
				$post_id,
				$source_signature,
				$restored_signature
			);
			$diagnostic_paths = self::gutenberg_structure_drift_diagnostic_paths( $post_id );
			self::write_validation_diagnostic_files(
				$diagnostic_paths['summary'],
				$diagnostic_paths['restored'],
				$diagnostic,
				$restored
			);
			return new WP_Error(
				'swq_full_article_gutenberg_structure_drift',
				sprintf( 'The Gutenberg block structure changed during full-article translation. Diagnostic: %s', $diagnostic_paths['summary'] )
			);
		}
		error_log(
			sprintf(
				'[SWQ %s Full Article] success post_id=%d requests=%d model=%s %s=%d source_chars=%d payload_chars=%d output_chars=%d protected_tokens=%d chunk_fallback=disabled',
				strtoupper( self::$selected_model ),
				$post_id,
				$state['request_count'],
				$state['request_model'],
				self::OPENAI_MODEL === self::$selected_model ? 'max_completion_tokens' : 'max_tokens',
				$state['max_tokens'],
				self::char_length( $content ),
				$state['payload_chars'],
				self::char_length( $restored ),
				$state['protected_count']
			)
		);

		return $restored;
	}


	// Only complete lexical tags own attributes. A quoted value can contain
	// newlines and '>', but cannot consume another tag or Gutenberg comment.
	private const URL_MARKUP = <<<'REGEX'
~<!--.*?-->|</?[a-z][a-z0-9:._-]*+(?=[\s/>])(?:[^<>"']++|"(?:[^"<]++|<(?![a-z!?/]))*+"|'(?:[^'<]++|<(?![a-z!?/]))*+')*+>~is
REGEX;
	private const URL_ATTRIBUTES = 'href|src|srcset|action|formaction|poster|cite|background|longdesc|data|xlink:href|data-src|data-srcset|data-href|data-url';

	/** Consume every attribute from the start, including unrelated quoted
	 * values containing text such as href='...'. Never decode or serialize. */
	private static function inventory_tag_links( string $tag, int $offset, array &$owners, array &$result ): void {
		if ( ! preg_match( '~^<([a-z][a-z0-9:._-]*)~i', $tag, $open ) ) { return; }
		$name = strtolower( $open[1] );
		$owners[$name] = ( $owners[$name] ?? 0 ) + 1;
		$pos = strlen( $open[0] );
		$attribute = <<<'REGEX'
~\G\s*+([^\s"'<>/=]++)(?:\s*+=\s*+(?:"([^"]*+)"|'([^']*+)'|([^\s>"']++)))?~
REGEX;
		while ( preg_match( $attribute, $tag, $match, PREG_UNMATCHED_AS_NULL, $pos ) ) {
			$pos += strlen( $match[0] );
			if ( ! preg_match( '~^(?:' . self::URL_ATTRIBUTES . ')$~iD', $match[1] ) ) { continue; }
			$value = $match[2] ?? $match[3] ?? $match[4] ?? null;
			if ( null === $value ) { continue; }
			if ( preg_match( self::PROTECTED_TOKEN_REGEX, $value ) ) {
				$result['issues'][] = [ 'offset' => $offset, 'value' => '', 'reason' => 'attribute_boundary' ];
				continue;
			}
			$result['link_offsets'][] = $offset + $pos - strlen( $match[0] );
			$result['attributes'][] = [ strtolower( $match[1] ), $value, $name, $owners[$name] ];
		}
	}

	/** Analyze URLs in exact raw text spans. Existing Gutenberg/code/image protection
	 * runs first for model input; structured tags and escaped program examples retain
	 * their context here. Explicit schemes never depend on a Unicode word boundary.
	 */
	private static function url_inventory( string $text ): array {
		$result = [ 'urls' => [], 'issues' => [], 'attributes' => [], 'markdown' => [], 'operands' => [], 'operand_offsets' => [], 'link_offsets' => [] ];
		$owners = [];
		preg_match_all( '~\]\(\s*(?:<([^>]+)>|([^\s<>]+))~u', $text, $markdown, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		$result['markdown'] = array_map( static fn( array $link ): string => $link[1] ?? $link[2], $markdown );

		// Match complete lexical tags, including quoted attributes and comments.
		// Unlike HTML reserialization, this preserves every original entity byte.
		if ( false === preg_match_all( self::URL_MARKUP, $text, $tags, PREG_OFFSET_CAPTURE ) ) {
			$result['issues'][] = [ 'offset' => 0, 'value' => '', 'reason' => 'invalid_markup' ];
			return $result;
		}
		$cursor = 0;
		$code_depth = 0;
		$paragraph_code = false;
		$escaped_code = false;
		$previous_tag = '';
		foreach ( $tags[0] as [ $tag, $offset ] ) {
			$visible = substr( $text, $cursor, $offset - $cursor );
			// Only an entire HTML text node in a matching pair can
			// delimit these examples. Keep every dot and entity byte.
			if ( preg_match( '~^<(p|a)\b~i', $previous_tag, $container )
				&& strtolower( $tag ) === '</' . strtolower( $container[1] ) . '>'
				&& preg_match( '~^https?://[a-z0-9.-]+/(?:[a-z0-9_/-]*\.\.\.|[a-z0-9_/-]*\?[a-z0-9_=-]+&amp;)$~iD', $visible ) ) {
				$result['urls'][] = [ 'offset' => $cursor, 'value' => $visible, 'protect' => true, 'reason' => '' ];
			} else {
				$block_end = (bool) preg_match( '~^</(?:p|li|h[1-6]|td|th|blockquote|div)\s*>$~iD', $tag );
				self::scan_url_text( $visible, $cursor, $block_end, $code_depth > 0 || $paragraph_code, $escaped_code, $result );
			}
			self::inventory_tag_links( $tag, $offset, $owners, $result );
			$previous_tag = $tag;
			self::scan_url_segment( $tag, $offset, true, false, $result );
			if ( preg_match( '~^<(script|style|pre|code|kbd|samp|textarea)\b~i', $tag ) ) {
				++$code_depth;
			} elseif ( preg_match( '~^</(?:script|style|pre|code|kbd|samp|textarea)\s*>~i', $tag ) ) {
				$code_depth = max( 0, $code_depth - 1 );
			} elseif ( preg_match( '~^<p(?:\s|>)~i', $tag ) ) {
				$end = stripos( $text, '</p>', $offset + strlen( $tag ) );
				$paragraph_code = false !== $end && self::has_program_line( substr( $text, $offset + strlen( $tag ), $end - $offset - strlen( $tag ) ) );
			} elseif ( preg_match( '~^</p\s*>~i', $tag ) ) {
				$paragraph_code = false;
			}
			$cursor = $offset + strlen( $tag );
		}
		self::scan_url_text( substr( $text, $cursor ), $cursor, true, $code_depth > 0 || $paragraph_code, $escaped_code, $result );
		return $result;
	}

	private static function has_program_line( string $text ): bool {
		return 1 === preg_match( '~(?:^|<br\s*/?>)\s*(?:(?:(?:public|private|protected|static|async)\s+)*function\s+[a-z_$][\w$]*\s*\(|(?:var|let|const)\s+[a-z_$][\w$]*\s*=|\$[a-z_]\w*\s*=|if\s*\([^\r\n<]+\)\s*\{)~imu', $text );
	}

	/** Read one literal value inside a single line and region, without decoding
	 * entities. Only a protocol search prefix may omit its closing quote. */
	private static function example_value_end( string $line, int $start, string $assignment ): ?int {
		$end = $start + strcspn( $line, " \t<>", $start );
		if ( $end === $start ) { return null; }
		$quote = <<<'REGEX'
~\G(?:\\?["']|&(?:quot|apos|#34|#39|#x22|#x27);)~i
REGEX;
		if ( ! preg_match( $quote, $line, $open, 0, $start ) ) {
			// A list with spaces needs delimiters to separate it from prose.
			if ( false !== stripos( $assignment, 'srcset' ) && '' !== trim( substr( $line, $end ) ) ) { return null; }
			return $end;
		}
		$from = $start + strlen( $open[0] );
		$close = strpos( $line, $open[0], $from );
		if ( false !== $close ) { return $close + strlen( $open[0] ); }
		$literal = substr( $line, $from, $end - $from );
		return preg_match( '~^(?:SWQURL\d{6}END|(?:https?|wss?|ftp)://)$~iD', $literal ) ? $end : null;
	}

	/** Keep raw example bytes and their place among existing anchors. URL
	 * tokens belong to the value. Other markers and line breaks end its scope. */
	private static function inventory_link_examples( string $text, int $offset, array &$result ): void {
		if ( ! str_contains( $text, '=' ) ) { return; }
		$boundary = '~\R|(?!SWQURL)' . substr( self::PROTECTED_TOKEN_REGEX, 1, -1 ) . '~u';
		$parts = preg_split( $boundary, $text, -1, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_OFFSET_CAPTURE );
		if ( false === $parts ) {
			$result['issues'][] = [ 'offset' => $offset, 'value' => '', 'reason' => 'invalid_text' ];
			return;
		}
		// A Latin identifier, namespace or compound attribute must not match
		// by suffix. CJK prose may touch the example without a space.
		$name = '(?<![a-z0-9_:-])(?:' . self::URL_ATTRIBUTES . ')';
		$pattern = '~(&lt;/?[a-z][a-z0-9:._-]*\b.*?&gt;)|' . $name . '\h*(?:\R\h*)?=\h*~iu';
		foreach ( $parts as $index => [ $line, $start ] ) {
			// Only the name may come from the preceding line. Require exactly
			// one line break and no intervening marker. Never extend a value.
			if ( $index && preg_match( '~^\h*=~u', $line ) ) {
				$previous = $parts[$index - 1][1];
				if ( preg_match( '~' . $name . '\h*\R\z~iu', substr( $text, $previous, $start - $previous ), $tail ) ) {
					$line = $tail[0] . $line;
					$start -= strlen( $tail[0] );
				}
			}
			$cursor = 0;
			while ( $cursor < strlen( $line ) ) {
				$found = preg_match( $pattern, $line, $match, PREG_OFFSET_CAPTURE, $cursor );
				if ( 0 === $found ) { break; }
				[ $prefix, $at ] = $match[0] ?? [ '', $cursor ];
				$end = $at + strlen( $prefix );
				$cursor = isset( $match[1] ) ? $end : self::example_value_end( $line, $end, $prefix );
				if ( false === $found || null === $cursor ) {
					$result['issues'][] = [ 'offset' => $offset + $start + $at, 'value' => $prefix, 'reason' => 'example_boundary' ];
					break;
				}
				$result['operand_offsets'][] = $offset + $start + $at;
				$result['operands'][] = substr( $line, $at, $cursor - $at );
			}
		}
	}

	/** Escaped PHP/HTML examples can span ordinary <br> tags. Their explicit
	 * delimiters establish code context without interpreting arbitrary // text.
	 */
	private static function scan_url_text( string $text, int $offset, bool $block_end, bool $code, bool &$escaped_code, array &$result ): void {
		self::inventory_link_examples( $text, $offset, $result );
		$code = $code || self::has_program_line( $text );
		$existing_tokens = substr( self::PROTECTED_TOKEN_REGEX, 1, -1 );
		preg_match_all( '~&lt;(?:\?php\b|script\b|style\b|/script\b|/style\b)|\?&gt;|' . $existing_tokens . '~iu', $text, $markers, PREG_OFFSET_CAPTURE );
		$cursor = 0;
		foreach ( $markers[0] as [ $marker, $position ] ) {
			self::scan_url_segment( substr( $text, $cursor, $position - $cursor ), $offset + $cursor, false, $code || $escaped_code, $result );
			if ( ! preg_match( self::PROTECTED_TOKEN_REGEX, $marker ) ) {
				$escaped_code = ! str_starts_with( $marker, '&lt;/' ) && '?&gt;' !== $marker;
			}
			$cursor = $position + strlen( $marker );
		}
		self::scan_url_segment( substr( $text, $cursor ), $offset + $cursor, false, $code || $escaped_code, $result, $block_end );
	}

	/** Ordered raw spans are shared by protection, exact comparison and diagnosis.
	 * Ambiguous bare IRI suffixes are retained in full, never truncated at Han,
	 * Kana or any other Unicode letter. Explicit quotes/attributes delimit IRIs.
	 */
	private static function scan_url_segment( string $text, int $base, bool $structured, bool $code, array &$result, bool $block_end = false ): void {
		if ( '' === $text ) { return; }
		$starts = <<<'REGEX'
~(?:https?|wss?|ftp)://|(?:mailto|tel):|\{\{[\w.-]+\}\}|(?<![a-z0-9_./:-])www\.|(?<![a-z0-9_:/])//(?=[\p{L}\p{N}\[])|(?<![a-z0-9._%:/-])(?:[a-z0-9-]+\.)+[a-z]{2,63}(?::\d+)?(?=/|[?#][a-z0-9._%\~-])|(?<![a-z0-9_:/])/(?!/)(?=[^\s<>"'\\]*\?[a-z0-9._%\~-]+=)|(?<![a-z0-9_:/])(?:[a-z0-9._%\~-]+/)*[a-z0-9._%\~-]*\?(?=[a-z0-9._%\~-]+=)~iu
REGEX;
		if ( false === preg_match_all( $starts, $text, $matches, PREG_OFFSET_CAPTURE ) ) {
			$result['issues'][] = [ 'offset' => $base, 'value' => '', 'reason' => 'invalid_text' ];
			return;
		}
		$covered = 0;
		foreach ( $matches[0] as [ $prefix, $at ] ) {
			if ( $at < $covered ) { continue; }
			$before = substr( $text, 0, $at );
			$left = '' === $before ? '' : mb_substr( $before, -1 );
			$rest = substr( $text, $at );
			// The colon in an HTTP diagnostic can itself be a legal path
			// character. Preserve the entire address AND the error suffix as
			// one immutable literal, so no decision about trimming is needed.
			if ( ! $structured && ! preg_match( '/[a-z0-9+._-]$/iD', $before )
				&& preg_match( '~^https?://[a-z0-9.-]+(?::[0-9]+)?/(?:[a-z0-9._/-]|%[a-f0-9]{2})+: (?:dial (?:unix|tcp)(?= )|Could not resolve host: [a-z0-9.-]+|0 Unknown Error)(?=$|[\s"\x27，。；！？])~iu', $rest, $diagnostic ) ) {
				$value = $diagnostic[0];
				$result['urls'][] = [ 'offset' => $base + $at, 'value' => $value, 'protect' => true, 'reason' => '' ];
				$covered = $at + strlen( $value );
				continue;
			}
			$quote_pairs = [ '"' => '"', "'" => "'", '`' => '`', '“' => '”', '‘' => '’', '「' => '」', '『' => '』', '«' => '»' ];
			$quote = $quote_pairs[$left] ?? '';
			$enclosed_end = '' !== $quote ? strpos( $rest, $quote, strlen( $prefix ) ) : false;
			$brackets = [ '(' => ')', '[' => ']', '（' => '）', '【' => '】' ];
			// A User-Agent contact comment uses (+URL). Treat the plus
			// as part of the opening delimiter only for a complete pair.
			if ( str_ends_with( $before, '(+' ) && preg_match( '~^https?://[^\s()<>]+\)(?=$|\s|[，。；！？](?![a-z0-9/?\#&=%._+-]))~iu', $rest, $contact ) ) {
				$enclosed_end = strlen( $contact[0] ) - 1;
			}
			if ( isset( $brackets[$left] ) ) {
				$close = $brackets[$left];
				preg_match_all( '~' . preg_quote( $left, '~' ) . '|' . preg_quote( $close, '~' ) . '~u', $rest, $delimiters, PREG_OFFSET_CAPTURE );
				$depth = 1;
				foreach ( $delimiters[0] as [ $delimiter, $position ] ) {
					$depth += $left === $delimiter ? 1 : -1;
					if ( 0 === $depth ) { $enclosed_end = $position; break; }
				}
			}
			if ( false !== $enclosed_end && ! preg_match( '/\s/u', substr( $rest, 0, $enclosed_end ) ) ) {
				$raw = substr( $rest, 0, $enclosed_end );
				$enclosed = true;
			} else {
				preg_match( '~\A[^\s<>"`\\\\、。，；！？：）》】」』“”‘’«»]+~u', $rest, $raw_match );
				$raw = $raw_match[0] ?? $prefix;
				$enclosed = false;
			}
			if ( preg_match( '~&(?:nbsp|quot|apos|lt|gt|#(?:32|34|39|60|62|160)|#x(?:20|22|27|3c|3e|a0));~i', $raw, $entity, PREG_OFFSET_CAPTURE ) ) {
				$raw = substr( $raw, 0, $entity[0][1] );
				$enclosed = true;
			}
			foreach ( [ '(' => ')', '[' => ']' ] as $open => $close ) {
				if ( $left === $open && str_ends_with( $raw, $close ) && substr_count( $raw, $close ) === substr_count( $raw, $open ) + 1 ) {
					$raw = substr( $raw, 0, -1 );
					$enclosed = true;
				}
			}
			if ( '' === $raw ) { continue; }
			$covered = $at + strlen( $raw );
			$right = substr( $text, $covered );
			$decoded = html_entity_decode( $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			$relative = str_starts_with( $raw, '//' );
			$reason = '';
			// A protocol name, search operand or template is a literal. Its
			// complete spelling must survive even when it has no usable host.
			if ( ! $structured && ! $enclosed && preg_match( '~^(?:https?|wss?|ftp)://[.,;!?]$~iD', $raw ) ) {
				$raw = $prefix;
				$covered = $at + strlen( $raw );
				$right = substr( $text, $covered );
			}
			$scheme_only = preg_match( '~^(?:https?|wss?|ftp)://$~iD', $raw );
			$search = preg_match( '~\b(?:href|src|action)\s*=\s*["\x27]?$~iD', $before );
			$example = preg_match( '~(?:\b(?:GET|POST|PUT|PATCH|DELETE|HEAD|OPTIONS|curl)|(?:请求|地址|网址|URL|URI|error|invalid)\s*[:：])\s*$~iuD', $before );
			// A bare label can end an English sentence. Require prose on the left
			// and a new sentence or a real block end, never just a tag/token split.
			if ( 'www.' === $raw && ! $structured && ! $code && ! $enclosed && ! $search && ! $example
				&& preg_match( '/\b[a-z]+\h+[a-z]+\h+\z/i', $before )
				&& ! preg_match( '/\b(?:ping|dig|host|nslookup|wget|ssh|ftp|telnet|cname)\h+\z/i', $before )
				&& ( ( $block_end && '' === trim( $right ) ) || preg_match( '/\A\h+[A-Z][a-z]*(?=[\s,]|\z)/', $right ) ) ) {
				continue;
			}
			$template = str_starts_with( $raw, '{{' ) || preg_match( '~^(?:https?:)?//\{\{[\w.-]+\}\}~i', $raw );
			$package = preg_match( '~^[\w.-]+\.[a-z]{2,63}/[\w./\~+@-]+[,:;!?)]?$~iD', $raw )
				&& ( preg_match( '~(?:\bgo\s+(?:get|install|mod\s+download)(?:\s+-[\w-]+)*|\b(?:package|import|module)|\bgo:\s*(?:downloading|extracting)|(?:软件包|模块|包路径|导入路径)\s*[:：]?)\s*["\x27]?$~iuD', $before )
					|| ( preg_match( '~(?:\bgo\b|软件包|导入路径|模块)~iu', $before ) && preg_match( '~/(?:v\d+|cmd/[\w-]+)(?:[.,;!?:)]|$)~iD', $raw ) ) );
			if ( $template && str_starts_with( $raw, '{{' ) && ! preg_match( '~^\{\{[\w.-]+\}\}[/?:#]~', $raw ) ) {
				$raw = $prefix;
				$covered = $at + strlen( $raw );
			}
			if ( $package && ! $enclosed && preg_match( '/[.,;!?:)]$/D', $raw ) ) {
				// Go import paths cannot end in a dot or these delimiters.
				$raw = rtrim( $raw, '.,;!?:)' );
				$covered = $at + strlen( $raw );
			}
			$literal = $template || $package || ( $scheme_only && ( $search || $enclosed || '' === $right || preg_match( '/\A[\s<.,;!?、。，；！？：]/u', $right ) ) )
				|| ( $example && preg_match( '~^https?:///(?!/)~i', $raw ) );
			if ( $literal && ! $structured && ( $enclosed || ! preg_match( '/[^\x00-\x7f]/u', $raw ) ) && ! preg_match( '/%(?![0-9a-f]{2})/i', $raw ) ) {
				$result['urls'][] = [ 'offset' => $base + $at, 'value' => $raw, 'protect' => true, 'reason' => '' ];
				continue;
			}
			if ( ! $structured && preg_match( '~\A&(?:lt|#60|#x3c);[^\s<>]+(?:>|&(?:gt|#62|#x3e);)~i', $right ) ) { $reason = 'uri_template_boundary'; }
			if ( $relative ) {
				$authority = preg_split( '~[/#?]~u', substr( $decoded, 2 ), 2 )[0];
				// An identifier followed by a call, or a single-word line in an
				// explicit code example, is a comment, not a URI. A dotted host
				// or a bracketed address is still treated as a possible URL.
				$single_label = ! str_contains( $authority, '.' ) && ! str_starts_with( $authority, '[' ) && ! preg_match( '/^localhost(?::\d+)?$/i', $authority );
				if ( ! $structured && ! $enclosed && ( preg_match( '~^//[A-Za-z_$][\w$]*(?:(?:::|->|\.)[A-Za-z_$][\w$]*)*\(~u', $raw ) || ( $single_label && $code && ! preg_match( '~[/#?:]~', substr( $raw, 2 ) ) ) ) ) { continue; }
				if ( ! $structured && ! $enclosed && $single_label ) { $reason = 'protocol_relative_context'; }
			}
			if ( ! $structured && ! $enclosed ) {
				if ( preg_match( '~^(?:https?|wss?|ftp)://~i', $raw ) && preg_match( '/[a-z0-9+._-]\z/i', $before ) ) { $reason = 'scheme_boundary'; }
				$left_clear = '' === $left || preg_match( '/[\s:：，、。；！？（(【\[>]/u', $left );
				$right_clear = '' === $right || preg_match( '/\A\s/u', $right ) || str_starts_with( $right, '<' );
				// Without explicit delimiters, a Unicode suffix could be either a
				// legal IRI component or adjoining prose. Block instead of guessing.
				if ( preg_match( '/[^\x00-\x7f]/u', $raw ) && ! ( $left_clear && $right_clear ) ) { $reason = 'unicode_boundary'; }
				// Unicode punctuation is also legal within an IRI. Where it follows
				// an internationalized component or introduces a URI-like suffix,
				// the apparent prose delimiter cannot safely establish the boundary.
				if ( preg_match( '/[^\x00-\x7f]/u', $raw ) && preg_match( '/\A[、。，；！？：）》】」』“”‘’«»]/u', $right ) ) {
					$reason = 'unicode_punctuation_boundary';
				}
				if ( preg_match( '/\A[、。，；！？：）》】」』“”‘’«»](?=\S)/u', $right )
					&& ! ( preg_match( '/\p{Han}\z/u', $before ) && preg_match( '/\A[，。；！？]\p{Han}/u', $right ) && ! preg_match( '/[^\x00-\x7f]/', $raw ) )
					&& ( '' === $left || preg_match( '/\s/u', $left ) || preg_match( '/[^\x00-\x7f]/u', $raw ) || preg_match( '/\A.[a-z0-9\/?#&=%._~-]/iu', $right ) ) ) { $reason = 'unicode_punctuation_boundary'; }
				if ( preg_match( '~(?:https?|wss?|ftp)://~iu', substr( $raw, strlen( $prefix ) ) ) && preg_match( '/[^\x00-\x7f]/u', $raw ) ) { $reason = 'multiple_uri_boundary'; }
				$balanced_parentheses = str_ends_with( $raw, ')' ) && substr_count( $raw, '(' ) === substr_count( $raw, ')' );
				$ipv6_authority = preg_match( '~^(?:(?:https?|wss?|ftp):)?//\[[a-f0-9:.]+\]$~i', $raw );
				if ( preg_match( '/[.,;!?:)\]]$/', $raw ) && ! $balanced_parentheses && ! $ipv6_authority ) { $reason = 'punctuation_boundary'; }
			}
			if ( preg_match( '~^(?:https?|wss?|ftp)://~i', $decoded ) || $relative || str_starts_with( strtolower( $decoded ), 'www.' ) ) {
				$uri = $relative ? 'https:' . $decoded : ( str_starts_with( strtolower( $decoded ), 'www.' ) ? 'https://' . $decoded : $decoded );
				$parts = parse_url( $uri );
				if ( ! $structured && ( false === $parts || empty( $parts['host'] ) || preg_match( '~[\s<>"\'\\\\()]~u', $parts['host'] ?? '' ) ) ) { $reason = 'invalid_authority'; }
			}
			if ( ! $structured && preg_match( '/%(?![0-9a-f]{2})/i', $decoded ) ) { $reason = 'percent_encoding'; }
			$entry = [ 'offset' => $base + $at, 'value' => $raw, 'protect' => ! $structured, 'reason' => $reason ];
			$result['urls'][] = $entry;
			if ( '' !== $reason ) { $result['issues'][] = $entry; }
		}
	}

	private static function url_signature( array $inventory ): array {
		return [ array_column( $inventory['urls'], 'value' ), $inventory['attributes'], $inventory['markdown'], $inventory['operands'] ];
	}

	/** Compare URI order across prose tokens, structured URL attributes and
	 * existing fixed code/structure anchors. Non-URL inline code may still
	 * reorder within its existing permitted sentence/anchor interval. */
	private static function url_order_signature( string $text, array $inventory, array $map ): array {
		$events = [];
		foreach ( $inventory['operand_offsets'] as $index => $offset ) { $events[$offset] = [ 'example', $inventory['operands'][$index] ]; }
		foreach ( $inventory['link_offsets'] as $index => $offset ) { $events[$offset] = [ 'attribute', $inventory['attributes'][$index] ]; }
		foreach ( $inventory['urls'] as $entry ) { $events[$entry['offset']] = [ 'url', $entry['value'] ]; }
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $text, $tokens, PREG_OFFSET_CAPTURE );
		foreach ( $tokens[0] as [ $token, $at ] ) {
			if ( str_starts_with( $token, 'SWQINLINE' ) ) {
				$value = $map[$token] ?? '';
				if ( self::url_inventory( $value )['urls'] ) { $events[$at] = [ 'inline_url', $value ]; }
			} elseif ( str_starts_with( $token, 'SWQURL' ) ) {
				$events[$at] = [ 'url_token', $token, $map[$token] ?? '' ];
			} else {
				$events[$at] = [ 'fixed', $token ];
			}
		}
		ksort( $events, SORT_NUMERIC );
		return array_values( $events );
	}

	private static function validate_exact_urls( string $source, string $translated, ?array &$signatures = null, array $protected_map = [] ) {
		// Existing JSON slash escaping denotes the identical URI value.
		$source = str_replace( '\\/', '/', $source );
		$translated = str_replace( '\\/', '/', $translated );
		$before = self::url_inventory( $source );
		$after = self::url_inventory( $translated );
		$expected = self::url_signature( $before );
		$actual = self::url_signature( $after );
		$expected[] = substr_count( strtolower( $source ), 'utm_source=chatgpt.com' );
		$actual[] = substr_count( strtolower( $translated ), 'utm_source=chatgpt.com' );
		$signatures = [ $expected, $actual ];
		if ( $before['issues'] || $after['issues'] || $expected !== $actual || ! self::url_token_sequence_valid( $source, $translated )
			|| self::url_order_signature( $source, $before, $protected_map ) !== self::url_order_signature( $translated, $after, $protected_map ) ) {
			return new WP_Error( 'swq_openai_url_drift', 'URL integrity verification failed. Review the recorded evidence.' );
		}
		return true;
	}

	/** Protect every unambiguous, model-visible URI as a fixed-order token.
	 * Tag/attribute values remain subject to exact markup and URL comparison.
	 */
	private static function protect_urls( string $payload, array &$map, int $first_index = 0 ) {
		if ( false !== stripos( $payload, 'SWQURL' ) ) {
			return new WP_Error( 'swq_full_article_token_collision', 'The source already contains a reserved URL protection token.' );
		}
		$inventory = self::url_inventory( $payload );
		if ( $inventory['issues'] ) {
			return new WP_Error( 'swq_url_source_boundary_ambiguous', 'The source contains a URL whose boundary cannot be safely determined before translation.', [ 'url_issues' => $inventory['issues'] ] );
		}
		$patches = [];
		foreach ( $inventory['urls'] as $entry ) {
			if ( ! $entry['protect'] ) { continue; }
			$token = sprintf( 'SWQURL%06dEND', $first_index + count( $patches ) + 1 );
			$map[$token] = $entry['value'];
			$patches[] = [ $entry['offset'], strlen( $entry['value'] ), $token ];
		}
		foreach ( array_reverse( $patches ) as [ $offset, $length, $token ] ) { $payload = substr_replace( $payload, $token, $offset, $length ); }
		return $payload;
	}

	private static function url_tokens_in_order( string $text ): array {
		preg_match_all( '/SWQURL\d+END/', $text, $matches );
		return $matches[0];
	}

	private static function url_token_sequence_valid( string $source, string $translated ): bool {
		$tokens = self::url_tokens_in_order( $translated );
		if ( self::url_tokens_in_order( $source ) !== $tokens || substr_count( strtolower( $translated ), 'swqurl' ) !== count( $tokens ) ) { return false; }
		// A URL token represents visible text, not an attribute, comment or tag.
		if ( false === preg_match_all( self::URL_MARKUP, $translated, $tags ) ) { return false; }
		foreach ( $tags[0] as $tag ) { if ( self::url_tokens_in_order( $tag ) ) { return false; } }
		return true;
	}

	/** Restore logical URI values before Plaintext/alt escaping and Gutenberg
	 * reconstruction. Separate an adjoining prose character outside the URL;
	 * the protected original byte sequence is never altered. */
	private static function restore_url_tokens( string $payload, array $map ): string {
		preg_match_all( '/SWQURL\d{6}END/', $payload, $tokens, PREG_OFFSET_CAPTURE );
		foreach ( array_reverse( $tokens[0] ) as [ $token, $offset ] ) {
			if ( ! isset( $map[$token] ) ) { continue; }
			$left = substr( $payload, 0, $offset );
			$right = substr( $payload, $offset + strlen( $token ) );
			$prefix = preg_match( '/[\p{L}\p{N}_]\z/u', $left ) && ! preg_match( '/SWQ(?!URL)[A-Z]+\d{6}END\z/', $left ) ? ' ' : '';
			$suffix = preg_match( '/\A[\p{L}\p{N}.,;!?:\/#&=%_~+\-、。，；！？：]/u', $right ) && ! preg_match( '/\ASWQ(?!URL)[A-Z]+\d{6}END/', $right ) ? ' ' : '';
			// An escaped closing quote is already a delimiter, not adjacent prose.
			if ( preg_match( '~^&(?:quot|apos|gt|#(?:34|39|62)|#x(?:22|27|3e));~i', $right ) ) { $suffix = ''; }
			if ( preg_match( '/\A[，。；！？、]/u', $right ) && preg_match( '/\p{Han}\z/u', $left ) ) { $prefix = ''; $suffix = ''; }
			// A space before a URI can make the following closing punctuation
			// ambiguous. Keep the adjacent Han context for the strict re-scan.
			if ( ' ' === $prefix && preg_match( '/\p{Han}\z/u', $left ) && preg_match( '/\A[）》】」』”’»](?=\S)/u', $right ) ) {
				$prefix = '';
			}
			if ( preg_match( '~^(?:https?|wss?|ftp)://$~iD', $map[$token] ) && preg_match( '/\A[.,;!?、。，；！？：]/u', $right ) ) { $suffix = ''; }
			$payload = substr_replace( $payload, $prefix . $map[$token] . $suffix, $offset, strlen( $token ) );
		}
		return $payload;
	}

	/** Re-lex restored logical text before existing region escaping/rebuilding.
	 * A model's adjacent prose must never extend or shorten the original URL. */
	private static function restore_checked_urls( string $payload, array $map ) {
		$expected = array_filter( $map, static fn( string $key ): bool => str_starts_with( $key, 'SWQURL' ), ARRAY_FILTER_USE_KEY );
		if ( ! $expected ) { return $payload; }
		$restored = self::restore_url_tokens( $payload, $map );
		$actual = [];
		// Term batches may use indices starting after the first unit's URI.
		$index = (int) substr( array_key_first( $expected ), 6, 6 ) - 1;
		$reprotected = self::protect_urls( $restored, $actual, $index );
		if ( is_wp_error( $reprotected ) && 'swq_url_source_boundary_ambiguous' === $reprotected->get_error_code() ) {
			$restored = self::delimit_parenthesized_urls( $restored, $expected );
			$actual = [];
			$reprotected = self::protect_urls( $restored, $actual, $index );
		}
		if ( is_wp_error( $reprotected ) || $actual !== $expected || is_wp_error( self::validate_exact_urls( $payload, $reprotected ) ) ) {
			return new WP_Error( 'swq_openai_url_drift', 'The reconstructed text did not preserve the exact URI boundaries.' );
		}
		return $restored;
	}

	/** A translated parenthetical can put prose between the opening bracket
	 * and a known URI. Delimit only matching visible values, leaving the prose
	 * intact. The caller still requires a clean scan and the exact token map. */
	private static function delimit_parenthesized_urls( string $text, array $expected ): string {
		$inventory = self::url_inventory( $text );
		$visible = array_filter( $inventory['urls'], static fn( $url ) => $url['protect'] );
		if ( array_column( $visible, 'value' ) !== array_values( $expected ) ) {
			return $text;
		}
		foreach ( array_reverse( $inventory['issues'] ) as $issue ) {
			$offset = $issue['offset'];
			$value = $issue['value'];
			$left = substr( $text, 0, $offset );
			$right = substr( $text, $offset + strlen( $value ) );
			if ( 'unicode_punctuation_boundary' !== $issue['reason'] || ! $issue['protect']
				|| ! preg_match( '/（[^（）<>\r\n]*\z/u', $left )
				|| ! preg_match( '/\A）(?=\s|[、。，；！？]|(?![\x00-\x7f])\p{L}|$)/u', $right )
				|| preg_match( '/[「」]/u', $value ) ) {
				return $text;
			}
			$text = substr_replace( $text, '「' . $value . '」', $offset, strlen( $value ) );
		}
		return $text;
	}

	/** The shared inventory supplies evidence; diagnosis never guesses a URL
	 * boundary or instructs a source edit merely because a model response failed. */
	private static function history_url_diagnosis( string $content, array $protected, string $output, string $target ): array {
		$input = $protected['payload'];
		$before = self::url_inventory( $input );
		$after = self::url_inventory( $output );
		if ( ! self::url_token_sequence_valid( $input, $output ) ) {
			$reason = 'url_token';
			$detail = '已确认存在模型输出完整性问题：URL 保护标记缺失、重复、改变、移动或位置错误。';
		} elseif ( $after['issues'] ) {
			$reason = 'response_boundary';
			$detail = '响应中的 URI 或属性边界无法可靠确定。';
		} elseif ( $before['attributes'] !== $after['attributes'] ) {
			$reason = 'link_attribute';
			$detail = '完整 HTML 标签中的链接属性值、数量、顺序或所属标签不一致。';
		} elseif ( $before['operands'] !== $after['operands'] ) {
			$reason = 'technical_fragment';
			$index = 0;
			while ( isset( $before['operands'][$index] ) && $before['operands'][$index] === ( $after['operands'][$index] ?? null ) ) { ++$index; }
			$detail = sprintf( '第 %d 个链接技术示例的内容、数量或顺序不一致，请核对回执及识别范围。', $index + 1 );
		} elseif ( self::url_signature( $before ) !== self::url_signature( $after ) ) {
			$reason = 'url_value';
			$detail = '已确认存在模型输出完整性问题：链接值、顺序或数量不一致。';
		} elseif ( self::url_order_signature( $input, $before, $protected['map'] ) !== self::url_order_signature( $output, $after, $protected['map'] ) ) {
			$reason = 'url_position';
			$detail = '链接或保护标记与结构锚点的相对位置不一致。';
		} elseif ( is_wp_error( self::restore_checked_urls( $output, $protected['map'] ) ) ) {
			$reason = 'restored_boundary';
			$detail = '恢复原始 URI 后译文边界未通过严格复核。';
		} else {
			$reason = 'unconfirmed';
			$detail = '本次复核未发现确定的链接差异，请核对回执版本及校验器对技术文本的识别。';
		}
		$lines = [ '源侧已通过 URL 预检。' . $detail, '请核实原请求和实际回执，暂无依据要求修改中文原文。' ];
		return [ 'body_sha256' => hash( 'sha256', $content ), 'target' => $target, 'reason' => $reason, 'lines' => $lines ];
	}

	private static function history_url_response_error( string $content, array $protected, string $output, string $target, array $state, string $raw ): WP_Error {
		$error = new WP_Error( 'swq_openai_url_drift', 'URL integrity verification failed. Review the recorded evidence.' );
		// The legacy data key is shared by history, automatic, ordinary and overwrite jobs.
		try {
			$diagnosis = self::history_url_diagnosis( $content, $protected, $output, $target );
			$diagnosis['receipt'] = $state['receipt_key'] ?? '';
			$diagnosis['response_sha256'] = hash( 'sha256', trim( $raw ) );
			$error->add_data( [ 'history_diagnosis' => $diagnosis ] );
		} catch ( Throwable $e ) { error_log( 'SWQ URL diagnosis unavailable.' ); }
		return $error;
	}

	private static function source_url_diagnosis( string $content, array $issues, string $target, int $post_id = 0 ): array {
		$lines = [ ( $post_id ? "中文文章 {$post_id} " : '' ) . 'URL 边界预检失败，尚未发出模型请求。' ];
		$blocks = [];
		$flatten = static function ( array $items ) use ( &$flatten, &$blocks ): void {
			foreach ( $items as $block ) {
				if ( null !== $block['blockName'] ) { $blocks[] = $block; }
				$flatten( $block['innerBlocks'] ?? [] );
			}
		};
		if ( array_filter( $issues, static fn( $issue ) => 'content' === ( $issue['field'] ?? 'content' ) ) ) {
			$flatten( parse_blocks( $content ) );
		}
		foreach ( $issues as $issue ) {
			$value = (string) $issue['value'];
			$field = $issue['field'] ?? 'content';
			$line = $field;
			if ( isset( $issue['unit'] ) && $field !== $issue['unit'] ) { $line .= ' ' . $issue['unit']; }
			if ( isset( $issue['leaf'] ) ) { $line .= '/' . $issue['leaf']; }
			if ( 'content' === $field ) {
				$locations = [];
				foreach ( $blocks as $index => $block ) {
					$html = html_entity_decode( $block['innerHTML'], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					if ( '' === $value || ! str_contains( $html, $value ) ) { continue; }
					$location = ( $index + 1 ) . ' ' . $block['blockName'];
					if ( preg_match( '~\balt=(["\x27])([^>]*?)\1~iu', $html, $alt ) && str_contains( $alt[2], $value ) ) { $location .= ' 图片替代文本'; }
					if ( preg_match( '~<figcaption\b[^>]*>(.*?)</figcaption>~isu', $html, $caption ) && str_contains( $caption[1], $value ) ) { $location .= ' 图片说明'; }
					$locations[] = $location;
				}
				$line = $locations ? 'Gutenberg 区块 ' . implode( '、', $locations ) : '正文（请核实包含该 URI 的实际区块）';
			}
			$line .= '，原因：' . ( $issue['reason'] ?? 'unknown' );
			// Paths and fragments can also contain secrets. Keep a fingerprint,
			// the block/field location and the machine-readable reason only.
			if ( '' !== $value ) { $line .= '，片段摘要 SHA-256：' . hash( 'sha256', $value ); }
			$lines[$line] = $line;
		}
		$lines = array_values( $lines );
		$lines[] = '人工确认：核实完整 URI 的真实起止边界，将完整技术地址设置为行内代码或保留正常超链接。代码示例应以其原有准确语言的正式代码块保护。保留原字符、查询参数和链接语义后再按正式机制恢复。';
		return [ 'body_sha256' => hash( 'sha256', $content ), 'target' => $target, 'reason' => 'source_boundary', 'lines' => $lines ];
	}

	private static function history_url_candidate_valid( string $candidate, array $protected, string $output, string $target ): bool {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $protected['payload'], $tokens );
		$url_signatures = null;
		if ( ! self::protected_token_sequence_is_strictly_valid( $output, $tokens[0] )
			|| is_wp_error( self::validate_protected_tokens( $output, $tokens[0], $protected['payload'], $protected['map'], $output ) )
			|| is_wp_error( self::validate_paragraph_runs( $output, $protected['paragraph_runs'] ) )
			|| is_wp_error( self::validate_plaintext_regions( $output, $protected['plain_regions'] ) )
			|| is_wp_error( self::validate_markup( $protected['payload'], $output ) )
			|| is_wp_error( self::validate_exact_urls( $protected['payload'], $output, $url_signatures, $protected['map'] ) )
			|| is_wp_error( self::validate_translation( $protected['payload'], $output, $target, false ) ) ) { return false; }
		$restored_urls = self::restore_checked_urls( $output, $protected['map'] );
		if ( is_wp_error( $restored_urls ) ) { return false; }
		$restored = self::restore_paragraph_runs( $restored_urls, $protected['paragraph_runs'] );
		if ( is_wp_error( $restored ) ) { return false; }
		$restored = self::restore_translatable_regions( $restored, $protected['plain_regions'], $protected['alt_regions'] );
		if ( is_wp_error( $restored ) ) { return false; }
		$restored = self::expand_article_map( $restored, $protected['map'], $protected['examples'] ?? [] );
		return null !== $restored
			&& self::paragraph_run_block_signature( $candidate ) === self::paragraph_run_block_signature( $restored );
	}

	/** Keep existing HTML tags and registered shortcodes, allowing paragraph-run reflow. */
	private static function validate_markup( string $source, string $translated, bool $inspect_rows = false ) {
		$signature = static function ( string $payload ): ?array {
			$payload = preg_replace( '~SWQ(?:PLAIN|ALT)START(\d{6})END.*?SWQ(?:PLAIN|ALT)STOP\1END~s', '', $payload );
			if ( ! is_string( $payload ) ) {
				return null;
			}
			$payload = preg_replace_callback(
				'~SWQPARARUNSTART(\d{6})END(.*?)SWQPARARUNSTOP\1END~s',
				static fn( array $run ): string => $run[1] . str_replace( [ '<p>', '</p>' ], '', $run[2] ),
				$payload
			);
			if ( ! is_string( $payload )
				|| false === preg_match_all( '~</?[a-z][a-z0-9:-]*\b(?:[^<>"\']|"[^"]*"|\'[^\']*\')*>~i', $payload, $tags )
				|| false === preg_match_all( '~\[/?([A-Za-z][A-Za-z0-9_-]*)(?:\s+[^\]\r\n]*)?/?\]~u', $payload, $codes, PREG_SET_ORDER ) ) {
				return null;
			}
			$shortcodes = [];
			foreach ( $codes as $code ) {
				if ( ! function_exists( 'shortcode_exists' ) || shortcode_exists( $code[1] ) ) {
					$shortcodes[] = $code[0];
				}
			}
			return [ $tags[0], $shortcodes ];
		};
		$expected = $signature( $source );
		$actual = $signature( $translated );
		if ( null === $expected || $expected !== $actual ) {
			$error = new WP_Error( 'swq_openai_markup_drift', 'Original HTML tags or shortcodes changed during translation.' );
			if ( $inspect_rows && $expected && $actual && $expected[1] === $actual[1] ) {
				$hint = self::missing_table_row_hint( $expected[0], $actual[0] );
				if ( '' !== $hint ) { $error->add_data( [ 'table_row_hint' => $hint ] ); }
			}
			return $error;
		}
		return true;
	}

	/** Only a whole, plain data row may be absent. Identical adjacent rows
	 * make the position ambiguous, so describe the table without guessing
	 * the missing text. Never copy text from the model into the prompt. */
	private static function missing_table_row_hint( array $source, array $actual ): string {
		$gap = count( $source ) - count( $actual );
		if ( $gap < 4 || $gap % 2 ) { return ''; }
		$prefix = 0;
		while ( $prefix < count( $actual ) && $source[$prefix] === $actual[$prefix] ) { ++$prefix; }
		$suffix_start = count( $actual );
		while ( $suffix_start && $source[$suffix_start + $gap - 1] === $actual[$suffix_start - 1] ) { --$suffix_start; }
		if ( $suffix_start > $prefix ) { return ''; }

		$table = $rows = 0;
		$inside = $missing = false;
		foreach ( $source as $i => $tag ) {
			if ( preg_match( '~^<table(?=\s|>)~i', $tag ) ) {
				if ( $inside ) { return ''; }
				$inside = true;
				++$table;
				$rows = 0;
			} elseif ( $inside && preg_match( '~^<tr(?=\s|>)~i', $tag ) ) {
				++$rows;
				// Any deletion start in [suffix_start, prefix] leaves the other tags identical.
				if ( ! $missing && $i >= $suffix_start && $i <= $prefix && '<tr>' === $tag
					&& '</tr>' === $source[$i + $gap - 1]
					&& preg_match( '~^<tr>(?:<td></td>)+</tr>$~D', implode( '', array_slice( $source, $i, $gap ) ) ) ) {
					$missing = true;
				}
			} elseif ( $inside && '</table>' === $tag ) {
				if ( $missing && $rows > 1 ) {
					return sprintf( 'Table %d in document order must contain exactly %d rows including any header rows. A previous translation omitted a data row. Translate every source row once in order, preserving every cell and technical identifier. Count the rows before returning the complete article. Do not output the count or this instruction.', $table, $rows );
				}
				$inside = false;
			}
		}
		return '';
	}

	/** Include deliberately misspelled and spaced examples, but never match across lines. */
	private const EXAMPLE_MARKER = '~SWQ(?:TRANSLATIONTAILGUARDEND|(?:BLOCK|INLINE|URL|HTML|STRUCT|PARARUNSTART|PARARUNSTOP|PLAINSTART|PLAINSTOP|ALTSTART|ALTSTOP)(?:[ \t]*[0-9](?:[ \t]*[0-9])*[ \t]*END)?)~i';

	/** A paired region or a correct/incorrect spelling comparison is evidence
	 * of an authored example. A lone leaked control token still fails closed. */
	private static function mixed_marker_example( string $text ): bool {
		if ( ! preg_match( self::PROTECTED_TOKEN_REGEX, $text ) || self::plaintext_is_transcript( $text )
			|| str_contains( $text, "\x60\x60\x60" )
			|| ! preg_match( '/\p{L}/u', preg_replace( self::EXAMPLE_MARKER, '', $text ) ) ) {
			return false;
		}
		// Keep command/log lines and URI components out of this mechanism.
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			if ( self::plaintext_machine_line( $line ) ) { return false; }
		}
		$probe = preg_replace( self::EXAMPLE_MARKER, 'SWQLITERALPROBE', $text );
		$inventory = self::url_inventory( $probe );
		if ( $inventory['issues'] ) { return false; }
		foreach ( $inventory['urls'] as $url ) {
			if ( str_contains( $url['value'], 'SWQLITERALPROBE' ) ) { return false; }
		}
		if ( preg_match( '/SWQ(PLAIN|ALT|PARARUN)START([0-9]{6})END.+?SWQ\1STOP\2END/s', $text ) ) {
			return true;
		}
		preg_match_all( self::EXAMPLE_MARKER, $text, $matches );
		foreach ( $matches[0] as $example ) {
			$compact = strtoupper( str_replace( [ ' ', "\t" ], '', $example ) );
			if ( preg_match( '/^(SWQ[A-Z]+)([0-9]{1,6})END$/D', $compact, $parts ) ) {
				$exact = sprintf( '%s%06dEND', $parts[1], $parts[2] );
				if ( $exact !== $example && in_array( $exact, $matches[0], true ) ) { return true; }
			}
		}
		return false;
	}

	/** Keep line boundaries, order and editable text on either side of literals. */
	private static function example_layout( string $text ): array {
		$layout = [];
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			$parts = preg_split( '/(SWQHTML[0-9]{6}END)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE );
			foreach ( $parts as $i => $value ) {
				if ( 0 === $i % 2 ) { $parts[$i] = '' !== trim( $value ); }
			}
			$layout[] = $parts;
		}
		return $layout;
	}

	/** A single labelled URI template can have different entity spellings
	 * in JSON, highlighted HTML and clipboard text. Never trim or re-encode
	 * the placeholder. Only the simple human label is eligible for editing. */
	private const TEMPLATE_LABEL = '[\p{L}\p{M}][\p{L}\p{M}\p{N} ]{0,95}[:：] *';

	private static function labelled_template( string $block, string $text ): ?array {
		if ( ! preg_match( '~^(' . self::TEMPLATE_LABEL . ')(https?://[a-z0-9.-]+/[a-z0-9_/-]*)(&lt;[a-z][a-z0-9_-]*>)$~iuD', $text, $m ) ) {
			return null;
		}
		$attributes = self::code_block_pro_attributes( $block );
		$rendered = $m[2] . substr( $m[3], 0, -1 ) . '&gt;';
		if ( ( $attributes['code'] ?? null ) !== $text || substr_count( $block, $m[1] . $m[2] ) !== 4
			|| ! str_contains( $attributes['codeHTML'] ?? '', '>' . $m[1] . $rendered . '</span>' )
			|| ! str_contains( $block, '>' . $text . '</textarea>' )
			|| ! str_contains( $block, '>' . $m[1] . $rendered . '</span>' ) ) {
			return null;
		}
		return [ 'label' => $m[1], 'prefix' => $m[2], 'literal' => $m[2] . $m[3] ];
	}

	/** Immutable blocks are checked in full. In editable examples compare
	 * every literal copy in attributes, clipboard text and highlighted HTML. */
	private static function code_examples( string $text ): ?array {
		if ( ! preg_match( self::PROTECTED_TOKEN_REGEX, $text ) && ! str_contains( $text, self::TRANSLATION_TAIL_GUARD ) ) {
			return [];
		}
		$examples = [];
		$remaining = self::replace_code_block_pro( $text, static function ( string $block ) use ( &$examples ): string {
			if ( preg_match( self::PROTECTED_TOKEN_REGEX, $block ) || str_contains( $block, self::TRANSLATION_TAIL_GUARD ) ) {
				$plain = self::extract_plaintext_code_block_pro_text( $block );
				if ( null !== $plain && self::mixed_marker_example( $plain ) ) {
					preg_match_all( self::EXAMPLE_MARKER, $plain, $logical );
					preg_match_all( self::EXAMPLE_MARKER, $block, $copies );
					if ( ! $copies[0] || array_unique( array_chunk( $copies[0], count( $logical[0] ) ), SORT_REGULAR ) !== [ $logical[0] ] ) {
						return $block;
					}
					$examples[] = $copies[0];
				} else {
					if ( null !== $plain && self::contains_cjk_text( $plain ) ) { return $block; }
					$examples[] = $block;
				}
			}
			return "\n";
		} );
		if ( null === $remaining ) { return null; }
		$remaining = preg_replace_callback( '~<code>(SWQ[A-Z]+[0-9]{6}END|SWQTRANSLATIONTAILGUARDEND)</code>~', static function ( array $match ) use ( &$examples ): string {
			if ( self::TRANSLATION_TAIL_GUARD !== $match[1] && ! preg_match( self::PROTECTED_TOKEN_REGEX, $match[1] ) ) { return $match[0]; }
			$examples[] = $match[0];
			return "\n";
		}, $remaining );
		if ( null === $remaining || preg_match( self::PROTECTED_TOKEN_REGEX, $remaining ) || str_contains( $remaining, self::TRANSLATION_TAIL_GUARD ) ) {
			return null;
		}
		return $examples ?: null;
	}

	private static function expand_article_map( string $text, array $map, array $examples ): ?string {
		// strtr performs a single, non-recursive expansion. The original
		// literals must still be confined to the same byte-identical examples.
		$full = $examples ? strtr( $text, $map ) : str_replace( array_keys( $map ), array_values( $map ), $text );
		return self::code_examples( $full ) === $examples ? $full : null;
	}

	private static function protect_content( string $content, bool $reveal_plaintext = false, string $target_language = 'en', bool $defer_diagnosis = false ) {
		$examples = self::code_examples( $content );
		if ( null === $examples ) {
			return new WP_Error(
				'swq_full_article_token_collision',
				'The source content already contains a reserved protected token.'
			);
		}

		$map              = [];
		$plain_regions    = [];
		$alt_regions      = [];
		$paragraph_runs   = [];
		$block_index    = 0;
		$inline_index   = 0;
		$html_index     = 0;
		$struct_index   = 0;
		$plain_index    = 0;
		$alt_index      = 0;

		$replace_block = static function ( array $matches ) use ( &$map, &$block_index ): string {
			$block_index++;
			$token = sprintf( 'SWQBLOCK%06dEND', $block_index );
			$map[ $token ] = (string) $matches[0];
			return $token;
		};

		$replace_inline = static function ( array $matches ) use ( &$map, &$inline_index ): string {
			$inline_index++;
			$token = sprintf( 'SWQINLINE%06dEND', $inline_index );
			$map[ $token ] = (string) $matches[0];
			return $token;
		};

		$replace_html = static function ( string $html ) use ( &$map, &$html_index, $content, $examples ): string {
			do {
				$token = sprintf( 'SWQHTML%06dEND', ++$html_index );
			} while ( $examples && str_contains( $content, $token ) );
			$map[ $token ] = $html;
			return $token;
		};

		$replace_structure = static function ( array $matches ) use ( &$map, &$struct_index ): string {
			$struct_index++;
			$token = sprintf( 'SWQSTRUCT%06dEND', $struct_index );
			$map[ $token ] = (string) $matches[0];
			return $token;
		};

		$make_plain_region = static function (
			string $original,
			string $source_text,
			string $type,
			bool $preserve_source = false
		) use ( &$plain_regions, &$plain_index, $replace_block, $replace_html ): string {
			$fixed_lines = [];
			$visible = rtrim( $source_text, "\r\n" );
			$mixed = 'code_block_pro' === $type && self::mixed_marker_example( $source_text );
			$template = 'code_block_pro' === $type ? self::labelled_template( $original, $source_text ) : null;
			$has_prose = $mixed || $template || self::contains_cjk_text( $source_text );
			$layout = [];
			if ( $template ) {
				$preserve_source = false;
				$template['token'] = $replace_html( $template['literal'] );
				$visible = $template['label'] . $template['token'];
				$layout = self::example_layout( $visible );
			} elseif ( $mixed ) {
				$preserve_source = false;
				// These anchors survive block serialization. Expand only once
				// afterwards so a quoted SWQSTRUCT cannot address the map.
				$visible = preg_replace_callback( self::EXAMPLE_MARKER, static fn( $m ) => $replace_html( $m[0] ), $visible );
				$layout = self::example_layout( $visible );
			}
			if ( self::plaintext_is_transcript( $source_text ) || ( $preserve_source && str_contains( $source_text, "\x60\x60\x60" ) ) ) {
				return $replace_block( [ $original ] );
			}
			if ( ! $template && ! $mixed && ! $preserve_source && $has_prose ) {
				// Protect fences before the outer Markdown pass inserts anchors
				// into an editable Plaintext region.
				$visible = preg_replace_callback( '~^[ \t]*\x60{3}[^\r\n]*\R.*?^[ \t]*\x60{3}[ \t]*(?=\R|$)~msu', static function ( array $match ) use ( &$fixed_lines, $replace_block ): string {
					$token = $replace_block( $match );
					$fixed_lines[$token] = $match[0];
					return $token;
				}, $visible );
				$lines = preg_split( '/\R/u', $visible );
				$editable = false;
				foreach ( $lines as $index => $line ) {
					// In an explicit code block freeze standalone paths and host:word
					// templates verbatim. Never accept a template as a usable authority.
					$code_literal = 'code_block_pro' === $type && (
						preg_match( '~^\h*[a-z0-9._-]*/(?!/)[a-z0-9._/\~-]*\h*$~iuD', $line )
						|| preg_match( '~^\h*https?://(?:[\p{L}\p{N}_-]+\.)+[\p{L}\p{N}_-]+:\p{L}[\p{L}_-]*\h*$~iuD', $line )
					);
					if ( $code_literal || self::plaintext_machine_line( $line ) ) {
						$token = $replace_block( [ $line ] );
						$fixed_lines[$token] = $line;
						$lines[$index] = $token;
					} elseif ( self::contains_cjk_text( $line ) ) {
						$editable = true;
					}
				}
				if ( $fixed_lines && ! $editable ) {
					return $replace_block( [ $original ] );
				}
				if ( $fixed_lines ) { $visible = implode( "\n", $lines ); }
			}
			// A machine-only Plaintext block is already contractually immutable.
			// If its code/template URI has no reliable boundary, retain the entire
			// original block as a fixed token instead of exposing ambiguous bytes.
			if ( ( $preserve_source || ! $has_prose ) && self::url_inventory( $source_text )['issues'] ) {
				return $replace_block( [ $original ] );
			}
			$plain_index++;
			$start_token = sprintf( 'SWQPLAINSTART%06dEND', $plain_index );
			$stop_token  = sprintf( 'SWQPLAINSTOP%06dEND', $plain_index );
			$plain_regions[] = [
				'start_token'     => $start_token,
				'stop_token'      => $stop_token,
				'original'        => $original,
				'source_text'     => $source_text,
				'type'            => $type,
				'preserve_source' => $preserve_source,
				'fixed_lines'     => $fixed_lines,
				'example_layout'  => $layout,
				'template'        => $template,
				'template_shape'  => $template ? str_replace( $template['label'] . $template['prefix'], $template['prefix'], $original ) : null,
			];

			return $start_token . "\n" . $visible . "\n" . $stop_token;
		};

		$make_alt_region = static function (
			string $original,
			string $source_text
		) use ( &$alt_regions, &$alt_index, $replace_html ): string {
			// Decoded alt text is data. A literal Gutenberg delimiter here
			// must never become an actual block comment after attribute escaping.
			$comments = [];
			$visible = preg_replace_callback( '~<!--\s+/?wp:[^<>]*-->~u', static function ( array $match ) use ( &$comments, $replace_html ): string {
				$token = $replace_html( self::escape_html_attribute( $match[0] ) );
				$comments[] = $token;
				return $token;
			}, $source_text );
			$alt_index++;
			$start_token = sprintf( 'SWQALTSTART%06dEND', $alt_index );
			$stop_token  = sprintf( 'SWQALTSTOP%06dEND', $alt_index );
			$alt_regions[] = [
				'start_token' => $start_token,
				'stop_token'  => $stop_token,
				'comments'    => $comments,
				'original'    => $original,
				'source_text' => $source_text,
			];

			return $start_token . "\n" . trim( $visible ) . "\n" . $stop_token;
		};

		$payload = $content;

		/*
		 * Code Block Pro blocks explicitly marked as Plaintext are special:
		 * expose their readable contents to the model so surrounding prose can
		 * be translated with the correct semantic context. Plaintext containing
		 * Han text may be translated; Plaintext containing only machine data,
		 * URLs, domains or identifiers is restored from the exact source text.
		 * Other code languages remain protected byte-for-byte as complete blocks.
		 */
		$next = self::replace_code_block_pro(
			$payload,
			static function ( string $block ) use ( $replace_block, $make_plain_region, $reveal_plaintext ): string {
				$text = self::extract_plaintext_code_block_pro_text( $block );
				if ( null === $text || ( ! self::mixed_marker_example( $text )
					&& ( preg_match( self::PROTECTED_TOKEN_REGEX, $block ) || str_contains( $block, self::TRANSLATION_TAIL_GUARD ) ) ) ) {
					return $replace_block( [ $block ] );
				}
				return $make_plain_region(
					$block,
					$text,
					'code_block_pro',
					! $reveal_plaintext && ! self::contains_cjk_text( $text )
				);
			}
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_code_block_protection_failed',
				'Could not protect or prepare Code Block Pro blocks.'
			);
		}
		$payload = $next;

		$next = preg_replace_callback(
			'~<!--\s+wp:(syntaxhighlighter/code|code)\b[^>]*-->.*?<!--\s+/wp:\1\s+-->~isu',
			$replace_block,
			$payload
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_code_block_protection_failed',
				'Could not protect non-translatable Gutenberg code blocks.'
			);
		}
		$payload = $next;

		$next = preg_replace_callback(
			'~<!--\s+wp:preformatted\b[^>]*-->.*?<!--\s+/wp:preformatted\s+-->~isu',
			static function ( array $matches ) use ( $replace_block, $make_plain_region, $reveal_plaintext ): string {
				$block = (string) $matches[0];
				$text  = self::extract_pre_element_text( $block );

				if ( null !== $text && ( $reveal_plaintext || self::contains_cjk_text( $text ) ) ) {
					return $make_plain_region( $block, $text, 'preformatted' );
				}

				return $replace_block( $matches );
			},
			$payload
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_preformatted_protection_failed',
				'Could not protect or prepare Gutenberg preformatted blocks.'
			);
		}
		$payload = $next;

		/* Remaining standalone pre elements are handled conservatively. */
		$next = preg_replace_callback(
			'~<pre\b[^>]*>.*?</pre\s*>~isu',
			static function ( array $matches ) use ( $replace_block, $make_plain_region, $reveal_plaintext ): string {
				$element = (string) $matches[0];
				$text    = self::extract_pre_element_text( $element );

				if ( null !== $text && ( $reveal_plaintext || self::contains_cjk_text( $text ) ) ) {
					return $make_plain_region( $element, $text, 'raw_pre' );
				}

				return $replace_block( $matches );
			},
			$payload
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_pre_element_protection_failed',
				'Could not protect or prepare standalone pre elements.'
			);
		}
		$payload = $next;

		$block_patterns = [
			[
				'pattern' => '~<(script|style|textarea)\b[^>]*>.*?</\\1\s*>~isu',
				'code'    => 'swq_full_article_block_code_element_protection_failed',
				'message' => 'Could not protect non-translatable block code elements.',
			],
			[
				'pattern' => '~```[\s\S]*?```~u',
				'code'    => 'swq_full_article_markdown_fence_protection_failed',
				'message' => 'Could not protect fenced Markdown code blocks.',
			],
		];

		foreach ( $block_patterns as $rule ) {
			$next = preg_replace_callback( $rule['pattern'], $replace_block, $payload );

			if ( ! is_string( $next ) ) {
				return new WP_Error( $rule['code'], $rule['message'] );
			}

			$payload = $next;
		}

		/*
		 * Image tags are never sent to the model. A natural-language alt value
		 * is exposed separately and is safely HTML-escaped when written back.
		 */
		$next = preg_replace_callback(
			'~<img\b[^>]*>~isu',
			static function ( array $matches ) use ( $replace_html, $make_alt_region, $reveal_plaintext, $target_language ): string {
				$tag = (string) $matches[0];
				if ( preg_match( '~\balt\s*=\s*(["\'])(.*?)\\1~isu', $tag, $alt_match ) ) {
					$alt_text = html_entity_decode(
						(string) $alt_match[2],
						ENT_QUOTES | ENT_HTML5,
						'UTF-8'
					);

					if ( '' !== trim( $alt_text ) && ( $reveal_plaintext || 'en' !== self::target_language_base( $target_language ) || self::contains_cjk_text( $alt_text ) ) ) {
						return $make_alt_region( $tag, $alt_text );
					}
				}

				return $replace_html( $tag );
			},
			$payload
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_image_tag_protection_failed',
				'Could not protect image tags or prepare image alt text.'
			);
		}
		$payload = $next;

		$inline_patterns = [
			[
				'pattern' => '~<(code|kbd)\b[^>]*>.*?</\\1\s*>~isu',
				'code'    => 'swq_full_article_inline_code_element_protection_failed',
				'message' => 'Could not protect non-translatable inline code elements.',
			],
		];

		foreach ( $inline_patterns as $rule ) {
			$next = preg_replace_callback( $rule['pattern'], $replace_inline, $payload );

			if ( ! is_string( $next ) ) {
				return new WP_Error( $rule['code'], $rule['message'] );
			}

			$payload = $next;
		}

		if ( $examples ) {
			$counts = array_count_values( $map );
			foreach ( array_count_values( array_filter( $examples, 'is_string' ) ) as $example => $count ) {
				if ( $count !== ( $counts[$example] ?? 0 ) ) {
					return new WP_Error( 'swq_full_article_token_collision', 'A literal marker is outside immutable code.' );
				}
			}
		}
		$payload = self::replace_safe_paragraph_runs( $payload, $paragraph_runs );

		/*
		 * Gutenberg block comments are non-translatable structural boundaries.
		 * Replace every remaining opening and closing block comment with an
		 * immovable token so the model cannot merge, delete or reorder blocks.
		 * Comments inside protected code blocks have already been removed from
		 * the payload and remain covered by their parent block token.
		 */
		$next = preg_replace_callback(
			'~<!--\s+/?wp:[\s\S]*?-->~u',
			$replace_structure,
			$payload
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_gutenberg_comment_protection_failed',
				'Could not protect Gutenberg block comments.'
			);
		}
		$payload = self::protect_urls( $next, $map );
		if ( is_wp_error( $payload ) ) {
			if ( 'swq_url_source_boundary_ambiguous' === $payload->get_error_code() ) {
				$data = $payload->get_error_data();
				if ( ! $defer_diagnosis ) {
					$data['history_diagnosis'] = self::source_url_diagnosis( $content, $data['url_issues'], $target_language );
				}
				$payload->add_data( $data );
			}
			return $payload;
		}

		return [
			'examples'       => $examples,
			'payload'        => $payload,
			'map'            => $map,
			'plain_regions'  => $plain_regions,
			'alt_regions'    => $alt_regions,
			'paragraph_runs' => $paragraph_runs,
		];
	}

	private static function replace_safe_paragraph_runs( string $payload, array &$paragraph_runs ): string {
		$candidates = self::safe_top_level_paragraph_candidates( $payload );
		if ( [] === $candidates ) {
			return $payload;
		}

		$runs = [];
		$current = [];
		foreach ( $candidates as $candidate ) {
			// An authored blank or punctuation-only paragraph is a fixed layout
			// boundary. It cannot be merged into the surrounding prose.
			if ( null !== self::fixed_paragraph_html( $candidate['html'] ) ) {
				if ( $current ) {
					$runs[] = $current;
					$current = [];
				}
				$runs[] = [ $candidate ];
				continue;
			}
			if ( [] !== $current && ! preg_match( '/^\s*$/u', substr( $payload, (int) $current[ count( $current ) - 1 ]['end'], (int) $candidate['start'] - (int) $current[ count( $current ) - 1 ]['end'] ) ) ) {
				$runs[] = $current;
				$current = [];
			}
			$current[] = $candidate;
		}
		if ( [] !== $current ) {
			$runs[] = $current;
		}

		for ( $index = count( $runs ) - 1; $index >= 0; $index-- ) {
			$run = $runs[ $index ];
			$id = $index + 1;
			$start_token = sprintf( 'SWQPARARUNSTART%06dEND', $id );
			$stop_token = sprintf( 'SWQPARARUNSTOP%06dEND', $id );
			$html = implode( "\n", array_column( $run, 'html' ) );
			$replacement = $start_token . "\n" . $html . "\n" . $stop_token;
			$start = (int) $run[0]['start'];
			$end = (int) $run[ count( $run ) - 1 ]['end'];
			$payload = substr_replace( $payload, $replacement, $start, $end - $start );
			array_unshift( $paragraph_runs, [
				'id' => $id,
				'start_token' => $start_token,
				'stop_token' => $stop_token,
				'fixed_html' => 1 === count( $run ) ? self::fixed_paragraph_html( $html ) : null,
			] );
		}

		return $payload;
	}

	private static function safe_top_level_paragraph_candidates( string $payload ): array {
		if ( ! function_exists( 'parse_blocks' ) ) {
			return [];
		}
		$blocks = parse_blocks( $payload );
		if ( ! is_array( $blocks ) ) {
			return [];
		}
		$expected = [];
		foreach ( $blocks as $block ) {
			if ( self::is_safe_top_level_paragraph_block( $block ) ) {
				$expected[] = trim( (string) $block['innerHTML'] );
			}
		}
		if ( [] === $expected ) {
			return [];
		}

		preg_match_all( '~<!--\s*(/?)wp:([A-Za-z0-9_/-]+)(.*?)-->~su', $payload, $matches, PREG_OFFSET_CAPTURE );
		$stack = [];
		$candidates = [];
		foreach ( $matches[0] as $index => $match ) {
			$comment = (string) $match[0];
			$offset = (int) $match[1];
			$closing = '/' === (string) $matches[1][ $index ][0];
			$name = (string) $matches[2][ $index ][0];
			$tail = trim( (string) $matches[3][ $index ][0] );
			$self_closing = ! $closing && str_ends_with( $tail, '/' );
			$attributes = trim( $self_closing ? substr( $tail, 0, -1 ) : $tail );
			if ( $self_closing ) {
				continue;
			}
			if ( ! $closing ) {
				$stack[] = [
					'name' => $name,
					'attributes' => $attributes,
					'start' => $offset,
					'content_start' => $offset + strlen( $comment ),
					'depth' => count( $stack ),
				];
				continue;
			}
			$opening = array_pop( $stack );
			if ( ! is_array( $opening ) || $name !== $opening['name'] ) {
				return [];
			}
			if ( 0 !== $opening['depth'] || 'paragraph' !== $name || '' !== $opening['attributes'] ) {
				continue;
			}
			$html = substr( $payload, (int) $opening['content_start'], $offset - (int) $opening['content_start'] );
			if ( ! self::is_safe_paragraph_html( $html ) ) {
				continue;
			}
			$candidates[] = [
				'start' => (int) $opening['start'],
				'end' => $offset + strlen( $comment ),
				'html' => trim( $html ),
			];
		}
		if ( [] !== $stack || count( $expected ) !== count( $candidates ) ) {
			return [];
		}
		foreach ( $candidates as $index => $candidate ) {
			if ( $expected[ $index ] !== $candidate['html'] ) {
				return [];
			}
		}
		return $candidates;
	}

	private static function is_safe_top_level_paragraph_block( $block ): bool {
		if ( ! is_array( $block )
			|| 'core/paragraph' !== (string) ( $block['blockName'] ?? '' )
			|| ! empty( $block['attrs'] ?? [] )
			|| ! empty( $block['innerBlocks'] ?? [] )
		) {
			return false;
		}
		return self::is_safe_paragraph_html( (string) ( $block['innerHTML'] ?? '' ) );
	}

	private static function is_safe_paragraph_html( string $html ): bool {
		if ( ! preg_match( '~^\s*<p>(.*?)</p>\s*$~su', $html, $matches ) ) {
			return false;
		}
		$inner = (string) $matches[1];
		if ( preg_match( '~<!--\s*/?wp:|<\/?(?:p|h[1-6]|ul|ol|li|figure|blockquote|table|pre|img)\b~iu', $inner )
			|| self::contains_shortcode_markup( $inner )
		) {
			return false;
		}
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $inner, $token_matches );
		foreach ( $token_matches[0] ?? [] as $token ) {
			if ( ! str_starts_with( (string) $token, 'SWQINLINE' ) && ! str_starts_with( (string) $token, 'SWQURL' ) ) {
				return false;
			}
		}
		return true;
	}

	private static function paragraph_text_kind( string $inner ): string {
		$plain = html_entity_decode( strip_tags( $inner ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		if ( '' === trim( $plain ) ) {
			return 'empty';
		}
		return 1 === preg_match( '/^[\p{P}\p{Z}\s]+$/u', $plain ) ? 'punctuation' : 'text';
	}

	/** Recognize only a source-authored, attribute-free fixed paragraph. */
	private static function fixed_paragraph_html( string $html ): ?string {
		if ( ! preg_match( '~^\s*<p>(.*?)</p>\s*$~su', $html, $matches ) || 'text' === self::paragraph_text_kind( $matches[1] ) ) {
			return null;
		}
		return trim( $html );
	}

	private static function contains_shortcode_markup( string $html ): bool {
		if ( ! function_exists( 'shortcode_exists' ) ) {
			return 1 === preg_match( '/\[[A-Za-z][A-Za-z0-9_-]*(?:\s[^\]]*)?\]/u', $html );
		}

		preg_match_all( '/\[(?:\/)?([A-Za-z][A-Za-z0-9_-]*)(?=[\s\]\/])/u', $html, $matches );
		foreach ( $matches[1] ?? [] as $tag ) {
			if ( shortcode_exists( (string) $tag ) ) {
				return true;
			}
		}

		return false;
	}

	private static function validate_paragraph_runs( string $payload, array $paragraph_runs ) {
		if ( [] === $paragraph_runs ) {
			return true;
		}
		$expected_markers = [];
		foreach ( $paragraph_runs as $run ) {
			$expected_markers[] = (string) ( $run['start_token'] ?? '' );
			$expected_markers[] = (string) ( $run['stop_token'] ?? '' );
		}
		preg_match_all( '/SWQPARARUN(?:START|STOP)\d{6}END/', $payload, $matches );
		if ( $expected_markers !== ( $matches[0] ?? [] ) ) {
			return new WP_Error( 'swq_full_article_paragraph_run_boundary_drift', 'Paragraph-run boundaries were missing, reordered, nested, or crossed.' );
		}
		foreach ( $paragraph_runs as $run ) {
			$region = self::extract_paragraph_run_region( $payload, $run );
			if ( is_wp_error( $region ) ) {
				return $region;
			}
			$validation = self::validate_paragraph_run_html( (string) $region['html'], $run['fixed_html'] ?? null );
			if ( is_wp_error( $validation ) ) {
				return $validation;
			}
		}
		return true;
	}

	private static function restore_paragraph_runs( string $payload, array $paragraph_runs ) {
		foreach ( $paragraph_runs as $run ) {
			$region = self::extract_paragraph_run_region( $payload, $run );
			if ( is_wp_error( $region ) ) {
				return $region;
			}
			$paragraphs = self::paragraph_run_paragraphs( (string) $region['html'], $run['fixed_html'] ?? null );
			if ( is_wp_error( $paragraphs ) ) {
				return $paragraphs;
			}
			$replacement = implode(
				"\n\n",
				array_map(
					static fn ( string $paragraph ): string => "<!-- wp:paragraph -->\n" . $paragraph . "\n<!-- /wp:paragraph -->",
					$paragraphs
				)
			);
			$payload = substr_replace( $payload, $replacement, (int) $region['offset'], (int) $region['length'] );
		}
		return $payload;
	}

	private static function extract_paragraph_run_region( string $payload, array $run ) {
		$start = (string) ( $run['start_token'] ?? '' );
		$stop = (string) ( $run['stop_token'] ?? '' );
		if ( '' === $start || '' === $stop ) {
			return new WP_Error( 'swq_full_article_paragraph_run_invalid', 'A paragraph-run marker was invalid.' );
		}
		$pattern = '~' . preg_quote( $start, '~' ) . '\s*(.*?)\s*' . preg_quote( $stop, '~' ) . '~su';
		if ( ! preg_match( $pattern, $payload, $matches, PREG_OFFSET_CAPTURE ) ) {
			return new WP_Error( 'swq_full_article_paragraph_run_missing', sprintf( 'Could not restore the paragraph run beginning with %s.', $start ) );
		}
		return [
			'html' => (string) $matches[1][0],
			'offset' => (int) $matches[0][1],
			'length' => strlen( (string) $matches[0][0] ),
		];
	}

	private static function validate_paragraph_run_html( string $html, ?string $fixed_html = null ) {
		if ( preg_match( '~<!--\s*/?wp:|SWQSTRUCT|SWQPARARUN(?:START|STOP)~iu', $html ) ) {
			return new WP_Error( 'swq_full_article_paragraph_run_forbidden_structure', 'A paragraph run contained Gutenberg or paragraph-run structure.' );
		}
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $html, $token_matches );
		foreach ( $token_matches[0] ?? [] as $token ) {
			if ( ! str_starts_with( (string) $token, 'SWQINLINE' ) && ! str_starts_with( (string) $token, 'SWQURL' ) ) {
				return new WP_Error( 'swq_full_article_paragraph_run_protected_region', 'A paragraph run contained a non-inline protected region.' );
			}
		}
		$paragraphs = self::paragraph_run_paragraphs( $html, $fixed_html );
		if ( is_wp_error( $paragraphs ) ) {
			return $paragraphs;
		}
		foreach ( $paragraphs as $paragraph ) {
			if ( ! self::inline_html_is_balanced( substr( $paragraph, 3, -4 ) ) ) {
				return new WP_Error( 'swq_full_article_paragraph_run_html_invalid', 'A paragraph run contained malformed inline HTML.' );
			}
		}
		return true;
	}

	private static function paragraph_run_paragraphs( string $html, ?string $fixed_html = null ) {
		if ( null !== $fixed_html ) {
			return $html === $fixed_html ? [ $fixed_html ] : new WP_Error( 'swq_full_article_fixed_paragraph_drift', 'An authored fixed paragraph was changed or replaced.' );
		}
		if ( preg_match( '~<\/?(?:h[1-6]|ul|ol|li|figure|blockquote|table|pre|img)\b~iu', $html ) ) {
			return new WP_Error( 'swq_full_article_paragraph_run_block_element', 'A paragraph run contained a forbidden block-level element.' );
		}
		preg_match_all( '~<p(?:\s+[^<>]*)?>(.*?)</p\s*>~isu', $html, $matches, PREG_OFFSET_CAPTURE );
		if ( empty( $matches[0] ) ) {
			return new WP_Error( 'swq_full_article_paragraph_run_empty', 'A paragraph run did not contain a top-level paragraph.' );
		}
		$cursor = 0;
		$paragraphs = [];
		foreach ( $matches[0] as $index => $match ) {
			$offset = (int) $match[1];
			if ( ! preg_match( '/^\s*$/u', substr( $html, $cursor, $offset - $cursor ) ) ) {
				return new WP_Error( 'swq_full_article_paragraph_run_root_invalid', 'A paragraph run contained non-paragraph root content.' );
			}
			$inner = (string) $matches[1][ $index ][0];
			if ( preg_match( '~<\/?p\b~iu', $inner ) ) {
				return new WP_Error( 'swq_full_article_paragraph_run_nested_paragraph', 'A paragraph run contained a nested paragraph.' );
			}
			$kind = self::paragraph_text_kind( $inner );
			if ( 'empty' === $kind ) {
				return new WP_Error( 'swq_full_article_paragraph_run_empty_paragraph', 'A paragraph run contained an empty paragraph.' );
			}
			if ( 'punctuation' === $kind ) {
				return new WP_Error( 'swq_full_article_paragraph_run_punctuation_only', 'A paragraph run contained a punctuation-only paragraph.' );
			}
			$paragraphs[] = '<p>' . $inner . '</p>';
			$cursor = $offset + strlen( (string) $match[0] );
		}
		if ( ! preg_match( '/^\s*$/u', substr( $html, $cursor ) ) ) {
			return new WP_Error( 'swq_full_article_paragraph_run_root_invalid', 'A paragraph run contained non-paragraph trailing content.' );
		}
		return $paragraphs;
	}

	private static function inline_html_is_balanced( string $html ): bool {
		$allowed = [ 'a', 'abbr', 'b', 'cite', 'code', 'del', 'em', 'i', 'ins', 'kbd', 'mark', 'q', 's', 'small', 'span', 'strong', 'sub', 'sup', 'time', 'u', 'var' ];
		$void = [ 'br', 'wbr' ];
		preg_match_all( '~<(/?)([A-Za-z][A-Za-z0-9:-]*)(?:\s+[^<>]*)?\s*(/?)>~s', $html, $matches );
		$stack = [];
		foreach ( $matches[0] as $index => $tag ) {
			$name = strtolower( (string) $matches[2][ $index ] );
			$closing = '/' === (string) $matches[1][ $index ];
			$self_closing = '/' === (string) $matches[3][ $index ];
			if ( ! in_array( $name, $allowed, true ) && ! in_array( $name, $void, true ) ) {
				return false;
			}
			if ( in_array( $name, $void, true ) || $self_closing ) {
				if ( $closing ) {
					return false;
				}
				continue;
			}
			if ( $closing ) {
				if ( $name !== array_pop( $stack ) ) {
					return false;
				}
			} else {
				$stack[] = $name;
			}
		}
		return [] === $stack;
	}

	private static function contains_cjk_text( string $text ): bool {
		return 1 === preg_match( '/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $text );
	}

	/** Require evidence of a transcript or a test vector, not just Han text,
	 * a short label or a URL. Keep author prose editable in mixed blocks. */
	private static function plaintext_machine_line( string $line ): bool {
		// Mixed transcripts may contain complete URI examples, User-Agent
		// comments or per-host counters. Keep the entire record, including
		// its punctuation. Never infer a shorter URL from a prose suffix.
		if ( preg_match( '~^\h*(?:(?:location:\h+)?https?://[a-z0-9.:-]+/[a-z0-9._%/-]*\.\.\.|https?://[\p{L}0-9.:-]+/[a-z0-9._%/-]*&lt;[a-z][a-z0-9_-]*>|\(\+https?://[a-z0-9.-]+/[a-z0-9._%/-]+\)|(?:[a-z0-9-]+\.)+[a-z]{2,63}(?:/[a-z0-9._/-]+)?[:：]\h*\d+)\h*$~iuD', $line ) ) {
			return true;
		}
		return 1 === preg_match(
			'~^\s*(?:[A-Z]:\\\\[^>\r\n]*>|PS\s+[A-Z]:\\\\[^>\r\n]*>|(?:\d{4}[-/]\d\d[-/]\d\d[ T]\d\d:\d\d:\d\d|\[(?:ERROR|WARN|INFO|DEBUG)\])\s*[^\r\n]*|(?:\S+\.js|\(index\)):\d+\s|[A-Z]+(?:Error|Exception):|(?:[A-Za-z]+[- ])+[A-Za-z]+:\s*https?://|\$\w+\s*[=:：]|\d{2,}\([^)\r\n]+\)(?:\s|$)|(?:curl|go\s+(?:install|get|build|run)|composer\s+\S+)\s|(?:[a-z_][\w.-]*=)[^\s]+$)~iu',
			$line
		) || 1 === preg_match( '~(.{2,16})\1{4,}~u', $line );
	}

	private static function plaintext_is_transcript( string $text ): bool {
		// A prompt plus its output, browser console or repeated input with
		// measured results gives context to otherwise free-form output lines.
		return 1 === preg_match( '~^\s*(?:PS\s+)?[A-Z]:\\\\[^>\r\n]*>.+\R~imu', $text )
			|| ( preg_match( '~^\s*(?:\S+\.js|\(index\)):\d+\s~mu', $text ) && preg_match( '~(?:Failed to load resource|(?:Error|Warning):|https?://)~i', $text ) )
			|| ( preg_match( '~(.{2,16})\1{4,}~u', $text ) && preg_match( '~^\s*(?:\d{2,}\(|\$\w+\s*[=:：])~mu', $text ) );
	}

	/** Match only delimiters. Highlighted markup and JSON can exceed PCRE's
	 * backtrack limit even for a single well-formed, immutable code block. */
	private static function replace_code_block_pro( string $content, callable $replace ): ?string {
		$pattern = '~<!--\s+(/?)wp:kevinbatdorf/code-block-pro(?=\s)~i';
		$output = '';
		$cursor = 0;
		$start = null;
		while ( true ) {
			$found = preg_match( $pattern, $content, $match, PREG_OFFSET_CAPTURE, $cursor );
			if ( false === $found ) { return null; }
			if ( ! $found ) { break; }
			[ $marker, $at ] = $match[0];
			$end = strpos( $content, '-->', $at + strlen( $marker ) );
			if ( false === $end ) { return null; }
			if ( '/' === $match[1][0] ) {
				if ( null === $start || '' !== trim( substr( $content, $at + strlen( $marker ), $end - $at - strlen( $marker ) ) ) ) { return null; }
				$output .= $replace( substr( $content, $start, $end + 3 - $start ) );
				$start = null;
			} else {
				if ( null !== $start ) { return null; }
				$output .= substr( $content, $cursor, $at - $cursor );
				$start = $at;
			}
			$cursor = $end + 3;
		}
		return null === $start ? $output . substr( $content, $cursor ) : null;
	}

	private static function extract_plaintext_code_block_pro_text( string $block ): ?string {
		$attributes = self::code_block_pro_attributes( $block );
		$language   = strtolower( trim( (string) ( $attributes['language'] ?? '' ) ) );

		if ( ! in_array( $language, [ 'plaintext', 'plain', 'text', 'txt' ], true ) ) {
			return null;
		}

		if ( isset( $attributes['code'] ) && is_string( $attributes['code'] ) ) {
			return $attributes['code'];
		}

		if ( preg_match( '~<textarea\b[^>]*>(.*?)</textarea\s*>~isu', $block, $matches ) ) {
			return html_entity_decode(
				(string) $matches[1],
				ENT_QUOTES | ENT_HTML5,
				'UTF-8'
			);
		}

		return null;
	}

	private static function code_block_pro_attributes( string $block ): array {
		if (
			! preg_match(
				'~<!--\s+wp:kevinbatdorf/code-block-pro(?:\s+(\{.*?\}))?\s+-->~su',
				$block,
				$matches
			)
			|| empty( $matches[1] )
		) {
			return [];
		}

		$attributes = json_decode( (string) $matches[1], true );
		return is_array( $attributes ) ? $attributes : [];
	}

	private static function is_plaintext_code_block_pro_attributes( array $attributes ): bool {
		$language = strtolower( trim( (string) ( $attributes['language'] ?? '' ) ) );
		return in_array( $language, [ 'plaintext', 'plain', 'text', 'txt' ], true );
	}

	private static function extract_pre_element_text( string $html ): ?string {
		if ( ! preg_match( '~<pre\b[^>]*>(.*?)</pre\s*>~isu', $html, $matches ) ) {
			return null;
		}

		$inner = (string) $matches[1];
		if ( preg_match( '~^\s*<code\b[^>]*>([^<]*)</code>\s*$~iD', $inner, $code ) ) {
			$inner = $code[1];
		}
		$inner = (string) preg_replace( '~<br\s*/?>~iu', "\n", $inner );
		$inner = strip_tags( $inner );

		return html_entity_decode( $inner, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	private static function restore_translatable_regions(
		string $payload,
		array $plain_regions,
		array $alt_regions
	) {
		foreach ( $plain_regions as $region ) {
			$restored = self::restore_plain_region( $payload, $region );
			if ( is_wp_error( $restored ) ) {
				return $restored;
			}
			$payload = $restored;
		}

		foreach ( $alt_regions as $region ) {
			$restored = self::restore_alt_region( $payload, $region );
			if ( is_wp_error( $restored ) ) {
				return $restored;
			}
			$payload = $restored;
		}

		return $payload;
	}

	private static function plaintext_structure_error( string $code, string $message ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			[
				'status'         => 422,
				'swq_error_type' => 'plaintext_structure_error',
				'retryable'      => false,
			]
		);
	}

	private static function validate_plaintext_regions( string $payload, array $plain_regions ) {
		foreach ( $plain_regions as $region ) {
			$start_token = (string) ( $region['start_token'] ?? '' );
			$stop_token  = (string) ( $region['stop_token'] ?? '' );
			$source_text = (string) ( $region['source_text'] ?? '' );
			$match       = self::extract_marker_region( $payload, $start_token, $stop_token );

			if ( is_wp_error( $match ) ) {
				return self::plaintext_structure_error(
					'swq_full_article_plaintext_region_missing',
					sprintf( 'Could not restore the Plaintext region beginning with %s.', $start_token )
				);
			}

			$translated_text = (string) $match['text'];
			if ( '' !== trim( $source_text ) && '' === trim( $translated_text ) ) {
				return self::plaintext_structure_error(
					'swq_full_article_plaintext_translation_empty',
					sprintf( 'The Plaintext region beginning with %s was empty after translation.', $start_token )
				);
			}

			$fixed = $region['fixed_lines'] ?? [];
			$remaining = $translated_text;
			if ( ! empty( $region['example_layout'] ) ) {
				$remaining = preg_replace( '/SWQHTML[0-9]{6}END/', '', $remaining );
				if ( self::example_layout( $translated_text ) !== $region['example_layout']
					|| preg_match( self::EXAMPLE_MARKER, preg_replace( '/SWQURL[0-9]{6}END/', '', $remaining ) ) ) {
					return self::plaintext_structure_error( 'swq_full_article_plaintext_boundary_drift', 'A literal example changed or crossed a line boundary.' );
				}
			}
			foreach ( $fixed as $token => $line ) {
				if ( 1 !== preg_match_all( '/^' . $token . '\r?$/m', $translated_text ) ) {
					return self::plaintext_structure_error( 'swq_full_article_plaintext_boundary_drift', 'A fixed Plaintext line was removed, duplicated or joined to prose.' );
				}
				$remaining = str_replace( $token, '', $remaining );
			}
			if ( $fixed && '' === trim( $remaining ) ) {
				return self::plaintext_structure_error( 'swq_full_article_plaintext_translation_empty', 'The editable Plaintext was omitted.' );
			}
			if ( preg_match( self::PROTECTED_TOKEN_REGEX, preg_replace( '/SWQURL\d{6}END/', '', $remaining ) ) ) {
				return self::plaintext_structure_error(
					'swq_full_article_plaintext_boundary_drift',
					sprintf(
						'The Plaintext region beginning with %s swallowed a protected boundary or adjacent region.',
						$start_token
					)
				);
			}
		}

		return true;
	}

	private static function restore_plain_region( string $payload, array $region ) {
		$start_token = (string) ( $region['start_token'] ?? '' );
		$stop_token  = (string) ( $region['stop_token'] ?? '' );
		$source_text     = (string) ( $region['source_text'] ?? '' );
		$original        = (string) ( $region['original'] ?? '' );
		$type            = (string) ( $region['type'] ?? '' );
		$preserve_source = ! empty( $region['preserve_source'] );

		$match = self::extract_marker_region( $payload, $start_token, $stop_token );
		if ( is_wp_error( $match ) ) {
			return $match;
		}

		if ( $preserve_source ) {
			/*
			 * The model saw this machine-readable value for semantic context,
			 * but restoration must use the complete original block byte-for-byte.
			 * Rebuilding a Code Block Pro block, even with identical visible text,
			 * can change serialized attributes or saved HTML and make Gutenberg
			 * report the block as invalid.
			 */
			return substr_replace(
				$payload,
				$original,
				(int) $match['offset'],
				(int) $match['length']
			);
		}

		$translated_text = self::normalize_plaintext_translation(
			(string) $match['text'],
			$source_text
		);
		if ( is_wp_error( $translated_text ) ) {
			return $translated_text;
		}

		if ( ! empty( $region['template'] ) ) {
			$t = $region['template'];
			if ( ! preg_match( '~^(' . self::TEMPLATE_LABEL . ')' . $t['token'] . '$~uD', $translated_text, $m ) ) {
				return self::plaintext_structure_error( 'swq_full_article_plaintext_boundary_drift', 'A labelled template lost its original boundary.' );
			}
			$rebuilt = str_replace( $t['label'] . $t['prefix'], $m[1] . $t['prefix'], $original );
			return substr_replace( $payload, $rebuilt, $match['offset'], $match['length'] );
		}

		$translated_text = strtr( $translated_text, $region['fixed_lines'] ?? [] );
		switch ( $type ) {
			case 'code_block_pro':
				// Preserve the original entity spellings in unchanged examples.
				// Re-escaping can change URL attributes and fixed-line counts.
				$replacement = $translated_text === $source_text && (
					self::escape_html_text( $source_text ) !== $source_text
					|| str_contains( $source_text, '](' )
					|| self::url_inventory( $source_text )['urls']
				)
					? $original
					: self::rebuild_plaintext_code_block_pro( $original, $translated_text );
				break;
			case 'preformatted':
			case 'raw_pre':
				$replacement = self::rebuild_pre_element( $original, $translated_text );
				break;
			default:
				return new WP_Error(
					'swq_full_article_plaintext_region_type_invalid',
					'An unknown Plaintext region type was encountered during restoration.'
				);
		}

		if ( is_wp_error( $replacement ) ) {
			return $replacement;
		}

		return substr_replace(
			$payload,
			$replacement,
			(int) $match['offset'],
			(int) $match['length']
		);
	}

	private static function restore_alt_region( string $payload, array $region ) {
		$start_token = (string) ( $region['start_token'] ?? '' );
		$stop_token  = (string) ( $region['stop_token'] ?? '' );
		$original    = (string) ( $region['original'] ?? '' );

		$match = self::extract_marker_region( $payload, $start_token, $stop_token );
		if ( is_wp_error( $match ) ) {
			return $match;
		}

		$translated_alt = trim( (string) $match['text'] );
		preg_match_all( '/SWQHTML\d{6}END/', $translated_alt, $comments );
		if ( $comments[0] !== ( $region['comments'] ?? [] ) ) {
			return new WP_Error( 'swq_full_article_alt_boundary_drift', 'An image alt example crossed a protected boundary.' );
		}
		$translated_alt = (string) preg_replace( '/\s+/u', ' ', $translated_alt );
		if ( '' === $translated_alt ) {
			return new WP_Error(
				'swq_full_article_alt_translation_empty',
				'An image alt translation was empty.'
			);
		}

		$replacement = self::rebuild_image_alt( $original, $translated_alt );
		if ( is_wp_error( $replacement ) ) {
			return $replacement;
		}

		return substr_replace(
			$payload,
			$replacement,
			(int) $match['offset'],
			(int) $match['length']
		);
	}

	private static function extract_marker_region(
		string $payload,
		string $start_token,
		string $stop_token
	) {
		if ( '' === $start_token || '' === $stop_token ) {
			return new WP_Error(
				'swq_full_article_marker_invalid',
				'A translatable-region marker was invalid.'
			);
		}

		$pattern = '~'
			. preg_quote( $start_token, '~' )
			. '[ \t]*\R(.*?)\R[ \t]*'
			. preg_quote( $stop_token, '~' )
			. '~su';

		if ( ! preg_match( $pattern, $payload, $matches, PREG_OFFSET_CAPTURE ) ) {
			return new WP_Error(
				'swq_full_article_marker_region_missing',
				sprintf( 'Could not restore the region beginning with %s.', $start_token )
			);
		}

		return [
			'text'   => (string) $matches[1][0],
			'offset' => (int) $matches[0][1],
			'length' => strlen( (string) $matches[0][0] ),
		];
	}

	private static function normalize_plaintext_translation(
		string $translated,
		string $source
	) {
		$source_newline = str_contains( $source, "\r\n" ) ? "\r\n" : "\n";
		$source_lf      = str_replace( [ "\r\n", "\r" ], "\n", $source );
		$translated_lf  = str_replace( [ "\r\n", "\r" ], "\n", trim( $translated, "\r\n" ) );
		$source_body    = rtrim( $source_lf, "\n" );
		$source_trailer = substr( $source_lf, strlen( $source_body ) );
		$leading = substr( $source_body, 0, strspn( $source_body, "\n" ) );
		$normalized = $leading . $translated_lf . $source_trailer;
		if ( "\r\n" === $source_newline ) {
			$normalized = str_replace( "\n", "\r\n", $normalized );
		}

		return $normalized;
	}

	private static function rebuild_plaintext_code_block_pro(
		string $block,
		string $translated_text
	) {
		$attributes = self::code_block_pro_attributes( $block );
		if ( [] === $attributes ) {
			return new WP_Error(
				'swq_full_article_plaintext_attributes_invalid',
				'Could not decode Code Block Pro attributes during Plaintext restoration.'
			);
		}

		$existing_code_html = isset( $attributes['codeHTML'] ) && is_string( $attributes['codeHTML'] )
			? $attributes['codeHTML']
			: '';
		$code_html = self::rebuild_code_block_pro_code_html( $existing_code_html, $translated_text );

		$attributes['code']              = $translated_text;
		$attributes['codeHTML']          = $code_html;
		$attributes['highestLineNumber'] = self::plaintext_line_count( $translated_text );

		if ( function_exists( 'serialize_block_attributes' ) ) {
			$encoded_attributes = serialize_block_attributes( $attributes );
		} else {
			$encoded_attributes = wp_json_encode(
				$attributes,
				JSON_UNESCAPED_UNICODE
				| JSON_UNESCAPED_SLASHES
				| JSON_HEX_TAG
				| JSON_HEX_AMP
				| JSON_HEX_APOS
				| JSON_HEX_QUOT
			);
		}

		if ( ! is_string( $encoded_attributes ) || '' === $encoded_attributes ) {
			return new WP_Error(
				'swq_full_article_plaintext_attributes_encode_failed',
				'Could not encode Code Block Pro attributes after Plaintext translation.'
			);
		}

		$next = preg_replace_callback(
			'~<!--\s+wp:kevinbatdorf/code-block-pro(?:\s+\{.*?\})?\s+-->~su',
			static fn (): string => '<!-- wp:kevinbatdorf/code-block-pro ' . $encoded_attributes . ' -->',
			$block,
			1
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_plaintext_comment_rebuild_failed',
				'Could not rebuild the Code Block Pro opening comment.'
			);
		}
		$block = $next;

		$escaped_text = self::escape_html_text( $translated_text );
		$next = preg_replace_callback(
			'~(<textarea\b[^>]*class=(["\'])[^"\']*code-block-pro-copy-button-textarea[^"\']*\\2[^>]*>).*?(</textarea\s*>)~isu',
			static fn ( array $matches ): string => (string) $matches[1] . $escaped_text . (string) $matches[3],
			$block,
			1
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_plaintext_textarea_rebuild_failed',
				'Could not rebuild the Code Block Pro copy textarea.'
			);
		}
		$block = $next;

		$next = preg_replace_callback(
			'~<pre\b[^>]*class=(["\'])[^"\']*\bshiki\b[^"\']*\\1[^>]*>.*?</pre\s*>~isu',
			static fn (): string => $code_html,
			$block,
			1
		);
		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_plaintext_code_html_rebuild_failed',
				'Could not rebuild the rendered Code Block Pro Plaintext HTML.'
			);
		}

		return $next;
	}

	private static function rebuild_code_block_pro_code_html(
		string $existing_code_html,
		string $translated_text
	): string {
		$opening = '<pre class="shiki light-plus" style="background-color: #FFFFFF" tabindex="0"><code>';
		$closing = '</code></pre>';

		if (
			preg_match(
				'~^(<pre\b[^>]*>\s*<code\b[^>]*>).*?(</code>\s*</pre>)$~isu',
				$existing_code_html,
				$matches
			)
		) {
			$opening = (string) $matches[1];
			$closing = (string) $matches[2];
		}

		$style = 'color: #000000';
		if (
			preg_match(
				'~<span\s+class=(["\'])line\\1>\s*<span\s+style=(["\'])(.*?)\\2>~isu',
				$existing_code_html,
				$style_match
			)
		) {
			$style = (string) $style_match[3];
		}

		$normalized = str_replace( [ "\r\n", "\r" ], "\n", $translated_text );
		$lines      = explode( "\n", $normalized );
		$line_html  = [];

		foreach ( $lines as $line ) {
			$line_html[] = '<span class="line"><span style="'
				. self::escape_html_attribute( $style )
				. '">'
				. self::escape_html_text( $line )
				. '</span></span>';
		}

		return $opening . implode( "\n", $line_html ) . $closing;
	}

	private static function rebuild_pre_element( string $html, string $translated_text ) {
		$escaped = self::escape_html_text( $translated_text );
		$wrapped = '~(<pre\b[^>]*>\s*<code\b[^>]*>)[^<]*(</code>\s*</pre\s*>)~iu';
		$next = preg_replace_callback(
			preg_match( $wrapped, $html ) ? $wrapped : '~(<pre\b[^>]*>).*?(</pre\s*>)~isu',
			static fn ( array $matches ): string => (string) $matches[1] . $escaped . (string) $matches[2],
			$html,
			1
		);

		if ( ! is_string( $next ) ) {
			return new WP_Error(
				'swq_full_article_pre_element_rebuild_failed',
				'Could not rebuild a translated preformatted element.'
			);
		}

		return $next;
	}

	private static function rebuild_image_alt( string $tag, string $translated_alt ) {
		$escaped_alt = self::escape_html_attribute( $translated_alt );
		$replaced    = false;

		$next = preg_replace_callback(
			'~(\balt\s*=\s*)(["\'])(.*?)\\2~isu',
			static function ( array $matches ) use ( $escaped_alt, &$replaced ): string {
				$replaced = true;
				return (string) $matches[1]
					. (string) $matches[2]
					. $escaped_alt
					. (string) $matches[2];
			},
			$tag,
			1
		);

		if ( ! is_string( $next ) || ! $replaced ) {
			return new WP_Error(
				'swq_full_article_alt_rebuild_failed',
				'Could not safely write the translated image alt attribute.'
			);
		}

		return $next;
	}

	private static function plaintext_line_count( string $text ): int {
		$normalized = str_replace( [ "\r\n", "\r" ], "\n", $text );
		return max( 1, count( explode( "\n", $normalized ) ) );
	}

	private static function escape_html_text( string $text ): string {
		return htmlspecialchars(
			$text,
			ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5,
			'UTF-8'
		);
	}

	private static function escape_html_attribute( string $text ): string {
		return self::escape_html_text( $text );
	}

	private static function validate_translation( string $source, string $translated, string $target_language, bool $record_diagnostics = true ) {
		if ( ! class_exists( 'SlyTranslate\\TranslationValidator' ) ) {
			return new WP_Error(
				'swq_full_article_validator_unavailable',
				'SlyTranslate TranslationValidator is unavailable.'
			);
		}

		$language = self::validate_target_language( $source, $translated, $target_language );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$validation = SlyTranslate\TranslationValidator::validate( $source, $translated, $target_language );
		if ( ! is_wp_error( $validation ) ) {
			return true;
		}

		$error_code = (string) $validation->get_error_code();

		if ( str_contains( $error_code, 'runaway' ) ) {
			$source_length     = max( 1, self::char_length( $source ) );
			$translated_length = self::char_length( $translated );

			if ( $translated_length <= $source_length * self::FULL_ARTICLE_RUNAWAY_OUTPUT_RATIO ) {
				return true;
			}

			$summary_file  = '/tmp/swq-glm53-runaway-summary.json';
			$output_file   = '/tmp/swq-glm53-runaway-output.txt';
			$ratio         = round( $translated_length / $source_length, 4 );
			$source_blocks = self::block_signature( $source );
			$output_blocks = self::block_signature( $translated );
			$han_count     = preg_match_all( '/\p{Han}/u', $translated, $han_matches );

			$summary = [
				'post_id'                    => (int) ( self::$state['post_id'] ?? 0 ),
				'target_language'            => $target_language,
				'error_code'                 => $error_code,
				'source_chars'               => $source_length,
				'output_chars'               => $translated_length,
				'output_to_source_ratio'     => $ratio,
				'allowed_ratio'              => self::FULL_ARTICLE_RUNAWAY_OUTPUT_RATIO,
				'max_tokens'                 => (int) ( self::$state['max_tokens'] ?? 0 ),
				'protected_tokens'            => (int) ( self::$state['protected_count'] ?? 0 ),
				'source_block_entries'       => count( $source_blocks ),
				'output_block_entries'       => count( $output_blocks ),
				'block_signature_identical'  => $source_blocks === $output_blocks,
				'output_han_character_count' => false === $han_count ? null : $han_count,
				'output_starts_with'         => self::char_slice( $translated, 0, 800 ),
				'output_ends_with'           => self::char_slice( $translated, -800, 800 ),
				'full_output_file'           => $output_file,
			];

			if ( $record_diagnostics ) { self::write_validation_diagnostic_files( $summary_file, $output_file, $summary, $translated ); }

			return new WP_Error(
				'swq_full_article_' . $error_code,
				sprintf(
					'%s Diagnostic: %s',
					$validation->get_error_message(),
					$summary_file
				),
				$validation->get_error_data()
			);
		}

		/*
		 * SlyTranslate's generic assistant-reply detector intentionally uses
		 * broad heuristics. In a full technical article, however, ordinary
		 * prose may legitimately contain words such as "critical", while
		 * translated Plaintext blocks may legitimately contain labels such as
		 * "English:", "Source:" or "Target:". Those cases must not invalidate
		 * an otherwise structurally sound full-article translation.
		 *
		 * Keep blocking unmistakable prompt leakage and assistant preambles,
		 * but bypass only the broad false positive.
		 */
		if ( 'invalid_translation_assistant_reply' === $error_code ) {
			$strong_markers = self::strong_prompt_leakage_markers( $source, $translated );

			$summary_file = '/tmp/swq-glm53-assistant-validation-summary.json';
			$output_file  = '/tmp/swq-glm53-assistant-validation-output.txt';
			$summary = [
				'post_id'                 => (int) ( self::$state['post_id'] ?? 0 ),
				'target_language'         => $target_language,
				'original_error_code'     => $error_code,
				'original_error_message'  => $validation->get_error_message(),
				'strong_leakage_detected' => ! empty( $strong_markers ),
				'strong_markers'          => $strong_markers,
				'broad_false_positive_signals' => self::broad_assistant_false_positive_signals(
					$source,
					$translated
				),
				'source_chars'            => self::char_length( $source ),
				'output_chars'            => self::char_length( $translated ),
				'output_starts_with'      => self::char_slice( $translated, 0, 800 ),
				'output_ends_with'        => self::char_slice( $translated, -800, 800 ),
				'full_output_file'        => $output_file,
			];

			if ( $record_diagnostics ) { self::write_validation_diagnostic_files( $summary_file, $output_file, $summary, $translated ); }

			if ( empty( $strong_markers ) ) {
				if ( $record_diagnostics ) { self::trace_event(
					'assistant_validation_false_positive_bypassed',
					[
						'diagnostic' => $summary_file,
						'signals'    => $summary['broad_false_positive_signals'],
					]
				); }
				return true;
			}

			return new WP_Error(
				'swq_full_article_' . $error_code,
				sprintf(
					'%s Strong prompt or assistant leakage was detected. Diagnostic: %s',
					$validation->get_error_message(),
					$summary_file
				),
				$validation->get_error_data()
			);
		}

		$summary_file = '/tmp/swq-glm53-validation-summary.json';
		$output_file  = '/tmp/swq-glm53-validation-output.txt';
		$summary = [
			'post_id'                => (int) ( self::$state['post_id'] ?? 0 ),
			'target_language'        => $target_language,
			'error_code'             => $error_code,
			'error_message'          => $validation->get_error_message(),
			'source_chars'           => self::char_length( $source ),
			'output_chars'           => self::char_length( $translated ),
			'output_starts_with'     => self::char_slice( $translated, 0, 800 ),
			'output_ends_with'       => self::char_slice( $translated, -800, 800 ),
			'full_output_file'       => $output_file,
		];

		if ( $record_diagnostics ) { self::write_validation_diagnostic_files( $summary_file, $output_file, $summary, $translated ); }

		return new WP_Error(
			'swq_full_article_' . $error_code,
			sprintf(
				'%s Diagnostic: %s',
				$validation->get_error_message(),
				$summary_file
			),
			$validation->get_error_data()
		);
	}

	private static function strong_prompt_leakage_markers( string $source, string $translated ): array {
		$source_lower     = strtolower( $source );
		$translated_lower = strtolower( $translated );
		$markers          = [];

		$exact_markers = [
			'full-article translation mode:',
			'target-language writing policy',
			'optional article-specific instructions:',
			'a token beginning with swqblock',
			'a token beginning with swqinline',
			'never translate, rename, remove, duplicate, split, wrap or renumber any protected token',
			'return only the complete translated article body',
			'critical output format',
			'mandatory translation rules',
			'critical: apply every translation rule above exactly',
			'critical: keep obeying the user-provided translation rules above',
			'additional style instructions (do not translate these lines',
			'do not rewrite unicode symbols or math notation',
			'return only the translated text and preserve html',
			'<slytranslate',
		];

		foreach ( $exact_markers as $marker ) {
			if ( false === strpos( $source_lower, $marker ) && false !== strpos( $translated_lower, $marker ) ) {
				$markers[] = $marker;
			}
		}

		$translated_plain = self::validation_plain_text( $translated );
		$source_plain     = self::validation_plain_text( $source );

		$opening_patterns = [
			'assistant_preamble' => '/^(?:sure|certainly|of course)[,!.:\s]+(?:here(?:\'s| is| are)|i(?:\'ll| will)|below)\b/iu',
			'translation_preamble' => '/^(?:here(?:\'s| is| are)|below is)\s+(?:the\s+)?(?:complete\s+)?(?:english\s+)?translation\b/iu',
			'prompt_echo_opener' => '/^(?:we\s+(?:need|have)\s+to\s+translate\b|translate\s+(?:the\s+)?(?:content|text|following|input)\s+from\b)/iu',
			'translation_heading' => '/^(?:#+\s*)?(?:translation|english translation|translated article)\s*:?(?:\R|$)/iu',
		];

		foreach ( $opening_patterns as $name => $pattern ) {
			if ( 1 !== preg_match( $pattern, $source_plain ) && 1 === preg_match( $pattern, $translated_plain ) ) {
				$markers[] = $name;
			}
		}

		return array_values( array_unique( $markers ) );
	}

	private static function broad_assistant_false_positive_signals( string $source, string $translated ): array {
		$source_lower     = strtolower( $source );
		$translated_lower = strtolower( $translated );
		$signals          = [];

		if ( false === strpos( $source_lower, 'critical' ) && false !== strpos( $translated_lower, 'critical' ) ) {
			$signals[] = 'ordinary_critical_word';
		}

		if ( false === strpos( $source_lower, 'mandatory' ) && false !== strpos( $translated_lower, 'mandatory' ) ) {
			$signals[] = 'ordinary_mandatory_word';
		}

		$source_plain     = self::validation_plain_text( $source );
		$translated_plain = self::validation_plain_text( $translated );
		$label_pattern    = '/(?:^|\b)(?:source|target|en|de|english|german|deutsch)\s*:/iu';

		if ( 1 !== preg_match( $label_pattern, $source_plain ) && 1 === preg_match( $label_pattern, $translated_plain ) ) {
			$signals[] = 'legitimate_bilingual_or_plaintext_label';
		}

		return $signals;
	}

	private static function validation_plain_text( string $text ): string {
		$text = preg_replace( '/<!--.*?-->/s', ' ', $text );
		if ( ! is_string( $text ) ) {
			$text = '';
		}

		$text = wp_strip_all_tags( $text );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );

		return is_string( $text ) ? trim( $text ) : '';
	}

	private static function write_validation_diagnostic_files(
		string $summary_file,
		string $output_file,
		array $summary,
		string $translated
	): void {
		$summary_json = wp_json_encode(
			$summary,
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
		);

		if ( is_string( $summary_json ) ) {
			@file_put_contents( $summary_file, $summary_json . "\n", LOCK_EX );
			@chmod( $summary_file, 0600 );
		}

		@file_put_contents( $output_file, $translated, LOCK_EX );
		@chmod( $output_file, 0600 );
	}

	private static function normalize_unique_protected_tokens( string $translated, array $expected_tokens ): string {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $translated, $strict_matches );
		$actual_tokens = isset( $strict_matches[0] ) && is_array( $strict_matches[0] ) ? $strict_matches[0] : [];
		$missing_tokens = array_values( array_diff( $expected_tokens, $actual_tokens ) );

		preg_match_all( self::PROTECTED_TOKEN_LIKE_REGEX, $translated, $token_like_matches );
		$token_like_tokens = isset( $token_like_matches[0] ) && is_array( $token_like_matches[0] )
			? $token_like_matches[0]
			: [];
		$token_like_counts = array_count_values( $token_like_tokens );
		$replacements      = [];
		$claimed_expected  = [];

		foreach ( $token_like_tokens as $token_like ) {
			if ( 1 === preg_match( '/^' . trim( self::PROTECTED_TOKEN_REGEX, '/' ) . '$/', $token_like ) ) {
				continue;
			}

			if ( 1 !== ( $token_like_counts[ $token_like ] ?? 0 )
				|| 1 !== preg_match(
					'/^SWQ(BLOCK|INLINE|HTML|STRUCT|PLAINSTART|PLAINSTOP|ALTSTART|ALTSTOP)(\d+)END$/',
					$token_like,
					$token_like_parts
				)
			) {
				return $translated;
			}

			$token_like_number = ltrim( (string) $token_like_parts[2], '0' );
			$token_like_number = '' === $token_like_number ? '0' : $token_like_number;
			$candidates        = [];

			foreach ( $missing_tokens as $missing_token ) {
				if ( 1 !== preg_match(
					'/^SWQ(BLOCK|INLINE|HTML|STRUCT|PLAINSTART|PLAINSTOP|ALTSTART|ALTSTOP)(\d{6})END$/',
					$missing_token,
					$expected_parts
				) ) {
					continue;
				}

				$expected_number = ltrim( (string) $expected_parts[2], '0' );
				$expected_number = '' === $expected_number ? '0' : $expected_number;

				if ( $token_like_parts[1] === $expected_parts[1] && $token_like_number === $expected_number ) {
					$candidates[] = $missing_token;
				}
			}

			if ( 1 !== count( $candidates ) || isset( $claimed_expected[ $candidates[0] ] ) ) {
				return $translated;
			}

			$replacements[ $token_like ]       = $candidates[0];
			$claimed_expected[ $candidates[0] ] = true;
		}

		if ( [] === $replacements ) {
			return $translated;
		}

		$normalized = strtr( $translated, $replacements );
		return self::protected_token_sequence_is_strictly_valid( $normalized, $expected_tokens )
			? $normalized
			: $translated;
	}

	private static function protected_token_sequence_is_strictly_valid( string $translated, array $expected_tokens ): bool {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $translated, $matches );
		$actual_tokens = isset( $matches[0] ) && is_array( $matches[0] ) ? $matches[0] : [];

		if ( count( $expected_tokens ) !== count( $actual_tokens )
			|| [] !== array_diff( $expected_tokens, $actual_tokens )
			|| [] !== array_diff( $actual_tokens, $expected_tokens )
			|| count( $actual_tokens ) !== count( array_unique( $actual_tokens ) )
		) {
			return false;
		}

		$expected_fixed_tokens = array_values(
			array_filter(
				$expected_tokens,
				[ self::class, 'is_fixed_order_protected_token' ]
			)
		);
		$actual_fixed_tokens = array_values(
			array_filter(
				$actual_tokens,
				[ self::class, 'is_fixed_order_protected_token' ]
			)
		);

		return $expected_fixed_tokens === $actual_fixed_tokens;
	}

	private static function recover_uniquely_located_missing_token(
		string $translated,
		string $source_payload,
		array $expected_tokens
	): string {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $translated, $matches );
		$actual_tokens  = isset( $matches[0] ) && is_array( $matches[0] ) ? $matches[0] : [];
		$missing_tokens = array_values( array_diff( $expected_tokens, $actual_tokens ) );

		if (
			1 !== count( $missing_tokens )
			|| [] !== array_diff( $actual_tokens, $expected_tokens )
			|| count( $actual_tokens ) !== count( array_unique( $actual_tokens ) )
		) {
			return $translated;
		}

		$missing_index = array_search( $missing_tokens[0], $expected_tokens, true );
		if ( false === $missing_index || str_starts_with( $missing_tokens[0], 'SWQURL' ) ) {
			return $translated;
		}

		$remaining_expected = $expected_tokens;
		array_splice( $remaining_expected, $missing_index, 1 );
		if ( $remaining_expected !== $actual_tokens ) {
			return $translated;
		}

		$missing  = $missing_tokens[0];
		$previous = $expected_tokens[ $missing_index - 1 ] ?? null;
		$next     = $expected_tokens[ $missing_index + 1 ] ?? null;
		$pattern  = '';
		$replace  = '';

		if ( is_string( $previous ) && is_string( $next ) ) {
			$source_pattern = '~' . preg_quote( $previous, '~' ) . '\\s*'
				. preg_quote( $missing, '~' ) . '\\s*' . preg_quote( $next, '~' ) . '~u';
			if ( 1 !== preg_match_all( $source_pattern, $source_payload ) ) {
				return $translated;
			}
			$pattern = '~(' . preg_quote( $previous, '~' ) . ')(\\s*)(' . preg_quote( $next, '~' ) . ')~u';
			$replace = '$1$2' . $missing . '$2$3';
		} elseif ( null === $previous && is_string( $next ) ) {
			if ( 1 !== preg_match( '~^\\s*' . preg_quote( $missing, '~' ) . '\\s*' . preg_quote( $next, '~' ) . '~u', $source_payload ) ) {
				return $translated;
			}
			$pattern = '~^(\\s*)(' . preg_quote( $next, '~' ) . ')~u';
			$replace = '$1' . $missing . '$1$2';
		} elseif ( is_string( $previous ) && null === $next ) {
			if ( 1 !== preg_match( '~' . preg_quote( $previous, '~' ) . '\\s*' . preg_quote( $missing, '~' ) . '\\s*$~u', $source_payload ) ) {
				return $translated;
			}
			$pattern = '~(' . preg_quote( $previous, '~' ) . ')(\\s*)$~u';
			$replace = '$1$2' . $missing . '$2';
		} else {
			return $translated;
		}

		if ( 1 !== preg_match_all( $pattern, $translated ) ) {
			return $translated;
		}

		$recovered = preg_replace( $pattern, $replace, $translated, 1 );
		return is_string( $recovered )
			&& self::protected_token_sequence_is_strictly_valid( $recovered, $expected_tokens )
			? $recovered
			: $translated;
	}

	private static function repair_uniquely_misnumbered_adjacent_token(
		string $translated,
		array $expected_tokens
	): string {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $translated, $matches, PREG_OFFSET_CAPTURE );
		$actual_matches = isset( $matches[0] ) && is_array( $matches[0] ) ? $matches[0] : [];
		$actual_tokens  = array_column( $actual_matches, 0 );
		$expected_count = count( $expected_tokens );

		if ( 0 === $expected_count
			|| $expected_count !== count( $actual_tokens )
			|| $expected_count !== count( array_unique( $expected_tokens ) )
		) {
			return $translated;
		}

		$missing_tokens = array_values( array_diff( $expected_tokens, $actual_tokens ) );
		if ( 1 !== count( $missing_tokens ) || [] !== array_diff( $actual_tokens, $expected_tokens ) ) {
			return $translated;
		}

		$duplicate_tokens = array_filter(
			array_count_values( $actual_tokens ),
			static fn ( int $count ): bool => $count > 1
		);
		if ( 1 !== count( $duplicate_tokens ) || 2 !== reset( $duplicate_tokens ) ) {
			return $translated;
		}

		$mismatch_indexes = [];
		foreach ( $expected_tokens as $index => $expected_token ) {
			if ( $expected_token !== $actual_tokens[ $index ] ) {
				$mismatch_indexes[] = $index;
			}
		}

		if ( 1 !== count( $mismatch_indexes ) ) {
			return $translated;
		}

		$mismatch_index = $mismatch_indexes[0];
		if ( 0 === $mismatch_index || $mismatch_index === $expected_count - 1 ) {
			return $translated;
		}

		$missing_token   = $missing_tokens[0];
		$duplicate_token = (string) array_key_first( $duplicate_tokens );
		if ( str_starts_with( $missing_token, 'SWQURL' ) || str_starts_with( $duplicate_token, 'SWQURL' ) ) { return $translated; }
		if ( $expected_tokens[ $mismatch_index ] !== $missing_token
			|| $actual_tokens[ $mismatch_index ] !== $duplicate_token
			|| $expected_tokens[ $mismatch_index - 1 ] !== $actual_tokens[ $mismatch_index - 1 ]
			|| $expected_tokens[ $mismatch_index + 1 ] !== $actual_tokens[ $mismatch_index + 1 ]
			|| ! self::is_fixed_order_protected_token( $missing_token )
			|| ! self::is_fixed_order_protected_token( $duplicate_token )
		) {
			return $translated;
		}

		$token_pattern = '/^SWQ([A-Z]+)(\d{6})END$/';
		if ( 1 !== preg_match( $token_pattern, $missing_token, $missing_parts )
			|| 1 !== preg_match( $token_pattern, $duplicate_token, $duplicate_parts )
			|| $missing_parts[1] !== $duplicate_parts[1]
			|| 1 !== abs( (int) $missing_parts[2] - (int) $duplicate_parts[2] )
		) {
			return $translated;
		}

		$actual_match = $actual_matches[ $mismatch_index ] ?? null;
		if ( ! is_array( $actual_match )
			|| $duplicate_token !== ( $actual_match[0] ?? null )
			|| ! is_int( $actual_match[1] ?? null )
		) {
			return $translated;
		}

		$repaired = substr_replace(
			$translated,
			$missing_token,
			$actual_match[1],
			strlen( $duplicate_token )
		);

		return self::protected_token_sequence_is_strictly_valid( $repaired, $expected_tokens )
			? $repaired
			: $translated;
	}

	private static function is_fixed_order_protected_token( string $token ): bool {
		return ! str_starts_with( $token, 'SWQINLINE' );
	}

	private static function remove_translation_tail_guard( string $translated ): array {
		$count   = substr_count( $translated, self::TRANSLATION_TAIL_GUARD );
		$trimmed = trim( $translated );
		$status  = 'missing';

		if ( 1 === $count ) {
			$status = str_ends_with( $trimmed, self::TRANSLATION_TAIL_GUARD )
				&& ! str_contains( $trimmed, '<slytranslate-output>' )
				&& ! str_contains( $trimmed, '</slytranslate-output>' )
				? 'present'
				: 'misplaced';
		} elseif ( $count > 1 ) {
			$status = 'duplicate';
		}

		return [
			'translation_tail_guard_expected' => true,
			'translation_tail_guard_status'   => $status,
			'translation_tail_guard_count'    => $count,
			'translated'                      => trim( str_replace( self::TRANSLATION_TAIL_GUARD, '', $translated ) ),
		];
	}

	private static function log_translation_tail_guard( array $diagnostic ): void {
		$log_data = [
			'translation_tail_guard_expected' => (bool) $diagnostic['translation_tail_guard_expected'],
			'translation_tail_guard_status'   => (string) $diagnostic['translation_tail_guard_status'],
			'translation_tail_guard_count'    => (int) $diagnostic['translation_tail_guard_count'],
		];

		self::trace_event( 'translation_tail_guard', $log_data );
		error_log(
			sprintf(
				'[SWQ %s Full Article] translation_tail_guard_expected=%s translation_tail_guard_status=%s translation_tail_guard_count=%d',
				strtoupper( self::$selected_model ),
				$log_data['translation_tail_guard_expected'] ? 'true' : 'false',
				$log_data['translation_tail_guard_status'],
				$log_data['translation_tail_guard_count']
			)
		);
	}

	private static function repair_missing_struct_token_tail(
		string $translated,
		array $expected_tokens,
		array $protected_map
	): array {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $translated, $matches );
		$actual_tokens = isset( $matches[0] ) && is_array( $matches[0] ) ? $matches[0] : [];

		$missing_tokens   = array_values( array_diff( $expected_tokens, $actual_tokens ) );
		$extra_tokens     = array_values( array_diff( $actual_tokens, $expected_tokens ) );
		$duplicate_tokens = array_filter(
			array_count_values( $actual_tokens ),
			static fn ( int $count ): bool => $count > 1
		);
		$result = [
			'attempted'  => false,
			'translated' => $translated,
			'tokens'     => $missing_tokens,
			'reason'     => '',
		];

		if ( [] === $missing_tokens ) {
			$result['reason'] = 'no_missing_tokens';
			return $result;
		}
		if ( [] !== $extra_tokens ) {
			$result['reason'] = 'extra_tokens_present';
			return $result;
		}
		if ( [] !== $duplicate_tokens ) {
			$result['reason'] = 'duplicate_tokens_present';
			return $result;
		}
		foreach ( $missing_tokens as $missing_token ) {
			if ( 1 !== preg_match( '/^SWQSTRUCT\d{6}END$/', $missing_token ) ) {
				$result['reason'] = 'missing_non_struct_token';
				return $result;
			}
		}

		$tail_count = count( $missing_tokens );
		if ( $missing_tokens !== array_slice( $expected_tokens, -$tail_count ) ) {
			$result['reason'] = 'missing_tokens_not_expected_tail_suffix';
			return $result;
		}

		$expected_fixed_tokens = array_values(
			array_filter(
				$expected_tokens,
				[ self::class, 'is_fixed_order_protected_token' ]
			)
		);
		$actual_fixed_tokens = array_values(
			array_filter(
				$actual_tokens,
				[ self::class, 'is_fixed_order_protected_token' ]
			)
		);

		if ( $actual_fixed_tokens !== array_slice( $expected_fixed_tokens, 0, count( $actual_fixed_tokens ) ) ) {
			$result['reason'] = 'actual_fixed_sequence_not_expected_prefix';
			return $result;
		}
		foreach ( $missing_tokens as $missing_token ) {
			if ( ! array_key_exists( $missing_token, $protected_map )
				|| ! is_string( $protected_map[ $missing_token ] )
			) {
				$result['reason'] = 'protected_content_missing';
				return $result;
			}
		}

		$separator            = '' === $translated || 1 === preg_match( '/\s$/u', $translated ) ? '' : "\n";
		$result['attempted']  = true;
		$result['translated'] = $translated . $separator . implode( "\n", $missing_tokens );
		$result['reason']     = 'eligible_tail_suffix';
		return $result;
	}

	private static function log_protected_token_tail_repair( array $repair, string $revalidation ): void {
		$diagnostic = [
			'protected_token_tail_repair_attempted'    => (bool) $repair['attempted'],
			'protected_token_tail_repair_count'        => $repair['attempted'] ? count( $repair['tokens'] ) : 0,
			'protected_token_tail_repair_tokens'       => $repair['tokens'],
			'protected_token_tail_repair_revalidation' => $revalidation,
			'protected_token_tail_repair_reason'       => (string) $repair['reason'],
		];

		self::trace_event( 'protected_token_tail_repair', $diagnostic );
		error_log(
			'[SWQ ' . strtoupper( self::$selected_model ) . ' Full Article] '
			. implode(
				' ',
				array_map(
					static fn ( string $key, $value ): string => $key . '=' . (
						is_array( $value )
							? (string) wp_json_encode( $value )
							: ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : (string) $value )
					),
					array_keys( $diagnostic ),
					array_values( $diagnostic )
				)
			)
		);
	}

	private static function validate_protected_tokens(
		string $translated,
		array $expected_tokens,
		string $source_payload,
		array $protected_map,
		string $raw_model_response
	) {
		preg_match_all( self::PROTECTED_TOKEN_REGEX, $translated, $matches );
		$actual_tokens = isset( $matches[0] ) && is_array( $matches[0] ) ? $matches[0] : [];

		$expected_count   = count( $expected_tokens );
		$actual_count     = count( $actual_tokens );
		$missing_tokens   = array_values( array_diff( $expected_tokens, $actual_tokens ) );
		$extra_tokens     = array_values( array_diff( $actual_tokens, $expected_tokens ) );
		$duplicate_tokens = [];
		$actual_counts    = array_count_values( $actual_tokens );

		foreach ( $actual_counts as $token => $count ) {
			if ( $count > 1 ) {
				$duplicate_tokens[ $token ] = $count;
			}
		}

		$expected_fixed_tokens = array_values(
			array_filter(
				$expected_tokens,
				[ self::class, 'is_fixed_order_protected_token' ]
			)
		);

		$actual_fixed_tokens = array_values(
			array_filter(
				$actual_tokens,
				[ self::class, 'is_fixed_order_protected_token' ]
			)
		);

		$all_tokens_valid = $expected_count === $actual_count
			&& [] === $missing_tokens
			&& [] === $extra_tokens
			&& [] === $duplicate_tokens;

		$fixed_order_valid = $expected_fixed_tokens === $actual_fixed_tokens;

		if ( $all_tokens_valid && $fixed_order_valid ) {
			return true;
		}

		$first_fixed_mismatch = 0;
		$max_fixed_count = max( count( $expected_fixed_tokens ), count( $actual_fixed_tokens ) );

		for ( $index = 0; $index < $max_fixed_count; $index++ ) {
			$expected = $expected_fixed_tokens[ $index ] ?? null;
			$actual   = $actual_fixed_tokens[ $index ] ?? null;

			if ( $expected !== $actual ) {
				$first_fixed_mismatch = $index + 1;
				break;
			}
		}

		$first_mismatch_index = null;
		$max_token_count = max( $expected_count, $actual_count );
		for ( $index = 0; $index < $max_token_count; $index++ ) {
			if ( ( $expected_tokens[ $index ] ?? null ) !== ( $actual_tokens[ $index ] ?? null ) ) {
				$first_mismatch_index = $index;
				break;
			}
		}

		$primary_missing_index = [] !== $missing_tokens
			? array_search( $missing_tokens[0], $expected_tokens, true )
			: false;
		$context_index = false !== $primary_missing_index ? $primary_missing_index : $first_mismatch_index;
		$previous_expected_token = is_int( $context_index ) && $context_index > 0
			? ( $expected_tokens[ $context_index - 1 ] ?? null )
			: null;
		$next_expected_token = is_int( $context_index )
			? ( $expected_tokens[ $context_index + 1 ] ?? null )
			: null;
		$source_context = self::token_context(
			$source_payload,
			$missing_tokens[0] ?? ( $expected_tokens[ $context_index ] ?? '' )
		);
		$response_context = self::token_gap_context(
			$translated,
			$previous_expected_token,
			$next_expected_token
		);

		$summary = [
			'post_id'                         => (int) ( self::$state['post_id'] ?? 0 ),
			'expected_count'                   => $expected_count,
			'actual_count'                     => $actual_count,
			'expected_fixed_count'             => count( $expected_fixed_tokens ),
			'actual_fixed_count'               => count( $actual_fixed_tokens ),
			'fixed_order_valid'                => $fixed_order_valid,
			'fixed_order'                      => $fixed_order_valid,
			'first_mismatch_index'             => $first_mismatch_index,
			'previous_expected_token'          => $previous_expected_token,
			'next_expected_token'              => $next_expected_token,
			'first_fixed_mismatch_position'    => $first_fixed_mismatch,
			'expected_fixed_at_mismatch'        => $first_fixed_mismatch > 0 ? ( $expected_fixed_tokens[ $first_fixed_mismatch - 1 ] ?? null ) : null,
			'actual_fixed_at_mismatch'          => $first_fixed_mismatch > 0 ? ( $actual_fixed_tokens[ $first_fixed_mismatch - 1 ] ?? null ) : null,
			'missing_tokens'                   => array_slice( $missing_tokens, 0, 20 ),
			'extra_tokens'                     => array_slice( $extra_tokens, 0, 20 ),
			'duplicate_tokens'                 => $duplicate_tokens,
			'missing_token_details'            => array_map(
				static fn ( string $token ): array => [
					'token'             => $token,
					'type'              => preg_replace( '/^SWQ([A-Z]+)\\d{6}END$/', '$1', $token ),
					'protected_content' => $protected_map[ $token ] ?? null,
				],
				array_slice( $missing_tokens, 0, 20 )
			),
			'source_context'                   => $source_context,
			'response_context'                 => $response_context,
		];

		$summary_file = '/tmp/swq-glm53-token-validation-summary.json';
		$output_file  = '/tmp/swq-glm53-token-validation-output.txt';
		$summary['raw_response_file'] = $output_file;
		$summary['diagnostic_file']   = $summary_file;
		$summary_json = wp_json_encode( $summary, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );

		if ( is_string( $summary_json ) ) {
			@file_put_contents( $summary_file, $summary_json . "\n", LOCK_EX );
			@chmod( $summary_file, 0600 );
		}

		@file_put_contents( $output_file, $raw_model_response, LOCK_EX );
		@chmod( $output_file, 0600 );

		return new WP_Error(
			'swq_full_article_token_validation_failed',
			sprintf(
				'Protected token validation failed: expected_count=%d, actual_count=%d, missing_tokens=%s, extra_tokens=%s, fixed_order=%s, first_mismatch_index=%s, previous_expected_token=%s, next_expected_token=%s, raw_response_file=%s, diagnostic_file=%s',
				$expected_count,
				$actual_count,
				wp_json_encode( array_slice( $missing_tokens, 0, 20 ) ),
				wp_json_encode( array_slice( $extra_tokens, 0, 20 ) ),
				$fixed_order_valid ? 'yes' : 'no',
				null === $first_mismatch_index ? 'null' : (string) $first_mismatch_index,
				$previous_expected_token ?? 'null',
				$next_expected_token ?? 'null',
				$output_file,
				$summary_file
			)
		);
	}

	private static function token_context( string $text, string $token, int $radius = 240 ): ?string {
		if ( '' === $token ) {
			return null;
		}
		$position = function_exists( 'mb_strpos' ) ? mb_strpos( $text, $token, 0, 'UTF-8' ) : strpos( $text, $token );
		if ( false === $position ) {
			return null;
		}
		return self::char_slice( $text, max( 0, (int) $position - $radius ), $radius * 2 + self::char_length( $token ) );
	}

	private static function token_gap_context(
		string $text,
		?string $previous_token,
		?string $next_token,
		int $radius = 240
	): ?string {
		$anchor = is_string( $previous_token ) ? $previous_token : ( $next_token ?? '' );
		return self::token_context( $text, $anchor, $radius );
	}

	private static function unwrap_model_output( string $output ): string {
		$output = trim( $output );
		$output = (string) preg_replace( '/^```(?:html|text)?\s*/i', '', $output );
		$output = (string) preg_replace( '/\s*```\s*$/', '', $output );

		if ( preg_match( '~^\s*<slytranslate-output>\s*(.*?)\s*</slytranslate-output>\s*$~is', $output, $matches ) ) {
			return trim( (string) $matches[1] );
		}

		if ( preg_match( '~^\s*<([A-Za-z][A-Za-z0-9:_-]*)>\s*(.*?)\s*</\1>\s*$~is', $output, $matches ) ) {
			return trim( (string) $matches[2] );
		}

		return trim( $output );
	}

	private static function block_signature( string $content ): array {
		if ( ! function_exists( 'parse_blocks' ) ) {
			return [];
		}

		$blocks = parse_blocks( $content );
		$signature = [];
		$walk = static function ( array $items, int $depth ) use ( &$walk, &$signature ): void {
			foreach ( $items as $block ) {
				$name = isset( $block['blockName'] ) && is_string( $block['blockName'] )
					? trim( $block['blockName'] )
					: '';
				if ( '' !== $name ) {
					$signature[] = $depth . ':' . $name;
				}
				if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'], $depth + 1 );
				}
			}
		};

		if ( is_array( $blocks ) ) {
			$walk( $blocks, 0 );
		}

		return $signature;
	}

	private static function paragraph_run_block_signature( string $content ): array {
		return array_column( self::paragraph_run_block_signature_items( $content ), 'signature' );
	}

	private static function paragraph_run_block_signature_items( string $content ): array {
		if ( ! function_exists( 'parse_blocks' ) ) {
			return [];
		}
		$blocks = parse_blocks( $content );
		if ( ! is_array( $blocks ) ) {
			return [];
		}
		$items = [];
		$walk = static function ( array $nested_blocks, int $depth, ?string $parent_name ) use ( &$walk, &$items ): void {
			$in_paragraph_run = false;
			foreach ( $nested_blocks as $block ) {
				if ( 0 === $depth && self::is_safe_top_level_paragraph_block( $block ) ) {
					$fixed = self::fixed_paragraph_html( (string) $block['innerHTML'] );
					if ( null !== $fixed ) {
						$items[] = [
							'signature'        => '0:FIXED_PARAGRAPH:' . hash( 'sha256', $fixed ),
							'depth'            => 0,
							'block_name'       => 'core/paragraph',
							'normalized'       => 'FIXED_PARAGRAPH',
							'is_paragraph_run' => false,
							'has_attributes'   => false,
							'attributes'       => [],
							'parent_name'      => null,
						];
						$in_paragraph_run = false;
						continue;
					}
					if ( ! $in_paragraph_run ) {
						$items[] = [
							'signature'        => '0:PARAGRAPH_RUN',
							'depth'            => 0,
							'block_name'       => 'core/paragraph',
							'normalized'       => 'PARAGRAPH_RUN',
							'is_paragraph_run' => true,
							'has_attributes'   => false,
							'attributes'       => [],
							'parent_name'      => null,
						];
						$in_paragraph_run = true;
					}
					continue;
				}
				$name = isset( $block['blockName'] ) && is_string( $block['blockName'] ) ? trim( $block['blockName'] ) : '';
				if ( '' === $name && self::is_ignorable_paragraph_run_signature_freeform( $block ) ) {
					continue;
				}
				$in_paragraph_run = false;
				if ( '' !== $name ) {
					$raw_attributes = $block['attrs'] ?? [];
					$attributes = is_array( $raw_attributes ) ? $raw_attributes : [];
					$signature_attributes = self::paragraph_run_signature_attributes( $name, $raw_attributes );
					$items[] = [
						'signature'        => $depth . ':' . $name . ':' . hash( 'sha256', wp_json_encode( $signature_attributes ) ?: '' ),
						'depth'            => $depth,
						'block_name'       => $name,
						'normalized'       => null,
						'is_paragraph_run' => false,
						'has_attributes'   => [] !== $attributes,
						'attributes'       => $attributes,
						'parent_name'      => $parent_name,
					];
				} else {
					$freeform_content = self::paragraph_run_signature_freeform_content( $block );
					$items[] = [
						'signature'        => $depth . ':FREEFORM:' . hash( 'sha256', $freeform_content ),
						'depth'            => $depth,
						'block_name'       => null,
						'normalized'       => 'FREEFORM',
						'is_paragraph_run' => false,
						'has_attributes'   => false,
						'attributes'       => [],
						'parent_name'      => $parent_name,
						'content_sha256'   => hash( 'sha256', $freeform_content ),
						'content_chars'    => self::char_length( $freeform_content ),
					];
				}
				if ( isset( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) && ! empty( $block['innerBlocks'] ) ) {
					$walk( $block['innerBlocks'], $depth + 1, '' !== $name ? $name : $parent_name );
				}
			}
		};
		$walk( $blocks, 0, null );
		return $items;
	}

	private static function paragraph_run_signature_attributes( string $block_name, $attributes ) {
		if ( 'kevinbatdorf/code-block-pro' !== $block_name || ! is_array( $attributes ) || ! self::is_plaintext_code_block_pro_attributes( $attributes ) ) {
			return $attributes;
		}
		$normalized = $attributes;
		unset( $normalized['code'], $normalized['codeHTML'], $normalized['highestLineNumber'] );
		return $normalized;
	}

	private static function is_ignorable_paragraph_run_signature_freeform( $block ): bool {
		if ( ! is_array( $block ) || ! empty( $block['innerBlocks'] ?? [] ) ) {
			return false;
		}
		return 1 === preg_match( '/^\s*$/u', self::paragraph_run_signature_freeform_content( $block ) );
	}

	private static function paragraph_run_signature_freeform_content( array $block ): string {
		$content = isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ? $block['innerHTML'] : '';
		if ( '' === $content && isset( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
			foreach ( $block['innerContent'] as $part ) {
				if ( is_string( $part ) ) {
					$content .= $part;
				}
			}
		}
		return $content;
	}

	private static function gutenberg_structure_drift_diagnostic_paths( int $post_id ): array {
		$safe_post_id = max( 0, $post_id );
		$prefix       = sprintf( '/tmp/swq-glm53-gutenberg-structure-drift-%d', $safe_post_id );

		return [
			'summary'  => $prefix . '-summary.json',
			'restored' => $prefix . '-restored.txt',
		];
	}

	private static function paragraph_run_structure_drift_diagnostic(
		string $source,
		string $restored,
		int $post_id,
		array $source_signature,
		array $restored_signature
	): array {
		$source_items   = self::paragraph_run_block_signature_items( $source );
		$restored_items = self::paragraph_run_block_signature_items( $restored );
		$max_count      = max( count( $source_signature ), count( $restored_signature ) );
		$first_mismatch = null;
		for ( $index = 0; $index < $max_count; $index++ ) {
			if ( ( $source_signature[ $index ] ?? null ) !== ( $restored_signature[ $index ] ?? null ) ) {
				$first_mismatch = $index;
				break;
			}
		}
		if ( null === $first_mismatch ) {
			$first_mismatch = 0;
		}

		$context = static function ( array $items, int $index ): array {
			$start = max( 0, $index - 5 );
			$end   = min( count( $items ), $index + 6 );
			$result = [];
			for ( $cursor = $start; $cursor < $end; $cursor++ ) {
				$item           = $items[ $cursor ];
				$item['index']  = $cursor;
				$result[]       = $item;
			}
			return $result;
		};
		$item = static function ( array $items, int $index ): array {
			if ( ! isset( $items[ $index ] ) ) {
				return [ 'status' => 'EOF', 'index' => $index ];
			}
			$result          = $items[ $index ];
			$result['index'] = $index;
			return $result;
		};

		return [
			'post_id'                    => $post_id,
			'error_code'                 => 'swq_full_article_gutenberg_structure_drift',
			'source_signature_count'     => count( $source_signature ),
			'restored_signature_count'   => count( $restored_signature ),
			'first_mismatch_index'       => $first_mismatch,
			'previous_matching_item'     => $first_mismatch > 0 ? $item( $source_items, $first_mismatch - 1 ) : [ 'status' => 'BOF', 'index' => -1 ],
			'source_item_at_mismatch'    => $item( $source_items, $first_mismatch ),
			'restored_item_at_mismatch'  => $item( $restored_items, $first_mismatch ),
			'source_signature'           => $source_signature,
			'restored_signature'         => $restored_signature,
			'source_signature_context'   => $context( $source_items, $first_mismatch ),
			'restored_signature_context' => $context( $restored_items, $first_mismatch ),
		];
	}

	private static function build_field_prompt(
		string $additional_prompt,
		string $field,
		string $target_language
	): string {
		$field_label = '' !== $field ? $field : 'text field';
		$prompt_parts = [
			self::build_target_language_field_rules( $target_language, $field ),
		];

		if ( '' !== trim( $additional_prompt ) ) {
			$prompt_parts[] = "OPTIONAL ARTICLE-SPECIFIC INSTRUCTIONS:\n" . trim( $additional_prompt );
		}

		$prompt_parts[] = sprintf(
			'The input is a single WordPress %s value. The target language determines only the language of expression. Preserve the scope of each source concept; do not introduce a language, locale, geographic, cultural, product or audience qualifier unless supported by the source. A general technical concept must remain general. Apply the requested target language and the shared integrity rules even if optional style instructions conflict. Translate only the source text and return only the translated value. Preserve URLs, domains, placeholders, variables, shortcodes, brand names, product names, plugin names, service names, commands, parameters, configuration keys, paths, filenames and identifiers exactly. Do not add explanations, labels, quotation marks, Markdown fences or content absent from the source.',
			$field_label
		);

		return implode( "\n\n", $prompt_parts );
	}

	private static function build_content_prompt( string $target_language ): string {
		$language_rules = self::build_target_language_content_rules( $target_language );

		return "全文翻译模式：\n\n"
			. "输入内容是一篇技术文章的完整正文。请将它作为一个连贯、可直接发布的完整文档翻译成目标语言。\n\n"
			. "请根据文章内容判断其实际技术领域，不要预设每篇文章都与 WordPress、PHP、Nginx、服务器或任何其他固定技术有关。\n\n"
			. $language_rules
			. "\n\n"
			. <<<'PROMPT'
上方提供的文章标题和摘要只用于理解上下文，不得将它们加入返回的正文。若可选风格指示与目标语言或以下完整性规则冲突，以目标语言及完整性规则为准。

不可翻译的代码、行内代码、固定 HTML 元素、Gutenberg 区块边界以及部分可翻译区域已替换为受保护占位符。

每个受保护占位符都必须逐字符原样复制，并且在输出中必须且只能出现一次。不得遗漏、重复、额外生成、复制、翻译、改名、拆开、包裹或重新编号任何占位符，也不得把一个段落中的占位符复制到另一个段落。占位符的类型、大小写和结尾必须保持不变；编号必须始终是固定 6 位数字，所有前导零都必须保留。

特别检查输出尾部：输入末尾的每个受保护占位符，即使其前后没有任何自然语言，也必须逐个原样输出。输出 HTML closing tag 不代表任务已经完成；HTML 之后仍可能存在代表 Gutenberg closing comment 的 SWQSTRUCT Token。只有确认输入中的最后一个受保护占位符已经按原顺序输出后，才可以结束正文并输出 </slytranslate-output>。不得因为文章语义、HTML 或可见正文看起来已经结束而省略尾部占位符。

SWQTRANSLATIONTAILGUARDEND 是内部完整性哨兵，不属于 WordPress 正文。它位于所有真实正文和受保护占位符之后，必须逐字符原样输出一次，并且必须保持在所有真实正文和受保护占位符之后、</slytranslate-output> 之前。不得翻译、改名、移动、重复或省略该哨兵。

例如，SWQSTRUCT000018END、SWQBLOCK000018END、SWQINLINE000018END 和 SWQHTML000018END 必须完整保留。SWQSTRUCT000018END 不得写成 SWQSTRUCT00018END、SWQSTRUCT000018end、SWQSTRUCT 000018 END 或 SWQSTRUCT000 018END。不得在占位符内部插入空格、换行、标点、HTML 标签或 Markdown 格式。

SWQBLOCK 开头的占位符代表一个完整、独立且不可翻译的代码块或代码元素。把每个 SWQBLOCK 当作不可移动的文档锚点，保持它们原有的相对顺序和文档位置。不得为了让目标语言更流畅而反转、交换或重新组合两个 SWQBLOCK；只能改写固定 Token 前、后或之间的自然语言，同时保持 Token 顺序不变。例如原文结构是“属性中：SWQBLOCK000001END……提交：SWQBLOCK000002END”时，必须保持 000001 在 000002 之前。

SWQINLINE 开头的占位符代表自然语言中的行内代码。每个 SWQINLINE 只能在其原句或原段落内部因目标语言语序需要而调整位置，不得移动到其他段落、列表项、标题、表格单元格或章节，也不得把前一段的 SWQINLINE 复制到后一段。

SWQHTML 开头的占位符代表固定 HTML 元素，必须逐字符原样保留一次，且不得移动。

SWQSTRUCT 开头的占位符代表原始 Gutenberg 起始或结束区块注释，是不可移动的区块边界。必须保持完整 SWQSTRUCT 序列的数量、顺序和位置，不得交换相邻结构 Token、删除区块边界，或把一个结构区间中的内容移动到另一个结构区间。

匹配的 SWQPARARUNSTART 与 SWQPARARUNSTOP 表示一个顶层、无 attributes 的连续普通 paragraph 区域。每个 START/STOP Token 必须逐字符原样保留一次，不得遗漏、重复、改名、移动、嵌套或交叉。如果原文的整个 START/STOP 区域只有一个原本存在的空 paragraph 或仅包含标点、空白的独立 paragraph，该区域是固定排版边界，必须逐字符保留其中的原始 <p>...</p>，不得添加、删除、合并、拆分或改写。其他区域内必须输出一个或多个顶层且无 attributes 的 <p>...</p>；为自然目标语言表达可合并或拆分这些普通 paragraph。合并或拆分时必须保持句子及其标点完整，不得产生空 paragraph，也不得留下仅包含句号、逗号、冒号、分号、括号或其他标点符号的独立 paragraph；如果自然语言内容被合并到相邻 paragraph，对应标点也必须随内容保留在合适的 paragraph 中。不得在区域内输出 Gutenberg block comment、heading、list、image、quote、table、pre、code block 或其他 block-level 元素；不得把区域内容移到 START/STOP 之外，也不得把固定区块内容移入区域。

匹配的 SWQPLAINSTART 与 SWQPLAINSTOP 之间的文本来自 Plaintext 或预格式化区块。每一对 START/STOP 是不可移动的区块级边界，必须完整、唯一、按编号顺序保留；不得把边界外的内容移入其中，也不得把区域内容移到边界外。默认翻译其中每个人类语言片段，包括作者编写的标签、注释、摘要、说明和描述，即使它们很短、单独占一行、看起来像终端输出，或与 URL、域名和标识符混合。允许翻译的自然语言可以按目标语言自然表达需要合并或拆分物理行，但区域不得为空或整体遗漏。保留机器值，但翻译其周围的人类语言说明。例如，翻译“中文站：”“英文站：”“选择 Browser”中的人类语言，并在保留域名的同时翻译“www.example.com：补丁正常输出”中的说明部分。只有当上下文明示某段原文措辞本身就是实际系统证据，修改它会造成事实错误时，才保留源语言；这项狭窄例外可用于确切界面标签、原始错误消息、原始日志或字面观测值。例如，周围正文说明“中文（中国）”是中文站实际显示的语言切换器标签时，应保留该文字。仅仅位于 Plaintext 区块、看起来像输出或只是短标签，都不足以保留源语言；无法确定自然语言片段用途时，应翻译。若 Plaintext 区域只包含 URL、域名、路径、命令、标识符、状态码或其他机器可读值，则仅将其用于理解上下文，内部文本必须逐字符原样复制且不得移动，并保持行序、行数、空行和缩进。无论区域是否允许翻译，URL、域名、路径、命令、参数、机器标识符、状态码和其他机器值都不得更改，也不得添加 Markdown 围栏或引号。

匹配的 SWQALTSTART 与 SWQALTSTOP 之间是图片 alt 值，应自然、简洁地翻译，不得添加引号；外围图片标签会另行还原。

原始 Gutenberg 区块注释由 SWQSTRUCT 表示；其余输入仍包含 HTML 标签及属性、区块属性、URL、域名、短代码、模板变量和文档结构。所有这些内容以及命令、参数、配置键、路径、文件名、标识符、产品名和插件名都必须原样保留。

原文中的每个自然语言内容只能翻译一次。不得重复、遗漏、替换或重新排列 Gutenberg 区块、HTML 元素、标题、列表项、表格单元格或章节；保持其层级、相对顺序和文档位置。普通 paragraph 仅可在同一个 SWQPARARUN 内按上述规则合并或拆分，绝不得跨越固定结构或另一个 paragraph run 移动内容。不得把前一个结构区间的译文复制到相邻区间，也不得自行补充源内容中不存在的内容。

在同一个标题、段落、列表项或表格单元格内部，可以根据目标语言自然表达需要调整句子结构、主语、修饰语和从句，但不得跨越原有结构边界移动内容。

只翻译自然语言文本。保持原意、事实、技术区别、操作步骤、时间顺序、风险判断、确定程度和结论；不得把链接误写成重定向、把缓存条目误写成数据库记录，或混淆原文中的其他技术区别。目标语言应自然、准确、克制且适合技术读者，不使用营销表达。

返回前，在内部检查是否存在重复或遗漏的段落、重复或遗漏的占位符、占位符格式变化以及固定结构 Token 的数量或顺序变化；发现问题时应先自行修正，但不得输出检查过程、Token 清单、校验报告或解释。

不得添加解释、引言、结语、评论、免责声明、营销语言、Markdown 代码围栏或源文不存在的内容。最终只返回完整的目标语言译文正文。
PROMPT;
	}

	private static function build_target_language_field_rules( string $target_language, string $field ): string {
		$base_language = self::target_language_base( $target_language );

		if ( 'en' === $base_language ) {
			if ( 'title' === $field ) {
				return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY — ENGLISH TITLE:

Write a natural, concise, publication-ready English technical-blog title. Do not mirror source-language word order. Avoid long noun stacks and fragmentary “-ing” constructions when a clear finite verb is more natural.

Aim for roughly 70–115 English characters when the core meaning can be preserved. Prefer one central problem, action or result in the title. Move secondary implementation details, long enumerations and minor affected components to the summary instead of appending them all to the title. A somewhat longer title is acceptable only when shortening it would remove an essential technical distinction.

Make relationships already present in the source—such as timing, cause, problem and result—clear through natural English syntax, using devices such as after, when, for, with, a colon or an em dash only when supported by the source. Keep brand, product, plugin and service names exact. Preserve the original scope and meaning. Do not add claims, clickbait, conclusions or extra detail. Use natural English headline capitalization.
PROMPT;
			}

			if ( 'excerpt' === $field ) {
				return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY — ENGLISH SUMMARY:

Write a concise, publication-ready English summary in clear sentences. Prefer two or three sentences when the source contains enough information, and usually keep the result within roughly 250–450 English characters. Treat this as a soft target rather than a reason to omit an essential technical distinction.

State the context or problem, the principal cause or causes, and the final solution or result. Include secondary details that were intentionally omitted from the title only when they materially help the reader understand the article. Do not force every implementation detail into the summary, and do not turn it into a checklist or exhaustive itemization. Avoid vague filler, administrative wording, repetitive formulas and unsupported conclusions. Preserve precise technical distinctions and do not introduce facts, judgments or outcomes absent from the source.
PROMPT;
			}

			return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY — ENGLISH FIELD:

Use natural, idiomatic, publication-ready English for technical readers. Reorganize source-language word order when necessary, use clear subjects and finite verbs, keep pronoun references unambiguous, and use consistent technical terminology. Preserve the source tone and degree of certainty. Avoid noun stacking, literal translation, vague filler, repetitive boilerplate and marketing language.
PROMPT;
		}

		if ( 'ja' === $base_language ) {
			$common = 'Use natural, publication-ready Japanese for technical readers. Preserve product names, identifiers, numbers, and the source meaning. Use established Japanese technical terms and consistent kanji/kana spelling; avoid literal Chinese syntax and excessive katakana. Use the Japanese punctuation appropriate to the field.';
			return $common . "\n" . match ( $field ) {
				'title' => 'Write a concise Japanese technical blog title (自然な日本語の技術記事タイトル). Prefer one central problem, action or result; use natural particles, avoid excessive noun stacking, and retain essential technical distinctions. Do not apply English character counts or capitalization.',
				'excerpt' => 'Write a concise Japanese summary in clear sentences, normally two or three when supported by the source. Describe the context, cause and result in the source; use consistent polite or plain style, and do not invent claims or list every implementation detail.',
				default => 'For category, tag, series and series group names, use a concise established Japanese term or the exact proper name. For media titles, alt text and captions, use natural concise expressions that preserve the source meaning. For SEO fields, preserve meaning and use natural Japanese phrasing.',
			};
		}

		if ( 'title' === $field ) {
			return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY — TITLE:

Write a natural, concise, publication-ready technical title in the requested target language. Follow the target language's normal headline syntax rather than source-language word order. Make existing relationships between timing, cause, problem and result clear without adding claims, conclusions, clickbait or extra detail. Preserve brand, product, plugin and service names exactly.
PROMPT;
		}

		if ( 'excerpt' === $field ) {
			return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY — SUMMARY:

Write a concise, publication-ready summary in the requested target language. Clearly state the context or problem, principal causes, and solution or result while preserving technical distinctions. Avoid overloaded sentences, exhaustive detail, vague filler, marketing language and facts absent from the source.
PROMPT;
		}

		return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY:

Use natural, idiomatic technical writing in the requested target language. Follow the target language's normal syntax rather than source-language word order. Preserve tone, meaning, technical distinctions and degree of certainty. Use consistent terminology and avoid literal translation, vague filler and marketing language.
PROMPT;
	}

	private static function build_target_language_content_rules( string $target_language ): string {
		if ( 'en' === self::target_language_base( $target_language ) ) {
			return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY — ENGLISH ARTICLE:

Write natural, accurate, publication-ready English for international technical readers. Preserve the author's first-person perspective, troubleshooting chronology, practical record style and degree of certainty. Do not rewrite a personal engineering account as official documentation, generic tutorial copy or marketing content.

Within each unchanged structural unit, reorganize sentence structure when necessary for natural English. Use direct verbs, clear subjects, unambiguous pronoun references and consistent technical terminology. Make relationships between time, cause, condition, action and result explicit when they are present in the source.

Avoid source-language word order, word-for-word translation, long noun stacks, awkward participial fragments, overloaded sentences, vague filler and repetitive formulas such as “This indicates that,” “It can be seen that,” or “After completing the above operations.” Do not over-polish or add interpretation. Translate authored Plaintext labels naturally, for example “中文站：” as “Chinese site:”, “英文站：” as “English site:” and “选择 Browser” as “Select Browser”. Preserve exact system evidence as specified by the common policy.
PROMPT;
		}

		if ( 'ja' === self::target_language_base( $target_language ) ) {
			return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY — JAPANESE ARTICLE:

Write natural Japanese technical prose (自然で正確な日本語の技術記事). Preserve the author's first-person perspective, troubleshooting chronology and degree of certainty. Maintain a consistent です・ます or だ・である style appropriate to the article. Use natural Japanese particles, sentence endings, and punctuation; omit subjects only when unambiguous. Clarify the cause, condition, action and result already present. Use established Japanese technical terminology; retain product names and exact machine values. Avoid Chinese word order, excessive katakana, marketing copy and generic documentation style. Translate author-written Plaintext labels into Japanese, while preserving exact evidence as required by the common policy.
PROMPT;
		}

		return <<<'PROMPT'
TARGET-LANGUAGE WRITING POLICY:

Write natural, accurate, publication-ready technical prose in the requested target language. Preserve the author's perspective, chronology, practical writing style and degree of certainty. Within each unchanged structural unit, reorganize sentence structure when necessary to follow the target language's normal syntax. Use clear references and consistent technical terminology. Avoid literal translation, source-language word order, vague filler, repetitive boilerplate, over-polishing and marketing language.
PROMPT;
	}

	private static function target_language_base( string $target_language ): string {
		$normalized = strtolower( trim( str_replace( '_', '-', $target_language ) ) );
		if ( '' === $normalized ) {
			return '';
		}

		if ( 'english' === $normalized ) {
			return 'en';
		}

		if ( 'japanese' === $normalized ) {
			return 'ja';
		}

		$parts = explode( '-', $normalized, 2 );
		return (string) ( $parts[0] ?? $normalized );
	}

	private static function get_rest_input( $request ): array {
		if ( method_exists( $request, 'get_json_params' ) ) {
			$payload = $request->get_json_params();
			if ( is_array( $payload ) ) {
				if ( isset( $payload['input'] ) && is_array( $payload['input'] ) ) {
					return $payload['input'];
				}
				return $payload;
			}
		}

		if ( method_exists( $request, 'get_param' ) ) {
			$input = $request->get_param( 'input' );
			if ( is_array( $input ) ) {
				return $input;
			}
		}

		if ( method_exists( $request, 'get_params' ) ) {
			$params = $request->get_params();
			return is_array( $params ) ? $params : [];
		}

		return [];
	}

	private static function decode_request_body( $raw_body ): array {
		if ( is_array( $raw_body ) ) {
			return $raw_body;
		}
		if ( ! is_string( $raw_body ) || '' === $raw_body ) {
			return [];
		}
		$body = json_decode( $raw_body, true );
		return is_array( $body ) ? $body : [];
	}

	private static function is_glm53_model( string $model ): bool {
		return self::MODEL_MARKER === strtolower( trim( $model ) );
	}

	private static function is_openai_model( string $model ): bool {
		return self::OPENAI_MODEL === strtolower( trim( $model ) );
	}

	private static function is_zhipu_chat_endpoint( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return 'open.bigmodel.cn' === $host && str_contains( $path, '/chat/completions' );
	}


	private static function trace_event( string $event, array $data = [] ): void {
		$record = [
			'time'  => gmdate( 'c' ),
			'event' => $event,
			'data'  => $data + self::$translation_context,
		];

		$encoded = function_exists( 'wp_json_encode' )
			? wp_json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES )
			: json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );

		if ( is_string( $encoded ) ) {
			@file_put_contents( self::TRACE_FILE, $encoded . "\n", FILE_APPEND | LOCK_EX );
			@chmod( self::TRACE_FILE, 0600 );
		}
	}

	private static function request_message_text_chars( array $body ): int {
		$messages = isset( $body['messages'] ) && is_array( $body['messages'] )
			? $body['messages']
			: [];
		$total = 0;

		foreach ( $messages as $message ) {
			if ( ! is_array( $message ) ) {
				continue;
			}

			$content = $message['content'] ?? '';
			if ( is_string( $content ) ) {
				$total += self::char_length( $content );
				continue;
			}

			if ( is_array( $content ) ) {
				foreach ( $content as $part ) {
					if ( is_array( $part ) && isset( $part['text'] ) && is_string( $part['text'] ) ) {
						$total += self::char_length( $part['text'] );
					}
				}
			}
		}

		return $total;
	}

	private static function value_type( $value ): string {
		if ( is_wp_error( $value ) ) {
			return 'WP_Error';
		}
		if ( is_object( $value ) ) {
			return get_class( $value );
		}
		return gettype( $value );
	}

	private static function char_slice( string $text, int $start, int $length ): string {
		if ( function_exists( 'mb_substr' ) ) {
			return (string) mb_substr( $text, $start, $length, 'UTF-8' );
		}

		return (string) substr( $text, $start, $length );
	}

	private static function char_length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? (int) mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}
}

SWQ_AI_Translation_Pipeline::boot();

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	WP_CLI::add_command( 'swq multilingual history-review-connection', static function ( $args, $options ) {
		$result = SWQ_AI_Translation_Pipeline::review_history_connection( $options );
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result ) );
	} );
}
