<?php
/** One-time WP-CLI migration before IndexNow is enabled. The manifest must contain proven equivalences. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) { exit( 1 ); }
if ( ! class_exists( 'SWQ_IndexNow' ) || false !== get_option( SWQ_IndexNow::KEY_OPTION, false ) ) {
	WP_CLI::error( 'The corrected IndexNow module must be installed and disabled.' );
}

$manifest_file = $args[0] ?? '';
$manifest_sha256 = $args[1] ?? '';
if ( ! is_readable( $manifest_file ) || ! is_string( $manifest_sha256 ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $manifest_sha256 )
	|| ! hash_equals( $manifest_sha256, (string) hash_file( 'sha256', $manifest_file ) ) ) { WP_CLI::error( 'A receipt manifest matching the approved SHA-256 is required.' ); }
$manifest = json_decode( file_get_contents( $manifest_file ), true, 512, JSON_THROW_ON_ERROR );
if ( 1 !== ( $manifest['version'] ?? null ) || ! is_array( $manifest['receipts'] ?? null ) || ! $manifest['receipts'] ) {
	WP_CLI::error( 'Invalid receipt manifest.' );
}

// Validate all original receipts and any prior equivalence before writing anything.
$prepared = [];
foreach ( $manifest['receipts'] as $entry ) {
	$id = (int) ( $entry['post_id'] ?? 0 );
	$receipt = $entry['receipt'] ?? null;
	$fingerprint = $entry['normalized_fingerprint'] ?? '';
	if ( $id <= 0 || isset( $prepared[ $id ] ) || ! is_array( $receipt ) || ! is_string( $fingerprint ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $fingerprint )
		|| ( $entry['receipt_serialized_sha256'] ?? '' ) !== hash( 'sha256', serialize( $receipt ) ) || get_post_meta( $id, SWQ_IndexNow::RESULT_META, true ) !== $receipt ) {
		WP_CLI::error( 'Original receipt identity mismatch for post ' . $id . '.' );
	}
	$equivalence = [ 'receipt' => $receipt, 'fingerprint' => $fingerprint ];
	if ( metadata_exists( 'post', $id, SWQ_IndexNow::LEGACY_RESULT_META ) && get_post_meta( $id, SWQ_IndexNow::LEGACY_RESULT_META, true ) !== $equivalence ) {
		WP_CLI::error( 'Existing receipt equivalence differs for post ' . $id . '.' );
	}
	$prepared[ $id ] = $equivalence;
}

$result = [];
foreach ( $prepared as $id => $equivalence ) {
	if ( ! SWQ_IndexNow::remember_legacy_receipt( $id, $equivalence['receipt'], $equivalence['fingerprint'] ) ) {
		WP_CLI::error( 'Receipt preservation failed for post ' . $id . '; IndexNow remains disabled.' );
	}
	$current = SWQ_IndexNow::candidate( $id );
	$result[] = [ 'post_id' => $id, 'original_receipt_preserved' => get_post_meta( $id, SWQ_IndexNow::RESULT_META, true ) === $equivalence['receipt'],
		'normalized_fingerprint' => $equivalence['fingerprint'], 'current_fingerprint' => $current['fingerprint'] ?? null,
		'current_matches_accepted_content' => ( $current['fingerprint'] ?? null ) === $equivalence['fingerprint'] ];
}
WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
