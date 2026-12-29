<?php
/** Explicit CLI operation on a marked local WordPress fixture. No save hooks at rest. */
declare( strict_types=1 );

if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }

final class SWQ_Internal_Link_Repair {
	private static int $saving = 0;

	/** Synchronous edit listeners can distinguish this save (including restore) from an editor. */
	public static function saving( int $id ): bool {
		return $id > 0 && $id === self::$saving;
	}

	private static function check( bool $ok, string $error ): void {
		if ( ! $ok ) { throw new RuntimeException( $error ); }
	}

	public static function require_fixture( string $dir ): void {
		global $wpdb;
		$root = realpath( ABSPATH );
		$tmp = realpath( __DIR__ . '/../tmp' );
		foreach ( [ $root, realpath( $dir ) ] as $path ) {
			self::check( $path && ( str_starts_with( $path, '/tmp/' ) || ( $tmp && str_starts_with( $path, "$tmp/" ) ) ), 'fixture_path' );
		}
		self::check( is_file( "$root/.swq-p0-test-fixture" ) && 'local' === wp_get_environment_type()
			&& WP_HTTP_BLOCK_EXTERNAL && DISABLE_WP_CRON && 'swq_links' === DB_NAME && str_starts_with( DB_HOST, 'localhost:/' )
			&& '1' === (string) $wpdb->get_var( 'SELECT @@skip_networking' ) && ! wp_using_ext_object_cache(), 'fixture_required' );
		self::check( current_user_can( 'manage_options' ) && current_user_can( 'unfiltered_html' ), 'actor' );
		$engines = $wpdb->get_col( "SELECT DISTINCT ENGINE FROM information_schema.tables WHERE table_schema=DATABASE() AND table_type='BASE TABLE'" );
		self::check( [ 'InnoDB' ] === $engines && ! $wpdb->last_error, 'transactional_tables_required' );
		$sync = array_intersect( (array) PLL()->options['sync'], [ 'post_parent','comment_status','ping_status','menu_order' ] );
		self::check( ! $sync, 'unsupported_peer_sync' );
	}

	/** All paths and content remain private. Approval binds the exact bytes read here. */
	public static function run( string $mode, string $file, string $approval, array $scope = [], ?callable $prepare = null ): array {
		$dir = dirname( $file );
		self::require_fixture( $dir );
		self::check( ! self::$saving && ! is_link( $file ) && is_file( $file ), 'plan_file' );
		self::check( in_array( $mode, [ 'apply', 'restore' ], true ) && ! array_diff( array_keys( $scope ), [ 'lang','post' ] ), 'arguments' );
		$json = file_get_contents( $file );
		self::check( is_string( $json ) && hash_equals( hash( 'sha256', $json ), $approval ), 'approval' );
		$plans = json_decode( $json, true, 512, JSON_THROW_ON_ERROR );
		if ( ! class_exists( 'SWQ_Internal_Links', false ) ) { require_once dirname( __DIR__ ) . '/swq-internal-links/resolution.php'; }
		$backup = "$dir/backup-$approval";
		if ( 'apply' === $mode && ! file_exists( $backup ) ) { mkdir( $backup, 0700 ); }
		self::check( is_dir( $backup ) && ! is_link( $backup ) && 0 === ( fileperms( $backup ) & 0077 ), 'private_backup' );
		$results = [];
		foreach ( $plans as $id => $plan ) {
			self::check( is_int( $id ) && $id > 0 && $id === $plan['id'], 'article_id' );
			if ( isset( $scope['post'] ) && ! in_array( (string) $id, explode( ',', $scope['post'] ), true ) ) { continue; }
			if ( isset( $scope['lang'] ) && ! in_array( $plan['language'], explode( ',', $scope['lang'] ), true ) ) { continue; }
			try {
				$status = SWQ_Multilingual_Relations::locked( static fn() => self::one( $plan, "$backup/$id", $mode, $prepare ) );
				self::check( ! is_wp_error( $status ), 'relation_lock' );
				$results[$id] = $status;
				echo "$id $status\n";
			} catch ( Throwable $e ) {
				throw new RuntimeException( "Stopped at $id: " . $e->getMessage(), 0, $e );
			}
		}
		self::check( (bool) $results, 'empty_scope' );
		return $results;
	}

