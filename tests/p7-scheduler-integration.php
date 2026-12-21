<?php
/** Native WordPress publication, old automatic receipts, and shared coordinator regression. */
require __DIR__ . '/p7-automation-integration.php';

function p7_scheduler_post( string $name ): int {
	$id = source_post( $name );
	good( wp_set_object_terms( $id, [], 'series' ), 'isolated scheduler post' );
	return $id;
}
function p7_scheduler_linked_tag( string $name, array $languages = [ 'en', 'ja' ] ): int {
	$id = term( $name, 'post_tag' );
	$members = [ 'zh' => $id ];
	foreach ( $languages as $language ) {
		$target = good( PLL()->model->term->insert( str_replace( '技术标签', [ 'en' => 'Technology tag', 'ja' => '技術タグ', 'de' => 'Technik-Tag' ][$language], $name ), 'post_tag', PLL()->model->get_language( $language ), [] ), 'linked scheduler tag' );
		$members[$language] = (int) $target['term_id'];
	}
	good( SWQ_Multilingual_Relations::link( 'term', $members ), 'linked scheduler group' );
	return $id;
}
function p7_scheduler_publish( int $id, array $tags ): void {
	$request = new WP_REST_Request( 'POST', '/wp/v2/posts/' . $id );
	$request->set_param( 'status', 'publish' );
	$request->set_param( 'tags', $tags );
	$request->set_param( 'lang', 'zh' );
	$response = rest_do_request( $request );
	good( $response->is_error() ? $response->as_error() : $response->get_data(), 'actual Gutenberg REST publication' );
	check( 'publish' === get_post_status( $id ), 'source published via real REST controller' );
}
function p7_scheduler_receipts( int $id ): array {
	return array_filter( (array) get_option( 'swq_ml_auto_publications', [] ), static fn( $r ) => $r['source_id'] === $id );
}
function p7_scheduler_tag_task( int $post, int $tag ): string {
	return 'swq_ml_auto_task_tag_' . $post . '_' . $tag;
}
function p7_scheduler_pending( int $post, int $tag, array $targets = [ 'en', 'ja' ] ): void {
	$key = p7_scheduler_tag_task( $post, $tag );
	check( add_option( $key, [ 'kind' => 'tag', 'source_id' => $post, 'term_id' => $tag, 'actor' => 1, 'targets' => array_fill_keys( $targets, [ 'status' => 'pending' ] ), 'created_at' => gmdate( 'c' ) ], '', false ), 'persist legacy independent task' );
}
function p7_scheduler_assigned( int $post, int $tag, string $language ): bool {
	return has_term( pll_get_term( $tag, $language ), 'post_tag', pll_get_post( $post, $language ) );
}

// P7's original newly created category hierarchy, series and grouping were already
// resolved by the original article's native publication before their own task ran.
$term_receipts = (array) get_option( 'swq_ml_auto_publications', [] );
foreach ( [ $root, $child, $series_group_new, $series_new ] as $id ) {
	$task = get_option( 'swq_ml_auto_task_term_' . $id );
	foreach ( [ 'en', 'ja' ] as $language ) {
		check( 'completed' === $task['targets'][$language]['status'] && $task['targets'][$language]['target_id'] === pll_get_term( $id, $language ) && ! isset( $term_receipts['swq_ml_auto_task_term_' . $id . ':' . $language] ), 'article-satisfied category/series membership independently verified without CDN work' );
	}
}

