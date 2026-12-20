<?php
/** Run only against the disposable instance described in docs/multilingual-p0.md. */
if ( PHP_SAPI !== 'cli' || $argc !== 2 ) {
	fwrite( STDERR, "Usage: php multilingual-integration.php /absolute/path/to/local-fixture\n" );
	exit( 2 );
}
$root = realpath( $argv[1] );
$local_root = realpath( __DIR__ . '/../tmp' );
if ( ! $root || ! ( ( $local_root && str_starts_with( $root, $local_root . '/' ) ) || str_starts_with( $root, '/tmp/' ) ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'Use an explicitly marked disposable WordPress fixture under tmp.' );
}
$_SERVER['HTTP_HOST'] = 'zh.swq-p0.test';
$_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) ) {
	throw new RuntimeException( 'Refusing to modify any database other than the local P0 fixture.' );
}
wp_set_current_user( 1 );
$prefix = 'p0-' . bin2hex( random_bytes( 4 ) );
$checks = 0;
$translations = [];
$translation_calls = 0;
add_filter( 'swq_ml_term_translation', static function ( $value, $text, $to, $from ) use ( &$translations, &$translation_calls ) {
	$translation_calls++;
	return $translations[$text][$to] ?? new WP_Error( 'unexpected_fixture_translation', "No fixed translation for $text -> $to" );
}, 10, 4 );
add_filter( 'pre_http_request', static function () { throw new RuntimeException( 'HTTP is forbidden in the integration fixture.' ); }, PHP_INT_MAX );

function check( $condition, string $label ): void {
	global $checks;
	if ( ! $condition ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	$checks++;
	echo "PASS $label\n";
}
function ok( $value, string $label ) {
	if ( is_wp_error( $value ) ) { throw new RuntimeException( $label . ': ' . $value->get_error_code() . ' ' . $value->get_error_message() . ' ' . json_encode( $value->get_error_data() ) ); }
	if ( false === $value || null === $value ) { throw new RuntimeException( $label . ': false/null' ); }
	return $value;
}
function equal_map( array $a, array $b ): bool {
	ksort( $a ); ksort( $b ); return $a === $b;
}
function raw_map( int $id, string $kind ): array {
	global $wpdb;
	$tax = PLL()->model->$kind->get_tax_translations();
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT tt.description FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} tt ON r.term_taxonomy_id=tt.term_taxonomy_id WHERE r.object_id=%d AND tt.taxonomy=%s", $id, $tax ) );
	if ( count( $rows ) !== 1 ) { throw new RuntimeException( 'Expected one physical translation group for ' . $id ); }
	return unserialize( $rows[0], [ 'allowed_classes' => false ] );
}
function verify_group( string $kind, array $expected, string $label ): void {
	foreach ( $expected as $lang => $id ) {
		$actual = 'post' === $kind ? pll_get_post_translations( $id ) : pll_get_term_translations( $id );
		check( equal_map( $actual, $expected ) && equal_map( raw_map( $id, $kind ), $expected ), $label . ' member=' . $lang );
	}
}
function term_fixture( string $name, string $lang, string $taxonomy = 'post_tag', array $args = [] ): int {
	$r = ok( PLL()->model->term->insert( $name, $taxonomy, PLL()->model->get_language( $lang ), $args ), 'insert fixture term ' . $name );
	return (int) $r['term_id'];
}
function post_fixture( string $title, string $lang, array $tags = [], int $category = 0 ): int {
	$id = ok( wp_insert_post( [ 'post_title' => $title, 'post_content' => '<!-- wp:paragraph --><p>Fixture</p><!-- /wp:paragraph -->', 'post_type' => 'post', 'post_status' => 'draft', 'post_author' => 1, 'post_date' => '2026-01-02 03:04:05' ], true ), 'create fixture post' );
	pll_set_post_language( $id, $lang );
	if ( $tags ) { ok( wp_set_object_terms( $id, $tags, 'post_tag' ), 'assign fixture tags' ); }
	if ( $category ) { ok( wp_set_object_terms( $id, [ $category ], 'category' ), 'assign fixture category' ); }
	return $id;
}
function tags_of( int $post ): array {
	global $wpdb;
	$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT tt.term_id FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} tt ON r.term_taxonomy_id=tt.term_taxonomy_id WHERE r.object_id=%d AND tt.taxonomy='post_tag'", $post ) ) );
	sort( $ids ); return $ids;
}
function same_set( array $actual, array $expected ): bool {
	sort( $actual ); sort( $expected ); return $actual === $expected;
}

