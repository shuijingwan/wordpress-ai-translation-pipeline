<?php
/** Real P7 automatic publication and P6 history publication; the existing fixture blocks all external HTTP. */
require __DIR__ . '/p7-automation-integration.php';

$fixture_config = get_option( SWQ_IndexNow::KEY_OPTION );
check( 3 === count( $fixture_config['legacy'] ) && 3 === count( array_unique( $fixture_config['legacy'] ) ) && ! isset( $fixture_config['legacy']['de.swq-p0.test'] ), 'three existing distinct keys configured once before publications' );
foreach ( $fixture_config['legacy'] as $fixture_key ) { check( trim( file_get_contents( ABSPATH . $fixture_key . '.txt' ) ) === $fixture_key, 'existing key file preserved' ); }
$submissions = [];
$indexnow_response = 200;
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$submissions, &$indexnow_response, $fixture_config ) {
	if ( SWQ_IndexNow::ENDPOINT !== $url ) { return $pre; }
	$body = json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR );
	check( 'POST' === $args['method'] && 5 === $args['timeout'] && 0 === $args['redirection'] && $args['sslverify'], 'IndexNow bounded TLS-verified POST' );
	$expected = $fixture_config['legacy'][ $body['host'] ] ?? hash_hmac( 'sha256', $body['host'], $fixture_config['seed'] );
	check( $expected === $body['key'] && 1 === count( $body['urlList'] ) && $body['host'] === wp_parse_url( $body['urlList'][0], PHP_URL_HOST )
		&& $body['host'] === wp_parse_url( $body['keyLocation'], PHP_URL_HOST ) && '/' . $expected . '.txt' === wp_parse_url( $body['keyLocation'], PHP_URL_PATH ), 'IndexNow host, key location and canonical payload agree' );
	$submissions[] = [ 'host' => $body['host'], 'url' => $body['urlList'][0], 'key_sha256' => hash( 'sha256', $body['key'] ), 'response' => $indexnow_response ];
	return 'transport' === $indexnow_response ? new WP_Error( 'http_request_failed', 'Simulated network timeout.' ) : response( [], $indexnow_response );
}, PHP_INT_MAX, 3 );

function indexnow_dispatch( int $id ): void {
	$time = wp_next_scheduled( SWQ_IndexNow::HOOK, [ $id ] );
	check( false !== $time, 'IndexNow real native single Cron event for ' . $id );
	good( wp_unschedule_event( $time, SWQ_IndexNow::HOOK, [ $id ], true ), 'consume native IndexNow event' );
	do_action( SWQ_IndexNow::HOOK, $id );
}

function indexnow_result( int $id ): array {
	return (array) get_post_meta( $id, SWQ_IndexNow::RESULT_META, true );
}

$published = [ 'zh-manual' => $new, 'en-auto' => pll_get_post( $new, 'en' ), 'ja-auto' => pll_get_post( $new, 'ja' ),
	'ja-history' => pll_get_post( $history_ids[0], 'ja' ), 'de-auto' => pll_get_post( $fourth, 'de' ) ];
foreach ( $published as $label => $id ) {
	$item = SWQ_IndexNow::candidate( $id );
	check( is_array( $item ) && $item['language'] === substr( $label, 0, 2 ) && 'publish' === get_post_status( $id ) && $item['url'] === get_permalink( $id ), 'IndexNow real canonical eligibility ' . $label );
	indexnow_dispatch( $id );
	check( 'submitted' === indexnow_result( $id )['status'] && end( $submissions )['url'] === get_permalink( $id ), 'IndexNow submitted ' . $label );
}
check( count( $submissions ) === count( $published ) && 4 === count( array_unique( array_column( $submissions, 'host' ) ) ) && 4 === count( array_unique( array_column( $submissions, 'key_sha256' ) ) ), 'four languages use distinct host keys from one configuration and one implementation' );