// A fresh immutable local history scope; no other article or real HTTP is involved.
update_option( 'slytranslate_new_post', '0' );
update_option( 'slytranslate_translate_terms', '1' );
update_option( 'swq_ml_auto_targets', [ 'en', 'ja' ] );
$history = [];
foreach ( [ 'first', 'second' ] as $label ) {
	$id = p7_scheduler_post( 'scheduler-history-' . $label );
	wp_update_post( [ 'ID' => $id, 'post_status' => 'publish', 'edit_date' => true, 'post_date' => '1996-01-01 12:00:00', 'post_date_gmt' => '1996-01-01 12:00:00' ] );
	$history[] = $id;
}
add_action( 'pre_get_posts', static function ( $query ) use ( $history ) {
	if ( 'zh' === $query->get( 'lang' ) && 'ids' === $query->get( 'fields' ) && 'post' === $query->get( 'post_type' ) && 'publish' === $query->get( 'post_status' ) && is_array( $query->get( 'orderby' ) ) ) { $query->set( 'post__in', $history ); }
}, 99 );
wp_clear_scheduled_hook( 'swq_ml_history_tick', [ 'ja' ] );
delete_option( 'swq_ml_history_run_ja' );
delete_option( 'swq_ml_history_job_ja' );
$plan2 = good( SWQ_Multilingual_Relations::history_preview( 'ja', 0 ), 'scheduler fixed history preview' );
check( $plan2['post_ids'] === $history, 'scheduler fixed history exact order' );
$run2 = good( SWQ_Multilingual_Relations::history_run_start( 'ja', $plan2['id'] ), 'start actual old native queue' );
update_option( 'slytranslate_new_post', '1' );
$tag_ids = [];
for ( $i = 1; $i <= 12; $i++ ) {
	$name = "$prefix Scheduler $i 技术标签";
	$tag_ids[] = $i <= 6 ? p7_scheduler_linked_tag( $name ) : term( $name, 'post_tag' );
}
$new2 = p7_scheduler_post( 'scheduler-new-12-tags' );
$pre_wire = count( $requests );
p7_scheduler_publish( $new2, $tag_ids );
$own = SWQ_Multilingual_Relations::auto_status( $new2 )['tasks'];
check( count( $own ) === 1 && array_key_exists( 'swq_ml_auto_task_post_' . $new2, $own ), 'first REST publication creates a single article task, no duplicate tag tasks' );
check( count( $own['swq_ml_auto_task_post_' . $new2]['initial_tags'] ) === 12, 'article task durably owns all twelve initial tags' );
check( count( $requests ) === $pre_wire, 'editor publication makes zero model calls' );
// The exact 12 old records already persisted by P7 must also remain safely recoverable.
foreach ( $tag_ids as $id ) { p7_scheduler_pending( $new2, $id ); }
check( count( SWQ_Multilingual_Relations::auto_status( $new2 )['tasks'] ) === 13, 'simulate previously persisted 24 target entries' );
p7_dispatch( $run2['job_id'], $history[0] );
$run2 = SWQ_Multilingual_Relations::history_run_status( 'ja' );
check( $run2['cursor'] === 1 && $run2['job_id'] === '' && $run2['next_source'] === $history[1], 'new article owns the boundary after the first history item' );
$active = p7_active();
check( $active && $active[1] === $new2, 'new article native worker before history' );
p7_dispatch( ...$active );
if ( ! p7_active() ) { SWQ_Multilingual_Relations::history_tick( 'ja' ); }
$active = p7_active();
check( $active && $active[1] === $new2, 'second language actual native worker' );
p7_dispatch( ...$active );
$run2 = SWQ_Multilingual_Relations::history_run_status( 'ja' );
check( $run2['cursor'] === 1 && $run2['plan'] === $plan2['id'] && $run2['next_source'] === $history[1] && $run2['job_id'] !== '', 'same final publication callback settles 24 redundant targets and enqueues original next history item' );
$tasks = SWQ_Multilingual_Relations::auto_status( $new2 )['tasks'];
foreach ( $tag_ids as $id ) {
	$task = $tasks[p7_scheduler_tag_task( $new2, $id )];
	foreach ( [ 'en', 'ja' ] as $language ) {
		check( 'completed' === $task['targets'][$language]['status'] && $task['targets'][$language]['target_id'] === pll_get_term( $id, $language ) && p7_scheduler_assigned( $new2, $id, $language ), 'verified redundant tag target ' . $id . ' ' . $language );
	}
}
check( count( p7_scheduler_receipts( $new2 ) ) === 2, 'only article publications produce CDN work, 24 redundant tag targets produce zero' );
foreach ( $tag_ids as $i => $id ) {
	$name = get_term( $id )->name;
	$calls = array_filter( array_slice( $requests, $pre_wire ), static fn( $r ) => $r['source'] === $name );
	check( count( $calls ) === ( $i < 6 ? 0 : 2 ), 'model calls exactly match six reused and six new term groups ' . $id );
}
foreach ( [ 'en', 'ja' ] as $language ) {
	$target_id = pll_get_post( $new2, $language );
	check( 'publish' === get_post_status( $target_id ) && get_post_field( 'post_date_gmt', $target_id, 'raw' ) === get_post_field( 'post_date_gmt', $new2, 'raw' ), 'twelve-tag article publication and date ' . $language );
}
p7_dispatch( $run2['job_id'], $history[1] );
check( 'completed' === SWQ_Multilingual_Relations::history_run_status( 'ja' )['status'], 'original history second article published without another 24 ticks' );