check( get_bloginfo( 'version' ) === '7.2' && POLYLANG_VERSION === '3.9.3' && get_file_data( WP_PLUGIN_DIR . '/slytranslate/slytranslate.php', [ 'version' => 'Version' ] )['version'] === '1.11.4', 'actual versions WordPress 7.2 / Polylang 3.9.3 / SlyTranslate 1.11.4' );
$adapter = \SlyTranslate\AI_Translate::get_adapter();
check( $adapter instanceof \SlyTranslate\PolylangAdapter && get_class( $adapter ) !== \SlyTranslate\PolylangAdapter::class, 'native adapter candidate extension selected' );

// Parent -> child -> grandchild created by the same exact term resolver.
$root_name = "$prefix 根"; $child_name = "$prefix 子"; $leaf_name = "$prefix 孫";
$root_cat = term_fixture( $root_name, 'zh', 'category' );
$child_cat = term_fixture( $child_name, 'zh', 'category', [ 'parent' => $root_cat ] );
$leaf_cat = term_fixture( $leaf_name, 'zh', 'category', [ 'parent' => $child_cat ] );
foreach ( [ 'en', 'ja', 'de' ] as $lang ) {
	$translations[$root_name][$lang] = "$prefix $lang root";
	$translations[$child_name][$lang] = "$prefix $lang child";
	$translations[$leaf_name][$lang] = "$prefix $lang leaf";
	$r = ok( SWQ_Multilingual_Relations::resolve_term( $leaf_cat, $lang, 'zh' ), 'resolve nested category' );
	check( (int) get_term( $r )->parent === (int) pll_get_term( $child_cat, $lang ) && (int) get_term( pll_get_term( $child_cat, $lang ) )->parent === (int) pll_get_term( $root_cat, $lang ), 'mapped parent chain ' . $lang );
}
verify_group( 'term', pll_get_term_translations( $leaf_cat ), 'four-language category' );

// Native article creation, existing translation and fourth language with raw DB evidence.
$source_name = "$prefix 中文标签";
$zt = term_fixture( $source_name, 'zh' );
$translations[$source_name] = [ 'en' => "$prefix English", 'ja' => "$prefix 日本語", 'de' => "$prefix Deutsch" ];
$zp = post_fixture( "$prefix source article", 'zh', [ $zt ], $leaf_cat );
$en = ok( $adapter->create_translation( $zp, 'en', [ 'post_title' => 'English title', 'post_content' => '<!-- wp:paragraph --><p>English body</p><!-- /wp:paragraph -->', 'post_excerpt' => 'English excerpt', 'post_status' => 'draft' ] ), 'native create en' );
verify_group( 'post', [ 'zh' => $zp, 'en' => $en ], 'initial bilingual relation' );
check( same_set( tags_of( $en ), [ pll_get_term( $zt, 'en' ) ] ), 'normal article creates translated tag and assigns it' );
$ja = ok( $adapter->create_translation( $zp, 'ja', [ 'post_title' => '日本語題名', 'post_content' => '<!-- wp:paragraph --><p>本文</p><!-- /wp:paragraph -->', 'post_status' => 'draft' ] ), 'native create ja' );
verify_group( 'post', [ 'zh' => $zp, 'en' => $en, 'ja' => $ja ], 'three-language article relation' );
$de = ok( $adapter->create_translation( $zp, 'de', [ 'post_title' => 'Deutsch', 'post_content' => '<!-- wp:paragraph --><p>Deutsch</p><!-- /wp:paragraph -->', 'post_status' => 'draft' ] ), 'native create de' );
$four = [ 'zh' => $zp, 'en' => $en, 'ja' => $ja, 'de' => $de ];
verify_group( 'post', $four, 'four-language article relation' );
$over = ok( $adapter->create_translation( $zp, 'en', [ 'overwrite' => true, 'post_title' => 'Updated English', 'post_content' => '<!-- wp:paragraph --><p>Updated</p><!-- /wp:paragraph -->', 'post_status' => 'draft' ] ), 'native overwrite en' );
check( (int) $over === (int) $en && get_post( $en )->post_title === 'Updated English' && get_post_status( $en ) === 'draft', 'overwrite retains ID and draft status, updates content' );
verify_group( 'post', $four, 'overwrite preserves all languages' );
verify_group( 'term', [ 'zh' => $zt, 'en' => pll_get_term( $zt, 'en' ), 'ja' => pll_get_term( $zt, 'ja' ), 'de' => pll_get_term( $zt, 'de' ) ], 'four-language tag relation' );

