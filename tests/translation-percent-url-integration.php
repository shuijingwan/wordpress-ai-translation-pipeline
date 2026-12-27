<?php
/** Disposable WordPress fixture with real Polylang and SlyTranslate, offline P1 transport. */
require __DIR__ . '/p1-pipeline-integration.php';

$pipeline = SWQ_AI_Translation_Pipeline::class;
$read = static fn( int $id ) => $wpdb->get_var( $wpdb->prepare( "SELECT post_title FROM {$wpdb->posts} WHERE ID=%d", $id ) );
$meta = static fn( int $id ) => $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id=%d AND meta_key=%s", $id, '_yoast_wpseo_title' ) );
$path = 'https://api.test/v1/%2Fpkg: Could not resolve host: api.test';
$url = 'https://example.test/%E6%97%A5%20a%25?ref=%2f&q=%23&q=%26#sec%20one';
$source = static function ( string $title, string $seo = '' ): int {
	$id = good( wp_insert_post( wp_slash( [ 'post_title' => $title, 'post_status' => 'draft', 'post_type' => 'post' ] ), true ), 'insert source' );
	pll_set_post_language( $id, 'zh' );
	if ( '' !== $seo ) {
		// Simulate an imported source: Yoast itself also strips URL octets
		// on ordinary metadata saves. Never bypass its target-side filters.
		global $wpdb;
		good( $wpdb->insert( $wpdb->postmeta, [ 'post_id' => $id, 'meta_key' => '_yoast_wpseo_title', 'meta_value' => $seo ] ), 'seed raw fixture only' );
		wp_cache_delete( $id, 'post_meta' );
	}
	return $id;
};
$translate = static fn( int $id, string $to, array $options = [] ) => $pipeline::translate_article( $options + [ 'post_id' => $id, 'source_language' => 'zh', 'target_language' => $to ] );
$client = static function ( int $id, string $title, string $seo = '' ) use ( $pipeline ) {
	$input = [ 'source_post_id' => $id, 'source_language' => 'zh', 'target_language' => 'ja' ];
	$package = good( $pipeline::prepare_client_translation( $input ), 'prepare client' );
	$values = [ 'title' => $title, 'meta:_yoast_wpseo_title' => $seo ];
	$input['source_hash'] = $package['source_hash'];
	foreach ( $package['units'] as $unit ) {
		$input['translations'][] = [ 'id' => $unit['id'], 'translated' => $values[ $unit['id'] ] ];
	}
	return $pipeline::apply_client_translation( $input );
};

$original = "技术文章标题 $path";
$source_id = $source( $original, "搜索标题 $url $url" );
check( ! str_contains( sanitize_text_field( $original ), '%2F' ), 'stock sanitizer reproduces the loss outside translation' );
$out = good( $translate( $source_id, 'ja' ), 'native translation with encoded path' );
$target = $out['translated_post_id'];
check( $read( $target ) === "技術記事のタイトル $path" && $read( $source_id ) === $original, 'MySQL preserves diagnostic, case and source' );
check( $meta( $target ) === "検索タイトル $url $url", 'MySQL preserves repeated SEO URLs with encoded path, query and fragment' );
check( good( $translate( $source_id, 'ja', [ 'overwrite' => true ] ), 'overwrite' )['translated_post_id'] === $target && $read( $target ) === "技術記事のタイトル $path", 'overwrite retains ID and bytes' );
$skipped = good( $translate( $source_id, 'de', [ 'translate_title' => false ] ), 'skip title' );
check( $read( $skipped['translated_post_id'] ) === $original, 'untranslated titles also use the guarded adapter' );
$english = good( $translate( $source_id, 'en' ), 'English' );
check( $read( $english['translated_post_id'] ) === "Technical article title $path", 'shared across languages' );

$pair = "$url $path";
$cid = $source( "技术文章标题 50% %41 $pair", "搜索标题 $url" );
$clean = sanitize_text_field( $original );
$other = [];
$observe = static function () use ( &$other, $original ) { $other[] = sanitize_text_field( $original ); };
add_action( 'save_post', $observe );
try {
	$via_client = good( $client( $cid, "技術記事のタイトル 50% %41 $pair", "検索タイトル C:\\pkg $url" ), 'client' );
} finally {
	remove_action( 'save_post', $observe );
}
$tid = $via_client['translated_post_id'];
check( $read( $tid ) === "技術記事のタイトル 50% $pair" && $meta( $tid ) === "検索タイトル C:\\pkg $url", 'only URL escapes survive, including client metadata after WP unslashing' );
check( $other && array_unique( $other ) === [ $clean ] && sanitize_text_field( $original ) === $clean, 'nested ordinary saves and subsequent sanitization unchanged' );