// A mixed real queue: a missing association, a missing translated term and a removed tag.
$ready = p7_scheduler_linked_tag( "$prefix Scheduler mixed ready 技术标签" );
$missing = term( "$prefix Scheduler mixed missing 技术标签", 'post_tag' );
$removed = term( "$prefix Scheduler removed 技术标签", 'post_tag' );
$before_mixed = count( $requests );
add_filter( 'pll_copy_taxonomies', [ SWQ_Multilingual_Relations::class, 'exclude_tag_sync' ], PHP_INT_MAX );
try {
	good( wp_add_object_terms( $new2, [ $ready, $missing, $removed ], 'post_tag' ), 'genuine published source tag additions' );
	good( wp_add_object_terms( pll_get_post( $new2, 'en' ), [ pll_get_term( $ready, 'en' ) ], 'post_tag' ), 'preexisting correct English association' );
	wp_remove_object_terms( pll_get_post( $new2, 'ja' ), [ pll_get_term( $ready, 'ja' ) ], 'post_tag' );
	wp_remove_object_terms( $new2, [ $removed ], 'post_tag' );
} finally { remove_filter( 'pll_copy_taxonomies', [ SWQ_Multilingual_Relations::class, 'exclude_tag_sync' ], PHP_INT_MAX ); }
check( p7_scheduler_assigned( $new2, $ready, 'en' ) && ! p7_scheduler_assigned( $new2, $ready, 'ja' ), 'mixed queue includes verified no-op and real missing association' );
$before_receipts = p7_scheduler_receipts( $new2 );
// Real cross-connection advisory lock: the competing coordinator cannot mutate state.
$lock_connection = mysqli_connect( '127.0.0.1', DB_USER, DB_PASSWORD, DB_NAME, (int) substr( strrchr( DB_HOST, ':' ), 1 ) );
$lock_name = 'swq_ml_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix ), 0, 48 );
check( '1' === (string) $lock_connection->query( "SELECT GET_LOCK('$lock_name',0)" )->fetch_row()[0], 'independent DB connection owns real shared lock' );
$before_lock = SWQ_Multilingual_Relations::auto_status( $new2 );
SWQ_Multilingual_Relations::history_tick( 'ja' );
check( $before_lock === SWQ_Multilingual_Relations::auto_status( $new2 ) && count( $requests ) === $before_mixed, 'contending coordinator makes no task, term or model change' );
$lock_connection->query( "SELECT RELEASE_LOCK('$lock_name')" );
$lock_connection->close();
SWQ_Multilingual_Relations::history_tick( 'ja' );
check( p7_scheduler_assigned( $new2, $ready, 'ja' ) && ! pll_get_term( $missing, 'en' ), 'one real operation per tick, no unnecessary extra generation' );
p7_drain();
check( p7_scheduler_assigned( $new2, $missing, 'en' ) && p7_scheduler_assigned( $new2, $missing, 'ja' ), 'mixed queue actual independent missing terms and relations resolved' );
$mixed = SWQ_Multilingual_Relations::auto_status( $new2 )['tasks'];
foreach ( [ 'en', 'ja' ] as $language ) { check( 'failed' === $mixed[p7_scheduler_tag_task( $new2, $removed )]['targets'][$language]['status'], 'removed source tag not falsely completed ' . $language ); }
check( count( $requests ) - $before_mixed === 2 && count( p7_scheduler_receipts( $new2 ) ) - count( $before_receipts ) === 3, 'mixed queue generates only missing terms and real CDN changes' );