// Post groups can unite only when there is no same-language collision.
$p1 = post_fixture( "$prefix p1", 'zh', [], $root_cat );
$p2 = post_fixture( "$prefix p2", 'en', [], pll_get_term( $root_cat, 'en' ) );
$p3 = post_fixture( "$prefix p3", 'ja', [], pll_get_term( $root_cat, 'ja' ) );
$p4 = post_fixture( "$prefix p4", 'de', [], pll_get_term( $root_cat, 'de' ) );
pll_save_post_translations( [ 'zh' => $p1, 'en' => $p2 ] );
pll_save_post_translations( [ 'ja' => $p3, 'de' => $p4 ] );
check( $adapter->link_translation( $p1, $p3, 'ja' ), 'disjoint article groups unite' );
verify_group( 'post', [ 'zh' => $p1, 'en' => $p2, 'ja' => $p3, 'de' => $p4 ], 'disjoint group union' );
check( ! $adapter->link_translation( $p1, $en, 'en' ), 'conflicting existing article groups rejected' );
verify_group( 'post', $four, 'conflict did not alter original article group' );

// Guard the private Polylang copy fallback even if a shared path accidentally assigns a missing cross-language tag.
$unresolved = term_fixture( "$prefix unresolved fallback", 'zh' );
$unrelated = term_fixture( "$prefix unrelated guard", 'en' );
$guard_post = post_fixture( "$prefix guard post", 'en', [ $unrelated ], pll_get_term( $root_cat, 'en' ) );
SWQ_Multilingual_Relations::locked( static function () use ( $guard_post, $unresolved ) {
	return wp_add_object_terms( $guard_post, $unresolved, 'post_tag' );
} );
// This deliberately bypasses the adapter preflight. The raw Core caller may retain
// the wrong-language relationship it explicitly added; the shared guard must not
// create a second term, and must not remove any existing valid tag.
check( ! pll_get_term( $unresolved, 'en' ) && in_array( $unrelated, tags_of( $guard_post ), true ), 'managed Polylang CRUD fallback cannot create an untranslated copy or remove an unrelated tag' );
wp_remove_object_terms( $guard_post, $unresolved, 'post_tag' );

// Exact-name reconciliation, cross-language/slug collisions and no model call on re-run.
$name = "$prefix exact name"; $same = term_fixture( $name, 'en' );
$s1 = term_fixture( "$prefix source exact", 'zh' );
check( ok( SWQ_Multilingual_Relations::resolve_term( $s1, 'en', 'zh', $name ), 'resolve exact' ) === $same, 'reuse exact target-language name' );
$calls = $translation_calls;
check( ok( SWQ_Multilingual_Relations::resolve_term( $s1, 'en', 'zh' ), 'resolve repeat' ) === $same && $translation_calls === $calls, 'repeat reuses existing relation without model' );
$slug_name = "$prefix same-slug"; $slug_holder = term_fixture( "$prefix same slug", 'en', 'post_tag', [ 'slug' => sanitize_title( $slug_name ) ] );
$s2 = term_fixture( "$prefix source slug", 'zh' );
$n2 = ok( SWQ_Multilingual_Relations::resolve_term( $s2, 'en', 'zh', $slug_name ), 'resolve slug collision' );
check( $n2 !== $slug_holder && get_term( $n2 )->name === $slug_name && get_term( $slug_holder )->name !== $slug_name, 'different names sharing a slug are not merged' );
$other_name = "$prefix identical across languages"; $foreign = term_fixture( $other_name, 'de' );
$s3 = term_fixture( "$prefix source foreign", 'zh' );
$n3 = ok( SWQ_Multilingual_Relations::resolve_term( $s3, 'en', 'zh', $other_name ), 'resolve foreign name' );
check( $n3 !== $foreign && pll_get_term_language( $foreign ) === 'de' && pll_get_term_language( $n3 ) === 'en', 'different-language same-name tag is not reused or reassigned' );

