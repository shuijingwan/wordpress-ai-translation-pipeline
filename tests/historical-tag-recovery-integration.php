<?php
/** Exercise interrupted corrections on the same disposable fixture as the ordinary merge tests. */
require __DIR__ . '/historical-tag-correction-integration.php';

function interrupt_correction( string $stage ): array {
	global $prefix;
	$label = $stage . '-' . bin2hex( random_bytes( 3 ) );
	$source = correction_group( "$label source", 'en', "$prefix $label old" );
	$target = correction_group( "$label target", 'en', "$prefix $label approved" );
	$extra = term_fixture( "$prefix $label protected", 'en' );
	$from = post_fixture( "$prefix $label from", 'en', [ $source['en'], $extra ] );
	$kept = post_fixture( "$prefix $label kept", 'en', [ $target['en'], $extra ] );
	$key = correction_record( correction_review( $source, $target, 'en' ) );
	$plan = ok( SWQ_Multilingual_Relations::correct_tag( $key ), 'stage preview' );
	$stop = static function ( $option, $previous, $value ) use ( $stage ) {
		if ( 'swq_ml_pending_tag_merge' === $option && $stage === $value['status'] ) {
			throw new RuntimeException( 'stage interrupted' );
		}
	};
	add_action( 'updated_option', $stop, 10, 3 );
	try {
		approve_correction( $plan );
		throw new RuntimeException( 'Missing interruption' );
	} catch ( RuntimeException $e ) {
		if ( 'stage interrupted' !== $e->getMessage() ) {
			throw $e;
		}
	} finally {
		remove_action( 'updated_option', $stop, 10 );
	}
	return [ $plan, $from, $kept, $extra ];
}

function reject_drift( string $label, array $plan, callable $restore ): void {
	global $failures;
	$result = SWQ_Multilingual_Relations::resume_merge( $plan['id'] );
	$pending = get_option( 'swq_ml_pending_tag_merge' );
	$blocked = is_wp_error( $result ) && ( $pending['id'] ?? '' ) === $plan['id'] && ! get_option( 'swq_ml_tag_merge_' . $plan['id'] );
	echo ( $blocked ? 'PASS ' : 'FAIL ' ) . $label . ' ' . ( is_wp_error( $result ) ? $result->get_error_code() : $result['status'] ) . "\n";
	if ( ! $blocked ) {
		$failures[] = $label;
	}
	$restore();
	if ( $pending ) {
		ok( SWQ_Multilingual_Relations::resume_merge( $plan['id'] ), 'resume after fixture restored' );
	}
}

$failures = [];
foreach ( [ 'migrated', 'linked', 'deleted' ] as $stage ) {
	[ $plan, $from, $kept, $extra ] = interrupt_correction( $stage );
	$post = 'deleted' === $stage ? $kept : $from;
	ok( wp_update_post( [ 'ID' => $post, 'post_status' => 'publish' ], true ), 'change fixture status' );
	reject_drift( "HC-001 $stage article status", $plan, static fn() => wp_update_post( [ 'ID' => $post, 'post_status' => 'draft' ], true ) );

	[ $plan, $from, $kept, $extra ] = interrupt_correction( $stage );
	ok( wp_remove_object_terms( $kept, [ $extra ], 'post_tag' ), 'lose protected tag' );
	reject_drift( "HC-001 $stage retained article protection", $plan, static fn() => wp_add_object_terms( $kept, [ $extra ], 'post_tag' ) );

	[ $plan ] = interrupt_correction( $stage );
	$foreign = correction_group( "$stage third", 'en', "$prefix $stage third" );
	$group_id = wp_get_object_terms( $foreign['en'], 'term_translations', [ 'fields' => 'ids' ] )[0];
	$raw = raw_map( $foreign['en'], 'term' );
	$claim = 'deleted' === $stage ? $plan['b']['en'] : $plan['keep']['en'];
	ok( wp_update_term( $group_id, 'term_translations', [ 'description' => wp_slash( serialize( array_replace( $raw, [ 'en' => $claim ] ) ) ) ] ), 'third group claim' );
	reject_drift( "HC-002 $stage reverse claim", $plan, static fn() => wp_update_term( $group_id, 'term_translations', [ 'description' => wp_slash( serialize( $raw ) ) ] ) );
}

[ $plan, $from ] = interrupt_correction( 'linked' );
pll_set_post_language( $from, 'ja' );
reject_drift( 'HC-001 linked source language', $plan, static fn() => pll_set_post_language( $from, 'en' ) );

[ $plan, $from, $kept ] = interrupt_correction( 'migrated' );
$additional = term_fixture( "$prefix concurrent additional tag", 'en' );
foreach ( [ $from, $kept ] as $post ) {
	ok( wp_add_object_terms( $post, [ $additional ], 'post_tag' ), 'add legitimate independent tag' );
}
ok( SWQ_Multilingual_Relations::resume_merge( $plan['id'] ), 'resume with additional tags' );
check( in_array( $additional, tags_of( $from ), true ) && in_array( $additional, tags_of( $kept ), true ), 'HC-001 concurrent additions survive recovery' );

foreach ( [ 'missing', 'wrong', 'unrelated' ] as $case ) {
	[ $plan ] = interrupt_correction( 'deleted' );
	$aliases = get_option( 'swq_ml_tag_aliases' );
	$changed = $aliases;
	$id = $plan['b']['en'];
	if ( 'wrong' === $case ) {
		$changed[$id] = $plan['keep']['ja'];
	} else {
		unset( $changed[ 'missing' === $case ? $id : $old['en'] ] );
	}
	update_option( 'swq_ml_tag_aliases', $changed, false );
	reject_drift( "HC-003 deleted $case alias", $plan, static fn() => update_option( 'swq_ml_tag_aliases', $aliases, false ) );
}
[ $plan ] = interrupt_correction( 'linked' );
$journal = get_option( 'swq_ml_pending_tag_merge' );
update_option( 'swq_ml_pending_tag_merge', array_replace( $journal, [ 'status' => 'deleted' ] ), false );
reject_drift( 'HC-003 deleted stage with live tags', $plan, static fn() => update_option( 'swq_ml_pending_tag_merge', $journal, false ) );

[ $plan ] = interrupt_correction( 'deleted' );
$aliases = get_option( 'swq_ml_tag_aliases' );
$damage = static function () use ( $plan, $aliases ) {
	$changed = $aliases;
	unset( $changed[$plan['b']['zh']] );
	update_option( 'swq_ml_tag_aliases', $changed, false );
};
add_action( 'swq_multilingual_tag_merge_completed', $damage );
reject_drift( 'HC-003 completion hook removes alias', $plan, static function () use ( $damage, $aliases ) {
	remove_action( 'swq_multilingual_tag_merge_completed', $damage );
	update_option( 'swq_ml_tag_aliases', $aliases, false );
} );
check( ! $failures, 'all phase drift rejected: ' . implode( ', ', $failures ) );
echo "PASS phase recovery checks.\n";