// Recovery at the boundary between a committed real association and its durable CDN receipt.
$interrupted = p7_scheduler_linked_tag( "$prefix Scheduler interrupted 技术标签" );
add_filter( 'pll_copy_taxonomies', [ SWQ_Multilingual_Relations::class, 'exclude_tag_sync' ], PHP_INT_MAX );
try {
	good( wp_add_object_terms( $new2, [ $interrupted ], 'post_tag' ), 'new source association for interrupted task' );
	foreach ( [ 'en', 'ja' ] as $language ) { good( wp_add_object_terms( pll_get_post( $new2, $language ), [ pll_get_term( $interrupted, $language ) ], 'post_tag' ), 'simulate committed target association' ); }
} finally { remove_filter( 'pll_copy_taxonomies', [ SWQ_Multilingual_Relations::class, 'exclude_tag_sync' ], PHP_INT_MAX ); }
$key = p7_scheduler_tag_task( $new2, $interrupted );
$task = get_option( $key );
$task['targets']['ja'] = [ 'status' => 'failed', 'work_started' => true, 'error' => 'fixture_interruption' ];
update_option( $key, $task, false );
good( SWQ_Multilingual_Relations::auto_resume( $key, 'ja' ), 'explicit recovery retains an interrupted independent mutation' );
check( ! empty( get_option( $key )['targets']['ja']['work_started'] ), 'durable mutation marker retained across explicit recovery' );
$before_interrupt = count( $requests ); $before_receipts = p7_scheduler_receipts( $new2 );
p7_drain();
check( count( $requests ) === $before_interrupt && count( p7_scheduler_receipts( $new2 ) ) === count( $before_receipts ) + 1 && isset( p7_scheduler_receipts( $new2 )[$key . ':ja'] ), 'resume committed work with exactly one necessary CDN receipt and zero model calls' );
$terminal = SWQ_Multilingual_Relations::auto_status( $new2 ); $saved = p7_scheduler_receipts( $new2 );
SWQ_Multilingual_Relations::history_tick( 'ja' );
check( $terminal === SWQ_Multilingual_Relations::auto_status( $new2 ) && $saved === p7_scheduler_receipts( $new2 ) && $before_interrupt === count( $requests ), 'repeated tick is idempotent' );

// Existing shared merge logic still runs for a real collision and preserves the other member.
$collision_existing = term( "$prefix Scheduler collision other", 'post_tag' );
$collision_name = "$prefix Scheduler collision 技术标签";
$collision = term( $collision_name, 'post_tag' );
$members = [ 'zh' => $collision_existing ];
foreach ( [ 'en' => 'Technology tag', 'ja' => '技術タグ', 'de' => 'Technik-Tag' ] as $language => $label ) {
	$t = good( PLL()->model->term->insert( str_replace( '技术标签', $label, $collision_name ), 'post_tag', PLL()->model->get_language( $language ), [] ), 'existing exact collision target' );
	$members[$language] = (int) $t['term_id'];
}
good( SWQ_Multilingual_Relations::link( 'term', $members ), 'existing collision translation group' );
add_filter( 'pll_copy_taxonomies', [ SWQ_Multilingual_Relations::class, 'exclude_tag_sync' ], PHP_INT_MAX );
try { good( wp_add_object_terms( $new2, [ $collision ], 'post_tag' ), 'genuine exact-name collision' ); }
finally { remove_filter( 'pll_copy_taxonomies', [ SWQ_Multilingual_Relations::class, 'exclude_tag_sync' ], PHP_INT_MAX ); }
p7_drain();
$canonical = SWQ_Multilingual_Relations::canonical_term( $collision );
check( $canonical === $collision_existing && SWQ_Multilingual_Relations::group( 'term', $canonical ) === SWQ_Multilingual_Relations::group( 'term', $members['de'] ), 'normal whole-group merge retains the fourth-language member' );
check( p7_scheduler_assigned( $new2, $canonical, 'en' ) && p7_scheduler_assigned( $new2, $canonical, 'ja' ), 'normal collision merge and added target tag association verified' );

