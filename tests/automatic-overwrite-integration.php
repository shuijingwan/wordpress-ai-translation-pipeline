<?php
/** Real saves, Polylang and WP-Cron with the P1 fixture's mock transport. */
require __DIR__ . '/p1-pipeline-integration.php';

use SWQ_Multilingual_Relations as Coordinator;

function update_fixture_post( string $lang ): int {
	global $leaf;
	$id = good( wp_insert_post( [
		'post_title' => '技术文章标题', 'post_excerpt' => '文章摘要说明',
		'post_content' => '<!-- wp:paragraph --><p>缓存配置说明</p><!-- /wp:paragraph -->', 'post_status' => 'draft',
	], true ), 'fixture post' );
	pll_set_post_language( $id, $lang );
	wp_set_object_terms( $id, [ pll_get_term( $leaf, $lang ) ], 'category' );
	good( wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ], true ), 'publish fixture' );
	return $id;
}

function edit_tasks( int $id, string $lang ): array {
	return array_filter( Coordinator::auto_status( $id )['tasks'], static fn( $t ) => ! empty( $t['automatic_update'] ) && isset( $t['targets'][$lang] ) );
}

function run_edit( int $id, string $lang, string $expected = 'completed' ): array {
	global $requests;
	$key = array_key_last( edit_tasks( $id, $lang ) );
	$count = count( $requests );
	Coordinator::history_tick( $lang );
	$row = get_option( $key )['targets'][$lang];
	if ( 'queued' === $row['status'] ) {
		$args = [ $row['job_id'], $id ];
		$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
		$time = wp_next_scheduled( $hook, $args );
		check( $time && wp_unschedule_event( $time, $hook, $args ), 'one scheduled native worker' );
		do_action( $hook, ...$args );
		$row = get_option( $key )['targets'][$lang];
		$after = count( $requests );
		do_action( $hook, ...$args );
		check( count( $requests ) === $after && $row === get_option( $key )['targets'][$lang], 'redelivery inert' );
	}
	$error = $row['error'] ?? '-';
	echo "RESULT $lang {$row['status']} $error calls=" . ( count( $requests ) - $count ) . "\n";
	check( $expected === $row['status'], "$lang $expected" );
	return $row;
}

