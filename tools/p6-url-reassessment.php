<?php
/** Read-only reassessment of the original frozen P6 inventory using the actual
 * shared candidate in a local WordPress installation. JSONL is written to stdout.
 * No source article, candidate manifest, or database record is changed here. */
if ( PHP_SAPI !== 'cli' || $argc !== 3 ) { throw new RuntimeException( 'Use a local fixture and frozen audit directory.' ); }
$fixture = realpath( $argv[1] );
$audit = realpath( $argv[2] );
$tmp = realpath( __DIR__ . '/../tmp' );
if ( ! $fixture || ! $audit || ! str_starts_with( $fixture, $tmp . '/' ) || ! str_starts_with( $audit, $tmp . '/' ) || ! is_file( $fixture . '/.swq-p0-test-fixture' ) ) { throw new RuntimeException( 'Only a disposable fixture and private local inventory are accepted.' ); }
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/'; $_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => static fn() => new WP_Error( 'offline_audit' ), 'accepted_args' => 0 ];
require $fixture . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! WP_HTTP_BLOCK_EXTERNAL ) { throw new RuntimeException( 'Refusing non-isolated WordPress.' ); }
$invoke = static fn( string $method, ...$args ) => ( new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, $method ) )->invoke( null, ...$args );
function p6_rows( string $filename ): Generator {
	$file = fopen( $filename, 'rb' );
	while ( false !== ( $line = fgets( $file ) ) ) { yield json_decode( $line, true, 512, JSON_THROW_ON_ERROR ); }
	fclose( $file );
}
function p6_url_map( array $protection ): array {
	return array_filter( $protection['map'], static fn( string $key ): bool => str_starts_with( $key, 'SWQURL' ), ARRAY_FILTER_USE_KEY );
}
$risks = [];
foreach ( p6_rows( $audit . '/risk-inventory.jsonl' ) as $row ) { $risks[$row['ID']] = $row; }
$editor = [];
foreach ( p6_rows( $audit . '/editor-validation-requests.jsonl' ) as $row ) { $editor[$row['ID']][$row['block_index']] = $row['before']; }
$count = 0;
foreach ( p6_rows( $audit . '/source-snapshot.jsonl' ) as $source ) {
	if ( 'article' !== $source['kind'] ) { continue; }
	$id = $source['ID']; $body = $source['post_content']; $old = $risks[$id] ?? [ 'risks' => [] ];
	if ( hash( 'sha256', $body ) !== $source['body_sha256'] || ( isset( $risks[$id] ) && ( $old['body_sha256'] !== $source['body_sha256'] || $old['source_identity'] !== $source['source_identity'] ) ) ) { throw new RuntimeException( 'Frozen identity mismatch: ' . $id ); }
	$protected = $invoke( 'protect_content', $body, false, 'ja' );
	$status = is_wp_error( $protected ) ? $protected->get_error_code() : 'pass';
	$maps = is_wp_error( $protected ) ? [] : p6_url_map( $protected );
	$roundtrip = ! is_wp_error( $protected ) && ! is_wp_error( $invoke( 'restore_checked_urls', $protected['payload'], $protected['map'] ) );
	$issues = is_wp_error( $protected ) ? ( $protected->get_error_data()['url_issues'] ?? [] ) : [];
	$fields = [];
	foreach ( [ 'post_title', 'post_excerpt' ] as $field ) {
		$field_map = [];
		$field_method = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'protect_urls' );
		$checked = $field_method->invokeArgs( null, [ $source[$field], &$field_map ] );
		if ( is_wp_error( $checked ) ) { $fields[$field] = $checked->get_error_code(); }
	}
	$blocks = []; $starts = [];
	$flatten = static function ( array $items ) use ( &$flatten, &$blocks ): void {
		foreach ( $items as $block ) { if ( null !== $block['blockName'] ) { $blocks[] = $block; } $flatten( $block['innerBlocks'] ); }
	};
	if ( $old['risks'] ) {
		$flatten( parse_blocks( $body ) );
		$processor = new WP_Block_Processor( $body );
		$index = 0;
		while ( $processor->next_token() ) {
			if ( $processor->is_html() || WP_Block_Processor::CLOSER === $processor->get_delimiter_type() ) { continue; }
			$span = $processor->get_span();
			$starts[++$index] = [ 'block' => $span->start, 'inner' => $span->start + $span->length ];
		}
	}
	$block_protection = []; $results = [];
	foreach ( $old['risks'] as $risk ) {
		$location = $risk['block_index']; $type = $risk['type']; $class = $risk['class'];
		$raw = substr( $body, $risk['offset'], $risk['length'] );
		$disposition = 'review_retained';
		if ( 'complete_unprotected_code' === $type ) { $disposition = 'source_code_fix_retained'; }
		elseif ( 'existing_protection_failure' === $type ) { $disposition = 'source_collision_retained'; }
		elseif ( 'code_boundary_review' !== $type && $location > 0 && isset( $blocks[$location - 1] ) ) {
			$has_editor_block = isset( $editor[$id][$location] );
			$block = $has_editor_block ? $editor[$id][$location] : $blocks[$location - 1]['innerHTML'];
			$start = $starts[$location][$has_editor_block ? 'block' : 'inner'] ?? -1;
			if ( ! isset( $block_protection[$location] ) ) { $block_protection[$location] = $invoke( 'protect_content', $block, false, 'ja' ); }
			$local = $block_protection[$location];
			if ( ! is_wp_error( $local ) && '' !== $raw && $start >= 0 && substr( $body, $start, strlen( $block ) ) === $block ) {
				$local_map = p6_url_map( $local );
				// Compare each exact original occurrence, not a prefix or a matching
				// domain. Repeated identical URLs confined to one block must all be
				// represented by independent immutable tokens.
				$entries = array_filter( $invoke( 'url_inventory', $block )['urls'], static fn( array $entry ): bool => $entry['protect'] && '' === $entry['reason'] && $raw === $entry['value'] );
				$exact_location = in_array( $risk['offset'] - $start, array_column( $entries, 'offset' ), true );
				$local_count = count( array_keys( $local_map, $raw, true ) );
				$full_count = count( array_keys( $maps, $raw, true ) );
				if ( $exact_location && $local_count >= count( $entries ) && $local_count > 0 && ! is_wp_error( $invoke( 'restore_checked_urls', $local['payload'], $local['map'] ) ) ) {
					if ( $roundtrip && $full_count >= $local_count ) { $disposition = 'covered_by_shared_tokens'; }
					elseif ( 'pass' !== $status ) { $disposition = 'covered_in_block_other_article_blocker'; }
				}
			}
		}
		$results[] = [ 'class' => $class, 'type' => $type, 'block_index' => $location, 'offset' => $risk['offset'], 'length' => $risk['length'], 'disposition' => $disposition ];
	}
	echo wp_json_encode( [ 'ID' => $id, 'date' => $source['post_date'], 'title' => $source['post_title'], 'body_sha256' => $source['body_sha256'], 'source_identity' => $source['source_identity'], 'body_preflight' => $status, 'field_preflight' => $fields, 'url_tokens' => count( $maps ), 'restoration_roundtrip' => $roundtrip, 'boundary_issues' => $issues, 'previous_risks' => $results ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), "\n";
	if ( 0 === ++$count % 100 ) { fwrite( STDERR, "$count sources\n" ); }
}
if ( 1511 !== $count ) { throw new RuntimeException( 'The complete frozen 1511-article scope is required.' ); }