	private static function current( array $plan, string $source, string $html ): array {
		$id = $plan['id'];
		$lang = $plan['language'];
		$a = SWQ_Link_Reader::read( $source );
		$b = SWQ_Link_Reader::read( $html );
		$core = SWQ_Internal_Links::live( $a, $b, $id );
		$rows = $lang === pll_default_language() ? [] : $core->compare( $id, $lang, $a, $b );
		return $core->plan( $id, $lang, $source, $html, $rows );
	}

	/** Reload WordPress fields under a row lock. Never update a post with SQL. */
	private static function read( int $id ): array {
		global $wpdb;
		$post = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $wpdb->posts WHERE ID=%d FOR UPDATE", $id ), ARRAY_A );
		self::check( $post && 'post' === $post['post_type'] && 'publish' === $post['post_status'] && '' === $post['post_password'], 'public_post' );
		$body = $post['post_content'];
		unset( $post['post_content'], $post['post_modified'], $post['post_modified_gmt'] );
		$terms = $wpdb->get_results( $wpdb->prepare( "SELECT term_taxonomy_id,term_order FROM $wpdb->term_relationships WHERE object_id=%d ORDER BY term_taxonomy_id FOR UPDATE", $id ), ARRAY_A );
		self::check( ! $wpdb->last_error, 'taxonomy_read' );
		$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key,meta_value FROM $wpdb->postmeta WHERE post_id=%d ORDER BY meta_id FOR UPDATE", $id ), ARRAY_A );
		self::check( ! $wpdb->last_error, 'metadata_read' );
		return [ $body, [ $post, $terms, $meta ] ];
	}