update_option( 'slytranslate_new_post', '0' );
update_option( 'slytranslate_translate_terms', '0' );
$members = [];
foreach ( [ 'zh', 'en', 'ja', 'de' ] as $lang ) { $members[$lang] = update_fixture_post( $lang ); }
[ 'zh' => $id, 'en' => $en, 'ja' => $ja, 'de' => $de ] = $members;
pll_save_post_translations( [ 'zh' => $id, 'en' => $en, 'ja' => $ja ] );
update_option( 'swq_ml_auto_coordinator', 'ja' );
update_option( 'swq_ml_auto_targets', [ 'en', 'ja' ] );
update_option( 'slytranslate_new_post', '1' );
$edit = static function ( array $fields ) use ( $id ) {
	global $requests;
	$before = count( $requests );
	good( wp_update_post( wp_slash( [ 'ID' => $id ] + $fields ), true ), 'editor update' );
	check( $before === count( $requests ), 'no transport in editor' );
};
$initial = count( $requests );
$old = get_post( $id );
$edit( [ 'post_title' => '技术文章标题 1' ] );
Coordinator::auto_new_post( $id, get_post( $id ), true, $old );
$edit( [ 'post_excerpt' => '' ] );
pll_save_post_translations( $members );
foreach ( [ 'en', 'ja' ] as $lang ) {
	check( count( edit_tasks( $id, $lang ) ) === 1, 'duplicate hook and pending edits coalesce' );
	run_edit( $id, $lang );
	$p = get_post( $members[$lang] );
	check( '' === $p->post_excerpt && str_ends_with( $p->post_title, ' 1' ), 'latest title, blank excerpt and additional member' );
}
update_option( 'swq_ml_auto_targets', [ 'de' ] );
$edit( [ 'post_excerpt' => '文章摘要说明' ] );
run_edit( $id, 'de' );
check( 'Zusammenfassung des Artikels' === get_post( $de )->post_excerpt, 'fourth language excerpt' );
update_option( 'swq_ml_auto_targets', [ 'en' ] );
foreach ( [
	'add link' => '<a href="https://example.test/docs">查看文档</a>',
	'href only' => '<a href="https://example.test/docs2">查看文档</a>',
	'anchor text' => '<a href="https://example.test/docs2">查看文档 2</a>',
	'unlink' => '查看文档 2',
	'punctuation' => '查看文档 2!',
	'code' => '查看文档 2! <code>cli --help</code>',
	'code only' => '查看文档 2! <code>cli --version</code>',
	'block' => '查看文档 2! <code>cli --version</code>',
] as $case => $value ) {
	$attrs = 'block' === $case ? ' {"anchor":"updated"}' : '';
	$html = "<!-- wp:paragraph$attrs -->\n<p>$value</p>\n<!-- /wp:paragraph -->";
	$edit( [ 'post_content' => $html ] );
	run_edit( $id, 'en' );
	check( get_post( $en )->post_content === str_replace( '查看文档', 'Read the docs', $html ), $case );
}
$before = Coordinator::auto_status()['tasks'];
$edit( [ 'post_content' => $html ] );
$edit( [ 'post_modified' => '2000-01-01 00:00:00' ] );
wp_set_object_terms( $id, [ $tag ], 'post_tag' );
wp_set_object_terms( $id, [ $series ], 'series' );
wp_set_object_terms( $id, [], 'series' );
wp_set_object_terms( $id, [], 'category' );
wp_set_object_terms( $id, [ $leaf ], 'category' );
update_post_meta( $id, '_yoast_wpseo_title', '搜索标题' );
delete_post_meta( $id, '_yoast_wpseo_title' );
$media = wp_insert_attachment( [ 'post_title' => '图片说明', 'post_mime_type' => 'image/png' ], '', $id );
update_post_meta( $id, '_thumbnail_id', $media );
delete_post_thumbnail( $id );
$page = wp_insert_post( [ 'post_type' => 'page', 'post_title' => 'Page', 'post_status' => 'publish' ] );
foreach ( [ $en, $ja, $de, $page, $media ] as $other ) {
	good( wp_update_post( [ 'ID' => $other, 'post_title' => 'Independent edit' ], true ), 'non-source' );
}
require_once ABSPATH . 'wp-admin/includes/post.php';
good( wp_create_post_autosave( wp_slash( [ 'post_ID' => $id, 'post_type' => 'post', 'post_content' => 'autosave', 'post_title' => 'draft' ] ) ), 'autosave' );
check( wp_get_post_revisions( $id ) && wp_get_post_autosave( $id ) && $before === Coordinator::auto_status()['tasks'], 'no-op, taxonomy, SEO, thumbnail, non-source, revision and autosave' );
$edit( [ 'post_title' => '技术文章标题 2' ] );
$original = get_post( $en )->post_title;
$manual = static fn() => SWQ_AI_Translation_Pipeline::translate_bulk( [ 'post_ids' => [ $id ], 'target_language' => 'en', 'overwrite' => true, 'background' => true ] );
$conflict = $manual();
check( is_wp_error( $conflict ) && 'swq_ordinary_conflict' === $conflict->get_error_code(), 'manual cannot adopt an automatic request' );
$interrupt = static function ( $response ) use ( $edit, &$interrupt ) {
	remove_filter( 'http_response', $interrupt, 99 );
	$edit( [ 'post_title' => '技术文章标题 3' ] );
	$edit( [ 'post_title' => '技术文章标题 4' ] );
	return $response;
};
add_filter( 'http_response', $interrupt, 99 );
$count = count( edit_tasks( $id, 'en' ) );
run_edit( $id, 'en', 'failed' );
check( $original === get_post( $en )->post_title && $count + 1 === count( edit_tasks( $id, 'en' ) ), 'in-flight edits retain one successor, no stale save' );
run_edit( $id, 'en' );
check( str_ends_with( get_post( $en )->post_title, ' 4' ), 'latest of three edits saved' );

