<?php
/** Reconstruct the public tag metadata in a disposable database and invoke the P0 preview. */
if ( PHP_SAPI !== 'cli' || $argc !== 4 ) { exit( 2 ); }
$root = realpath( $argv[1] );
if ( ! $root || ! str_starts_with( $root, realpath( __DIR__ . '/../tmp' ) . '/' ) || ! is_file( $root . '/.swq-p2-fixture' ) || basename( $root ) !== 'p2-tag-fixture' ) {
	throw new RuntimeException( 'Disposable P2 tag fixture required.' );
}
$_SERVER['HTTP_HOST'] = 'www.shuijingwanwq.com';
$_SERVER['SERVER_NAME'] = $_SERVER['HTTP_HOST'];
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p2_tags' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
	throw new RuntimeException( 'Refusing a non-fixture database.' );
}
wp_set_current_user( 1 );
$snapshot = hash_file( 'sha256', $argv[2] );
$data = json_decode( file_get_contents( $argv[2] ), true, 512, JSON_THROW_ON_ERROR );
$audit = json_decode( file_get_contents( $argv[3] ), true, 512, JSON_THROW_ON_ERROR );

function insert_rows( string $table, string $columns, string $format, array $rows ): void {
	global $wpdb;
	foreach ( array_chunk( $rows, 400 ) as $chunk ) {
		$values = [];
		foreach ( $chunk as $row ) { $values[] = $wpdb->prepare( $format, ...$row ); }
		if ( false === $wpdb->query( "INSERT INTO $table ($columns) VALUES " . implode( ',', $values ) ) ) {
			throw new RuntimeException( 'Fixture import failed: ' . $wpdb->last_error );
		}
	}
}

$loaded = get_option( 'swq_p2_tag_fixture_loaded' );
if ( $loaded && $loaded !== $snapshot ) {
	throw new RuntimeException( 'Use a fresh disposable fixture for a different snapshot.' );
}
if ( ! $loaded ) {
	$term_rows = $tax_rows = $relationships = $posts = [];
	$tag_tt = [];
	foreach ( $data['tags'] as $tag ) {
		$term_rows[] = [ $tag['term_id'], $tag['name'], $tag['slug'] ];
		$tax_rows[] = [ $tag['term_taxonomy_id'], $tag['term_id'], 'post_tag', '', $tag['wp_count'] ];
		$tag_tt[$tag['term_id']] = $tag['term_taxonomy_id'];
	}
	foreach ( $data['tag_groups'] as $tt => $group ) {
		$term_rows[] = [ $group['term_id'], 'pll_snapshot_' . $tt, 'pll-snapshot-' . $tt ];
		$tax_rows[] = [ $tt, $group['term_id'], 'term_translations', serialize( $group['map'] ), count( $group['physical'] ) ];
	}
	$lang_ids = [];
	foreach ( $data['languages'] as $language ) {
		$slug = str_replace( 'pll_', '', $language['slug'] );
		$lang_ids[$language['term_id']] = PLL()->model->get_language( $slug )->get_tax_prop( $language['taxonomy'], 'term_taxonomy_id' );
	}
	foreach ( $data['tag_links'] as $link ) {
		$tt = 'term_language' === $link['taxonomy'] ? $lang_ids[$link['term_id']] : $link['term_taxonomy_id'];
		$relationships[$link['tag_id'] . ':' . $tt] = [ $link['tag_id'], $tt ];
	}
	foreach ( $data['tag_article_objects'] as $link ) {
		$id = $link['object_id'];
		$tt = $tag_tt[$link['tag_id']];
		$relationships[$id . ':' . $tt] = [ $id, $tt ];
		$posts[$id] = [ $id, 'Fixture article ' . $id, 'fixture-' . $id, $link['post_type'], $link['post_status'] ];
		$tt = $lang_ids[$link['language_id']] ?? 0;
		if ( $tt ) { $relationships[$id . ':' . $tt] = [ $id, $tt ]; }
	}
	$wpdb->query( 'START TRANSACTION' );
	try {
		insert_rows( $wpdb->terms, 'term_id,name,slug', '(%d,%s,%s)', $term_rows );
		insert_rows( $wpdb->term_taxonomy, 'term_taxonomy_id,term_id,taxonomy,description,count', '(%d,%d,%s,%s,%d)', $tax_rows );
		insert_rows( $wpdb->posts, 'ID,post_title,post_name,post_type,post_status,post_content,post_excerpt,to_ping,pinged,post_content_filtered', "(%d,%s,%s,%s,%s,'','','','','')", array_values( $posts ) );
		insert_rows( $wpdb->term_relationships, 'object_id,term_taxonomy_id', '(%d,%d)', array_values( $relationships ) );
		if ( ! update_option( 'swq_p2_tag_fixture_loaded', $snapshot ) || false === $wpdb->query( 'COMMIT' ) ) {
			throw new RuntimeException( 'Could not commit the local snapshot.' );
		}
	} catch ( Throwable $error ) {
		$wpdb->query( 'ROLLBACK' );
		wp_cache_flush();
		throw $error;
	}
	wp_cache_flush();
}
$plans = [];
foreach ( $audit['exact_name_collisions'] as $collision ) {
	$ids = $collision['tags'];
	// Rank using the native validated group. This picks the canonical group
	// for a multi-way collision; each pair still uses the P0 merge preview.
	$ranks = [];
	foreach ( $ids as $id ) {
		$group = SWQ_Multilingual_Relations::group( 'term', $id );
		$ranks[$id] = is_wp_error( $group ) ? PHP_INT_MAX : ( $group['zh'] ?? PHP_INT_MAX );
	}
	asort( $ranks, SORT_NUMERIC );
	$keep = array_key_first( $ranks );
	foreach ( array_keys( $ranks ) as $other ) {
		if ( $keep === $other ) { continue; }
		$plan = SWQ_Multilingual_Relations::preview_merge( $keep, $other, $collision['language'], $collision['name'] );
		$plans[] = [ 'pair' => [ $keep, $other ], 'name' => $collision['name'], 'plan' => is_wp_error( $plan ) ? [ 'error' => $plan->get_error_code(), 'message' => $plan->get_error_message(), 'data' => $plan->get_error_data() ] : $plan ];
	}
}
echo wp_json_encode( $plans, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) . "\n";
