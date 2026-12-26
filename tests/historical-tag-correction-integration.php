<?php
/** Use the same disposable four-language fixture and safety checks as the ordinary merge regression. */
require __DIR__ . '/multilingual-integration.php';

function correction_group( string $label, string $language, string $name ): array {
	global $prefix;
	$map = [];
	foreach ( [ 'en', 'ja', 'zh' ] as $lang ) {
		$map[$lang] = term_fixture( $lang === $language ? $name : "$prefix $label $lang", $lang );
	}
	ok( pll_save_term_translations( $map ), 'fixture group' );
	return $map;
}

function correction_review( array $source, array $target, string $lang ): array {
	return [
		'status' => 'approved', 'purpose' => 'confirmed',
		'evidence_sha256' => hash( 'sha256', 'fixture translation review' ), 'evidence_row' => 'fixture-' . $source['zh'],
		'source_id' => $source['zh'], 'source_language' => 'zh', 'source_name' => get_term( $source['zh'] )->name,
		'old_id' => $source[$lang], 'old_name' => get_term( $source[$lang] )->name,
		'language' => $lang, 'target_id' => $target[$lang], 'name' => get_term( $target[$lang] )->name,
		'source_group' => $source, 'target_group' => $target,
	];
}

function correction_record( array $review ): string {
	$id = hash( 'sha256', wp_json_encode( $review ) );
	add_option( 'swq_ml_tag_review_' . $id, $review, '', false );
	return $id;
}

function correction_error( $result, string $code, string $label ): void {
	check( is_wp_error( $result ) && $result->get_error_code() === $code, $label );
}

function approve_correction( array $plan ) {
	return SWQ_Multilingual_Relations::correct_tag( $plan['review_id'], $plan['id'], $plan['member_approval'] );
}

