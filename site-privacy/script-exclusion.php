<?php
// Appended to the shared WPCode PHP snippet with the reviewed loader IDs.
add_filter( 'wpcode_snippet_output', static function ( $output, $snippet ) use ( $swq_privacy_snippet_ids ) {
	if ( ! in_array( (int) $snippet->get_id(), $swq_privacy_snippet_ids, true ) || ! is_page() ) {
		return $output;
	}
	$policy = (int) get_option( 'wp_page_for_privacy_policy' );
	if ( ! $policy ) {
		return $output;
	}
	$current = get_queried_object_id();
	if ( $current === $policy ) {
		return '';
	}
	$translations = function_exists( 'pll_get_post_translations' ) ? pll_get_post_translations( $policy ) : [];
	return in_array( $current, $translations, true ) ? '' : $output;
}, 10, 2 );