// Core rejects names case-insensitively even though the business identity is exact.
$lower = "$prefix cookie";
$upper = "$prefix Cookie";
$case_source = term_fixture( "$prefix case source", 'zh' );
$case_holder = term_fixture( $lower, 'ja', 'post_tag', [ 'slug' => sanitize_title( $lower ) . '-ja' ] );
$case_target = ok( SWQ_Multilingual_Relations::resolve_term( $case_source, 'ja', 'zh', $upper ), 'resolve different-case name with distinct URL' );
check( $case_target !== $case_holder && get_term( $case_target )->name === $upper && get_term( $case_holder )->name === $lower && get_term( $case_target )->slug !== get_term( $case_holder )->slug, 'different-case exact names remain separate and obtain valid distinct URLs' );
check( pll_get_term( $case_source, 'ja' ) === $case_target && ! pll_get_term( $case_holder, 'zh' ), 'case-distinct target never merges or reassigns the other group' );

$technical_name = "$prefix yii\\\\db\\\\Expression";
$technical_source = term_fixture( "$prefix technical source", 'zh' );
$first_orphan = term_fixture( wp_slash( $technical_name ), 'ja', 'post_tag', [ 'slug' => "$prefix-technical-orphan-1" ] );
$second_orphan = term_fixture( wp_slash( $technical_name ), 'ja', 'post_tag', [ 'slug' => "$prefix-technical-orphan-2" ] );
$technical_target = ok( SWQ_Multilingual_Relations::resolve_term( $technical_source, 'ja', 'zh', $technical_name ), 'resolve name with literal backslashes and orphan candidates' );
check( get_term( $technical_target )->name === $technical_name && pll_get_term( $technical_source, 'ja' ) === $technical_target, 'exact technical name survives WordPress query unslashing' );
check( $technical_target === $first_orphan && ! get_term( $second_orphan, 'post_tag' ) && SWQ_Multilingual_Relations::canonical_term( $second_orphan ) === $first_orphan, 'exact technical-name orphan candidates reconcile through the normal Chinese-based merge' );
$same_technical_source = term_fixture( "$prefix second technical source", 'zh' );
$technical_reused = ok( SWQ_Multilingual_Relations::resolve_term( $same_technical_source, 'ja', 'zh', $technical_name ), 'merge identical technical name' );
check( $technical_reused === $technical_target && SWQ_Multilingual_Relations::canonical_term( $same_technical_source ) === $technical_source, 'identical backslash name reuses the actual target and canonical group' );

$symbol_name = strtr( substr( hash( 'sha256', $prefix ), 0, 24 ), '0123456789abcdef', '@@@@@@@@########' );
check( '' === sanitize_title( $symbol_name ), 'punctuation-only name has no natural slug' );
$symbol_source = term_fixture( $symbol_name, 'zh', 'post_tag', [ 'slug' => "$prefix-symbol" ] );
$symbol_en = term_fixture( $symbol_name, 'en', 'post_tag', [ 'slug' => "$prefix-symbol-en" ] );
ok( SWQ_Multilingual_Relations::link( 'term', [ 'zh' => $symbol_source, 'en' => $symbol_en ] ), 'link punctuation source group' );
$symbol_ja = ok( SWQ_Multilingual_Relations::resolve_term( $symbol_source, 'ja', 'zh', $symbol_name ), 'create punctuation name with independent URL' );
check( get_term( $symbol_ja )->name === $symbol_name && '' !== get_term( $symbol_ja )->slug && $symbol_ja !== $symbol_en, 'punctuation label receives a valid slug without altering exact name or foreign member' );
verify_group( 'term', [ 'zh' => $symbol_source, 'en' => $symbol_en, 'ja' => $symbol_ja ], 'punctuation label exact group' );