$old = correction_group( 'old', 'en', "$prefix 历史名称" );
$keep = correction_group( 'keep', 'en', "$prefix approved" );
$review = correction_review( $old, $keep, 'en' );
$key = correction_record( $review );
$before_calls = $translation_calls;
correction_error( SWQ_Multilingual_Relations::correct_tag( str_repeat( 'a', 64 ) ), 'swq_ml_review_invalid', 'missing trusted record' );
foreach ( [ 'evidence_sha256' => '', 'evidence_row' => '', 'status' => 'pending', 'purpose' => 'hold' ] as $field => $value ) {
	$invalid = array_replace( $review, [ $field => $value ] );
	correction_error( SWQ_Multilingual_Relations::correct_tag( correction_record( $invalid ) ), 'swq_ml_review_invalid', "unapproved $field" );
}
foreach ( [ 'name' => "$prefix other", 'target_id' => $keep['ja'], 'source_id' => $keep['zh'], 'old_name' => 'stale', 'source_name' => 'stale' ] as $field => $value ) {
	$invalid = array_replace( $review, [ $field => $value ] );
	correction_error( SWQ_Multilingual_Relations::correct_tag( correction_record( $invalid ) ), 'swq_ml_review_identity', "incorrect $field" );
}
correction_error( SWQ_Multilingual_Relations::preview_merge( $old['en'], $keep['en'], 'en', $review['name'] ), 'swq_ml_no_collision', 'ordinary merge still rejects different names' );
check( SWQ_Multilingual_Relations::resolve_term( $old['zh'], 'en', 'zh' ) === $old['en'], 'ordinary resolution still reuses existing target' );
correction_error( SWQ_Multilingual_Relations::resolve_term( $old['zh'], 'en', 'zh', $review['name'] ), 'swq_ml_existing_name_mismatch', 'ordinary resolver cannot replace historical tag' );
$extra = term_fixture( "$prefix independent", 'en' );
$draft = post_fixture( "$prefix draft", 'en', [ $old['en'], $extra ] );
$published = post_fixture( "$prefix published", 'en', [ $old['en'], $keep['en'], $extra ] );
ok( wp_update_post( [ 'ID' => $published, 'post_status' => 'publish' ], true ), 'publish fixture' );
$ja_post = post_fixture( "$prefix ja draft", 'ja', [ $old['ja'] ] );
$plan = ok( SWQ_Multilingual_Relations::correct_tag( $key ), 'reviewed preview' );
check( $plan['type'] === 'historical_correction' && $plan['keep'] === $keep && count( $plan['dispositions'] ) === 3, 'retains the approved target group, with explicit dispositions' );
check( count( $plan['urls'] ) === 6 && $plan['article_state'][$draft]['status'] === 'draft' && $plan['article_state'][$published]['status'] === 'publish', 'archive and article snapshots' );
check( same_set( $plan['article_state'][$published]['after'], [ $keep['en'], $extra ] ), 'co-assignment deduplicated in preview' );
correction_error( SWQ_Multilingual_Relations::execute_plan( $plan ), 'swq_ml_plan_invalid', 'ordinary execution rejects typed correction' );
correction_error( SWQ_Multilingual_Relations::correct_tag( $key, $plan['id'] ), 'swq_ml_members_unapproved', 'plan alone cannot authorize retirement' );
correction_error( SWQ_Multilingual_Relations::correct_tag( $key, $plan['id'], 'en:' . $old['en'] . ':' . $keep['en'] ), 'swq_ml_members_unapproved', 'missing other languages' );
correction_error( SWQ_Multilingual_Relations::correct_tag( $key, str_repeat( '0', 64 ), $plan['member_approval'] ), 'swq_ml_plan_stale', 'invalid fingerprint' );
$more = post_fixture( "$prefix concurrent", 'en', [ $keep['en'] ] );
correction_error( approve_correction( $plan ), 'swq_ml_plan_stale', 'target-side article changed after approval' );
$plan = ok( SWQ_Multilingual_Relations::correct_tag( $key ), 'updated preview' );
ok( wp_update_term( $old['en'], 'post_tag', [ 'name' => "$prefix changed" ] ), 'concurrent name change' );
correction_error( approve_correction( $plan ), 'swq_ml_review_identity', 'source identity changed after approval' );
ok( wp_update_term( $old['en'], 'post_tag', [ 'name' => $review['old_name'] ] ), 'restore fixture name' );
$plan = ok( SWQ_Multilingual_Relations::correct_tag( $key ), 'fresh preview' );
$interrupt = static function ( $id, $tax ) use ( $old ) {
	if ( 'post_tag' === $tax && $id === $old['ja'] ) {
		throw new RuntimeException( 'correction interrupted' );
	}
};
add_action( 'pre_delete_term', $interrupt, 1, 2 );
try {
	approve_correction( $plan );
	throw new RuntimeException( 'Expected interruption' );
} catch ( RuntimeException $error ) {
	check( $error->getMessage() === 'correction interrupted', 'interruption after first retirement' );
} finally {
	remove_action( 'pre_delete_term', $interrupt, 1 );
}
$journal = get_option( 'swq_ml_pending_tag_merge' );
check( $journal['status'] === 'linked' && $journal['id'] === $plan['id'], 'typed journal retained' );
$changed = $journal;
$changed['review']['name'] = 'altered';
update_option( 'swq_ml_pending_tag_merge', $changed, false );
correction_error( SWQ_Multilingual_Relations::resume_merge( $plan['id'] ), 'swq_ml_plan_invalid', 'tampered journal rejected' );
update_option( 'swq_ml_pending_tag_merge', $journal, false );
delete_option( 'swq_ml_tag_review_' . $key );
correction_error( SWQ_Multilingual_Relations::resume_merge( $plan['id'] ), 'swq_ml_plan_invalid', 'revoked review blocks recovery' );
correction_record( $review );
$done = ok( SWQ_Multilingual_Relations::resume_merge( $plan['id'] ), 'recover correction' );
check( $done['status'] === 'completed' && ! get_option( 'swq_ml_pending_tag_merge' ), 'recovery completed' );
verify_group( 'term', $keep, 'retained group' );
foreach ( [ $draft, $published ] as $post ) {
	check( same_set( tags_of( $post ), [ $extra, $keep['en'] ] ), 'all source articles migrated with unrelated tags' );
}
check( tags_of( $ja_post ) === [ $keep['ja'] ] && tags_of( $more ) === [ $keep['en'] ], 'Japanese and target-only associations preserved' );
check( approve_correction( $plan ) === $done && SWQ_Multilingual_Relations::resume_merge( $plan['id'] ) === $done, 'repeat execution and recovery return completed receipt' );

