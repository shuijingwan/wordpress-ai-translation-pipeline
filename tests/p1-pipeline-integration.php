<?php
/** Real WordPress/Polylang/SlyTranslate/Connector integration; all HTTP is intercepted. */
if ( PHP_SAPI !== 'cli' || $argc < 2 || $argc > 3 ) {
	throw new RuntimeException( 'Usage: php p1-pipeline-integration.php /path/to/local-fixture [prepare]' );
}
$root = realpath( $argv[1] );
$local_root = realpath( __DIR__ . '/../tmp' );
if ( ! $root || ! ( ( $local_root && str_starts_with( $root, $local_root . '/' ) ) || str_starts_with( $root, '/tmp/' ) ) || ! is_file( $root . '/.swq-p0-test-fixture' ) ) {
	throw new RuntimeException( 'Use an explicitly marked disposable WordPress fixture.' );
}
$_SERVER['HTTP_HOST'] = $_SERVER['SERVER_NAME'] = 'zh.swq-p0.test';
$_SERVER['REQUEST_URI'] = '/wp-admin/';
$_SERVER['REQUEST_METHOD'] = 'GET';
define( 'WP_ADMIN', true );
$bootstrap_block = static fn() => new WP_Error( 'fixture_network_blocked', 'No HTTP during fixture bootstrap.' );
$GLOBALS['wp_filter']['pre_http_request'][PHP_INT_MAX][] = [ 'function' => $bootstrap_block, 'accepted_args' => 0 ];
require $root . '/wp-load.php';
if ( 'local' !== wp_get_environment_type() || 'swq_p0' !== DB_NAME || ! str_starts_with( DB_HOST, '127.0.0.1:' ) || ! defined( 'WP_HTTP_BLOCK_EXTERNAL' ) || ! WP_HTTP_BLOCK_EXTERNAL ) {
	throw new RuntimeException( 'Refusing to modify a non-fixture database or use uncontrolled HTTP.' );
}
if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
	throw new RuntimeException( 'Enable WP-Cron only in this disposable fixture to test the native queue transport.' );
}
wp_set_current_user( 1 );
const SOL_BASE = 'https://openai-api.shuijingwanwq.com:8443/v1';
const GLM_BASE = 'https://open.bigmodel.cn/api/paas/v4';
const OTHER_BASE = 'https://fixture-other-provider.test/v1';
if ( 'prepare' === ( $argv[2] ?? '' ) ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$providers = [];
	foreach ( [ 'gpt-6.2-sol' => SOL_BASE, 'glm-5.3' => GLM_BASE, 'fixture-chat' => OTHER_BASE ] as $model => $url ) {
		$providers[] = [ 'id' => $model, 'name' => $model, 'endpoint_url' => $url, 'default_model' => $model, 'api_key' => 'offline-fixture-placeholder', 'enabled' => true, 'timeout' => 30, 'endpoint_type' => 'generic' ];
	}
	update_option( 'ultimate_ai_connector_providers', $providers );
	update_option( 'slytranslate_model_slug', 'gpt-6.2-sol' );
	update_option( 'slytranslate_meta_translate', '_yoast_wpseo_title _yoast_wpseo_metadesc _yoast_wpseo_primary_category slim_seo swq_fixture_long_meta' );
	update_option( 'slytranslate_meta_clear', '_yoast_wpseo_primary_category' );
	update_option( 'slytranslate_translate_terms', '1' );
	update_option( 'slytranslate_new_post', '0' );
	$plugin = 'ultimate-ai-connector-compatible-endpoints/ultimate-ai-connector-compatible-endpoints.php';
	if ( ! is_plugin_active( $plugin ) ) {
		$result = activate_plugin( $plugin );
		if ( is_wp_error( $result ) ) { throw new RuntimeException( $result->get_error_message() ); }
	}
	echo "P1 Connector fixture prepared\n";
	exit;
}
remove_filter( 'pre_http_request', $bootstrap_block, PHP_INT_MAX );
$checks = 0;
$requests = [];
$blocked = [];
$mode = 'ok';
$translations = [
	'技术文章标题' => [ 'en' => 'Technical article title', 'ja' => '技術記事のタイトル', 'de' => 'Titel des technischen Artikels' ],
	'文章摘要说明' => [ 'en' => 'Article summary', 'ja' => '記事の概要です', 'de' => 'Zusammenfassung des Artikels' ],
	'缓存配置说明' => [ 'en' => 'Cache configuration', 'ja' => 'キャッシュ設定の説明', 'de' => 'Cache-Konfiguration' ],
	'查看文档' => [ 'en' => 'Read the docs', 'ja' => 'ドキュメントを確認する', 'de' => 'Dokumentation lesen' ],
	'执行命令' => [ 'en' => 'Run the command', 'ja' => 'コマンドを実行する', 'de' => 'Befehl ausführen' ],
	'Example image' => [ 'en' => 'Example image', 'ja' => 'サンプル画像', 'de' => 'Beispielbild' ],
	'示例图片' => [ 'en' => 'Example image', 'ja' => 'サンプル画像', 'de' => 'Beispielbild' ],
	'图片独立替代文字' => [ 'en' => 'Independent image alt', 'ja' => '画像の代替テキスト', 'de' => 'Alternativtext des Bilds' ],
	'图片标题' => [ 'en' => 'Image title', 'ja' => '画像のタイトル', 'de' => 'Bildtitel' ],
	'输入法配置' => [ 'en' => 'Input method configuration', 'ja' => '入力メソッドの設定', 'de' => 'Eingabemethoden-Konfiguration' ],
	'操作系统' => [ 'en' => 'Operating systems', 'ja' => 'オペレーティングシステム', 'de' => 'Betriebssysteme' ],
	'系统平台' => [ 'en' => 'System platform', 'ja' => 'システムプラットフォーム', 'de' => 'Systemplattform' ],
	'图片说明' => [ 'en' => 'Image caption', 'ja' => '画像のキャプション', 'de' => 'Bildunterschrift' ],
	'图片详细描述' => [ 'en' => 'Image description', 'ja' => '画像の詳細説明', 'de' => 'Bildbeschreibung' ],
	'技术分类' => [ 'en' => 'Technology category', 'ja' => '技術カテゴリ', 'de' => 'Technik-Kategorie' ],
	'缓存子分类' => [ 'en' => 'Cache subcategory', 'ja' => 'キャッシュのサブカテゴリ', 'de' => 'Cache-Unterkategorie' ],
	'技术标签' => [ 'en' => 'Technology tag', 'ja' => '技術タグ', 'de' => 'Technik-Tag' ],
	'技术系列' => [ 'en' => 'Technology series', 'ja' => '技術シリーズ', 'de' => 'Technik-Reihe' ],
	'技术系列分组' => [ 'en' => 'Technology series group', 'ja' => '技術シリーズグループ', 'de' => 'Technik-Reihengruppe' ],
	'搜索标题' => [ 'en' => 'Search title', 'ja' => '検索タイトル', 'de' => 'Suchtitel' ],
	'搜索摘要' => [ 'en' => 'Search summary', 'ja' => '検索用の概要', 'de' => 'Suchzusammenfassung' ],
];
function check( $ok, string $label ): void {
	global $checks;
	if ( ! $ok ) { throw new RuntimeException( 'FAIL: ' . $label ); }
	++$checks;
	echo "PASS $label\n";
}
function good( $value, string $label ) {
	if ( is_wp_error( $value ) ) { throw new RuntimeException( "$label: " . $value->get_error_code() . ': ' . $value->get_error_message() ); }
	if ( false === $value || null === $value ) { throw new RuntimeException( "$label returned no value" ); }
	return $value;
}
function response( array $body, int $status = 200 ): array {
	return [ 'headers' => [ 'content-type' => 'application/json' ], 'body' => wp_json_encode( $body ), 'response' => [ 'code' => $status, 'message' => 200 === $status ? 'OK' : 'Fixture error' ], 'cookies' => [], 'filename' => null ];
}
// Registered after the pipeline request guard, this replaces transport only.
// Deliver the response through the actual http_response hooks because WordPress
// returns preempted HTTP results before invoking those hooks itself.
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) use ( &$requests, &$blocked, &$mode, $translations ) {
	if ( false !== $pre ) { $blocked[] = is_wp_error( $pre ) ? $pre->get_error_code() : 'unexpected preemption'; return $pre; }
	$bases = [ SOL_BASE => 'gpt-6.2-sol', GLM_BASE => 'glm-5.3', OTHER_BASE => 'fixture-chat' ];
	foreach ( $bases as $base => $model ) {
		if ( $url === $base . '/models' && 'GET' === $args['method'] ) {
			return response( [ 'object' => 'list', 'data' => [ [ 'id' => $model, 'object' => 'model' ] ] ] );
		}
		if ( $url !== $base . '/chat/completions' || 'POST' !== $args['method'] ) { continue; }
		$body = json_decode( $args['body'], true, 512, JSON_THROW_ON_ERROR );
		$prompt = $body['messages'][0]['content'];
		if ( is_array( $prompt ) ) { $prompt = implode( '', array_column( $prompt, 'text' ) ); }
		if ( ! preg_match( '~\n\nZH:\n\n(.*?)\n\n(EN|JA|DE):$~s', $prompt, $matches ) ) { throw new RuntimeException( 'Unexpected SlyTranslate wire prompt frame.' ); }
		$source = $matches[1]; $lang = strtolower( $matches[2] );
		$requests[] = [ 'url' => $url, 'model' => $body['model'], 'effort' => $body['reasoning_effort'] ?? null, 'max' => $body['max_completion_tokens'] ?? $body['max_tokens'] ?? null, 'timeout' => $args['timeout'], 'stream' => $body['stream'] ?? null, 'redirection' => $args['redirection'], 'keys' => array_keys( $body ), 'source' => $source, 'target' => $lang, 'prompt' => $prompt ];
		if ( 'timeout' === $mode || ( 'media-failure' === $mode && '图片说明' === $source ) ) { return new WP_Error( 'http_request_failed', 'Fixture timeout.' ); }
		if ( '429' === $mode ) { return apply_filters( 'http_response', response( [ 'error' => [ 'message' => 'rate limit' ] ], 429 ), $args, $url ); }
		$dictionary = [];
		foreach ( $translations as $key => $values ) { $dictionary[$key] = $values[$lang]; }
		$output = 'passthrough' === $mode ? $source : strtr( $source, $dictionary );
		$units = json_decode( $source, true );
		if ( is_array( $units ) && isset( $units[0]['id'], $units[0]['text'], $units[0]['field'] ) ) {
			$output = wp_json_encode( array_map( static fn( $u ) => [ 'id' => $u['id'], 'text' => 'bad-term-batch' === $mode ? "invalid\nname" : strtr( $u['text'], $dictionary ) ], $units ), JSON_UNESCAPED_UNICODE );
		}
		if ( 'bad-body' === $mode && str_contains( $source, 'SWQTRANSLATIONTAILGUARDEND' ) ) {
			$output = str_replace( 'tag=affiliate', 'tag=wrong', $output );
			$output = preg_replace( '/SWQURL\d{6}END/', 'https://example.test/docs?tag=wrong', $output, 1 );
		}
		$body = [ 'id' => 'fixture-completion', 'object' => 'chat.completion', 'created' => time(), 'model' => $model,
			'choices' => [ [ 'index' => 0, 'message' => [ 'role' => 'assistant', 'content' => '<slytranslate-output>' . $output . '</slytranslate-output>' ], 'finish_reason' => 'length' === $mode ? 'length' : 'stop' ] ],
			'usage' => [ 'prompt_tokens' => 120, 'prompt_tokens_details' => [ 'cached_tokens' => 20, 'cache_write_tokens' => 10 ], 'completion_tokens' => 80, 'completion_tokens_details' => [ 'reasoning_tokens' => 50 ], 'total_tokens' => 200 ] ];
		return apply_filters( 'http_response', response( $body ), $args, $url );
	}
	// WP core, cron loopbacks and every unlisted endpoint are denied.
	return new WP_Error( 'fixture_network_blocked', 'External or unrecognized HTTP blocked.' );
}, PHP_INT_MAX, 3 );
function rest( string $name, array $input ) {
	$request = new WP_REST_Request( 'POST', '/ai-translate/v1/ai-translate/' . $name . '/run' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( [ 'input' => $input ] ) );
	$result = rest_do_request( $request );
	return $result->is_error() ? $result->as_error() : $result->get_data();
}
function term( string $name, string $taxonomy, int $parent = 0 ): int {
	$term = good( PLL()->model->term->insert( $name, $taxonomy, PLL()->model->get_language( 'zh' ), [ 'parent' => $parent ] ), 'source term' );
	return (int) $term['term_id'];
}
$prefix = 'P1-' . bin2hex( random_bytes( 3 ) );
$top = term( "$prefix 操作系统", 'category' );
$middle = term( "$prefix 系统平台", 'category', $top );
$cat = term( "$prefix 技术分类", 'category', $middle );
$leaf = term( "$prefix 缓存子分类", 'category', $cat );
$tag = term( "$prefix 输入法配置", 'post_tag' );
$series = term( "$prefix 技术系列", 'series' );
$series_group = term( "$prefix 技术系列分组", 'series_group' );
good( wp_set_object_terms( orgseries_group_id( $series ), [ $series_group ], 'series_group' ), 'assign actual PublishPress series category' );
$body = '<!-- wp:heading --><h2>缓存配置说明</h2><!-- /wp:heading -->' . "\n"
	. '<!-- wp:group --><div class="wp-block-group"><!-- wp:paragraph --><p>查看文档 <a href="https://example.test/docs?tag=affiliate&amp;utm_source=existing">查看文档</a> <code>curl --retry 0</code></p><!-- /wp:paragraph --><!-- wp:code --><pre class="wp-block-code"><code>echo "中文";</code></pre><!-- /wp:code --></div><!-- /wp:group -->' . "\n"
	. '<!-- wp:paragraph --><p>执行命令 [gallery ids="1,2"]</p><!-- /wp:paragraph -->' . "\n"
	. '<!-- wp:paragraph --><p>查看文档 https://example.test/visible?tag=original&amp;order=2</p><!-- /wp:paragraph -->';