$id = $published['zh-manual'];
$count = count( $submissions );
wp_update_post( [ 'ID' => $id, 'post_title' => get_post_field( 'post_title', $id, 'raw' ) ] );
wp_update_post( [ 'ID' => $id, 'post_title' => get_post_field( 'post_title', $id, 'raw' ) ] );
indexnow_dispatch( $id );
check( $count === count( $submissions ) && ! wp_next_scheduled( SWQ_IndexNow::HOOK, [ $id ] ), 'identical repeated saves neither duplicate events nor submit again' );
wp_update_post( [ 'ID' => $id, 'post_title' => get_post_field( 'post_title', $id, 'raw' ) . ' 更新' ] );
indexnow_dispatch( $id );
check( $count + 1 === count( $submissions ), 'changed published Chinese article submitted once' );

update_option( 'slytranslate_new_post', '0' );
$draft = source_post( 'indexnow-draft' );
$count = count( $submissions );
check( ! wp_next_scheduled( SWQ_IndexNow::HOOK, [ $draft ] ), 'draft has no publication event' );
SWQ_IndexNow::deliver( $draft );
$password = source_post( 'indexnow-password' );
wp_update_post( [ 'ID' => $password, 'post_password' => 'fixture-only', 'post_status' => 'publish' ] );
SWQ_IndexNow::deliver( $password );
$unpublished = source_post( 'indexnow-unpublished' );
wp_update_post( [ 'ID' => $unpublished, 'post_status' => 'publish' ] );
wp_update_post( [ 'ID' => $unpublished, 'post_status' => 'draft' ] );
indexnow_dispatch( $unpublished );
check( $count === count( $submissions ), 'draft, protected and withdrawn posts never submitted' );

$admin = static fn( $url ) => 'https://admin.swq-p0.test/wp-admin/post.php';
add_filter( 'get_canonical_url', $admin );
check( null === SWQ_IndexNow::candidate( $id ), 'administrative host rejected' );
remove_filter( 'get_canonical_url', $admin );
$preview = static fn( $url ) => $url . '?preview=true';
add_filter( 'get_canonical_url', $preview );
check( null === SWQ_IndexNow::candidate( $id ), 'preview URL rejected' );
remove_filter( 'get_canonical_url', $preview );
$noindex = source_post( 'indexnow-noindex' );
update_post_meta( $noindex, '_yoast_wpseo_meta-robots-noindex', '1' );
wp_update_post( [ 'ID' => $noindex, 'post_status' => 'publish' ] );
indexnow_dispatch( $noindex );
$alternate = source_post( 'indexnow-alternate-canonical' );
update_post_meta( $alternate, '_yoast_wpseo_canonical', get_permalink( $id ) );
wp_update_post( [ 'ID' => $alternate, 'post_status' => 'publish' ] );
indexnow_dispatch( $alternate );
check( $count === count( $submissions ), 'noindex and externally canonicalized articles skipped' );