$ja_keep = correction_group( 'approved Japanese', 'ja', "$prefix 正式語" );
$first = correction_group( 'first', 'ja', "$prefix 旧語一" );
$second = correction_group( 'second', 'ja', "$prefix 旧語二" );
$first_key = correction_record( correction_review( $first, $ja_keep, 'ja' ) );
$second_key = correction_record( correction_review( $second, $ja_keep, 'ja' ) );
$first_plan = ok( SWQ_Multilingual_Relations::correct_tag( $first_key ), 'Japanese correction' );
$second_plan = ok( SWQ_Multilingual_Relations::correct_tag( $second_key ), 'shared target preview' );
ok( approve_correction( $first_plan ), 'first shared correction' );
correction_error( approve_correction( $second_plan ), 'swq_ml_plan_stale', 'even an empty group changes the shared target fingerprint' );
$second_plan = ok( SWQ_Multilingual_Relations::correct_tag( $second_key ), 'renew shared target plan' );
ok( approve_correction( $second_plan ), 'second shared correction' );
verify_group( 'term', $ja_keep, 'Japanese target group' );

$multi = correction_group( 'multiple', 'en', "$prefix multi formal" );
$other = correction_group( 'other', 'en', "$prefix multi other" );
$duplicate = term_fixture( get_term( $multi['en'] )->name, 'en', 'post_tag', [ 'slug' => "$prefix-multi-duplicate" ] );
pll_save_term_translations( [ 'en' => $duplicate, 'zh' => $other['zh'], 'ja' => $other['ja'] ] );
$source = correction_group( 'source', 'en', "$prefix multi old" );
$review = correction_review( $source, $multi, 'en' );
correction_error( SWQ_Multilingual_Relations::correct_tag( correction_record( $review ) ), 'swq_ml_review_ambiguous', 'multiple targets require a reviewed choice' );
$review['candidate_ids'] = [ $multi['en'], $duplicate ];
$key = correction_record( $review );
$plan = ok( SWQ_Multilingual_Relations::correct_tag( $key ), 'explicit multi-target review' );
check( $plan['keep'] === $multi && $plan['matches'] === $review['candidate_ids'], 'selected target is bound, other target untouched' );
$third_group = wp_get_object_terms( $duplicate, 'term_translations', [ 'fields' => 'ids' ] )[0];
$third = raw_map( $duplicate, 'term' );
ok( wp_update_term( $third_group, 'term_translations', [ 'description' => wp_slash( serialize( array_replace( $third, [ 'zh' => $source['zh'] ] ) ) ) ] ), 'simulate third group claim' );
correction_error( approve_correction( $plan ), 'swq_ml_group_invalid', 'third group claim blocks correction' );
ok( wp_update_term( $third_group, 'term_translations', [ 'description' => wp_slash( serialize( $third ) ) ] ), 'restore third group fixture' );
$extra_member = term_fixture( "$prefix unexpected member", 'en' );
$group_id = array_key_first( $plan['groups'] );
ok( wp_set_object_terms( $extra_member, [ (int) $group_id ], 'term_translations' ), 'simulate unexpected physical member' );
correction_error( approve_correction( $plan ), 'swq_ml_group_invalid', 'unexpected physical membership blocks correction' );
check( $translation_calls === $before_calls, 'no translation calls during correction' );
echo "PASS historical tag corrections, $checks total checks.\n";