foreach ( [
	'source private' => [ $id, 'post_status', 'private' ], 'source draft' => [ $id, 'post_status', 'draft' ],
	'source password' => [ $id, 'post_password', 'protected' ], 'target draft' => [ $en, 'post_status', 'draft' ],
	'target password' => [ $en, 'post_password', 'protected' ], 'target edit' => [ $en, 'post_content', 'manual' ],
] as $case => [ $other, $field, $value ] ) {
	$edit( [ 'post_title' => "技术文章标题 $case" ] );
	Coordinator::history_tick( 'en' );
	$restore = get_post( $other )->$field;
	wp_update_post( [ 'ID' => $other, $field => $value ] );
	$calls = count( $requests );
	run_edit( $id, 'en', 'failed' );
	check( $value === get_post( $other )->$field && $calls === count( $requests ), "$case protected before transport" );
	wp_update_post( [ 'ID' => $other, $field => $restore ] );
	if ( $id === $other && 'post_status' === $field ) {
		// Settle the distinct re-publication event while its existing translation is public.
		Coordinator::history_tick( 'ja' );
		$first = get_option( 'swq_ml_auto_task_post_' . $id );
		check( 'reused' === $first['targets']['en']['status'] && $calls === count( $requests ), 're-publication reuses existing target' );
	}
}
$edit( [ 'post_title' => '技术文章标题 config' ] );
update_option( 'swq_ml_auto_targets', [ 'de' ] );
run_edit( $id, 'en', 'failed' );
update_option( 'swq_ml_auto_targets', [ 'en' ] );
good( Coordinator::auto_resume( array_key_last( edit_tasks( $id, 'en' ) ), 'en' ), 'resume after configuration restored' );
run_edit( $id, 'en' );
foreach ( [ 'post_title', 'post_content' ] as $field ) {
	$edit( [ $field => '' ] );
	$before = count( $requests );
	check( 'swq_auto_empty_source' === run_edit( $id, 'en', 'failed' )['error'] && $before === count( $requests ) && get_post( $en )->$field !== '', "blank $field stopped" );
	$edit( [ $field => 'post_title' === $field ? '技术文章标题 restored' : '<!-- wp:paragraph --><p>查看文档</p><!-- /wp:paragraph -->' ] );
	run_edit( $id, 'en' );
}
// F06. A real source edit may return to an old digest, even one with a failed admission.
$edit( [ 'post_title' => '技术文章标题 S1' ] );
update_option( 'swq_ml_auto_targets', [ 'de' ] );
run_edit( $id, 'en', 'failed' );
$failed = array_key_last( edit_tasks( $id, 'en' ) );
$record = get_option( $failed );
update_option( 'swq_ml_auto_targets', [ 'en' ] );
foreach ( [ 'S2', 'S1', 'S2' ] as $version ) {
	$edit( [ 'post_title' => '技术文章标题 ' . $version ] );
	run_edit( $id, 'en' );
	check( str_ends_with( get_post( $en )->post_title, $version ) && get_option( $failed ) === $record, 'current version wins, previous failure unchanged' );
}

wp_clear_scheduled_hook( 'swq_ml_history_tick', [ 'en' ] );
$deny = static fn( $pre, $event ) => 'swq_ml_history_tick' === $event->hook ? false : $pre;
add_filter( 'pre_schedule_event', $deny, 99, 2 );
$request = new WP_REST_Request( 'POST', "/wp/v2/posts/$id" );
$request->set_param( 'title', '技术文章标题 unscheduled' );
$response = rest_do_request( $request );
remove_filter( 'pre_schedule_event', $deny, 99 );
$key = array_key_last( edit_tasks( $id, 'en' ) );
check( 200 === $response->get_status() && str_ends_with( get_post( $id )->post_title, 'unscheduled' )
	&& 'en swq_auto_schedule_failed' === ( $response->get_headers()['X-SWQ-Translation-Error'] ?? '' )
	&& 'failed' === get_option( $key )['targets']['en']['status'], 'editor success distinct from scheduling failure' );
good( Coordinator::auto_resume( $key, 'en' ), 'resume after schedule restored' );
run_edit( $id, 'en' );

