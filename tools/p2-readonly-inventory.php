<?php
/** Stream to PHP CLI. No WordPress bootstrap, cache API, or database writes. Output is an ignored local audit artifact. */
if ( PHP_SAPI !== 'cli' ) { exit( 2 ); }
ini_set( 'display_errors', '0' );
ini_set( 'log_errors', '0' );
mysqli_report( MYSQLI_REPORT_OFF );
$stage = 'root validation';
$db = null;
function unpack_option( ?string $raw ) {
	if ( null === $raw ) { return null; }
	if ( preg_match( '/^[abdisONC]:/', $raw ) ) {
		$value = @unserialize( $raw, [ 'allowed_classes' => false ] );
		return false === $value && 'b:0;' !== $raw ? null : $value;
	}
	return $raw;
}
function safe_token( $value ): ?string {
	if ( ! is_string( $value ) || ! preg_match( '~^[A-Za-z0-9_./:@-]{1,100}$~D', $value ) || preg_match( '/^(?:sk-|ghp_|AKIA|AIza|Bearer)/i', $value ) ) { return null; }
	return $value;
}
function public_origin( $value ): ?string {
	if ( ! is_string( $value ) || '' === $value ) { return null; }
	$p = parse_url( $value );
	if ( ! is_array( $p ) || ! isset( $p['host'], $p['scheme'] ) || ! in_array( $p['scheme'], [ 'http', 'https' ], true ) ) { return null; }
	return $p['scheme'] . '://' . $p['host'] . ( isset( $p['port'] ) ? ':' . (int) $p['port'] : '' );
}
function prompt_fingerprint( ?string $value ): array {
	if ( null === $value ) { return [ 'present' => false ]; }
	$default = 'Translate the content from {FROM_CODE} to {TO_CODE} preserving html, formatting, embedded media, and source symbols. Do not rewrite Unicode symbols or math notation as LaTeX or ASCII. Only return the new content.';
	return [
		'present' => true, 'empty' => '' === trim( $value ), 'bytes' => strlen( $value ), 'sha256' => hash( 'sha256', $value ), 'matches_native_default' => $default === $value,
		'from_placeholder' => str_contains( $value, '{FROM_CODE}' ), 'to_placeholder' => str_contains( $value, '{TO_CODE}' ),
		'english_mentions' => preg_match_all( '/\bEnglish\b|英语|英文|英語/iu', $value ), 'japanese_mentions' => preg_match_all( '/\bJapanese\b|日语|日文|日本語/iu', $value ),
		'english_target_directive' => (bool) preg_match( '/(?:translate|write|respond|return|output|only|翻译|输出|译为|写成)[^\r\n.!?。！？]{0,80}(?:\bEnglish\b|英语|英文|英語)/iu', $value ),
	];
}
/** Never output snippet code, identifiers used by service credentials, or arbitrary option values. */
/** Select only language/control-flow code from a PHP snippet, with arbitrary literal values removed. */
function language_flow( string $code ): array {
	$sanitized = '';
	foreach ( token_get_all( '<?php ' . $code ) as $token ) {
		if ( ! is_array( $token ) ) { $sanitized .= $token; continue; }
		[ $type, $text ] = $token;
		if ( in_array( $type, [ T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_ENCAPSED_AND_WHITESPACE ], true ) ) { $sanitized .= str_repeat( "\n", substr_count( $text, "\n" ) ); continue; }
		if ( T_CONSTANT_ENCAPSED_STRING === $type ) {
			$value = trim( $text, "'\"" );
			$sanitized .= preg_match( '/^(?:zh|en|ja|zh_CN|en_US|ja_JP|zh-CN|en-US|ja-JP|slug|locale|HTTP_HOST|SERVER_NAME|(?:www|en|ja|admin|media)\.shuijingwanwq\.com)$/iD', $value ) ? "'" . $value . "'" : "'[value]'";
			$sanitized .= str_repeat( "\n", substr_count( $text, "\n" ) );
		} elseif ( in_array( $type, [ T_LNUMBER, T_DNUMBER ], true ) && ! in_array( $text, [ '0','1' ], true ) ) { $sanitized .= '[number]'; }
		else { $sanitized .= $text; }
	}
	$lines = explode( "\n", $sanitized ); $selected = [];
	foreach ( $lines as $i => $line ) {
		if ( preg_match( '/pll_current_language|pll_get_post_language|pll_home_url|get_locale|\$(?:current_lang|lang|language|host)\b|HTTP_HOST|location\.(?:hostname|origin)/i', $line ) ) {
			foreach ( range( max( 0, $i - 1 ), min( count( $lines ) - 1, $i + 3 ) ) as $j ) {
				if ( strlen( $lines[$j] ) < 300 && preg_match( '/^[\x20-\x7E\t]*$/D', $lines[$j] ) ) { $selected[$j + 1] = trim( $lines[$j] ); }
			}
		}
	}
	return array_slice( $selected, 0, 100, true );
}
function public_blocks( string $content ): array {
	$blocks = [];
	preg_match_all( '/<!--\s+wp:([a-z0-9_\/-]+)(?:\s+(\{.*?\}))?\s*\/?-->/s', $content, $matches, PREG_SET_ORDER );
	foreach ( $matches as $block ) {
		$attrs = isset( $block[2] ) ? json_decode( $block[2], true ) : [];
		$record = ['type' => $block[1]];
		foreach ( [ 'lang','mode','ref','display','hide_current','hide_if_no_translation','redirect_to_home','show_text','show_flags','slug','theme','tagName','kind','type','id' ] as $key ) {
			if ( isset( $attrs[$key] ) && ( is_bool( $attrs[$key] ) || is_int( $attrs[$key] ) || safe_token( $attrs[$key] ) ) ) { $record[$key] = $attrs[$key]; }
		}
		if ( isset( $attrs['label'] ) && is_string( $attrs['label'] ) && mb_strlen( $attrs['label'] ) < 100 && ! preg_match( '/(?:password|secret|sk-)/i', $attrs['label'] ) ) { $record['label'] = $attrs['label']; }
		if ( isset( $attrs['url'] ) && is_string( $attrs['url'] ) ) {
			$url = parse_url( $attrs['url'] ); $origin = public_origin( $attrs['url'] );
			$record['url'] = ( $origin ?? '' ) . ( $url['path'] ?? '' );
		}
		$blocks[] = $record;
	}
	return $blocks;
}
function code_fingerprint( string $code ): array {
	$tests = [
		'polylang_language' => '/pll_(?:current_language|get_post_language|default_language|home_url|the_languages)/i',
		'locale' => '/(?:get_locale|determine_locale|language_attributes|WPLANG)/i',
		'host' => '/HTTP_HOST|location\.hostname|location\.host|SERVER_NAME/i',
		'chinese_literal' => '/[\x27\x22](?:zh|zh_CN|zh-CN)[\x27\x22]/i',
		'english_literal' => '/[\x27\x22](?:en|en_US|en-US)[\x27\x22]/i',
		'japanese_literal' => '/[\x27\x22](?:ja|ja_JP|ja-JP)[\x27\x22]/i',
		'adsense' => '/adsbygoogle|pagead2\.googlesyndication\.com|ca-pub-/i',
		'privacy_message' => '/fundingchoicesmessages|googlefc|google\.com\/recaptcha|consent/i',
		'ga4' => '/googletagmanager\.com|gtag\s*\(|google-analytics\.com/i',
		'baidu' => '/hm\.baidu\.com|_hmt\b/i',
		'views' => '/pvc_|post_views|post-views-counter/i',
		'translation_config' => '/slytranslate_(?:model|prompt|default|translate_terms|new_post)|reasoning_effort|http_request_args|wp_ai_client/i',
	];
	$flags = [];
	foreach ( $tests as $key => $pattern ) { if ( preg_match( $pattern, $code ) ) { $flags[] = $key; } }
	preg_match_all( '/(?:pll_current_language\s*\([^)]{0,20}\)|\$(?:lang|language|current_lang|current_language|locale|host))\s*(?:===|==|!==|!=)\s*[\x27\x22](?:zh|en|ja|zh_CN|en_US|ja_JP|zh-CN|en-US|ja-JP|(?:www|en|ja|admin|media)\.shuijingwanwq\.com)[\x27\x22]/i', $code, $matches );
	$hosts = [];
	foreach ( [ 'www', 'en', 'ja', 'admin', 'media' ] as $host ) { if ( str_contains( $code, $host . '.shuijingwanwq.com' ) ) { $hosts[] = $host; } }
	// Only the exact matched condition contains known language/host literals. No surrounding source text.
	$conditions = array_values( array_unique( array_filter( $matches[0], static fn( $v ) => (bool) preg_match( '/^[A-Za-z0-9_.$()\s= !\x27\x22-]+$/D', $v ) ) ) );
	return [ 'sha256' => hash( 'sha256', $code ), 'bytes' => strlen( $code ), 'flags' => $flags, 'host_labels' => $hosts, 'conditions' => $conditions ];
}
try {
	$root = '/data/wwwroot/www.shuijingwanwq.com';
	if ( isset( $argv[1] ) ) {
		$root = realpath( $argv[1] );
		if ( ! $root || ! is_file( $root . '/.swq-p0-test-fixture' ) || str_starts_with( $root, '/data/wwwroot/' ) ) { throw new RuntimeException(); }
	}
	$stage = 'existing DB connection mechanism';
	// Same literal-only mechanism already used by the project's earlier read-only audit.
	// Connection parameters remain solely in memory on the database client host.
	$config = file_get_contents( $root . '/wp-config.php' );
	$constant = static function ( string $name ) use ( $config ): string {
		$pattern = '~define\s*\(\s*[\x27\x22]' . preg_quote( $name, '~' ) . '[\x27\x22]\s*,\s*([\x27\x22])(.*?)\1\s*\)~s';
		if ( ! preg_match( $pattern, $config, $m ) ) { throw new RuntimeException(); }
		return $m[2];
	};
	if ( ! preg_match( '~\$table_prefix\s*=\s*[\x27\x22]([A-Za-z0-9_]+)[\x27\x22]~', $config, $m ) ) { throw new RuntimeException(); }
	$p = $m[1];
	$db = mysqli_init();
	$db->options( MYSQLI_OPT_CONNECT_TIMEOUT, 8 );
	if ( ! $db->real_connect( $constant( 'DB_HOST' ), $constant( 'DB_USER' ), $constant( 'DB_PASSWORD' ), $constant( 'DB_NAME' ) ) ) { throw new RuntimeException(); }
	unset( $constant, $config, $m );
	if ( ! $db->set_charset( 'utf8mb4' ) || ! $db->begin_transaction( MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT ) ) { throw new RuntimeException(); }
	$stage = 'read-only transaction confirmed';
	$select = static function ( string $sql ) use ( $db ): array {
		if ( ! preg_match( '/^SELECT\s/i', $sql ) || str_contains( $sql, ';' ) ) { throw new RuntimeException(); }
		$result = $db->query( preg_replace( '/^SELECT\s/i', 'SELECT /*+ MAX_EXECUTION_TIME(12000) */ ', $sql, 1 ) );
		if ( ! $result instanceof mysqli_result ) { throw new RuntimeException(); }
		$rows = $result->fetch_all( MYSQLI_ASSOC ); $result->free();
		return $rows;
	};
	// Verify snapshot transaction server-side without accessing credentials or grants.
	$options = [];
	$stage = 'allowlisted option inventory';
	$option_names = [ 'slytranslate_prompt','slytranslate_prompt_addon','slytranslate_model_slug','slytranslate_new_post','slytranslate_translate_terms','slytranslate_translate_slugs','slytranslate_context_window_tokens','slytranslate_force_direct_api','slytranslate_direct_api_url','slytranslate_learned_context_windows','slytranslate_glossary','polylang','active_plugins','stylesheet','template','home','siteurl','blogname','blogdescription','permalink_structure','tag_base','category_base','upload_url_path','show_on_front','page_on_front','page_for_posts','wp_page_for_privacy_policy','blog_public','ultimate_ai_connector_providers','ultimate_ai_connector_default_model','ultimate_ai_connector_endpoint_url','ultimate_ai_connector_timeout','ultimate_ai_connector_provider_order','wpcode_snippets','ihaf_insert_header','ihaf_insert_footer','ihaf_insert_body','wpseo','wpseo_titles','swq_ml_tag_redirects','swq_ml_tag_aliases','post_views_counter_settings_general' ];
	$sql_names = "'" . implode( "','", $option_names ) . "'";
	foreach ( $select( "SELECT option_name,option_value FROM {$p}options WHERE option_name IN ($sql_names)" ) as $r ) { $options[$r['option_name']] = $r['option_value']; }
	$inventory = $select( "SELECT option_name FROM {$p}options WHERE (option_name LIKE 'slytranslate_%' OR option_name LIKE 'ai_translate_%' OR option_name LIKE 'ultimate_ai_connector_%' OR option_name LIKE 'wpcode_%' OR option_name LIKE 'wp_ai_%') AND option_name NOT LIKE 'slytranslate_queue_job_%' ORDER BY option_name" );
	$report = [ 'captured_utc' => gmdate( 'c' ), 'mode' => 'mysqli read-only consistent snapshot, SELECT only, no WordPress bootstrap', 'option_names' => array_values( array_filter( array_column( $inventory, 'option_name' ), 'safe_token' ) ) ];
	$report['translation'] = [ 'prompt' => prompt_fingerprint( $options['slytranslate_prompt'] ?? null ), 'prompt_addon' => prompt_fingerprint( $options['slytranslate_prompt_addon'] ?? null ), 'model_present' => array_key_exists( 'slytranslate_model_slug', $options ), 'model' => safe_token( $options['slytranslate_model_slug'] ?? '' ), 'model_empty' => '' === trim( $options['slytranslate_model_slug'] ?? '' ), 'direct_api_origin' => public_origin( $options['slytranslate_direct_api_url'] ?? null ), 'glossary_count' => count( (array) unpack_option( $options['slytranslate_glossary'] ?? null ) ) ];
	foreach ( [ 'slytranslate_new_post','slytranslate_translate_terms','slytranslate_translate_slugs','slytranslate_context_window_tokens','slytranslate_force_direct_api' ] as $key ) { $report['translation'][$key] = isset( $options[$key] ) && is_numeric( $options[$key] ) ? (int) $options[$key] : null; }
	$report['connector'] = [ 'legacy_default_model' => safe_token( $options['ultimate_ai_connector_default_model'] ?? '' ), 'legacy_origin' => public_origin( $options['ultimate_ai_connector_endpoint_url'] ?? null ), 'legacy_timeout' => isset( $options['ultimate_ai_connector_timeout'] ) ? (int) $options['ultimate_ai_connector_timeout'] : null, 'providers' => [] ];
	$providers = (array) unpack_option( $options['ultimate_ai_connector_providers'] ?? null );
	$order = (array) unpack_option( $options['ultimate_ai_connector_provider_order'] ?? null );
	foreach ( $providers as $provider ) {
		if ( ! is_array( $provider ) ) { continue; }
		$report['connector']['providers'][] = [ 'origin' => public_origin( $provider['endpoint_url'] ?? '' ), 'default_model' => safe_token( $provider['default_model'] ?? '' ), 'timeout' => (int) ( $provider['timeout'] ?? 360 ), 'enabled' => (bool) ( $provider['enabled'] ?? false ), 'endpoint_type' => safe_token( $provider['endpoint_type'] ?? '' ), 'order_index' => array_search( $provider['id'] ?? '', $order, true ) ];
	}
	$report['connector']['official_openai_db_credential_configured'] = (bool) $select( "SELECT COUNT(*) AS n FROM {$p}options WHERE option_name='connectors_ai_openai_api_key' AND LENGTH(option_value)>0" )[0]['n'];
	foreach ( $providers as $provider ) {
		if ( ! is_array( $provider ) || empty( $provider['endpoint_url'] ) ) { continue; }
		$cache_key = '_transient_ult_ai_connector_models_' . md5( $provider['endpoint_url'] );
		$cached_models = $select( "SELECT option_value FROM {$p}options WHERE option_name='$cache_key'" );
		$report['connector']['db_model_discovery'][public_origin( $provider['endpoint_url'] )] = array_values( array_filter( array_column( (array) unpack_option( $cached_models[0]['option_value'] ?? null ), 'id' ), 'safe_token' ) );
	}
	unset( $providers, $order, $cached_models );
	$pll = (array) unpack_option( $options['polylang'] ?? null );
	$report['polylang'] = array_intersect_key( $pll, array_flip( [ 'force_lang','default_lang','hide_default','browser','media_support','sync','post_types','taxonomies','rewrite','redirect_lang','version','nav_menus','domains' ] ) );
	foreach ( $report['polylang']['domains'] ?? [] as $lang => $url ) { $report['polylang']['domains'][$lang] = public_origin( $url ); }
	$report['site'] = array_intersect_key( $options, array_flip( [ 'stylesheet','template','blogname','blogdescription','permalink_structure','tag_base','category_base','show_on_front','page_on_front','page_for_posts','wp_page_for_privacy_policy','blog_public' ] ) );
	foreach ( [ 'home','siteurl','upload_url_path' ] as $key ) { $report['site'][$key] = public_origin( $options[$key] ?? '' ); }
	$report['site']['active_plugins'] = array_values( array_filter( (array) unpack_option( $options['active_plugins'] ?? null ), 'safe_token' ) );
	$seo = (array) unpack_option( $options['wpseo'] ?? null ); $titles = (array) unpack_option( $options['wpseo_titles'] ?? null );
	$report['seo'] = array_intersect_key( $seo + $titles, array_flip( [ 'enable_xml_sitemap','enable_opengraph','opengraph','noindex-post','noindex-page','noindex-post_tag','noindex-category','noindex-series','noindex-series_group','enable_indexables','disable-indexables' ] ) );
	$pvc = (array) unpack_option( $options['post_views_counter_settings_general'] ?? null );
	$report['post_views_counter'] = [ 'counter_mode' => safe_token( $pvc['counter_mode'] ?? null ), 'post_types_count' => array_values( array_filter( (array) ( $pvc['post_types_count'] ?? [] ), 'safe_token' ) ), 'count_interval' => is_numeric( $pvc['count_interval']['number'] ?? null ) ? (int) $pvc['count_interval']['number'] : null, 'count_interval_unit' => safe_token( $pvc['count_interval']['type'] ?? null ) ];
	unset( $pvc );
	$report['w3tc'] = [];
	$w3_file = $root . '/wp-content/w3tc-config/master.php';
	if ( is_readable( $w3_file ) ) {
		$raw = file_get_contents( $w3_file ); $pos = strpos( $raw, '{' );
		$w3 = false === $pos ? [] : json_decode( substr( $raw, $pos ), true );
		$report['w3tc'] = array_intersect_key( (array) $w3, array_flip( [ 'pgcache.enabled','pgcache.engine','objectcache.enabled','objectcache.engine','cdn.enabled','cdn.engine','browsercache.enabled','pgcache.cache.query','pgcache.cache.home','pgcache.reject.logged','pgcache.cache.ssl','pgcache.purge.terms' ] ) );
		unset( $raw, $w3 );
	}
	$stage = 'WPCode active snippet inventory';
	$cache = (array) unpack_option( $options['wpcode_snippets'] ?? null ); $cached = [];
	foreach ( $cache as $location => $snippets ) {
		foreach ( is_array( $snippets ) ? $snippets : [] as $snippet ) {
			if ( ! is_array( $snippet ) || empty( $snippet['id'] ) ) { continue; }
			$cached[(int) $snippet['id']] = [ 'location' => safe_token( $location ), 'type' => safe_token( $snippet['code_type'] ?? '' ), 'conditional_rules' => (bool) ( $snippet['use_rules'] ?? false ), 'rules_language' => code_fingerprint( json_encode( $snippet['rules'] ?? [] ) ?: '' ), 'code' => code_fingerprint( (string) ( $snippet['code'] ?? '' ) ), 'language_flow' => 'php' === ( $snippet['code_type'] ?? '' ) ? language_flow( (string) ( $snippet['code'] ?? '' ) ) : [] ];
		}
	}
	$report['wpcode'] = [];
	foreach ( $select( "SELECT ID,post_title,post_content FROM {$p}posts WHERE post_type='wpcode' AND post_status='publish' ORDER BY ID" ) as $row ) {
		$id = (int) $row['ID']; $title = (string) $row['post_title'];
		$report['wpcode'][] = [ 'id' => $id, 'title' => preg_match( '/^[\p{L}\p{N}\p{Zs}_.()\/[\]-]{1,90}$/uD', $title ) && ! preg_match( '/(?:key|secret|password|token|sk-)/i', $title ) ? $title : '[title omitted]', 'cached' => isset( $cached[$id] ), 'post_code' => code_fingerprint( (string) $row['post_content'] ), 'cache_entry' => $cached[$id] ?? null ];
		unset( $cached[$id] );
	}
	$report['wpcode_cached_without_published_post'] = array_keys( $cached );
	foreach ( [ 'ihaf_insert_header','ihaf_insert_footer','ihaf_insert_body' ] as $key ) { $report['wpcode_global'][$key] = code_fingerprint( (string) ( $options[$key] ?? '' ) ); }
	unset( $cache, $cached, $options );
	$stage = 'Polylang terms and tags';
	$languages = $select( "SELECT t.term_id,tt.term_taxonomy_id,t.name,t.slug,tt.taxonomy,tt.description FROM {$p}terms t JOIN {$p}term_taxonomy tt USING(term_id) WHERE tt.taxonomy IN ('language','term_language') ORDER BY tt.taxonomy,t.term_id" );
	foreach ( $languages as &$language ) {
		$desc = (array) unpack_option( $language['description'] ); unset( $language['description'] );
		$language['properties'] = array_intersect_key( $desc, array_flip( [ 'locale','rtl','flag_code','w3c','term_group','slug','name' ] ) );
	}
	unset( $language );
	$report['languages'] = $languages;
	$report['tags'] = $select( "SELECT t.term_id,t.name,t.slug,tt.term_taxonomy_id,tt.count AS wp_count FROM {$p}term_taxonomy tt JOIN {$p}terms t USING(term_id) WHERE tt.taxonomy='post_tag' ORDER BY t.term_id" );
	$tag_set = array_fill_keys( array_column( $report['tags'], 'term_id' ), true );
	$report['tag_links'] = $select( "SELECT r.object_id AS tag_id,tt.term_taxonomy_id,tt.taxonomy,tt.term_id FROM {$p}term_relationships r JOIN {$p}term_taxonomy tt USING(term_taxonomy_id) JOIN {$p}term_taxonomy tag ON tag.term_id=r.object_id AND tag.taxonomy='post_tag' WHERE tt.taxonomy IN ('term_language','term_translations') ORDER BY tag_id,tt.taxonomy,tt.term_id" );
	$all_groups = [];
	foreach ( $select( "SELECT term_taxonomy_id,term_id,description FROM {$p}term_taxonomy WHERE taxonomy='term_translations'" ) as $g ) {
		$map = unpack_option( $g['description'] );
		$members = []; $invalid = ! is_array( $map );
		foreach ( is_array( $map ) ? $map : [] as $lang => $id ) {
			if ( ! is_string( $lang ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,20}$/D', $lang ) || ( ! is_int( $id ) && ! ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) { $invalid = true; continue; }
			$members[$lang] = (int) $id;
		}
		$all_groups[(int) $g['term_taxonomy_id']] = [ 'term_id' => (int) $g['term_id'], 'map' => $members, 'invalid' => $invalid, 'physical' => [] ];
	}
	foreach ( $select( "SELECT r.object_id,tt.term_taxonomy_id FROM {$p}term_relationships r JOIN {$p}term_taxonomy tt USING(term_taxonomy_id) WHERE tt.taxonomy='term_translations' ORDER BY tt.term_taxonomy_id,r.object_id" ) as $r ) { $all_groups[(int) $r['term_taxonomy_id']]['physical'][] = (int) $r['object_id']; }
	$report['tag_groups'] = array_filter( $all_groups, static function ( $g ) use ( $tag_set ) { foreach ( array_merge( $g['physical'], array_values( $g['map'] ) ) as $id ) { if ( isset( $tag_set[$id] ) ) { return true; } } return false; } );
	$stage = 'tag article association counts';
	$report['tag_counts'] = $select( "SELECT tt.term_id AS tag_id,COUNT(DISTINCT r.object_id) AS total_objects,COUNT(DISTINCT CASE WHEN post.post_type='post' THEN post.ID END) AS articles,COUNT(DISTINCT CASE WHEN post.post_type='post' AND post.post_status='publish' THEN post.ID END) AS published_articles FROM {$p}term_taxonomy tt LEFT JOIN {$p}term_relationships r USING(term_taxonomy_id) LEFT JOIN {$p}posts post ON post.ID=r.object_id WHERE tt.taxonomy='post_tag' GROUP BY tt.term_id ORDER BY tt.term_id" );
	$report['tag_article_languages'] = $select( "SELECT tt.term_id AS tag_id,lang.term_taxonomy_id AS language_id,COUNT(DISTINCT post.ID) AS articles FROM {$p}term_taxonomy tt JOIN {$p}term_relationships tr ON tr.term_taxonomy_id=tt.term_taxonomy_id JOIN {$p}posts post ON post.ID=tr.object_id AND post.post_type='post' LEFT JOIN (SELECT r.object_id,l.term_taxonomy_id FROM {$p}term_relationships r JOIN {$p}term_taxonomy l USING(term_taxonomy_id) WHERE l.taxonomy='language') lang ON lang.object_id=post.ID WHERE tt.taxonomy='post_tag' GROUP BY tt.term_id,lang.term_taxonomy_id" );
	$stage = 'article relation snapshots for isolated merge previews';
	$report['tag_article_objects'] = $select( "SELECT tt.term_id AS tag_id,r.object_id,post.post_type,post.post_status,lang.term_taxonomy_id AS language_id FROM {$p}term_taxonomy tt JOIN {$p}term_relationships r USING(term_taxonomy_id) LEFT JOIN {$p}posts post ON post.ID=r.object_id LEFT JOIN (SELECT r2.object_id,l.term_taxonomy_id FROM {$p}term_relationships r2 JOIN {$p}term_taxonomy l USING(term_taxonomy_id) WHERE l.taxonomy='language') lang ON lang.object_id=r.object_id WHERE tt.taxonomy='post_tag' ORDER BY tt.term_id,r.object_id" );
	$stage = 'site layout inventory';
	$report['site_layout'] = [];
	foreach ( $select( "SELECT ID,post_name,post_title,post_type,post_content FROM {$p}posts WHERE post_type IN ('wp_template','wp_template_part','wp_navigation') AND post_status='publish' ORDER BY post_type,ID" ) as $row ) {
		$report['site_layout'][] = [ 'id' => (int) $row['ID'], 'slug' => $row['post_name'], 'title' => $row['post_title'], 'type' => $row['post_type'], 'blocks' => public_blocks( $row['post_content'] ) ];
	}
	$report['template_theme_links'] = $select( "SELECT post.ID,tt.taxonomy,t.slug FROM {$p}posts post JOIN {$p}term_relationships r ON r.object_id=post.ID JOIN {$p}term_taxonomy tt USING(term_taxonomy_id) JOIN {$p}terms t USING(term_id) WHERE post.post_type IN ('wp_template','wp_template_part','wp_navigation') AND post.post_status='publish' AND tt.taxonomy IN ('wp_theme','wp_template_part_area')" );
	$report['site_string_translations'] = [];
	foreach ( $select( "SELECT t.slug,tm.meta_value FROM {$p}termmeta tm JOIN {$p}terms t USING(term_id) JOIN {$p}term_taxonomy tt USING(term_id) WHERE tt.taxonomy='language' AND tm.meta_key='_pll_strings_translations'" ) as $row ) {
		$strings = (array) unpack_option( $row['meta_value'] ); $public = [];
		foreach ( $strings as $entry ) { if ( is_array( $entry ) && isset( $entry[0],$entry[1] ) && in_array( $entry[0], [ $report['site']['blogname'] ?? '', $report['site']['blogdescription'] ?? '' ], true ) ) { $public[$entry[0]] = $entry[1]; } }
		$report['site_string_translations'][$row['slug']] = [ 'count' => count( $strings ), 'site_strings' => $public ];
	}
	$report['series_order_summary'] = $select( "SELECT series.term_id,COUNT(DISTINCT post.ID) AS published_posts,COUNT(DISTINCT CASE WHEN pm.meta_value REGEXP '^[1-9][0-9]*$' THEN post.ID END) AS valid_parts,COUNT(DISTINCT CASE WHEN pm.meta_value REGEXP '^[1-9][0-9]*$' THEN pm.meta_value END) AS distinct_parts FROM {$p}term_taxonomy series JOIN {$p}term_relationships r USING(term_taxonomy_id) JOIN {$p}posts post ON post.ID=r.object_id AND post.post_type='post' AND post.post_status='publish' LEFT JOIN {$p}postmeta pm ON pm.post_id=post.ID AND pm.meta_key=CONCAT('_series_part_',series.term_id) WHERE series.taxonomy='series' GROUP BY series.term_id" );
	$report['queue'] = [ 'jobs' => (int) $select( "SELECT COUNT(*) AS n FROM {$p}options WHERE option_name LIKE 'slytranslate_queue_job_%'" )[0]['n'], 'action_scheduler_tables' => array_column( $select( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('{$p}actionscheduler_actions','{$p}actionscheduler_claims')" ), 'TABLE_NAME' ) ];
	// Read only the public scheduling constants, never evaluate configuration or print its contents.
	$cfg = file_get_contents( $root . '/wp-config.php' );
	foreach ( ['DISABLE_WP_CRON','ALTERNATE_WP_CRON','WP_CRON_LOCK_TIMEOUT'] as $key ) { $report['queue'][$key] = preg_match( '~define\s*\(\s*[\x27\x22]' . $key . '[\x27\x22]\s*,\s*(true|false|[0-9]+)\s*\)~i', $cfg, $m ) ? strtolower( $m[1] ) : null; }
	unset( $cfg,$m );
	$stage = 'public page and article samples';
	$report['pages'] = $select( "SELECT post.ID,post.post_title,post.post_name,t.slug AS lang FROM {$p}posts post JOIN {$p}term_relationships r ON r.object_id=post.ID JOIN {$p}term_taxonomy tt ON tt.term_taxonomy_id=r.term_taxonomy_id AND tt.taxonomy='language' JOIN {$p}terms t USING(term_id) WHERE post.post_type='page' AND post.post_status='publish' ORDER BY post.ID LIMIT 200" );
	$report['nav_menus'] = $select( "SELECT t.term_id,t.name,t.slug,tt.count FROM {$p}terms t JOIN {$p}term_taxonomy tt USING(term_id) WHERE tt.taxonomy='nav_menu' ORDER BY t.term_id" );
	$report['samples'] = [];
	$source = "FROM {$p}posts post JOIN {$p}term_relationships r ON r.object_id=post.ID JOIN {$p}term_taxonomy tt ON tt.term_taxonomy_id=r.term_taxonomy_id AND tt.taxonomy='language' JOIN {$p}terms t USING(term_id) WHERE post.post_type='post' AND post.post_status='publish' AND t.slug='zh'";
	$fields = "post.ID,post.post_title,DATE(post.post_date) AS date,CHAR_LENGTH(post.post_content) AS content_chars,CHAR_LENGTH(post.post_excerpt) AS excerpt_chars,(LENGTH(post.post_content)-LENGTH(REPLACE(post.post_content,'<!-- wp:','')))/8 AS block_openers,LOCATE('<img',post.post_content)>0 AS has_image,(LOCATE('<code',post.post_content)>0 OR LOCATE('code-block-pro',post.post_content)>0) AS has_code,(SELECT COUNT(*) FROM {$p}term_relationships r2 JOIN {$p}term_taxonomy tt2 USING(term_taxonomy_id) WHERE r2.object_id=post.ID AND tt2.taxonomy='post_tag') AS tags,(SELECT COUNT(*) FROM {$p}term_relationships r2 JOIN {$p}term_taxonomy tt2 USING(term_taxonomy_id) WHERE r2.object_id=post.ID AND tt2.taxonomy='series') AS series,EXISTS(SELECT 1 FROM {$p}postmeta pm WHERE pm.post_id=post.ID AND pm.meta_key='_thumbnail_id' AND pm.meta_value!='0') AS thumbnail";
	foreach ( [ 'short' => [ 'CHAR_LENGTH(post.post_content) BETWEEN 500 AND 1800', 'ABS(CHAR_LENGTH(post.post_content)-1100)' ], 'complex' => [ 'CHAR_LENGTH(post.post_content) BETWEEN 4500 AND 15000 AND LOCATE(\'<!-- wp:\',post.post_content)>0 AND LOCATE(\'<img\',post.post_content)>0 AND (LOCATE(\'<code\',post.post_content)>0 OR LOCATE(\'code-block-pro\',post.post_content)>0)', 'series DESC,thumbnail DESC,ABS(CHAR_LENGTH(post.post_content)-8500)' ], 'long' => [ 'CHAR_LENGTH(post.post_content) BETWEEN 18000 AND 35000', 'series DESC,thumbnail DESC,ABS(CHAR_LENGTH(post.post_content)-21000)' ] ] as $kind => [ $where, $order ] ) { $report['samples'][$kind] = $select( "SELECT $fields $source AND $where ORDER BY $order,post.ID DESC LIMIT 3" ); }
	$report['historical_acceptance_post_status'] = $select( "SELECT ID,post_status,post_type,CHAR_LENGTH(post_content) AS content_chars FROM {$p}posts WHERE ID IN (28359,28360,28361,28362) ORDER BY ID" );
	$db->rollback(); $db->close(); $db = null;
	$stage = 'encode sanitized result';
	echo json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), PHP_EOL;
} catch ( Throwable $e ) {
	if ( $db instanceof mysqli ) { $db->rollback(); $db->close(); }
	fwrite( STDERR, 'Read-only inventory stopped at: ' . $stage . PHP_EOL ); exit( 1 );
}