// Exact duplicate name across two already complete groups. B-only language survives.
$collision = "$prefix 同名タグ";
$az = term_fixture( "$prefix 中文 A", 'zh' ); $ae = term_fixture( "$prefix English A", 'en' );
$aj = term_fixture( $collision, 'ja', 'post_tag', [ 'slug' => "$prefix-ja-a" ] );
$bz = term_fixture( "$prefix 中文 B", 'zh' ); $be = term_fixture( "$prefix English B", 'en' );
$bj = term_fixture( $collision, 'ja', 'post_tag', [ 'slug' => "$prefix-ja-b" ] );
$bd = term_fixture( "$prefix Deutsch B", 'de' );
check( $aj !== $bj && get_term( $aj )->name === get_term( $bj )->name, 'real duplicate target-name fixture with unique slugs' );
pll_save_term_translations( [ 'zh' => $az, 'en' => $ae, 'ja' => $aj ] );
pll_save_term_translations( [ 'zh' => $bz, 'en' => $be, 'ja' => $bj, 'de' => $bd ] );
$extra = []; $articles = [];
foreach ( [ 'zh' => $bz, 'en' => $be, 'ja' => $bj, 'de' => $bd ] as $lang => $id ) {
	$extra[$lang] = term_fixture( "$prefix unrelated $lang", $lang );
	$articles[$lang] = post_fixture( "$prefix article $lang", $lang, [ $id, $extra[$lang] ], pll_get_term( $root_cat, $lang ) ?: $root_cat );
}
$plan = ok( SWQ_Multilingual_Relations::preview_merge( $az, $bz, 'ja', $collision ), 'preview full groups' );
check( get_term( $bz ) instanceof WP_Term && same_set( tags_of( $articles['zh'] ), [ $bz, $extra['zh'] ] ) && $plan['keep']['zh'] === $az && $plan['keep']['de'] === $bd, 'preview no deletion, lower Chinese ID, adopt missing language' );
check( ! isset( $plan['redirects'] ) && count( $plan['cache_urls'] ) === 3 && same_set( array_map( static fn( $url ) => wp_parse_url( $url, PHP_URL_HOST ), $plan['cache_urls'] ), [ 'zh.swq-p0.test', 'en.swq-p0.test', 'ja.swq-p0.test' ] ), 'old archive URLs retained for cache invalidation only' );
// Interrupt just before second deletion; previous articles have already been migrated.
$delete_count = 0;
$interrupt = static function ( $id, $taxonomy ) use ( &$delete_count, $plan ) {
	if ( 'post_tag' === $taxonomy && isset( $plan['remove'][$id] ) && ++$delete_count === 2 ) { throw new RuntimeException( 'controlled interruption' ); }
};
add_action( 'pre_delete_term', $interrupt, 1, 2 );
try { SWQ_Multilingual_Relations::execute_plan( $plan ); throw new RuntimeException( 'Expected controlled interruption' ); }
catch ( RuntimeException $e ) { check( 'controlled interruption' === $e->getMessage(), 'controlled interruption after first deletion' ); }
finally { remove_action( 'pre_delete_term', $interrupt, 1 ); }
$pending = get_option( 'swq_ml_pending_tag_merge' );
check( $pending['status'] === 'linked' && $pending['id'] === $plan['id'], 'journal retained for recovery' );
foreach ( [ 'zh' => $az, 'en' => $ae, 'ja' => $aj, 'de' => $bd ] as $lang => $keep ) {
	check( in_array( $keep, tags_of( $articles[$lang] ), true ) && in_array( $extra[$lang], tags_of( $articles[$lang] ), true ), 'no lost article associations after interruption ' . $lang );
}
$done = ok( SWQ_Multilingual_Relations::resume_merge( $plan['id'] ), 'resume merge' );
check( $done['status'] === 'completed' && ! get_option( 'swq_ml_pending_tag_merge' ), 'resume completed and cleared pending journal' );
verify_group( 'term', [ 'zh' => $az, 'en' => $ae, 'ja' => $aj, 'de' => $bd ], 'whole four-language tag group' );
foreach ( [ 'zh' => $az, 'en' => $ae, 'ja' => $aj, 'de' => $bd ] as $lang => $keep ) {
	check( same_set( tags_of( $articles[$lang] ), [ $keep, $extra[$lang] ] ), 'all article relationships including unrelated preserved ' . $lang );
}
foreach ( $plan['remove'] as $old => $new ) {
	check( ! get_term( $old ) && SWQ_Multilingual_Relations::canonical_term( $old ) === $new, 'deleted term ID resolves to retained tag ' . $old );
}
check( ! isset( $done['redirects'] ) && ! method_exists( SWQ_Multilingual_Relations::class, 'redirect_target' ), 'no new redirect mapping or runtime redirect lookup' );
check( ok( SWQ_Multilingual_Relations::resume_merge( $plan['id'] ), 'repeat resume' ) === $done && SWQ_Multilingual_Relations::canonical_term( $bz ) === $az, 'idempotent completed merge and deleted-ID alias' );