function source_post( string $suffix, bool $media = false ): int {
	global $prefix, $body, $leaf, $tag, $series, $series_group;
	$id = good( wp_insert_post( wp_slash( [ 'post_title' => "$prefix $suffix 技术文章标题", 'post_excerpt' => '文章摘要说明', 'post_content' => $body, 'post_status' => 'draft', 'post_type' => 'post', 'post_author' => 1 ] ), true ), 'source post' );
	pll_set_post_language( $id, 'zh' );
	foreach ( [ 'category' => $leaf, 'post_tag' => $tag, 'series' => $series ] as $taxonomy => $term ) { good( wp_set_object_terms( $id, [ $term ], $taxonomy ), 'assign source taxonomy' ); }
	update_post_meta( $id, '_yoast_wpseo_primary_category', $leaf );
	update_post_meta( $id, '_yoast_wpseo_title', '搜索标题' );
	update_post_meta( $id, '_yoast_wpseo_metadesc', '搜索摘要' );
	if ( $media ) {
		$attachment = good( wp_insert_attachment( [ 'post_title' => '图片说明', 'post_excerpt' => '图片说明', 'post_content' => '图片详细描述', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], '', $id, true ), 'source attachment' );
		pll_set_post_language( $attachment, 'zh' );
		update_attached_file( $attachment, "$prefix.png" );
		update_post_meta( $attachment, '_wp_attachment_metadata', [ 'width' => 1, 'height' => 1, 'file' => "$prefix.png", 'sizes' => [] ] );
		update_post_meta( $attachment, '_wp_attachment_image_alt', '图片独立替代文字' );
		update_post_meta( $id, '_thumbnail_id', $attachment );
		wp_update_post( wp_slash( [ 'ID' => $id, 'post_content' => $body . '<!-- wp:image {"id":' . $attachment . '} --><figure class="wp-block-image"><img src="' . wp_get_attachment_url( $attachment ) . '" alt="示例图片" class="wp-image-' . $attachment . '"/></figure><!-- /wp:image -->' ] ), true );
	}
	return $id;
}
function group_is( int $id, array $expected ): bool {
	global $wpdb;
	$actual = pll_get_post_translations( $id ); ksort( $actual ); ksort( $expected );
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT tt.description FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON r.term_taxonomy_id=tt.term_taxonomy_id WHERE r.object_id=%d AND tt.taxonomy='post_translations'", $id ) );
	$physical = 1 === count( $rows ) ? unserialize( $rows[0], [ 'allowed_classes' => false ] ) : [];
	ksort( $physical );
	return $actual === $expected && $physical === $expected;
}
function article( $result, string $label ): int {
	$result = good( $result, $label );
	check( ! empty( $result['translated_post_id'] ), "$label returned translated ID" );
	return (int) $result['translated_post_id'];
}
check( get_bloginfo( 'version' ) === '7.2' && POLYLANG_VERSION === '3.9.3', 'real WordPress 7.2 / Polylang 3.9.3' );
check( get_file_data( WP_PLUGIN_DIR . '/slytranslate/slytranslate.php', [ 'version' => 'Version' ] )['version'] === '1.11.4' && get_file_data( WP_PLUGIN_DIR . '/ultimate-ai-connector-compatible-endpoints/ultimate-ai-connector-compatible-endpoints.php', [ 'version' => 'Version' ] )['version'] === '2.2.1', 'actual SlyTranslate 1.11.4 and Connector 2.2.1' );
check( has_action( SlyTranslate\TranslationQueue::WORKER_HOOK, [ SWQ_AI_Translation_Pipeline::class, 'process_queued_translation' ] ) === 10 && false === has_action( SlyTranslate\TranslationQueue::WORKER_HOOK, [ SlyTranslate\TranslationQueue::class, 'process_queued_translation' ] ), 'native scheduler uses only protected worker callback' );
check( class_exists( 'WPSEO_Primary_Term' ) && get_file_data( WP_PLUGIN_DIR . '/wordpress-seo/wp-seo.php', [ 'version' => 'Version' ] )['version'] === '29.1', 'actual Yoast SEO 29.1 primary category API' );
$zh = source_post( 'shared', true );
foreach ( [ $top, $middle, $cat, $leaf ] as $category ) { check( ! pll_get_term( $category, 'en' ), 'fresh English category missing before translation' ); }
$ja_top = good( SWQ_Multilingual_Relations::resolve_term( $top, 'ja', 'zh', "$prefix オペレーティングシステム" ), 'precreate Japanese root' );
check( ! pll_get_term( $middle, 'ja' ) && ! pll_get_term( $cat, 'ja' ) && ! pll_get_term( $leaf, 'ja' ), 'partial Japanese hierarchy before translation' );
// Seed a historical URL that ordinary editor saves would clean.
$original = str_replace( 'utm_source=existing', 'utm_source=chatgpt.com', get_post_field( 'post_content', $zh, 'raw' ) );
$wpdb->update( $wpdb->posts, [ 'post_content' => $original ], [ 'ID' => $zh ] );
clean_post_cache( $zh );
$save_observed = [];
add_filter( 'wp_insert_post_data', static function ( $data ) use ( &$save_observed ) {
	if ( str_contains( wp_unslash( $data['post_content'] ), 'utm_source=chatgpt.com' ) ) { $save_observed[] = true; }
	return $data;
}, PHP_INT_MAX );
$en = article( rest( 'translate-content', [ 'post_id' => $zh, 'target_language' => 'en' ] ), 'REST English' );
check( 'draft' === get_post_status( $en ) && str_contains( get_post_field( 'post_title', $en ), 'Technical article title' ) && 'Article summary' === get_post_field( 'post_excerpt', $en ), 'English draft title and excerpt translated' );
check( group_is( $zh, [ 'zh' => $zh, 'en' => $en ] ), 'existing bilingual group' );
$ja = article( wp_get_ability( 'ai-translate/translate-content' )->execute( [ 'post_id' => $zh, 'target_language' => 'ja' ] ), 'Abilities Japanese' );
check( group_is( $zh, [ 'zh' => $zh, 'en' => $en, 'ja' => $ja ] ), 'third language keeps bilingual group' );
$de = article( rest( 'translate-content', [ 'post_id' => $zh, 'target_language' => 'de' ] ), 'REST German' );
$group = [ 'zh' => $zh, 'en' => $en, 'ja' => $ja, 'de' => $de ];
foreach ( $group as $id ) { check( group_is( $id, $group ), 'complete four-language article group member ' . $id ); }
foreach ( [ 'en' => $en, 'ja' => $ja, 'de' => $de ] as $lang => $id ) {
	$content = get_post_field( 'post_content', $id, 'raw' );
	check( str_contains( $content, 'tag=affiliate&amp;utm_source=chatgpt.com' ) && str_contains( $content, 'curl --retry 0' ) && str_contains( $content, 'echo "中文";' ) && str_contains( $content, '[gallery ids="1,2"]' ), "$lang exact affiliate URL, inline code, block code, shortcode" );
	check( str_contains( $content, $translations['缓存配置说明'][$lang] ) && str_contains( get_post_field( 'post_excerpt', $id ), $translations['文章摘要说明'][$lang] ), "$lang body and excerpt translated" );
	check( str_contains( $content, 'https://example.test/visible?tag=original&amp;order=2' ) && ! str_contains( $content, 'SWQURL' ), "$lang visible URI restored byte-for-byte" );
	check( get_post_meta( $id, '_yoast_wpseo_title', true ) === $translations['搜索标题'][$lang] && get_post_meta( $id, '_yoast_wpseo_metadesc', true ) === $translations['搜索摘要'][$lang], "$lang SEO fields translated" );
	foreach ( [ 'category' => $leaf, 'post_tag' => $tag, 'series' => $series ] as $taxonomy => $term_id ) {
		$mapped = pll_get_term( $term_id, $lang );
		check( $mapped && in_array( $mapped, wp_get_object_terms( $id, $taxonomy, [ 'fields' => 'ids' ] ), true ), "$lang $taxonomy mapped" );
	}
	check( pll_get_term( $series_group, $lang ) && in_array( pll_get_term( $series_group, $lang ), wp_get_object_terms( orgseries_group_id( pll_get_term( $series, $lang ) ), 'series_group', [ 'fields' => 'ids' ] ), true ), "$lang PublishPress series category on actual grouping post" );
	check( (int) get_term( pll_get_term( $leaf, $lang ) )->parent === (int) pll_get_term( $cat, $lang ), "$lang translated category parent" );
	check( (int) get_term( pll_get_term( $cat, $lang ) )->parent === (int) pll_get_term( $middle, $lang ) && (int) get_term( pll_get_term( $middle, $lang ) )->parent === (int) pll_get_term( $top, $lang ) && 0 === (int) get_term( pll_get_term( $top, $lang ) )->parent, "$lang complete four-level target category hierarchy" );
	check( [ (int) pll_get_term( $leaf, $lang ) ] === array_map( 'intval', wp_get_object_terms( $id, 'category', [ 'fields' => 'ids', 'lang' => '' ] ) ), "$lang only source-assigned leaf category on article" );
	check( (int) pll_get_term( $leaf, $lang ) === ( new WPSEO_Primary_Term( 'category', $id ) )->get_primary_term(), "$lang mapped primary category validated by actual Yoast after assignment" );
	$term_requests = array_filter( $requests, static fn( $r ) => $r['source'] === "$prefix 输入法配置" && $r['target'] === $lang );
	check( 1 === count( $term_requests ) && str_contains( reset( $term_requests )['prompt'], 'A general technical concept must remain general' ) && str_contains( get_term( pll_get_term( $tag, $lang ) )->name, $translations['输入法配置'][$lang] ), "$lang shared semantic-scope rule on actual taxonomy wire prompt and formal name" );
}
check( $ja_top === pll_get_term( $top, 'ja' ), 'existing Japanese root reused' );
$media = array_map( 'get_post_thumbnail_id', $group );
foreach ( $media as $lang => $attachment ) { check( $attachment && group_is( $attachment, $media ), "$lang full four-language media relation" ); }
check( get_post_meta( $media['ja'], '_wp_attachment_image_alt', true ) === $translations['示例图片']['ja'] && get_post_field( 'post_excerpt', $media['ja'] ) === $translations['图片说明']['ja'] && get_post_field( 'post_content', $media['ja'] ) === $translations['图片详细描述']['ja'], 'featured alt derived from body; independent caption/description translated' );
check( ! array_filter( $requests, static fn( $r ) => $r['source'] === '图片独立替代文字' ), 'no redundant featured alt model call' );
foreach ( [ 'en', 'ja', 'de' ] as $lang ) { check( get_post_field( 'post_title', $media[$lang], 'raw' ) === $translations['图片说明'][$lang] && 1 === count( array_filter( $requests, static fn( $r ) => $r['source'] === '图片说明' && $r['target'] === $lang ) ), "$lang new featured title uses same translation as identical caption with one request" ); }
wp_update_post( [ 'ID' => $media['ja'], 'post_title' => '手動設定のタイトル' ] );
update_post_meta( $media['ja'], '_wp_attachment_image_alt', '手動設定の代替テキスト' );
wp_update_post( [ 'ID' => $ja, 'post_status' => 'publish' ] );
wp_update_post( [ 'ID' => $en, 'post_status' => 'publish' ] );
// Keep a valid manual primary distinct from the source's primary.
wp_set_object_terms( $zh, [ $leaf, $cat ], 'category' );
wp_set_object_terms( $ja, [ pll_get_term( $leaf, 'ja' ), pll_get_term( $cat, 'ja' ) ], 'category' );
// Seed deliberately distinct historical editorial choices without native global sync.
SWQ_Multilingual_Relations::locked( static fn() => ( new WPSEO_Primary_Term( 'category', $ja ) )->set_primary_term( pll_get_term( $cat, 'ja' ) ) );
$before = count( $requests );
$overwritten = article( rest( 'translate-content', [ 'post_id' => $zh, 'target_language' => 'ja', 'overwrite' => true, 'post_status' => 'draft' ] ), 'Japanese overwrite' );
check( $ja === $overwritten && 'publish' === get_post_status( $ja ) && group_is( $ja, $group ), 'overwrite preserves ID, publish status and group' );
check( '手動設定の代替テキスト' === get_post_meta( $media['ja'], '_wp_attachment_image_alt', true ) && 5 === count( $requests ) - $before, 'overwrite retains manual alt and does not retranslate terms/media' );
check( '手動設定のタイトル' === get_post_field( 'post_title', $media['ja'], 'raw' ), 'existing manual target media title preserved' );
check( pll_get_term( $cat, 'ja' ) === ( new WPSEO_Primary_Term( 'category', $ja ) )->get_primary_term(), 'valid manual Yoast primary survives overwrite and configured native clear option' );
SWQ_Multilingual_Relations::locked( static fn() => delete_post_meta( $en, '_yoast_wpseo_primary_category' ) );
$english_overwrite = article( rest( 'translate-content', [ 'post_id' => $zh, 'target_language' => 'en', 'overwrite' => true ] ), 'English overwrite regression' );
check( $en === $english_overwrite && 'publish' === get_post_status( $en ) && group_is( $en, $group ), 'existing published English translation preserves ID, status and all four language relations' );
check( (int) pll_get_term( $leaf, 'en' ) === ( new WPSEO_Primary_Term( 'category', $en ) )->get_primary_term(), 'missing English primary repaired on overwrite' );
check( $leaf === ( new WPSEO_Primary_Term( 'category', $zh ) )->get_primary_term() && (int) pll_get_term( $cat, 'ja' ) === ( new WPSEO_Primary_Term( 'category', $ja ) )->get_primary_term() && (int) pll_get_term( $leaf, 'de' ) === ( new WPSEO_Primary_Term( 'category', $de ) )->get_primary_term(), 'mapping and overwrites never propagate primary changes to other language members even with Polylang taxonomy sync enabled' );
check( $original === get_post_field( 'post_content', $zh, 'raw' ), 'Chinese source unchanged' );
check( count( $save_observed ) >= 4 && class_exists( 'SWQ_Blog_Link_Sanitizer' ), 'actual sanitizer preserves validated legacy URLs on REST and Abilities saves before exact persistence' );
check( ! apply_filters( 'swq_blog_link_sanitizer_preserve_translation', false, [ 'post_content' => wp_slash( $original ) ] ), 'sanitizer scope removed after apply' );
// Manual non-JS row action uses native nonce and redirect, stopped by test hook before exit.
$manual = source_post( 'manual' ); $_GET = [ 'post_id' => $manual, 'lang' => 'ja', '_wpnonce' => wp_create_nonce( 'slytranslate_single_' . $manual . '_ja' ) ]; $_REQUEST = $_GET;
$redirect = static function ( $url ) { throw new RuntimeException( 'fixture-redirect:' . $url ); };
add_filter( 'wp_redirect', $redirect );
try { do_action( 'admin_post_slytranslate_single' ); } catch ( RuntimeException $e ) { check( str_contains( $e->getMessage(), 'slytranslate_done=1' ), 'manual row action successful redirect' ); }
remove_filter( 'wp_redirect', $redirect );
check( pll_get_post( $manual, 'ja' ) > 0, 'manual legacy action saved protected translation' );
// Native enqueue and status, actual worker hook. No custom scheduler or external request.
$scheduled = [];
SlyTranslate\TranslationQueue::set_scheduler_for_testing( static function ( $hook, $args ) use ( &$scheduled ) { $scheduled[] = [ $hook, $args ]; } );
$q1 = source_post( 'queue1' ); $q2 = source_post( 'queue2' );
$queued = good( wp_get_ability( 'ai-translate/translate-content-bulk' )->execute( [ 'post_ids' => [ $q1, $q2 ], 'target_language' => 'ja', 'background' => true ] ), 'bulk queue' );
check( $queued['queued'] && count( $scheduled ) === 2, 'native queue schedules one job item per post' );
foreach ( $scheduled as [ $hook, $args ] ) { wp_set_current_user( 0 ); do_action( $hook, ...$args ); check( 0 === get_current_user_id(), 'worker restores anonymous cron context' ); }
wp_set_current_user( 1 );
$job = SlyTranslate\TranslationQueue::get_job_status( $queued['job_id'] );
check( 'completed' === $job['status'] && 2 === $job['succeeded'] && 2 === $job['processed'], 'native queue completed both protected translations' );
$before = count( $requests ); do_action( $scheduled[0][0], ...$scheduled[0][1] );
check( count( $requests ) === $before && SlyTranslate\TranslationQueue::get_job_status( $queued['job_id'] ) === $job, 'duplicate queue delivery is idempotent' );
$scheduled = []; $auto = source_post( 'auto' ); update_option( 'slytranslate_new_post', '1' );
wp_set_current_user( 0 );
wp_publish_post( $auto );
check( get_current_user_id() === 0, 'scheduled publication restores unauthenticated cron user' );
wp_set_current_user( 1 );
update_option( 'slytranslate_new_post', '0' );
check( count( $scheduled ) === 3, 'native AutoPublishTranslationService scheduled three missing languages' );
foreach ( $scheduled as [ $hook, $args ] ) { wp_set_current_user( 0 ); do_action( $hook, ...$args ); }
wp_set_current_user( 1 );
check( count( pll_get_post_translations( $auto ) ) === 4 && 'draft' === get_post_status( pll_get_post( $auto, 'ja' ) ), 'auto publish workers retain all languages and create drafts' );
// Failure before apply, including no silent retry/downgrade; existing target remains intact.
$old = get_post_field( 'post_content', $ja, 'raw' );
foreach ( [ 'timeout', 'length', 'bad-body', '429' ] as $failure ) {
	$mode = $failure; $r = rest( 'translate-content', [ 'post_id' => $zh, 'target_language' => 'ja', 'overwrite' => true ] );
	check( is_wp_error( $r ) && $old === get_post_field( 'post_content', $ja, 'raw' ) && group_is( $ja, $group ), "$failure rejected without changing target/group" );
}
$mode = 'ok';
$editor_text = good( rest( 'translate-text', [ 'text' => '技术标签', 'source_language' => 'zh', 'target_language' => 'ja' ] ), 'editor text' );
check( $editor_text['translated_text'] === '技術タグ', 'editor short text uses shared field policy' );
$editor_block = good( wp_get_ability( 'ai-translate/translate-blocks' )->execute( [ 'content' => $body, 'source_language' => 'zh', 'target_language' => 'ja' ] ), 'editor block' );
check( str_contains( $editor_block['translated_content'], 'キャッシュ設定の説明' ) && str_contains( $editor_block['translated_content'], 'tag=affiliate&amp;utm_source=existing' ), 'editor block uses protected body policy' );
$long_chinese = '这里记录了技术配置中的实际过程并且详细说明了发现问题之后逐步执行的操作以及最终验证的结果';
$mode = 'passthrough';
check( is_wp_error( rest( 'translate-text', [ 'text' => $long_chinese, 'source_language' => 'zh', 'target_language' => 'ja' ] ) ), 'substantial unchanged source prose is rejected for Japanese' );
check( '技術' === good( rest( 'translate-text', [ 'text' => '技術', 'source_language' => 'zh', 'target_language' => 'ja' ] ), 'kanji term' )['translated_text'], 'kanji-only terms are allowed' );
$mode = 'ok';
$client_id = source_post( 'client' );
$prepared = good( rest( 'prepare-client-translation', [ 'source_post_id' => $client_id, 'target_language' => 'ja' ] ), 'client prepare' );
$dictionary = [];
foreach ( $translations as $key => $values ) { $dictionary[$key] = $values['ja']; }
$client_units = [];
foreach ( $prepared['units'] as $unit ) { $client_units[] = [ 'id' => $unit['id'], 'translated' => strtr( $unit['source'], $dictionary ) ]; }
$client_input = [ 'source_post_id' => $client_id, 'target_language' => 'ja', 'source_hash' => $prepared['source_hash'], 'translations' => $client_units ];
$bad_client = $client_input;
foreach ( $bad_client['translations'] as &$unit ) { if ( 'content' === $unit['id'] ) { $unit['translated'] = str_replace( 'tag=affiliate', 'tag=wrong', $unit['translated'] ); } } unset( $unit );
check( is_wp_error( rest( 'apply-client-translation', $bad_client ) ) && ! pll_get_post( $client_id, 'ja' ), 'client apply cannot bypass URL/structure integrity' );
$client_target = article( wp_get_ability( 'ai-translate/apply-client-translation' )->execute( $client_input ), 'validated client apply' );
check( 'draft' === get_post_status( $client_target ) && str_contains( get_post_field( 'post_content', $client_target, 'raw' ), 'tag=affiliate' ), 'external client packages share draft/save safeguards' );
$sync_id = source_post( 'syncbulk' );
$sync_bulk = good( rest( 'translate-content-bulk', [ 'post_ids' => [ $sync_id ], 'target_language' => 'ja' ] ), 'synchronous bulk REST' );
check( 1 === $sync_bulk['succeeded'] && pll_get_post( $sync_id, 'ja' ), 'synchronous bulk shares whole article path' );
$scheduled = []; $cancel_id = source_post( 'cancel' );
$cancel_job = good( rest( 'translate-content-bulk', [ 'post_ids' => [ $cancel_id ], 'target_language' => 'ja', 'background' => true ] ), 'cancel queue' );
$before = count( $requests );
check( good( rest( 'cancel-translation', [ 'job_id' => $cancel_job['job_id'] ] ), 'cancel queue status' )['job_cancelled'], 'queue uses native cancellation' );
do_action( $scheduled[0][0], ...$scheduled[0][1] );
check( count( $requests ) === $before && ! pll_get_post( $cancel_id, 'ja' ), 'cancelled worker cannot generate or save' );
$scheduled = []; $fail_id = source_post( 'queue-fail' );
$failure_job = good( rest( 'translate-content-bulk', [ 'post_ids' => [ $fail_id ], 'target_language' => 'ja', 'background' => true ] ), 'queue failure setup' );
$mode = 'timeout'; do_action( $scheduled[0][0], ...$scheduled[0][1] ); $mode = 'ok';
check( 1 === SlyTranslate\TranslationQueue::get_job_status( $failure_job['job_id'] )['failed'] && ! pll_get_post( $fail_id, 'ja' ), 'queue failure audited without creating partial translation' );
// Use actual WordPress cron storage and dispatch, in addition to the deterministic scheduler seam.
SlyTranslate\TranslationQueue::set_scheduler_for_testing( null );
check( 'wp_cron' === SlyTranslate\TranslationQueue::get_transport(), 'native WP-Cron transport available in isolated environment' );
$cron_post = source_post( 'wp-cron' );
$cron_job = good( rest( 'translate-content-bulk', [ 'post_ids' => [ $cron_post ], 'target_language' => 'ja', 'background' => true ] ), 'native WP-Cron enqueue' );
$cron_hook = SlyTranslate\TranslationQueue::WORKER_HOOK;
$cron_args = [ $cron_job['job_id'], $cron_post ];
$event = wp_get_scheduled_event( $cron_hook, $cron_args );
check( $event && $event->args === $cron_args, 'actual WP-Cron event stores native queue arguments' );
wp_unschedule_event( $event->timestamp, $cron_hook, $cron_args );
wp_set_current_user( 0 ); do_action( $cron_hook, ...$cron_args ); wp_set_current_user( 1 );
check( 'completed' === SlyTranslate\TranslationQueue::get_job_status( $cron_job['job_id'] )['status'] && pll_get_post( $cron_post, 'ja' ), 'actual WP-Cron scheduled worker uses protected full article path' );

