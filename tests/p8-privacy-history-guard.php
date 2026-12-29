<?php
/** Inspect an existing cloned P8 run. Never create a job or dispatch Cron. */
if ( ! defined( 'WP_CLI' ) || ! WP_CLI || wp_get_environment_type() !== 'local' || DB_HOST !== '127.0.0.1:32788' || DB_NAME !== 'swq_p8_20261226' || ! is_file( ABSPATH . '.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'P8 cloned fixture only.' );
}
global $wpdb;
$run = get_option( 'swq_ml_history_run_ja' );
$automatic = SWQ_Multilingual_Relations::auto_status();
$job = get_option( 'slytranslate_queue_job_' . $run['job_id'] );
$events = _get_cron_array();
$indexnow = $wpdb->get_results( "SELECT meta_id,post_id,meta_value FROM {$wpdb->postmeta} WHERE meta_key IN ('_swq_indexnow_result','_swq_indexnow_legacy_result') ORDER BY meta_id", ARRAY_A );
if ( ! $job || ! wp_next_scheduled( 'swq_ml_history_tick', [ 'ja' ] ) ) { throw new RuntimeException( 'Missing existing history or schedule.' ); }
$snapshot = [
	'plan' => $run['plan'], 'cursor' => $run['cursor'], 'job_id' => $run['job_id'],
	'history_sha256' => hash( 'sha256', serialize( $run ) ), 'native_job_sha256' => hash( 'sha256', serialize( $job ) ),
	'auto_tasks' => count( $automatic['tasks'] ), 'automatic_sha256' => hash( 'sha256', serialize( $automatic['tasks'] ) ),
	'auto_targets' => get_option( 'swq_ml_auto_targets' ), 'auto_enabled' => get_option( 'slytranslate_new_post' ),
	'cron_sha256' => hash( 'sha256', serialize( $events ) ), 'scheduled' => wp_next_scheduled( 'swq_ml_history_tick', [ 'ja' ] ),
	'indexnow_sha256' => hash( 'sha256', serialize( $indexnow ) ), 'indexnow_events' => count( array_filter( $events, static fn( $hooks ) => isset( $hooks['swq_indexnow_submit_post'] ) ) ),
];
if ( $args[0] === 'capture' ) {
	$handle = fopen( $args[1], 'xb' );
	if ( ! $handle || ! fwrite( $handle, wp_json_encode( $snapshot, JSON_PRETTY_PRINT ) ) ) { throw new RuntimeException( 'Cannot preserve baseline.' ); }
	fclose( $handle );
} elseif ( $args[0] !== 'verify' || $snapshot !== json_decode( file_get_contents( $args[1] ), true, 512, JSON_THROW_ON_ERROR ) ) {
	throw new RuntimeException( 'Privacy maintenance changed history, automation, Cron or IndexNow.' );
}
echo wp_json_encode( $snapshot, JSON_PRETTY_PRINT ), "\n";