// Normal resolution merges an existing target from another group with the canonical source.
$c1 = term_fixture( "$prefix canonical source", 'zh' ); $e1 = term_fixture( "$prefix canonical English", 'en' );
$c2 = term_fixture( "$prefix losing source", 'zh' ); $e2 = term_fixture( "$prefix losing English", 'en' );
$j2 = term_fixture( "$prefix 既存日本語", 'ja' );
pll_save_term_translations( [ 'zh' => $c1, 'en' => $e1 ] );
pll_save_term_translations( [ 'zh' => $c2, 'en' => $e2, 'ja' => $j2 ] );
check( ok( SWQ_Multilingual_Relations::resolve_term( $c1, 'ja', 'zh', get_term( $j2 )->name ), 'normal resolver group collision' ) === $j2, 'normal resolver adopts existing target and merges groups' );
verify_group( 'term', [ 'zh' => $c1, 'en' => $e1, 'ja' => $j2 ], 'normal resolver resulting groups' );
check( ! get_term( $c2 ) && ! get_term( $e2 ), 'normal group collision removes only losing Chinese and English' );

// Explicit canonical direction and groups with a missing Chinese baseline.
$named = "$prefix 指定同名";
$a0 = term_fixture( "$prefix preferred first", 'zh' ); $a1 = term_fixture( $named, 'ja', 'post_tag', [ 'slug' => "$prefix-pref-first" ] );
$b0 = term_fixture( "$prefix preferred second", 'zh' ); $b1 = term_fixture( $named, 'ja', 'post_tag', [ 'slug' => "$prefix-pref-second" ] );
pll_save_term_translations( [ 'zh' => $a0, 'ja' => $a1 ] ); pll_save_term_translations( [ 'zh' => $b0, 'ja' => $b1 ] );
$prefer = ok( SWQ_Multilingual_Relations::preview_merge( $a0, $b0, 'ja', $named, $b0 ), 'explicit canonical preview' );
check( $prefer['keep']['zh'] === $b0 && $prefer['keep']['ja'] === $b1, 'specified Chinese baseline overrides lower ID consistently' );
ok( SWQ_Multilingual_Relations::execute_plan( $prefer ), 'explicit canonical merge' );
verify_group( 'term', [ 'zh' => $b0, 'ja' => $b1 ], 'explicit canonical resulting group' );
$n = "$prefix 基準なし"; $xj = term_fixture( $n, 'ja', 'post_tag', [ 'slug' => "$prefix-no-zh-a" ] ); $yj = term_fixture( $n, 'ja', 'post_tag', [ 'slug' => "$prefix-no-zh-b" ] );
$err = SWQ_Multilingual_Relations::preview_merge( $xj, $yj, 'ja', $n );
check( is_wp_error( $err ) && 'swq_ml_canonical_missing' === $err->get_error_code() && get_term( $xj ) && get_term( $yj ), 'two groups without Chinese baseline are retained for review' );
$yz = term_fixture( "$prefix only Chinese baseline", 'zh' );
pll_save_term_translations( [ 'zh' => $yz, 'ja' => $yj ] );
$single = ok( SWQ_Multilingual_Relations::preview_merge( $xj, $yj, 'ja', $n ), 'single canonical preview' );
check( $single['keep']['zh'] === $yz && $single['keep']['ja'] === $yj, 'single Chinese baseline always wins' );
ok( SWQ_Multilingual_Relations::execute_plan( $single ), 'single canonical merge' );
verify_group( 'term', [ 'zh' => $yz, 'ja' => $yj ], 'single canonical merged group' );

