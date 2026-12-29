<?php
/** Run inside the marked, disposable WP fixture with an empty private test directory. */
if ( PHP_SAPI !== 'cli' || ! defined( 'ABSPATH' ) ) { exit( 1 ); }
require_once dirname( __DIR__ ) . '/tools/internal-link-repair.php';
require_once dirname( __DIR__ ) . '/swq-internal-links/resolution.php';
$dir = $args[0] ?? '';
SWQ_Internal_Link_Repair::require_fixture( $dir );
if ( ! $dir || ! is_dir( $dir ) || array_diff( scandir( $dir ), [ '.', '..' ] ) ) {
	throw new RuntimeException( 'Use an empty fixture test directory' );
}

function repair_check( bool $ok, string $test ): void {
	if ( ! $ok ) { throw new RuntimeException( "FAIL $test" ); }
	echo "PASS $test\n";
}

function repair_refuses( callable $call, string $reason ): void {
	try { $call(); }
	catch ( RuntimeException $e ) {
		repair_check( str_ends_with( $e->getMessage(), $reason ), "blocked $reason" );
		return;
	}
	throw new RuntimeException( "Expected refusal: $reason" );
}

function repair_edit( int $id, array $fields ): void {
	$result = SWQ_Multilingual_Relations::run_without_date_sync( static fn() => wp_update_post( wp_slash( [ 'ID' => $id ] + $fields ), true ) );
	if ( $id !== $result ) { throw new RuntimeException( 'Test edit failed' ); }
}

function repair_group( string $body, array $languages = [ 'zh','en','ja' ] ): array {
	$map = [];
	foreach ( $languages as $lang ) {
		$id = wp_insert_post( wp_slash( [
			'post_title' => 'Local link test ' . $lang, 'post_content' => $body, 'post_type' => 'post',
			'post_status' => 'draft', 'meta_input' => [ '_slytranslate_generated' => 1 ],
		] ), true );
		if ( is_wp_error( $id ) ) { throw new RuntimeException( 'Fixture insert failed' ); }
		pll_set_post_language( $id, $lang );
		$map[$lang] = $id;
	}
	pll_save_post_translations( $map );
	foreach ( $map as $id ) { repair_edit( $id, [ 'post_status' => 'publish' ] ); }
	return $map;
}

// Let Yoast create real permalink rows for the synthetic fixture even in local mode.
add_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' );
$ref = repair_group( '<p>Target</p>' );
$url = get_permalink( $ref['zh'] );
$body = "<!-- wp:paragraph --><p><a href='$url'>See also</a> <a href='$url?x=2'>Query</a></p><!-- /wp:paragraph -->";
$body .= '<!-- wp:code --><pre><code><samp custom-test="keep">cmd</samp></code></pre><!-- /wp:code -->';
$group = repair_group( $body );
$site = [
	'home' => get_option( 'home' ), 'structure' => get_option( 'permalink_structure' ),
	'source' => pll_default_language(), 'domains' => get_option( 'polylang' )['domains'], 'mode' => 3,
];
$posts = [];
foreach ( [ $group, $ref ] as $map ) {
	foreach ( $map as $lang => $id ) {
		$posts[$id] = [
			'id' => $id, 'langs' => [ $lang ], 'groups' => [ $map['zh'] => $map ], 'urls' => [ get_permalink( $id ) ],
			'status' => 'publish', 'locked' => false, 'date' => get_post( $id )->post_date,
		];
	}
}
$core = new SWQ_Internal_Links( $site, $posts );
$links = SWQ_Link_Reader::read( $body );
$plans = [];
foreach ( [ 'en','ja' ] as $lang ) {
	$id = $group[$lang];
	[ $plans[$id], $expected[$id] ] = $core->plan( $id, $lang, $body, $body, $core->compare( $id, $lang, $links, $links ) );
	repair_check( 1 === count( $plans[$id]['changes'] ) && str_contains( $expected[$id], "$url?x=2" ), "ordinary and query $lang" );
}
$path = "$dir/plan.json";
file_put_contents( $path, json_encode( $plans, JSON_THROW_ON_ERROR ) );
$sha = hash_file( 'sha256', $path );
$run = static fn( $mode = 'apply', $scope = [] ) => SWQ_Internal_Link_Repair::run( $mode, $path, $sha, $scope );
$en = $group['en'];
$ja = $group['ja'];
$target = $ref['en'];
$read = static fn( $id ) => get_post_field( 'post_content', $id, 'raw' );
$edit = $body . '<p>Independent edit</p>';
repair_refuses( static fn() => SWQ_Internal_Link_Repair::run( 'apply', $path, str_repeat( '0', 64 ) ), 'approval' );
repair_edit( $en, [ 'post_content' => $edit ] );
repair_refuses( $run, 'content_changed' );
repair_check( $read( $en ) === $edit, 'preserve independent edit' );
repair_edit( $en, [ 'post_content' => $body ] );
repair_edit( $group['zh'], [ 'post_content' => $edit ] );
repair_refuses( $run, 'input_changed' );
repair_edit( $group['zh'], [ 'post_content' => $body ] );
$terms = wp_get_object_terms( $target, 'post_translations', [ 'fields' => 'ids' ] );
wp_remove_object_terms( $target, $terms, 'post_translations' );
repair_refuses( $run, 'relationship' );
wp_set_object_terms( $target, $terms, 'post_translations' );
repair_edit( $target, [ 'post_status' => 'draft' ] );
repair_refuses( $run, 'proposal_changed' );
repair_edit( $target, [ 'post_status' => 'publish' ] );
$hidden = $posts;
$hidden[$target]['status'] = 'draft';
$prior = new SWQ_Internal_Links( $site, $hidden );
repair_check( 'unavailable' === $prior->compare( $en, 'en', $links, $links )[0]['category']
	&& 'candidates' === $core->compare( $en, 'en', $links, $links )[0]['category'], 'late target eligible on fresh preview' );