$bad = $source( "技术文章标题 $pair" );
foreach ( [
	'change case' => str_replace( '%2F', '%2f', $pair ),
	'decode' => str_replace( '%2F', '/', $pair ),
	'omission' => $path,
	'duplicate' => "$url $pair",
	'reorder' => "$path $url",
	'query' => str_replace( '&q=%23', '', $pair ),
	'diagnostic' => str_replace( 'host:', 'hostname:', $pair ),
	'placeholder' => "$pair SWQURL000001END",
] as $case => $changed ) {
	check( is_wp_error( $client( $bad, "技術記事のタイトル $changed" ) ) && ! pll_get_post( $bad, 'ja' ), "reject $case before target creation" );
}

// A URL hidden in an attribute or stripped tag cannot be smuggled through
// as trusted markup. All non-URL characters use normal core sanitization.
$plan = new ReflectionMethod( $pipeline, 'prepare_adapter_text' );
foreach ( [ "  <b>日本語</b>\n\t50% %41 ", '<script>alert(1)</script>中文 <i>test</i> ', '<bad onclick="x">hello</bad> ', '<style>a{}</style> 100% ', 'SWQPCT123END ' ] as $prefix ) {
	$raw = $prefix . $url;
	$fields = [];
	good( $plan->invokeArgs( null, [ $raw, $raw, 'title', &$fields, $bad ] ), 'safe text' );
	$expected = str_replace( 'URLHERE', $url, sanitize_text_field( $prefix . 'URLHERE' ) );
	check( $fields['title']['expected'] === $expected, 'normal HTML, whitespace and non-URL percent filtering' );
}
foreach ( [ '<a href="' . $url . '">link</a>', "<script> $url </script>", 'https://example.test/%2Z', 'https://example.test/a%' ] as $raw ) {
	$fields = [];
	check( is_wp_error( $plan->invokeArgs( null, [ $raw, $raw, 'title', &$fields, $bad ] ) ) && ! $fields, 'refuse removed or malformed URL' );
}
$excerpt_id = $source( '技术文章标题' );
wp_update_post( [ 'ID' => $excerpt_id, 'post_excerpt' => "文章摘要说明 %40 $url" ] );
$excerpt_target = good( $translate( $excerpt_id, 'en' ), 'excerpt' )['translated_post_id'];
check( get_post_field( 'post_excerpt', $excerpt_target, 'raw' ) === "Article summary %40 $url", 'excerpt remains outside text sanitizer scope' );

// A registered post-type sanitizer may impose a stricter policy. A local
// marker must neither suppress that callback nor make its changes acceptable.
$hook = 'sanitize_post_meta__yoast_wpseo_title_for_post';
$previous = $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [];
$reject = static fn() => '';
add_filter( $hook, $reject );
try {
	$fields = [];
	$err = $plan->invokeArgs( null, [ $url, $url, 'meta:_yoast_wpseo_title', &$fields, $bad ] );
	check( is_wp_error( $err ) && 'swq_meta_sanitization_drift' === $err->get_error_code() && ! $fields, 'registered subtype policy still blocks save' );
} finally {
	remove_filter( $hook, $reject );
}
check( $previous === ( $GLOBALS['wp_filter'][ $hook ]->callbacks ?? [] ), 'original metadata filters preserved and temporary filters removed' );

// A new plugin or adapter that changes a saved field must not receive a
// successful translation result. No compensating database write is allowed.
$corrupt = static function ( $data ) {
	$data['post_title'] = str_replace( '%2F', '/', $data['post_title'] );
	return $data;
};
$fault = $source( $original );
add_filter( 'wp_insert_post_data', $corrupt, PHP_INT_MAX );
try {
	$err = $client( $fault, "技術記事のタイトル $path" );
} finally {
	remove_filter( 'wp_insert_post_data', $corrupt, PHP_INT_MAX );
}
check( is_wp_error( $err ) && 'swq_text_persistence_failed' === $err->get_error_code() && 'draft' === get_post_status( pll_get_post( $fault, 'ja' ) ), 'detect title drift after native save' );
$blocked_meta = static fn( $result, $post, $key ) => '_yoast_wpseo_title' === $key ? false : $result;
$fault = $source( '技术文章标题', "搜索标题 $url" );
add_filter( 'update_post_metadata', $blocked_meta, 10, 3 );
try {
	$err = $client( $fault, '技術記事のタイトル', "検索タイトル $url" );
} finally {
	remove_filter( 'update_post_metadata', $blocked_meta, 10 );
}
check( is_wp_error( $err ) && 'swq_text_persistence_failed' === $err->get_error_code(), 'detect missing meta after native save' );
echo "PASS encoded URL integration with real WordPress storage and mocked transport\n";