// A term_exists response from the wrong language must not cause language reassignment.
$foreign_name = "$prefix forced wrong-language candidate";
$foreign_id = term_fixture( $foreign_name, 'de' );
$source_id = term_fixture( "$prefix bad term_exists source", 'zh' );
$force_existing = static function ( $name, $tax ) use ( $foreign_name, $foreign_id ) {
	return 'post_tag' === $tax && $name === $foreign_name ? new WP_Error( 'term_exists', 'synthetic collision', $foreign_id ) : $name;
};
add_filter( 'pre_insert_term', $force_existing, 20, 2 );
$err = SWQ_Multilingual_Relations::resolve_term( $source_id, 'en', 'zh', $foreign_name );
remove_filter( 'pre_insert_term', $force_existing, 20 );
check( is_wp_error( $err ) && pll_get_term_language( $foreign_id ) === 'de' && ! pll_get_term( $source_id, 'en' ), 'term_exists wrong language is rejected with source and candidate intact' );
// Core's last-minute uniqueness check can return an existing ID as success.
$duplicate_success = static function ( $duplicate, $name, $tax ) use ( $foreign_name, $foreign_id ) {
	return 'post_tag' === $tax && $name === $foreign_name ? get_term( $foreign_id ) : $duplicate;
};
add_filter( 'wp_insert_term_duplicate_term_check', $duplicate_success, 20, 3 );
$err = SWQ_Multilingual_Relations::resolve_term( $source_id, 'en', 'zh', $foreign_name );
remove_filter( 'wp_insert_term_duplicate_term_check', $duplicate_success, 20 );
check( is_wp_error( $err ) && pll_get_term_language( $foreign_id ) === 'de' && ! pll_get_term( $source_id, 'en' ), 'successful duplicate ID from Core cannot reassign an existing term language' );

check( is_wp_error( SWQ_Multilingual_Relations::resolve_term( $s1, 'en', 'zh', "$prefix inconsistent official name" ) ), 'known linked label differing from supplied formal name is reported' );
$amp = "$prefix R&D C++"; $az2 = term_fixture( "$prefix source ampersand", 'zh' );
$ampt = ok( SWQ_Multilingual_Relations::resolve_term( $az2, 'en', 'zh', $amp ), 'normal WP name normalization' );
check( html_entity_decode( get_term( $ampt )->name, ENT_QUOTES ) === $amp, 'WordPress entity escaping still permits exact formal name matching' );

// Native client-apply entry used by the custom full-article pipeline.
$prepared = ok( \SlyTranslate\ClientTranslationWorkflowService::prepare_single( [ 'source_post_id' => $zp, 'target_language' => 'ja', 'source_language' => 'zh', 'overwrite' => true, 'post_status' => 'draft' ] ), 'client prepare' );
$body = '<!-- wp:paragraph --><p>固定本文 <code>go run</code>.</p><!-- /wp:paragraph -->';
$applied = ok( \SlyTranslate\ClientTranslationWorkflowService::apply_single( [ 'source_post_id' => $zp, 'target_language' => 'ja', 'source_language' => 'zh', 'overwrite' => true, 'post_status' => 'draft', 'source_hash' => $prepared['source_hash'], 'translations' => [ [ 'id' => 'title', 'translated' => '更新された題名' ], [ 'id' => 'content', 'translated' => $body ] ] ] ), 'client apply' );
check( $applied['translated_post_id'] === $ja && get_post_field( 'post_content', $ja, 'raw' ) === $body && get_post_status( $ja ) === 'draft', 'actual client apply uses adapter and preserves fixed Gutenberg body' );
verify_group( 'post', $four, 'client apply preserves all four languages' );
$mv = post_fixture( "$prefix move", 'en', [], pll_get_term( $root_cat, 'en' ) );
$mvz = post_fixture( "$prefix move source", 'zh', [], $root_cat );
pll_save_post_translations( [ 'zh' => $mvz, 'en' => $mv ] );
check( true === $adapter->set_post_language( $mv, 'de' ), 'explicit language change to unused slot' );
verify_group( 'post', [ 'zh' => $mvz, 'de' => $mv ], 'language mutation preserves other members' );
check( is_wp_error( $adapter->set_post_language( $mv, 'zh' ) ), 'occupied article language rejects even direct mutation' );

