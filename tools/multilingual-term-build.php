<?php
/** Resumable operator command: wp eval-file tools/multilingual-term-build.php <private-dir> <plan|generate|repair|apply|recover|status|verify> <target> [seed.json|batch-limit]. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'SWQ_Multilingual_Relations' ) || ! class_exists( 'SWQ_AI_Translation_Pipeline' ) ) {
	throw new RuntimeException( 'Use WP-CLI with the formal translation and relation plugins.' );
}

final class SWQ_Term_Build_Command {
	private string $dir;
	private string $target;
	private array $manifest;
	private array $translations = [];
	private array $unresolved = [];
	private array $repairable = [];
	private array $repair_attempted = [];
	private array $results = [];
	private array $prepared_merges = [];
	private const SOURCE = 'zh';
	private const TAXONOMIES = [ 'category', 'series_group', 'series', 'post_tag' ];

	public function __construct( array $arguments ) {
		[ $dir, $mode, $target, $extra ] = array_pad( $arguments, 4, '' );
		$directory = realpath( $dir );
		if ( ! $directory || ! is_dir( $directory ) || ! is_writable( $directory ) || str_starts_with( $directory . '/', rtrim( ABSPATH, '/' ) . '/' ) || 0700 !== ( fileperms( $directory ) & 0777 ) ) {
			throw new RuntimeException( 'Provide an existing private mode-0700 directory outside the WordPress document root.' );
		}
		if ( ! preg_match( '/^[a-z0-9-]+$/D', $target ) || self::SOURCE === $target || ! in_array( $mode, [ 'plan', 'generate', 'repair', 'apply', 'recover', 'status', 'verify' ], true ) || ! current_user_can( 'manage_categories' ) ) {
			throw new RuntimeException( 'Invalid mode, target language or operator permissions.' );
		}
		$this->dir = $directory;
		$this->target = $target;
		$lock = fopen( $directory . '/job.lock', 'c+' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			throw new RuntimeException( 'This term build already has an active worker.' );
		}
		try {
			if ( 'plan' === $mode && ! is_file( $this->dir . '/manifest.json' ) ) {
				$this->plan( $extra );
			}
			$this->manifest = $this->read( 'manifest.json' );
			if ( $this->manifest['target'] !== $target || $this->manifest['source'] !== self::SOURCE ) { throw new RuntimeException( 'Manifest identity mismatch.' ); }
			$this->load_progress();
			if ( 'generate' === $mode ) { $this->generate( max( 1, (int) ( $extra ?: 8 ) ) ); }
			if ( 'repair' === $mode ) { $this->repair(); }
			if ( 'apply' === $mode ) { $this->apply( max( 1, (int) ( $extra ?: 100 ) ) ); }
			if ( 'recover' === $mode ) { $this->apply( max( 1, (int) ( $extra ?: 100 ) ), true ); }
			if ( 'verify' === $mode ) { $this->verify(); }
			$this->status();
		} finally {
			fclose( $lock );
		}
	}

	private function read( string $file ): array {
		return json_decode( file_get_contents( $this->dir . '/' . $file ), true, 512, JSON_THROW_ON_ERROR );
	}

	private function write( string $file, array $data ): void {
		$path = $this->dir . '/' . $file;
		$temp = $path . '.tmp';
		$handle = fopen( $temp, 'wb' );
		if ( ! $handle ) { throw new RuntimeException( 'Could not open durable job file.' ); }
		chmod( $temp, 0600 );
		$text = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
		if ( ! is_string( $text ) || fwrite( $handle, $text ) !== strlen( $text ) || ! fflush( $handle ) || ! fsync( $handle ) ) { throw new RuntimeException( 'Could not persist job file.' ); }
		fclose( $handle );
		if ( ! rename( $temp, $path ) ) { throw new RuntimeException( 'Could not finalize durable job file.' ); }
	}

	private function event( array $event ): void {
		$event['time'] = gmdate( 'c' );
		$handle = fopen( $this->dir . '/events.jsonl', 'ab' );
		if ( ! $handle ) { throw new RuntimeException( 'Could not open event journal.' ); }
		chmod( $this->dir . '/events.jsonl', 0600 );
		$line = wp_json_encode( $event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n";
		if ( fwrite( $handle, $line ) !== strlen( $line ) || ! fflush( $handle ) || ! fsync( $handle ) ) { throw new RuntimeException( 'Could not persist event.' ); }
		fclose( $handle );
	}

	private function plan( string $seed_path ): void {
		$terms = [];
		foreach ( self::TAXONOMIES as $taxonomy ) {
			$found = get_terms( [ 'taxonomy' => $taxonomy, 'lang' => self::SOURCE, 'hide_empty' => false, 'orderby' => 'id', 'order' => 'ASC', 'cache_results' => false ] );
			if ( is_wp_error( $found ) ) { throw new RuntimeException( 'Could not inventory ' . $taxonomy ); }
			foreach ( $found as $term ) {
				$id = (int) $term->term_id;
				$terms[$id] = [ 'id' => $id, 'taxonomy' => $taxonomy, 'name' => $term->name, 'description' => $term->description, 'parent' => (int) $term->parent ];
			}
		}
		$ordered = [];
		$visit = function ( int $id, array $ancestors = [] ) use ( &$visit, &$ordered, $terms ) {
			if ( isset( $ordered[$id] ) ) { return; }
			if ( ! isset( $terms[$id] ) || isset( $ancestors[$id] ) ) { throw new RuntimeException( 'Missing or circular taxonomy parent ' . $id ); }
			$ancestors[$id] = true;
			if ( $terms[$id]['parent'] ) { $visit( $terms[$id]['parent'], $ancestors ); }
			$ordered[$id] = $terms[$id];
		};
		foreach ( array_keys( $terms ) as $id ) { $visit( $id ); }
		$seeds = [];
		if ( $seed_path ) {
			$reviewed = json_decode( file_get_contents( $seed_path ), true, 512, JSON_THROW_ON_ERROR );
			foreach ( $reviewed as $id => $seed ) {
				$source = $ordered[$id] ?? null;
				if ( ! $source || $source['taxonomy'] !== $seed['taxonomy'] || $source['name'] !== $seed['source_name'] || $source['description'] !== $seed['source_description'] ) { throw new RuntimeException( 'Reviewed source taxonomy identity differs: ' . (int) $id ); }
				$seeds[$id . ':name'] = $seed['name'];
				if ( '' !== trim( $source['description'] ) && '' !== trim( $seed['description'] ) ) { $seeds[$id . ':description'] = $seed['description']; }
			}
		}
		$this->write( 'manifest.json', [ 'source' => self::SOURCE, 'target' => $this->target, 'model' => 'gpt-6.2-sol', 'created' => gmdate( 'c' ), 'terms' => $ordered, 'reviewed' => $seeds ] );
	}

	private function load_progress(): void {
		$this->translations = $this->manifest['reviewed'];
		foreach ( glob( $this->dir . '/request-*.json' ) as $path ) {
			$receipt = $this->read( basename( $path ) );
			if ( 'repair' === ( $receipt['kind'] ?? '' ) ) {
				$this->repair_attempted += array_fill_keys( $receipt['units'], true );
			}
			if ( 'returned' === $receipt['state'] ) {
				$this->translations += $receipt['translations'];
				$this->unresolved += $receipt['errors'];
				$this->repairable += $receipt['errors'];
			} else {
				foreach ( $receipt['units'] as $id ) { $this->unresolved[$id] = $receipt['state'] === 'sent' ? 'unknown_request_outcome' : $receipt['error']; }
			}
		}
		$this->unresolved = array_diff_key( $this->unresolved, $this->translations );
		$this->repairable = array_diff_key( $this->repairable, $this->translations, $this->repair_attempted );
		$events = $this->dir . '/events.jsonl';
		if ( is_file( $events ) ) {
			foreach ( file( $events, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
				$event = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
				if ( 'term' === $event['event'] ) { $this->results[$event['source']] = $event; }
				if ( 'merge_prepared' === $event['event'] ) { $this->prepared_merges[$event['plan']['id']] = true; }
			}
		}
	}

	/** Validate the original identities and existing translation groups before choosing paid inputs. */
	private function inspect( array $source ) {
		$canonical = SWQ_Multilingual_Relations::canonical_term( $source['id'] );
		$term = get_term( $canonical, $source['taxonomy'] );
		if ( ! $term instanceof WP_Term || pll_get_term_language( $canonical ) !== self::SOURCE ) { return new WP_Error( 'invalid_source', 'Missing source or language.' ); }
		if ( $canonical === $source['id'] && ( $term->name !== $source['name'] || $term->description !== $source['description'] || (int) $term->parent !== $source['parent'] ) ) { return new WP_Error( 'changed_source', 'The source changed after planning.' ); }
		$group = SWQ_Multilingual_Relations::group( 'term', $canonical );
		if ( is_wp_error( $group ) ) { return $group; }
		return [ 'canonical' => $canonical, 'target' => (int) ( $group[$this->target] ?? 0 ), 'term' => $term ];
	}

	private function generate( int $max_batches ): void {
		$units = [];
		$batches = 0;
		foreach ( $this->manifest['terms'] as $source ) {
			$id = $source['id'];
			// Never pay for a completed target or for an identity already merged by this job.
			if ( isset( $this->results[$id] ) ) { continue; }
			$missing = false;
			foreach ( [ 'name', 'description' ] as $field ) {
				$key = $id . ':' . $field;
				$missing = $missing || ( '' !== trim( $source[$field] ) && ! isset( $this->translations[$key] ) && ! isset( $this->unresolved[$key] ) );
			}
			if ( ! $missing ) { continue; }
			$state = $this->inspect( $source );
			if ( is_wp_error( $state ) ) {
				$this->results[$id] = [ 'event' => 'term', 'source' => $id, 'status' => 'failed', 'error' => $state->get_error_code() ];
				$this->event( $this->results[$id] );continue;
			}
			if ( $state['target'] ) { continue; }
			foreach ( [ 'name', 'description' ] as $field ) {
				$key = $id . ':' . $field;
				if ( '' === trim( $source[$field] ) || isset( $this->translations[$key] ) || isset( $this->unresolved[$key] ) ) { continue; }
				$units[] = [ 'id' => $key, 'text' => $source[$field], 'field' => $field ];
				if ( count( $units ) >= 256 ) {
					$this->request( $units );$units = [];
					if ( ++$batches >= $max_batches ) { return; }
				}
			}
		}
		if ( $units ) { $this->request( $units ); }
	}

	/** One explicit recovery attempt for returned, invalid fields; never replay unknown billing outcomes. */
	private function repair(): void {
		$units = [];
		foreach ( $this->repairable as $key => $error ) {
			[ $id, $field ] = explode( ':', $key, 2 );
			$source = $this->manifest['terms'][(int) $id] ?? null;
			if ( ! $source || ! in_array( $field, [ 'name', 'description' ], true ) ) { continue; }
			$state = $this->inspect( $source );
			if ( is_wp_error( $state ) || $state['target'] ) { continue; }
			$units[] = [ 'id' => $key, 'text' => $source[$field], 'field' => $field ];
			if ( count( $units ) >= 256 ) { $this->request( $units, 'repair' ); $units = []; }
		}
		if ( $units ) { $this->request( $units, 'repair' ); }
	}

	private function request( array $units, string $kind = 'generate' ): void {
		$identity = hash( 'sha256', wp_json_encode( $units ) . ( 'repair' === $kind ? ':repair' : '' ) );
		$file = 'request-' . $identity . '.json';
		if ( is_file( $this->dir . '/' . $file ) ) { throw new RuntimeException( 'Refusing to repeat a recorded request identity.' ); }
		$receipt = [ 'state' => 'sent', 'kind' => $kind, 'units' => array_column( $units, 'id' ), 'model' => 'gpt-6.2-sol', 'reasoning' => 'xhigh', 'started' => gmdate( 'c' ) ];
		$this->write( $file, $receipt );
		try {
			$result = SWQ_AI_Translation_Pipeline::translate_term_units( $units, $this->target, self::SOURCE, [ 'model_slug' => 'gpt-6.2-sol' ] );
		} catch ( Throwable $error ) {
			$result = new WP_Error( 'term_batch_transport_exception', 'Model call failed; billing outcome may be unknown.' );
		}
		$receipt['finished'] = gmdate( 'c' );
		if ( is_wp_error( $result ) ) {
			$receipt['state'] = 'failed';$receipt['error'] = $result->get_error_code();$this->write( $file, $receipt );
			throw new RuntimeException( 'Paid request stopped with recorded failure: ' . $receipt['error'] . '. Resume skips this request; review unresolved identities.' );
		}
		$receipt['state'] = 'returned';$receipt += $result;
		$this->write( $file, $receipt );
		$this->translations += $result['translations'];$this->unresolved += $result['errors'];
		$this->unresolved = array_diff_key( $this->unresolved, $this->translations );
		WP_CLI::line( 'Translated batch: ' . count( $result['translations'] ) . ' valid fields, ' . count( $result['errors'] ) . ' unresolved.' );
	}

	private function apply( int $limit, bool $recover = false ): void {
		if ( ! in_array( $this->target, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ) { throw new RuntimeException( 'Register the target language before applying names.' ); }
		$pending = get_option( 'swq_ml_pending_tag_merge' );
		if ( $pending ) {
			if ( ! is_array( $pending ) || $pending['target'] !== $this->target || ! isset( $this->prepared_merges[$pending['id']] ) ) { throw new RuntimeException( 'An unrelated or unverified pending merge requires review.' ); }
			$result = SWQ_Multilingual_Relations::resume_merge( $pending['id'] );
			if ( is_wp_error( $result ) ) { throw new RuntimeException( 'Pending merge could not resume: ' . $result->get_error_code() ); }
			$this->event( [ 'event' => 'merge_resumed', 'plan' => $result ] );
		}
		$block_model = static fn() => new WP_Error( 'unprepared_taxonomy_field', 'This apply phase may only consume already verified translations.' );
		$block_http = static fn() => new WP_Error( 'prepared_term_apply_no_http', 'Prepared terminology apply does not generate translations or call external services.' );
		$merge_prepare = function ( $plan ) { $this->event( [ 'event' => 'merge_prepared', 'plan' => $plan ] ); };
		$merge_complete = function ( $plan ) { $this->event( [ 'event' => 'merge_completed', 'plan' => $plan ] ); };
		add_filter( 'swq_ml_term_translation', $block_model, PHP_INT_MAX );
		add_filter( 'pre_http_request', $block_http, PHP_INT_MAX );
		add_action( 'swq_multilingual_tag_merge_prepared', $merge_prepare );
		add_action( 'swq_multilingual_tag_merge_completed', $merge_complete );
		$processed = 0;
		try {
			foreach ( $this->manifest['terms'] as $source ) {
				$id = $source['id'];
				$previous = $this->results[$id]['status'] ?? null;
				if ( 'success' === $previous || ( 'failed' === $previous && ! $recover ) || ( null === $previous && $recover ) ) { continue; }
				$state = $this->inspect( $source );
				if ( is_wp_error( $state ) ) { $this->record_term( $id, $state );continue; }
				if ( ! $state['target'] && ( ! isset( $this->translations[$id . ':name'] ) || ( '' !== trim( $source['description'] ) && ! isset( $this->translations[$id . ':description'] ) ) ) ) { continue; }
				$name = $this->translations[$id . ':name'] ?? null;
				$description = $this->translations[$id . ':description'] ?? null;
				$result = SWQ_Multilingual_Relations::resolve_term( $state['canonical'], $this->target, self::SOURCE, $name, $description );
				$this->record_term( $id, $result, $state['canonical'], (bool) $state['target'] );
				if ( get_option( 'swq_ml_pending_tag_merge' ) ) { throw new RuntimeException( 'Merge journal is pending; safe recovery required.' ); }
				if ( ++$processed >= $limit ) { return; }
			}
		} finally {
			remove_filter( 'swq_ml_term_translation', $block_model, PHP_INT_MAX );
			remove_filter( 'pre_http_request', $block_http, PHP_INT_MAX );
			remove_action( 'swq_multilingual_tag_merge_prepared', $merge_prepare );
			remove_action( 'swq_multilingual_tag_merge_completed', $merge_complete );
		}
	}

	private function record_term( int $id, $result, int $canonical = 0, bool $reused = false ): void {
		$entry = [ 'event' => 'term', 'source' => $id, 'status' => is_wp_error( $result ) ? 'failed' : 'success', 'canonical' => SWQ_Multilingual_Relations::canonical_term( $canonical ?: $id ), 'target' => is_wp_error( $result ) ? 0 : (int) $result, 'reused' => $reused, 'error' => is_wp_error( $result ) ? $result->get_error_code() : null ];
		$this->event( $entry );$this->results[$id] = $entry;
	}

	private function status(): void {
		$counts = [];
		foreach ( $this->manifest['terms'] as $term ) {
			$tax = $term['taxonomy'];$counts[$tax] = $counts[$tax] ?? [ 'initial' => 0, 'successful' => 0, 'failed' => 0, 'pending' => 0 ];++$counts[$tax]['initial'];
			$status = $this->results[$term['id']]['status'] ?? 'pending';
			++$counts[$tax][ 'success' === $status ? 'successful' : $status ];
		}
		$summary = [ 'counts' => $counts, 'reviewed_fields' => count( $this->manifest['reviewed'] ), 'translated_fields' => count( $this->translations ), 'unresolved_fields' => count( $this->unresolved ), 'request_receipts' => count( glob( $this->dir . '/request-*.json' ) ?: [] ) ];
		$this->write( 'status.json', $summary );WP_CLI::line( wp_json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}

	private function verify(): void {
		$covered = [];
		$covered_sources = [];
		$targets = [];
		$errors = [];
		foreach ( $this->manifest['terms'] as $source ) {
			$state = $this->inspect( $source );
			$id = $source['id'];
			$taxonomy = $source['taxonomy'];
			$target = ! is_wp_error( $state ) && $state['target'] ? get_term( $state['target'], $taxonomy ) : null;
			$parent = $source['parent'] ? (int) pll_get_term( $source['parent'], $this->target ) : 0;
			if ( ! $target instanceof WP_Term || pll_get_term_language( $target->term_id ) !== $this->target || (int) $target->parent !== $parent || ( $source['parent'] && ! $parent ) || ( isset( $this->results[$id] ) && 'failed' === $this->results[$id]['status'] ) ) {
				$errors[$id] = is_wp_error( $state ) ? $state->get_error_code() : ( $this->results[$id]['error'] ?? 'missing_or_invalid_target' );
				continue;
			}
			$expected_name = $this->translations[$id . ':name'] ?? null;
			if ( null !== $expected_name && SWQ_Multilingual_Relations::stored_name( $expected_name, $taxonomy ) !== $target->name ) {
				$errors[$id] = 'formal_target_name_mismatch';
				continue;
			}
			if ( 'series' === $taxonomy && ! $this->verify_series_groups( $state['canonical'], $target->term_id ) ) {
				$errors[$id] = 'series_group_mapping_invalid';
				continue;
			}
			$covered[$taxonomy] = ( $covered[$taxonomy] ?? 0 ) + 1;
			$covered_sources[$taxonomy][$state['canonical']] = true;
			$targets[$taxonomy][$target->term_id] = true;
		}
		$current = [];
		$extra_sources = [];
		foreach ( self::TAXONOMIES as $taxonomy ) {
			$ids = get_terms( [ 'taxonomy' => $taxonomy, 'lang' => self::SOURCE, 'hide_empty' => false, 'fields' => 'ids', 'cache_results' => false ] );
			$target_ids = get_terms( [ 'taxonomy' => $taxonomy, 'lang' => $this->target, 'hide_empty' => false, 'fields' => 'ids', 'cache_results' => false ] );
			if ( is_wp_error( $ids ) || is_wp_error( $target_ids ) ) { throw new RuntimeException( 'Final inventory failed: ' . $taxonomy ); }
			$uncovered = array_values( array_diff( $ids, array_keys( $covered_sources[$taxonomy] ?? [] ) ) );
			$current[$taxonomy] = [ 'source' => count( $ids ), 'covered' => count( $ids ) - count( $uncovered ), 'target' => count( $target_ids ), 'unmapped_target_ids' => array_values( array_diff( $target_ids, array_keys( $targets[$taxonomy] ?? [] ) ) ) ];
			if ( $uncovered ) { $extra_sources[$taxonomy] = $uncovered; }
		}
		$summary = [ 'covered_initial_ids' => $covered, 'unique_targets' => array_map( 'count', $targets ), 'current_coverage' => $current, 'uncovered_current_source_ids' => $extra_sources, 'errors' => $errors ];
		$this->write( 'verification.json', $summary );WP_CLI::line( wp_json_encode( $summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE ) );
	}

	private function verify_series_groups( int $source, int $target ): bool {
		$source_post = orgseries_group_id( $source, false );
		if ( ! $source_post ) { return true; }
		$args = [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ];
		$source_terms = wp_get_object_terms( $source_post, 'series_group', $args );
		if ( is_wp_error( $source_terms ) ) { return false; }
		if ( ! $source_terms ) { return true; }
		$target_post = orgseries_group_id( $target, false );
		if ( ! $target_post ) { return false; }
		$actual = wp_get_object_terms( $target_post, 'series_group', $args );
		return ! is_wp_error( $actual ) && ! array_diff( array_map( fn( $id ) => pll_get_term( $id, $this->target ), $source_terms ), $actual );
	}
}
try { new SWQ_Term_Build_Command( $args ); } catch ( Throwable $error ) { WP_CLI::error( $error->getMessage() ); }