// A first publication with an existing published target and a protected target draft
// cannot rely on native new-article generation to cover the initial tags.
$conflict2 = p7_scheduler_post( 'scheduler-existing-target' );
$manual_en = article( rest( 'translate-content', [ 'post_id' => $conflict2, 'target_language' => 'en' ] ), 'existing English before initial publication' );
$manual_ja = article( rest( 'translate-content', [ 'post_id' => $conflict2, 'target_language' => 'ja' ] ), 'existing Japanese draft before initial publication' );
wp_update_post( [ 'ID' => $manual_en, 'post_status' => 'publish' ] );
$original_bodies = [ get_post_field( 'post_content', $manual_en, 'raw' ), get_post_field( 'post_content', $manual_ja, 'raw' ) ];
$fallback_tag = term( "$prefix Scheduler fallback 技术标签", 'post_tag' );
$before_fallback = count( $requests );
p7_scheduler_publish( $conflict2, [ $fallback_tag ] );
check( count( SWQ_Multilingual_Relations::auto_status( $conflict2 )['tasks'] ) === 1, 'initial tag work first belongs to the article task' );
p7_drain();
$fallback_tasks = SWQ_Multilingual_Relations::auto_status( $conflict2 )['tasks'];
$fallback_post = $fallback_tasks['swq_ml_auto_task_post_' . $conflict2];
check( 'reused' === $fallback_post['targets']['en']['status'] && 'failed' === $fallback_post['targets']['ja']['status'], 'reuse and protected manual draft remain explicit terminal states' );
check( p7_scheduler_assigned( $conflict2, $fallback_tag, 'en' ) && pll_get_term( $fallback_tag, 'ja' ) && 'draft' === get_post_status( $manual_ja ) && ! has_term( pll_get_term( $fallback_tag, 'ja' ), 'post_tag', $manual_ja ), 'unmet initial tags fall back to genuine work without editing target draft' );
check( $original_bodies === [ get_post_field( 'post_content', $manual_en, 'raw' ), get_post_field( 'post_content', $manual_ja, 'raw' ) ] && count( $requests ) - $before_fallback === 2, 'existing article bodies protected, only two necessary term model requests' );

// Native fourth language expansion, the first publish hook is not a two-language assumption.
update_option( 'swq_ml_auto_targets', [ 'en', 'ja', 'de' ] );
$fourth2 = p7_scheduler_post( 'scheduler-fourth' );
$fourth_tag = term( "$prefix Scheduler fourth 技术标签", 'post_tag' );
p7_scheduler_publish( $fourth2, [ $fourth_tag ] );
check( count( SWQ_Multilingual_Relations::auto_status( $fourth2 )['tasks'] ) === 1, 'fourth language first publication shares single article responsibility' );
p7_scheduler_pending( $fourth2, $fourth_tag, [ 'en', 'ja', 'de' ] );
p7_drain();
foreach ( [ 'en', 'ja', 'de' ] as $language ) {
	check( 'publish' === get_post_status( pll_get_post( $fourth2, $language ) ) && p7_scheduler_assigned( $fourth2, $fourth_tag, $language ), 'same real publication and verified tag ' . $language );
}
check( count( p7_scheduler_receipts( $fourth2 ) ) === 3, 'fourth language verified no redundant cache work' );
check( ! array_filter( array_slice( $requests, $pre_wire ), static fn( $r ) => $r['model'] !== 'gpt-6.2-sol' || $r['effort'] !== 'xhigh' || $r['max'] !== 128000 || $r['stream'] !== false ), 'scheduler real wire policy unchanged' );
echo "PASS P7 scheduler: 12 tags, 24 pre-existing target records, same handoff, genuine mixed work, lock, recovery, merge and fourth language; model and publication HTTP simulated\n";