$edit( [ 'post_title' => '技术文章标题 mapping' ] );
Coordinator::history_tick( 'en' );
pll_save_post_translations( [ 'zh' => $id, 'ja' => $ja, 'de' => $de ] );
$before = count( $requests );
run_edit( $id, 'en', 'failed' );
check( ! pll_get_post( $id, 'en' ) && count( $requests ) === $before, 'missing mapping protected' );
pll_save_post_translations( $members );
$edit( [ 'post_title' => '技术文章标题 delete' ] );
Coordinator::history_tick( 'en' );
wp_delete_post( $en, true );
run_edit( $id, 'en', 'failed' );
check( ! pll_get_post( $id, 'en' ) && count( $requests ) === $before, 'deleted target not recreated' );
// A dispatched history item still owns creation. Only its original worker may
// settle the stale input. Explicit recovery keeps the same frozen plan.
add_action( 'pre_get_posts', static function ( $query ) use ( $id ) {
	if ( 'zh' === $query->get( 'lang' ) && 'ids' === $query->get( 'fields' ) && 'post' === $query->get( 'post_type' )
		&& 'publish' === $query->get( 'post_status' ) && is_array( $query->get( 'orderby' ) ) ) {
		$query->set( 'post__in', [ $id ] );
	}
}, 99 );
$plan = good( Coordinator::history_preview( 'en', 0 ), 'history preview' );
check( [ $id ] === $plan['post_ids'], 'one missing translation' );
$run = good( Coordinator::history_run_start( 'en', $plan['id'] ), 'history dispatch' );
$old = edit_tasks( $id, 'en' );
update_option( 'swq_ml_auto_targets', [ 'en', 'ja' ] );
$edit( [ 'post_title' => '技术文章标题 history' ] );
check( $old === edit_tasks( $id, 'en' ), 'no competing creation' );
run_edit( $id, 'ja' );
$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
$args = [ $run['job_id'], $id ];
$before = count( $requests );
wp_unschedule_event( wp_next_scheduled( $hook, $args ), $hook, $args );
do_action( $hook, ...$args );
$blocked_run = Coordinator::history_run_status( 'en' );
check( 'blocked' === $blocked_run['status'] && 'history_source_changed' === $blocked_run['error']['code']
	&& $before === count( $requests ) && ! pll_get_post( $id, 'en' ), 'stale history job settled without transport' );
$resumed = good( Coordinator::history_run_control( 'en', 'resume' ), 'history recovery' );
check( 'running' === $resumed['status'] && $resumed['plan'] === $plan['id'] && $run['job_id'] !== $resumed['job_id']
	&& $id === $resumed['next_source'], 'same history scope and cursor, fresh worker' );
// F04. A password is not in the frozen source digest.
$edit( [ 'post_password' => 'protected' ] );
$args = [ $resumed['job_id'], $id ];
check( wp_unschedule_event( wp_next_scheduled( $hook, $args ), $hook, $args ), 'consume resumed history event' );
do_action( $hook, ...$args );
$blocked = Coordinator::history_run_status( 'en' );
check( 'blocked' === $blocked['status'] && $blocked['plan'] === $plan['id'] && 0 === $blocked['cursor']
	&& 'history_source_changed' === $blocked['error']['code'] && $before === count( $requests ) && ! pll_get_post( $id, 'en' ), 'password prevents history transport' );

update_option( 'swq_ml_auto_targets', [ 'en' ] );
// F05. Only the original worker may settle its first-publication job.
$first_id = update_fixture_post( 'zh' );
$first_key = 'swq_ml_auto_task_post_' . $first_id;
Coordinator::history_tick( 'ja' );
$job_id = get_option( $first_key )['targets']['en']['job_id'];
$native = 'slytranslate_queue_job_' . $job_id;
$job = get_option( $native );
$hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
$args = [ $job_id, $first_id ];
$before = count( $requests );
good( wp_update_post( [ 'ID' => $first_id, 'post_title' => '技术文章标题 newer' ], true ), 'edit before worker' );
$foreign = $job;
$foreign['options']['overwrite'] = true;
update_option( $native, $foreign );
do_action( $hook, ...$args );
check( get_option( $native ) === $foreign, 'foreign options never settled' );
update_option( $native, $job );
check( wp_unschedule_event( wp_next_scheduled( $hook, $args ), $hook, $args ), 'consume scheduled delivery' );
do_action( $hook, ...$args );
$closed = get_option( $native );
check( 'completed' === $closed['status'] && 1 === $closed['failed'] && 'swq_auto_source_changed' === $closed['results'][0]['error_code']
	&& $before === count( $requests ) && ! pll_get_post( $first_id, 'en' ), 'authenticated stale first job closed without transport' );
good( Coordinator::auto_resume( $first_key, 'en' ), 'resume first task' );
Coordinator::history_tick( 'ja' );
check( 'queued' === get_option( $first_key )['targets']['en']['status'] && $job_id !== get_option( $first_key )['targets']['en']['job_id']
	&& get_option( $native ) === $closed, 'latest first translation dispatch, original receipt retained' );
echo 'PASS automatic overwrite simulated calls=' . ( count( $requests ) - $initial ) . "\n";