// Independent media translation uses the same field transport exactly once per text value.
$independent = good( wp_insert_attachment( [ 'post_title' => '图片标题', 'post_excerpt' => '图片说明', 'post_content' => '图片详细描述', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], '', $zh, true ), 'independent attachment' );
pll_set_post_language( $independent, 'zh' ); update_post_meta( $independent, '_wp_attachment_image_alt', '图片独立替代文字' );
$before = count( $requests );
$translated_media = good( PLL()->model->post->create_media_translation( $independent, 'ja' ), 'manual media duplication' );
check( 4 === count( $requests ) - $before && '画像の代替テキスト' === get_post_meta( $translated_media, '_wp_attachment_image_alt', true ) && '画像のタイトル' === get_post_field( 'post_title', $translated_media, 'raw' ), 'independent media distinct title, alt, caption, description each translated exactly once' );
$identical = good( wp_insert_attachment( [ 'post_title' => '图片说明', 'post_excerpt' => '图片说明', 'post_content' => '图片说明', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], '', $zh, true ), 'identical media fields' );
pll_set_post_language( $identical, 'zh' ); update_post_meta( $identical, '_wp_attachment_image_alt', '图片说明' );
$before = count( $requests );
$identical_ja = good( PLL()->model->post->create_media_translation( $identical, 'ja' ), 'identical media duplication' );
check( 1 === count( $requests ) - $before && '画像のキャプション' === get_post_field( 'post_title', $identical_ja, 'raw' ) && '画像のキャプション' === get_post_field( 'post_excerpt', $identical_ja, 'raw' ) && '画像のキャプション' === get_post_field( 'post_content', $identical_ja, 'raw' ) && '画像のキャプション' === get_post_meta( $identical_ja, '_wp_attachment_image_alt', true ), 'four identical compatible attachment fields reuse one official translation' );
// A manual title supplied by an earlier callback may have a different purpose.
$manual_title_source = good( wp_insert_attachment( [ 'post_title' => '图片说明', 'post_excerpt' => '图片说明', 'post_mime_type' => 'image/png', 'post_status' => 'inherit' ], '', $zh, true ), 'manual title source' );
pll_set_post_language( $manual_title_source, 'zh' );
$manual_title_callback = static function ( $source, $target ) use ( $manual_title_source ) {
	if ( $manual_title_source === (int) $source ) { wp_update_post( [ 'ID' => $target, 'post_title' => '編集者が設定したタイトル' ] ); }
};
add_action( 'pll_translate_media', $manual_title_callback, 15, 2 );
$before = count( $requests );
$manual_title_target = good( PLL()->model->post->create_media_translation( $manual_title_source, 'ja' ), 'media with prefilled manual title' );
remove_action( 'pll_translate_media', $manual_title_callback, 15 );
check( 1 === count( $requests ) - $before && '編集者が設定したタイトル' === get_post_field( 'post_title', $manual_title_target, 'raw' ) && '画像のキャプション' === get_post_field( 'post_excerpt', $manual_title_target, 'raw' ), 'earlier manual title preserved and not presumed a formal caption translation' );
$inline = source_post( 'inline-alt-reuse', true );
$inline_attachment = get_post_thumbnail_id( $inline );
wp_update_post( wp_slash( [ 'ID' => $inline_attachment, 'post_title' => '示例图片', 'post_excerpt' => '示例图片', 'post_content' => '示例图片' ] ) );
$before = count( $requests );
$inline_target = good( rest( 'translate-content', [ 'post_id' => $inline, 'target_language' => 'ja' ] ), 'inline alt with identical media source' );
check( 'サンプル画像' === get_post_field( 'post_title', $inline_target['featured_image_sync']['target_attachment_id'], 'raw' ) && ! array_filter( array_slice( $requests, $before ), static fn( $r ) => $r['source'] === '示例图片' ), 'validated inline-body alt reused for identical attachment title/caption/description without extra request' );
$no_primary = source_post( 'missing-primary' );
delete_post_meta( $no_primary, '_yoast_wpseo_primary_category' );
$no_primary_ja = article( rest( 'translate-content', [ 'post_id' => $no_primary, 'target_language' => 'ja' ] ), 'missing source primary' );
check( ! ( new WPSEO_Primary_Term( 'category', $no_primary_ja ) )->get_primary_term() && ! metadata_exists( 'post', $no_primary_ja, '_yoast_wpseo_primary_category' ), 'missing source primary does not invent target category' );
$invalid_primary = source_post( 'invalid-primary' );
update_post_meta( $invalid_primary, '_yoast_wpseo_primary_category', $top );
$invalid_primary_ja = article( rest( 'translate-content', [ 'post_id' => $invalid_primary, 'target_language' => 'ja' ] ), 'unassigned source primary' );
check( ! ( new WPSEO_Primary_Term( 'category', $invalid_primary_ja ) )->get_primary_term(), 'unassigned source primary ignored' );
SWQ_Multilingual_Relations::locked( static function () use ( $no_primary, $no_primary_ja, $leaf ) {
	update_post_meta( $no_primary, '_yoast_wpseo_primary_category', $leaf );
	update_post_meta( $no_primary_ja, '_yoast_wpseo_primary_category', $leaf );
} );
article( rest( 'translate-content', [ 'post_id' => $no_primary, 'target_language' => 'ja', 'overwrite' => true ] ), 'invalid target primary' );
check( pll_get_term( $leaf, 'ja' ) === ( new WPSEO_Primary_Term( 'category', $no_primary_ja ) )->get_primary_term(), 'invalid copied source-language primary corrected during overwrite' );
// Existing explicit empty alt may be intentional decorative-image metadata.
update_post_meta( $media['ja'], '_wp_attachment_image_alt', '' );
article( rest( 'translate-content', [ 'post_id' => $zh, 'target_language' => 'ja', 'overwrite' => true ] ), 'Japanese overwrite with empty manual alt' );
check( metadata_exists( 'post', $media['ja'], '_wp_attachment_image_alt' ) && '' === get_post_meta( $media['ja'], '_wp_attachment_image_alt', true ), 'explicit empty manual alt remains empty' );
$media_failure_source = source_post( 'media-failure', true );
$mode = 'media-failure';
$media_failure = good( rest( 'translate-content', [ 'post_id' => $media_failure_source, 'target_language' => 'ja' ] ), 'feature media failure article' ); $mode = 'ok';
check( 'swq_media_text_translation_warning' === $media_failure['featured_image_sync']['warning_code'] && 'draft' === get_post_status( $media_failure['translated_post_id'] ), 'media failure is explicitly reported while validated article remains saved as draft' );
$no_title = source_post( 'alt-fallback', true );
wp_update_post( [ 'ID' => $no_title, 'post_title' => '', 'post_content' => '' ] );
$fallback = good( rest( 'translate-content', [ 'post_id' => $no_title, 'target_language' => 'ja' ] ), 'article without title/body' );
check( 'attachment' === $fallback['featured_image_sync']['alt_source'] && '画像の代替テキスト' === get_post_meta( $fallback['featured_image_sync']['target_attachment_id'], '_wp_attachment_image_alt', true ) && '' === get_post_field( 'post_title', $fallback['translated_post_id'], 'raw' ), 'no title/body uses independent source alt exactly once and preserves empty title' );
$mixed_alt = source_post( 'mixed-language-alt', true );
wp_update_post( wp_slash( [ 'ID' => $mixed_alt, 'post_content' => str_replace( 'alt="示例图片"', 'alt="Example image"', get_post_field( 'post_content', $mixed_alt, 'raw' ) ) ] ) );
$mixed_result = good( rest( 'translate-content', [ 'post_id' => $mixed_alt, 'target_language' => 'ja' ] ), 'mixed-language alt article' );
check( 'サンプル画像' === get_post_meta( $mixed_result['featured_image_sync']['target_attachment_id'], '_wp_attachment_image_alt', true ) && str_contains( get_post_field( 'post_content', $mixed_result['translated_post_id'], 'raw' ), 'alt="サンプル画像"' ), 'Latin-language descriptive alt is translated for a non-English target' );
// Native structured SEO metadata is translated by its original per-key specification.
$meta_source = source_post( 'extended-meta' );
$long_meta = str_repeat( '缓存配置说明。', 60 );
update_post_meta( $meta_source, 'swq_fixture_long_meta', $long_meta );
update_post_meta( $meta_source, '_yoast_wpseo_linkdex', '99' );
update_post_meta( $meta_source, 'slim_seo', [ 'title' => '搜索标题', 'description' => '搜索摘要 https://example.test/meta?aff=123&x=2', 'canonical' => 'https://example.test/?tag=affiliate' ] );
$meta_target = article( rest( 'translate-content', [ 'post_id' => $meta_source, 'target_language' => 'ja' ] ), 'extended meta article' );
check( get_post_meta( $meta_target, 'swq_fixture_long_meta', true ) === str_repeat( 'キャッシュ設定の説明。', 60 ), 'long configured text meta no longer silently omitted by native client preparation' );
check( get_post_meta( $meta_target, 'slim_seo', true ) === [ 'title' => '検索タイトル', 'description' => '検索用の概要 https://example.test/meta?aff=123&x=2', 'canonical' => 'https://example.test/?tag=affiliate' ], 'native structured SEO rules translate only specified keys and preserve URL tokens and array structure' );
// Yoast 29.1 sanitizes the empty score to its registered zero/default value.
check( in_array( get_post_meta( $meta_target, '_yoast_wpseo_linkdex', true ), [ '', '0' ], true ) && '99' === get_post_meta( $meta_source, '_yoast_wpseo_linkdex', true ), 'native SEO score clear policy retained' );
$client_bulk = good( wp_get_ability( 'ai-translate/prepare-client-translation-bulk' )->execute( [ 'post_ids' => [ $meta_source ], 'target_language' => 'de' ] ), 'client bulk prepare' );
$client_package = $client_bulk['packages'][0];
check( in_array( 'meta:swq_fixture_long_meta', array_column( $client_package['units'], 'id' ), true ) && ! in_array( 'meta:slim_seo', array_column( $client_package['units'], 'id' ), true ), 'client bulk prepare includes long fields and excludes serialized metadata' );
$dictionary = [];
foreach ( $translations as $key => $values ) { $dictionary[$key] = $values['de']; }
$client_package['translations'] = array_map( static fn( $u ) => [ 'id' => $u['id'], 'translated' => strtr( $u['source'], $dictionary ) ], $client_package['units'] );
$client_applied = good( wp_get_ability( 'ai-translate/apply-client-translation-bulk' )->execute( [ 'packages' => [ $client_package ] ] ), 'client bulk apply' );
check( 1 === $client_applied['succeeded'] && group_is( $meta_source, [ 'zh' => $meta_source, 'ja' => $meta_target, 'de' => (int) pll_get_post( $meta_source, 'de' ) ] ), 'validated client bulk apply keeps existing language members and native metadata' );
// Real Connector selects another configured provider while preserving shared content logic.
$other = source_post( 'other' );
foreach ( [ 'glm-5.3' => 'en', 'fixture-chat' => 'de' ] as $model => $lang ) { article( rest( 'translate-content', [ 'post_id' => $other, 'target_language' => $lang, 'model_slug' => $model ] ), "$model provider article" ); }