// A second history scope proves a failing IndexNow request cannot interrupt an actual running native plan.
$next_scope = [ source_post( 'indexnow-history-first' ), source_post( 'indexnow-history-next' ) ];
foreach ( $next_scope as $history_id ) {
	wp_set_object_terms( $history_id, [], 'series' );
	wp_update_post( [ 'ID' => $history_id, 'post_date' => '1996-01-01 12:00:00', 'post_date_gmt' => '1996-01-01 12:00:00', 'post_status' => 'publish', 'edit_date' => true ] );
}
add_action( 'pre_get_posts', static function ( $query ) use ( $next_scope ) {
	if ( 'zh' === $query->get( 'lang' ) && 'ids' === $query->get( 'fields' ) && 'post' === $query->get( 'post_type' ) && 'publish' === $query->get( 'post_status' ) && is_array( $query->get( 'orderby' ) ) ) { $query->set( 'post__in', $next_scope ); }
}, PHP_INT_MAX );
wp_clear_scheduled_hook( 'swq_ml_history_tick', [ 'ja' ] );
delete_option( 'swq_ml_history_run_ja' );
delete_option( 'swq_ml_history_job_ja' );
$plan = good( SWQ_Multilingual_Relations::history_preview( 'ja', 0 ), 'IndexNow failure scope' );
check( $plan['post_ids'] === $next_scope, 'ordered two-article history scope' );
$run = good( SWQ_Multilingual_Relations::history_run_start( 'ja', $plan['id'] ), 'start real history for IndexNow error validation' );
p7_dispatch( $run['job_id'], $next_scope[0] );
$run = SWQ_Multilingual_Relations::history_run_status( 'ja' );
check( 1 === $run['cursor'] && 'running' === $run['status'], 'history still running at next article' );
$failed_id = pll_get_post( $next_scope[0], 'ja' );
$indexnow_response = 'transport';
indexnow_dispatch( $failed_id );
check( 'temporary_failure' === indexnow_result( $failed_id )['status'] && 1 === indexnow_result( $failed_id )['attempts'] && wp_next_scheduled( SWQ_IndexNow::HOOK, [ $failed_id ] ), 'transport failure persisted with bounded retry' );
check( $run === SWQ_Multilingual_Relations::history_run_status( 'ja' ), 'IndexNow network failure preserves active history plan and cursor' );
p7_dispatch( $run['job_id'], $next_scope[1] );
check( 'completed' === SWQ_Multilingual_Relations::history_run_status( 'ja' )['status'], 'next historical article still published' );
$indexnow_response = 202;
indexnow_dispatch( $failed_id );
check( 'accepted' === indexnow_result( $failed_id )['status'] && 2 === indexnow_result( $failed_id )['attempts'] && ! wp_next_scheduled( SWQ_IndexNow::HOOK, [ $failed_id ] ), '202 pending ownership verification recorded and retry stops' );
$count = count( $submissions );
SWQ_IndexNow::deliver( $failed_id );
check( $count === count( $submissions ), 'accepted event replay never submits again' );

$other_id = pll_get_post( $next_scope[1], 'ja' );
$indexnow_response = 503;
indexnow_dispatch( $other_id );
indexnow_dispatch( $other_id );
$count = count( $submissions );
SWQ_IndexNow::deliver( $other_id );
check( 2 === indexnow_result( $other_id )['attempts'] && $count === count( $submissions ) && ! wp_next_scheduled( SWQ_IndexNow::HOOK, [ $other_id ] ), 'second temporary failure stops further retry' );

$concurrent = source_post( 'indexnow-concurrent' );
wp_update_post( [ 'ID' => $concurrent, 'post_status' => 'publish' ] );
global $wpdb;
$lock = 'swq_indexnow_' . md5( DB_NAME . ':' . $wpdb->prefix . ':' . $concurrent );
[$db_host, $db_port] = explode( ':', DB_HOST, 2 );
$connection = new mysqli( $db_host, DB_USER, DB_PASSWORD, DB_NAME, (int) $db_port );
check( '1' === (string) $connection->query( "SELECT GET_LOCK('$lock',0)" )->fetch_row()[0], 'second database connection holds article notification lock' );
$count = count( $submissions );
SWQ_IndexNow::deliver( $concurrent );
check( $count === count( $submissions ), 'overlapping callback cannot duplicate notification' );
$connection->query( "SELECT RELEASE_LOCK('$lock')" );
$connection->close();
$indexnow_response = 200;
indexnow_dispatch( $concurrent );
check( 'submitted' === indexnow_result( $concurrent )['status'], 'notification succeeds after lock released' );

echo 'PASS IndexNow real P6/P7 publication, four languages, key ownership payload, replay protection, failure isolation and bounded retry. ' . count( $submissions ) . ' simulated IndexNow calls, zero real HTTP submissions.' . "\n";