// Existing pipeline's featured-image logic with real Polylang attachment metadata.
$attachment = ok( wp_insert_attachment( [ 'post_title' => "$prefix fixture image", 'post_mime_type' => 'image/png', 'post_status' => 'inherit', 'post_parent' => $zp ], '', $zp, true ), 'source media attachment' );
pll_set_post_language( $attachment, 'zh' );
update_attached_file( $attachment, "$prefix-image.png" );
// Real set_post_thumbnail() requires readable image metadata; no actual physical transfer.
update_post_meta( $attachment, '_wp_attachment_metadata', [ 'width' => 1, 'height' => 1, 'file' => "$prefix-image.png", 'sizes' => [] ] );
update_post_meta( $zp, '_thumbnail_id', $attachment );
$sync = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'sync_featured_image' );
$media = [ 'zh' => $attachment ];
foreach ( [ 'en' => $en, 'ja' => $ja, 'de' => $de ] as $lang => $post_id ) {
	if ( count( $media ) > 1 ) {
		$media_group_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tt.term_id FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=r.term_taxonomy_id WHERE r.object_id=%d AND tt.taxonomy='post_translations'", $attachment ) );
		$cached_media = get_term( $media_group_id, 'post_translations' );
		$cached_media->description = serialize( [ 'zh' => $attachment ] );
		wp_cache_set( $media_group_id, $cached_media, 'terms' );
	}
	$r = ok( $sync->invoke( null, $zp, $post_id, $lang, '', "$prefix $lang image" ), 'existing media sync' );
	$media[$lang] = $r['target_attachment_id'];
	check( $media[$lang] > 0 && get_post_thumbnail_id( $post_id ) === $media[$lang] && get_post_meta( $media[$lang], '_wp_attached_file', true ) === get_post_meta( $attachment, '_wp_attached_file', true ), 'real translated featured attachment shares source file ' . $lang );
}
verify_group( 'post', $media, 'actual media group across four languages despite stale cached members' );

// Cache regression: actual stale Polylang group term and relationship caches.
foreach ( [ 'post' => $zp, 'term' => $zt ] as $kind => $id ) {
	global $wpdb;
	$tax = PLL()->model->$kind->get_tax_translations();
	$group_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT tt.term_id FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id=r.term_taxonomy_id WHERE r.object_id=%d AND tt.taxonomy=%s", $id, $tax ) );
	$cached = get_term( $group_id, $tax );
	$cached->description = serialize( [ 'zh' => $id ] );
	wp_cache_set( $group_id, $cached, 'terms' );
	wp_cache_set( $id, [ $group_id ], $tax . '_relationships' );
	check( count( ok( SWQ_Multilingual_Relations::group( $kind, $id ), 'fresh cached group' ) ) === 4, 'fresh read bypasses stale physical group cache ' . $kind );
}

// Native term ability and REST callback are both wired to the shared service.
$ability = wp_get_ability( 'ai-translate/translate-terms' );
check( $ability instanceof WP_Ability, 'native term ability registered' );
$bulk_name = "$prefix bulk source"; $bulk = term_fixture( $bulk_name, 'zh' ); $translations[$bulk_name]['ja'] = "$prefix bulk 日本語";
$input = [ 'taxonomy' => 'post_tag', 'source_language' => 'zh', 'target_language' => 'ja', 'term_ids' => [ $bulk ], 'dry_run' => true ];
$before_calls = $translation_calls;
$report = ok( $ability->execute( $input ), 'native ability dry run' );
check( $report['results'][0]['status'] === 'would_translate' && $translation_calls === $before_calls && ! pll_get_term( $bulk, 'ja' ), 'ability preview makes no model call or term write' );
$input['dry_run'] = false;
$request = new WP_REST_Request( 'POST', '/ai-translate/v1/ai-translate/translate-terms/run' );
$request->set_header( 'Content-Type', 'application/json' ); $request->set_body( wp_json_encode( [ 'input' => $input ] ) );
$response = rest_do_request( $request );
check( $response->get_status() === 200 && $response->get_data()['succeeded'] === 1 && get_term( pll_get_term( $bulk, 'ja' ) )->name === $translations[$bulk_name]['ja'], 'native REST term translation uses shared resolver' );
echo "PASS $checks checks; fixed term translation calls: $translation_calls; external HTTP blocked.\n";