	private static function one( array $plan, string $path, string $mode, ?callable $prepare ): string {
		global $wpdb;
		$id = $plan['id'];
		$src = $plan['source'];
		$restore = 'restore' === $mode;
		$raw = $plan['original'] ?? $plan['before'];
		unset( $plan['original'] );
		self::check( $raw !== $plan['after'] && ! is_link( $path ) && current_user_can( 'edit_post', $id ), 'invalid_operation' );
		// Also protect ordinary reads by the Polylang API until the save finishes.
		self::check( false !== $wpdb->query( 'SET TRANSACTION ISOLATION LEVEL SERIALIZABLE' )
			&& false !== $wpdb->query( 'START TRANSACTION' ), 'transaction' );
		try {
			wp_cache_delete( $id, 'posts' );
			[ $body, $state ] = self::read( $id );
			$sha = hash( 'sha256', $body );
			self::check( $sha === $raw || $sha === $plan['after'], 'content_changed' );
			if ( $restore && $sha === $raw ) { $wpdb->query( 'ROLLBACK' ); return 'already_original'; }
			$original = $sha === $raw ? $body : ( is_file( $path ) ? file_get_contents( $path ) : false );
			self::check( is_string( $original ) && hash( 'sha256', $original ) === $raw, 'backup_mismatch' );
			$group = $plan['group'];
			if ( $sha === $plan['after'] ) {
				// No new proposal on replay or undo. A later translation can extend either
				// group, and a referenced post need no longer be public to undo this edit.
				$current = SWQ_Internal_Links::live( [], [], $id );
				$group = $current->group( $id );
				self::check( ! array_diff_assoc( $plan['group'], $group )
					&& $current->source_id( $id, $plan['language'] ) === $src
					&& $current->url( $id ) === $plan['url'], 'article_identity' );
				$refs = [];
				foreach ( $plan['changes'] as $change ) {
					$ref = $change['ref'];
					$map = $refs[$ref] ??= SWQ_Multilingual_Relations::group( 'post', $ref );
					self::check( is_array( $map ) && 'post' === get_post_type( $ref ) && ( $map[pll_default_language()] ?? null ) === $ref
						&& ( $map[$plan['language']] ?? null ) === $change['target'], 'reference_identity' );
				}
				if ( ! $restore ) { $wpdb->query( 'ROLLBACK' ); return 'already_applied'; }
				$wanted = $original;
			} else {
				$source = $src === $id ? $original : self::read( $src )[0];
				$html = $prepare ? $prepare( $id, $original ) : $original;
				if ( $prepare ) { $source = $prepare( $src, $source ); }
				self::check( hash( 'sha256', $source ) === $plan['source_sha'] && hash( 'sha256', $html ) === $plan['before'], 'input_changed' );
				[ $fresh, $wanted ] = self::current( $plan, $source, $html );
				self::check( $fresh === $plan, 'proposal_changed' );
			}
			if ( ! $restore && ! file_exists( $path ) ) {
				$f = fopen( $path, 'xb' );
				self::check( (bool) $f, 'backup_open' );
				try { self::check( fwrite( $f, $body ) === strlen( $body ) && fsync( $f ), 'backup_write' ); }
				finally { fclose( $f ); }
			}
			self::check( is_file( $path ) && file_get_contents( $path ) === $original, 'backup_mismatch' );
			self::save( $id, $wanted );
			[ $actual, $after ] = self::read( $id );
			self::check( $actual === $wanted && $after === $state, $actual !== $wanted ? 'readback' : 'metadata_changed' );
			self::check( get_post_field( 'post_content', $id, 'raw' ) === $wanted
				&& SWQ_Multilingual_Relations::group( 'post', $id ) === $group && get_permalink( $id ) === $plan['url'], 'post_save_identity' );
			self::check( false !== $wpdb->query( 'COMMIT' ), 'commit' );
			return $restore ? 'restored' : 'applied';
		} catch ( Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			clean_post_cache( $id );
			throw $e;
		}
	}

	/** P6 term/date isolation plus the pipeline's exact-body filter, scoped to one validated update. */
	private static function save( int $id, string $body ): void {
		$protect = static fn( $keys, $sync, $from ) => $sync && (int) $from === $id ? [] : $keys;
		$exact = static function ( $data, $post, $raw ) use ( $id, $body ) {
			if ( (int) ( $post['ID'] ?? 0 ) === $id && wp_unslash( $raw['post_content'] ) === $body ) {
				$data['post_content'] = wp_slash( $body );
			}
			return $data;
		};
		self::$saving = $id;
		add_filter( 'pll_copy_taxonomies', $protect, PHP_INT_MAX, 3 );
		add_filter( 'pll_copy_post_metas', $protect, PHP_INT_MAX, 3 );
		add_filter( 'wp_insert_post_data', $exact, PHP_INT_MAX, 3 );
		try {
			$updated = SWQ_Multilingual_Relations::run_without_date_sync( static fn() =>
				wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => $body ] ), true ) );
			self::check( $updated === $id, 'save_failed' );
		} finally {
			remove_filter( 'wp_insert_post_data', $exact, PHP_INT_MAX );
			remove_filter( 'pll_copy_post_metas', $protect, PHP_INT_MAX );
			remove_filter( 'pll_copy_taxonomies', $protect, PHP_INT_MAX );
			self::$saving = 0;
		}
	}
}

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'swq link-repair', static function ( $args, $options ) {
		if ( 3 !== count( $args ) ) { WP_CLI::error( 'Expected apply|restore PLAN SHA256 [--post=ID] [--lang=LANG]' ); }
		try { SWQ_Internal_Link_Repair::run( $args[0], $args[1], $args[2], $options ); }
		catch ( Throwable $e ) { WP_CLI::error( $e->getMessage() ); }
	} );
}
