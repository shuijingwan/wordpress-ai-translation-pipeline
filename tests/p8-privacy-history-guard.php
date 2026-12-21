<?php
/** Verify privacy configuration changes leave a real local history plan and automation queue untouched. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || DB_HOST !== '127.0.0.1:32788' || ! is_file( ABSPATH . '.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'P8 local fixture only.' );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'p8_fixture_no_external_http' ), PHP_INT_MAX );
$mode = $args[0] ?? '';
if ( $mode === 'start' ) {
	update_option( 'slytranslate_new_post', '0' );
	$id = wp_insert_post( [ 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'P8 local pending historical source', 'post_content' => '<!-- wp:paragraph --><p>Local source</p><!-- /wp:paragraph -->', 'post_date' => '2001-01-01 00:00:00', 'post_date_gmt' => '2001-01-01 00:00:00' ], true );
	if ( is_wp_error( $id ) ) { throw new RuntimeException( $id->get_error_message() ); }
	pll_set_post_language( $id, 'zh' );
	wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ], true );
	$preview = SWQ_Multilingual_Relations::history_preview( 'ja', 0 );
	if ( is_wp_error( $preview ) ) { throw new RuntimeException( $preview->get_error_message() ); }
	$result = SWQ_Multilingual_Relations::history_run_start( 'ja', $preview['id'] );
	if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
	update_option( 'swq_ml_auto_targets', [ 'en', 'ja' ] );
	update_option( 'swq_ml_auto_coordinator', 'ja' );
	update_option( 'slytranslate_new_post', '1' );
	update_option( 'slytranslate_translate_terms', '1' );
}
$run = get_option( 'swq_ml_history_run_ja' );
$automatic = SWQ_Multilingual_Relations::auto_status();
$snapshot = [ 'plan' => $run['plan'], 'cursor' => $run['cursor'], 'job_id' => $run['job_id'], 'history_sha256' => hash( 'sha256', serialize( $run ) ), 'auto_tasks' => count( $automatic['tasks'] ), 'automatic_sha256' => hash( 'sha256', serialize( $automatic['tasks'] ) ), 'scheduled' => wp_next_scheduled( 'swq_ml_history_tick', [ 'ja' ] ) ];
if ( $mode === 'start' ) { file_put_contents( $args[1], wp_json_encode( $snapshot, JSON_PRETTY_PRINT ) ); }
elseif ( $mode === 'verify' && $snapshot !== json_decode( file_get_contents( $args[1] ), true, 512, JSON_THROW_ON_ERROR ) ) { throw new RuntimeException( 'Privacy configuration altered history or automatic task state.' ); }
echo wp_json_encode( $snapshot, JSON_PRETTY_PRINT ), "\n";