// P5: identity-preserving bulk taxonomy fields use one recorded verified Sol request.
$before_batch = count( $requests );
$batch = good( SWQ_AI_Translation_Pipeline::translate_term_units( [ [ 'id' => '1:name', 'text' => '输入法配置', 'field' => 'name' ], [ 'id' => '2:name', 'text' => 'Ubuntu', 'field' => 'name' ], [ 'id' => '3:description', 'text' => '缓存配置说明 https://example.test/first?x=1&aff=12', 'field' => 'description' ], [ 'id' => '4:description', 'text' => '查看文档 https://example.test/second#fragment', 'field' => 'description' ] ], 'ja', 'zh', [ 'model_slug' => 'gpt-6.2-sol' ] ), 'P5 term batch' );
check( count( $requests ) === $before_batch + 1 && ! $batch['errors'] && $batch['translations'] === [ '1:name' => '入力メソッドの設定', '2:name' => 'Ubuntu', '3:description' => 'キャッシュ設定の説明 https://example.test/first?x=1&aff=12', '4:description' => 'ドキュメントを確認する https://example.test/second#fragment' ], 'one exact-identity xhigh term batch preserves names and separate URI token maps' );
$mode = 'bad-term-batch';
$invalid_batch = good( SWQ_AI_Translation_Pipeline::translate_term_units( [ [ 'id' => '1:name', 'text' => '输入法配置', 'field' => 'name' ] ], 'ja', 'zh', [ 'model_slug' => 'gpt-6.2-sol' ] ), 'rejected P5 term batch' );
$mode = 'ok';
check( ! $invalid_batch['translations'] && $invalid_batch['errors']['1:name'] === 'swq_term_batch_invalid_name' && $invalid_batch['rejected']['1:name'] === "invalid\nname", 'invalid term response is retained for controlled review but never treated as an approved name' );
$historical = source_post( 'p5-historical' );
wp_update_post( [ 'ID' => $historical, 'post_date' => '2001-01-02 03:04:05', 'post_date_gmt' => '2001-01-02 03:04:05', 'post_status' => 'publish', 'edit_date' => true ] );
$historic_date = get_post( $historical );
$historical_ja = article( rest( 'translate-content', [ 'post_id' => $historical, 'target_language' => 'ja' ] ), 'historical Japanese draft' );
$target_date = get_post( $historical_ja );
check( $target_date->post_date === $historic_date->post_date && $target_date->post_date_gmt === $historic_date->post_date_gmt && strtotime( $target_date->post_modified_gmt ) > strtotime( $historic_date->post_date_gmt ) + 86400 && $target_date->post_status === 'draft', 'historical publication date inherited with real modified time and draft lifecycle' );
wp_update_post( [ 'ID' => $historical_ja, 'post_status' => 'publish' ] );
check( get_post_field( 'post_date_gmt', $historical_ja, 'raw' ) === $historic_date->post_date_gmt, 'actual publication preserves inherited historical GMT date' );
SWQ_Multilingual_Relations::run_without_date_sync( static fn() => wp_update_post( [ 'ID' => $historical_ja, 'post_date' => '2002-01-02 03:04:05', 'post_date_gmt' => '2002-01-02 03:04:05', 'edit_date' => true ] ) );
$old_target = get_post( $historical_ja );
article( rest( 'translate-content', [ 'post_id' => $historical, 'target_language' => 'ja', 'overwrite' => true ] ), 'historical overwrite' );
check( get_post_field( 'post_date_gmt', $historical_ja, 'raw' ) === $old_target->post_date_gmt && get_post_field( 'post_name', $historical_ja, 'raw' ) === $old_target->post_name && get_post_field( 'post_date_gmt', $historical, 'raw' ) === $historic_date->post_date_gmt, 'overwrite preserves actual existing target date/slug and original date' );
$earlier = source_post( 'p5-earliest' );$same_date = source_post( 'p5-same-date' );
foreach ( [ $earlier, $same_date ] as $id ) { wp_update_post( [ 'ID' => $id, 'post_date' => '1999-01-01 12:00:00', 'post_date_gmt' => '1999-01-01 12:00:00', 'post_status' => 'publish', 'edit_date' => true ] ); }
$history = good( SWQ_Multilingual_Relations::history_preview( 'ja', 50 ), 'history preview' );
$earlier_position = array_search( $earlier, $history['post_ids'], true );
check( false !== $earlier_position && ( $history['post_ids'][$earlier_position + 1] ?? 0 ) === $same_date && ! in_array( $historical, $history['post_ids'], true ), 'history preview uses original publication time then ID and excludes a completed target' );
$sol = array_filter( $requests, static fn( $r ) => SOL_BASE . '/chat/completions' === $r['url'] );
check( count( $sol ) > 30 && ! array_filter( $sol, static fn( $r ) => 'gpt-6.2-sol' !== $r['model'] || 'xhigh' !== $r['effort'] || 128000 !== $r['max'] || $r['timeout'] < 600 || false !== $r['stream'] || 0 !== $r['redirection'] || [ 'model', 'messages', 'reasoning_effort', 'max_completion_tokens', 'stream' ] !== $r['keys'] ), 'every actual Sol wire request uses exact model/xhigh/128000/600s/nonstreaming/no redirect' );
check( ! array_filter( $requests, static fn( $r ) => 'gpt-6.2-sol' !== $r['model'] && 'xhigh' === $r['effort'] ), 'other providers never receive xhigh' );
foreach ( [ 'gpt-6.2-sol', 'glm-5.3', 'fixture-chat' ] as $provider ) {
	check( (bool) array_filter( $requests, static fn( $r ) => $provider === $r['model'] && str_contains( $r['source'], 'SWQURL' ) && str_contains( $r['prompt'], 'each represent one exact original URI' ) && ! str_contains( $r['source'], 'https://example.test/visible?tag=original' ) ), "$provider uses the same URL protection on actual model-visible body" );
}
$ja_requests = array_filter( $sol, static fn( $r ) => 'ja' === $r['target'] );
check( ! array_filter( $ja_requests, static fn( $r ) => str_contains( $r['prompt'], 'publication-ready English' ) || str_contains( $r['prompt'], '70–115 English characters' ) || str_contains( $r['prompt'], '完整的英文译文正文' ) ), 'Japanese prompts contain no English-only writing policy' );
check( (bool) array_filter( $ja_requests, static fn( $r ) => str_contains( $r['prompt'], 'JAPANESE ARTICLE' ) ), 'Japanese body writing policy is present in actual request' );
check( (bool) array_filter( $sol, static fn( $r ) => 'en' === $r['target'] && str_contains( $r['prompt'], '70–115 English characters' ) ), 'existing English title rules retained' );
check( (bool) array_filter( $sol, static fn( $r ) => 'de' === $r['target'] && str_contains( $r['prompt'], 'requested target language' ) ), 'fourth language uses generic writing rules' );
$wire = array_map( static fn( $r ) => array_diff_key( $r, [ 'prompt' => true, 'source' => true ] ), $requests );
file_put_contents( dirname( __DIR__ ) . '/tmp/p1-wire-requests.json', wp_json_encode( $wire, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
echo 'PASS ' . $checks . ' integration checks; ' . count( $requests ) . ' simulated generation requests, ' . count( $sol ) . ' Sol; no external HTTP.' . "\n";