$drift = static fn( $url, $post ) => $post->ID === $target ? $url . 'moved/' : $url;
add_filter( 'post_link', $drift, 99, 2 );
repair_refuses( $run, 'proposal_changed' );
remove_filter( 'post_link', $drift, 99 );
$fail = static fn( $empty, $post ) => $en === (int) ( $post['ID'] ?? 0 ) || $empty;
add_filter( 'wp_insert_post_empty_content', $fail, 10, 2 );
repair_refuses( $run, 'save_failed' );
remove_filter( 'wp_insert_post_empty_content', $fail );
$corrupt = static function ( $id ) use ( $en, &$corrupt ) {
	if ( $en !== $id ) { return; }
	remove_action( 'wp_after_insert_post', $corrupt );
	repair_edit( $en, [ 'post_content' => '<p>Unexpected saved result</p>' ] );
};
add_action( 'wp_after_insert_post', $corrupt );
repair_refuses( $run, 'readback' );
repair_check( ! SWQ_Internal_Link_Repair::saving( $en ) && $read( $en ) === $body && $read( $ja ) === $body, 'rollback and hook cleanup' );
$stop = static function ( $id ) use ( $ja ) { if ( $id === $ja ) { throw new RuntimeException( 'interrupted' ); } };
repair_check( wp_kses_post( $body ) !== $body, 'KSES would change the code fixture' );
add_filter( 'content_save_pre', 'wp_filter_post_kses' );
add_action( 'pre_post_update', $stop );
repair_refuses( $run, 'interrupted' );
remove_action( 'pre_post_update', $stop );
remove_filter( 'content_save_pre', 'wp_filter_post_kses' );
repair_check( $read( $en ) === $expected[$en] && $read( $ja ) === $body, 'only first article committed' );
repair_check( $run() === [ $en => 'already_applied', $ja => 'applied' ], 'resume when target is public again' );
repair_check( $run( 'apply', [ 'lang' => 'ja' ] ) === [ $ja => 'already_applied' ], 'language filter' );
repair_edit( $en, [ 'post_content' => $edit ] );
repair_refuses( static fn() => $run( 'restore' ), 'content_changed' );
repair_check( $read( $en ) === $edit, 'restore preserves subsequent edits' );
repair_edit( $en, [ 'post_content' => $expected[$en] ] );
$backup = "$dir/backup-$sha/$en";
$original = file_get_contents( $backup );
file_put_contents( $backup, 'damaged synthetic backup' );
repair_refuses( static fn() => $run( 'restore' ), 'backup_mismatch' );
file_put_contents( $backup, $original );
repair_check( $run( 'restore', [ 'post' => (string) $en ] ) === [ $en => 'restored' ] && $read( $ja ) === $expected[$ja], 'targeted restore' );
repair_check( $run( 'restore' ) === [ $en => 'already_original', $ja => 'restored' ] && $read( $en ) === $body && $read( $ja ) === $body, 'idempotent restore' );

// A fresh proposal is strict. Replaying a completed edit must not require
// regenerating a proposal from today's source, indexes or publication state.
$ref = repair_group( '<p>Reference</p>', [ 'zh', 'en' ] );
$url = get_permalink( $ref['zh'] );
$html = "<p><a href='$url'>Earlier post</a></p>";
$pair = repair_group( $html, [ 'zh', 'en' ] );
$en = $pair['en'];
$links = SWQ_Link_Reader::read( $html );
$core = SWQ_Multilingual_Relations::locked( static fn() => SWQ_Internal_Links::live( $links, $links, $en ) );
[ $plan, $localized ] = $core->plan( $en, 'en', $html, $html, $core->compare( $en, 'en', $links, $links ) );
repair_check( 1 === count( $plan['changes'] ), 'two-language plan' );
$path = "$dir/pair.json";
file_put_contents( $path, json_encode( [ $en => $plan ], JSON_THROW_ON_ERROR ) );
$sha = hash_file( 'sha256', $path );
$run = static fn( $mode = 'apply' ) => SWQ_Internal_Link_Repair::run( $mode, $path, $sha )[$en];
repair_check( 'applied' === $run() && $localized === $read( $en ), 'first apply' );
$pair += repair_group( '<p>New peer</p>', [ 'ja' ] );
pll_save_post_translations( $pair );
repair_check( 'already_applied' === $run(), 'current group gained Japanese' );
$ref += repair_group( '<p>New reference peer</p>', [ 'ja' ] );
pll_save_post_translations( $ref );
repair_check( 'already_applied' === $run(), 'referenced group gained Japanese' );
if ( in_array( 'de', pll_languages_list(), true ) ) {
	$pair += repair_group( '<p>Fourth language</p>', [ 'de' ] );
	pll_save_post_translations( $pair );
	repair_check( 'already_applied' === $run() && pll_get_post( $en, 'de' ) === $pair['de'], 'fourth language added' );
}
foreach ( [ [ $pair, 'zh', 'article_identity' ], [ $ref, 'en', 'reference_identity' ] ] as [ $map, $lang, $error ] ) {
	$replacement = repair_group( '<p>Different article</p>', [ $lang ] );
	pll_save_post_translations( $replacement + $map );
	repair_refuses( static fn() => $run( 'restore' ), $error );
	pll_save_post_translations( $map );
	repair_check( $read( $en ) === $localized, 'never undo through a replaced member' );
}
foreach ( [ 'post_translations', 'language' ] as $taxonomy ) {
	$terms = wp_get_object_terms( $ref['en'], $taxonomy, [ 'fields' => 'ids' ] );
	wp_remove_object_terms( $ref['en'], $terms, $taxonomy );
	repair_refuses( static fn() => $run( 'restore' ), 'reference_identity' );
	wp_set_object_terms( $ref['en'], $terms, $taxonomy );
	repair_check( 'already_applied' === $run(), "required $taxonomy restored" );
}
repair_edit( $ref['en'], [ 'post_status' => 'draft' ] );
repair_check( 'restored' === $run( 'restore' ) && $html === $read( $en ), 'undo after new languages and reference withdrawal' );
repair_check( 'already_original' === $run( 'restore' ), 'second undo after additions' );
repair_edit( $ref['en'], [ 'post_status' => 'publish' ] );
repair_refuses( $run, 'proposal_changed' );
remove_filter( 'Yoast\WP\SEO\should_index_indexables', '__return_true' );
