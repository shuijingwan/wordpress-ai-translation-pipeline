<?php
/** Local actual-parser regression. The input is the private, frozen P6 audit
 * directory, containing 35 cases and the saved production response snapshots.
 * No WordPress database bootstrap, HTTP or model call is made. */
$root = dirname(__DIR__);
$audit = realpath($argv[1] ?? '');
if (!$audit || !str_starts_with($audit, $root . '/tmp/') || !is_file($audit . '/comparison-cases.jsonl')) { throw new RuntimeException('Use the private local comparison audit directory.'); }
$wp = $root . '/tmp/p3-closeout-p0/';
define('ABSPATH', $wp);
function add_filter(...$args): void {}
function do_action(...$args): void {}
function __($text, $domain = '') { return $text; }
function wp_json_encode($value, $flags = 0) { return json_encode($value, $flags); }
function is_wp_error($value): bool { return $value instanceof WP_Error; }
function shortcode_exists($name): bool { return in_array($name, ['gallery','video'], true); }
function apply_filters( $tag, $value, ...$args ) { return $value; }
require $wp . 'wp-includes/class-wp-error.php';
require $wp . 'wp-includes/html-api/class-wp-html-span.php';
require $wp . 'wp-includes/class-wp-block-processor.php';
foreach (['block', 'frame', ''] as $suffix) { require $wp . 'wp-includes/class-wp-block-parser' . ($suffix ? '-' . $suffix : '') . '.php'; }
require $wp . 'wp-includes/formatting.php';
require $wp . 'wp-includes/http.php';
require $wp . 'wp-includes/blocks.php';
require $root . '/tmp/p8-fixture/wp-content/plugins/slytranslate/inc/TranslationRuntime.php';
require $root . '/tmp/p8-fixture/wp-content/plugins/slytranslate/inc/TranslationValidator.php';
require $root . '/swq-ai-translation-pipeline.php';
$invoke = static fn($method, ...$args) => (new ReflectionMethod(SWQ_AI_Translation_Pipeline::class, $method))->invoke(null, ...$args);
function ensure($ok, string $label): void { if (!$ok) { throw new RuntimeException($label); } }
function show_result($result) { return is_wp_error($result) ? $result->get_error_code() : $result; }
function report(array $row): void { echo json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), "\n"; }

/** Counterfactual replay ONLY: remap known retained literal addresses in a paid
 * response/stored historical paragraph. An old API response is never reused as a
 * new request or saved. Matching suffixes below are the explicit audited cases,
 * not a production URI parser or a general truncation rule. */
$simulate = static function(array $protected, string $old_source, string $old_target, array $suffixes = []) use ($invoke): string {
    $url_map = array_filter($protected['map'], static fn($key) => str_starts_with($key, 'SWQURL'), ARRAY_FILTER_USE_KEY);
    ensure(strtr($protected['payload'], $url_map) === $old_source, 'URL protection changed unrelated source payload');
    $source_entries = array_values(array_filter($invoke('url_inventory', $old_source)['urls'], static fn($e) => $e['protect']));
    ensure(array_column($source_entries, 'value') === array_values($url_map), 'new token map does not match the source URI inventory exactly');
    $entries = array_values(array_filter($invoke('url_inventory', $old_target)['urls'], static fn($e) => $e['protect']));
    ensure(count($entries) === count($url_map), 'historical output URI count differs');
    $keys = array_keys($url_map);
    foreach (array_reverse($entries, true) as $i => $entry) {
        $token = $keys[$i]; $expected = $url_map[$token];
        ensure($entry['value'] === $expected || (isset($suffixes[$expected]) && $entry['value'] === $expected . $suffixes[$expected]), 'historical literal URL changed or boundary is unproven');
        $old_target = substr_replace($old_target, $token, $entry['offset'], strlen($expected));
    }
    return $old_target;
};

$cases = [];
foreach (file($audit . '/comparison-cases.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) { $case = json_decode($line, true, 512, JSON_THROW_ON_ERROR); $cases[$case['name']] = $case; }
ensure(count($cases) === 35, 'the complete historical and controlled matrix is required');
foreach ($cases as $name => $c) {
    $name = (string) $name;
    $strict = show_result($invoke('validate_exact_urls', $c['source'], $c['target']));
    $row = ['case'=>$name,'kind'=>$c['kind'],'direct_comparison'=>$strict];
    if ($c['kind'] === 'actual_japanese_payload') {
        $snapshot = json_decode(file_get_contents($root . '/tmp/' . $c['snapshot']), true, 512, JSON_THROW_ON_ERROR);
        $source = $snapshot['source']['post_content'];
        ensure(hash('sha256', $source) === $c['source_body_sha256'], 'historical source digest differs');
        $receipts = array_values(array_filter($snapshot['source_api'], static fn($entry) => ($entry['meta'] ?? $entry)['receipt'] === $c['receipt']));
        ensure(count($receipts) === 1, 'one exact historical receipt');
        $receipt = $receipts[0]; $meta = $receipt['meta'] ?? $receipt;
        $raw = $receipt['response']['choices'][0]['message']['content'];
        ensure(hash('sha256', $raw) === $c['raw_model_content_sha256'] && $meta['response_sha256'] === $c['response_sha256'] && $meta['model'] === 'gpt-6.2-sol' && $meta['reasoning_effort'] === 'xhigh' && $meta['max_completion_tokens'] === 128000 && $meta['stream'] === false, 'actual saved response identity and model policy');
        $tail = $invoke('remove_translation_tail_guard', $invoke('unwrap_model_output', $raw));
        preg_match_all((new ReflectionClass(SWQ_AI_Translation_Pipeline::class))->getConstant('PROTECTED_TOKEN_REGEX'), $c['source'], $old_tokens);
        $old_output = $invoke('normalize_unique_protected_tokens', $tail['translated'], $old_tokens[0]);
        $old_output = $invoke('recover_uniquely_located_missing_token', $old_output, $c['source'], $old_tokens[0]);
        $old_output = $invoke('repair_uniquely_misnumbered_adjacent_token', $old_output, $old_tokens[0]);
        ensure($old_output === $c['target'], 'normalized case must reproduce actual historical response');
        $row['verified_paid_response_sha256'] = $c['raw_model_content_sha256'];
        $p = $invoke('protect_content', $source, false, 'ja');
        if (in_array($name, ['241','298','326'], true)) {
            ensure(is_wp_error($p) && 'swq_url_source_boundary_ambiguous' === $p->get_error_code(), 'ambiguous source must stop before generation');
            $row['preflight'] = $p->get_error_code(); $row['diagnosis'] = $p->get_error_data()['history_diagnosis'];
        } else {
            ensure(!is_wp_error($p), 'clear historical source rejected: ' . $name . ' ' . json_encode(is_wp_error($p)?$p->get_error_data():[]));
            $known = ['http://dev.mysql.com/downloads/file.php?id=409777'=>'で'];
            $replayed = $simulate($p, $c['source'], $c['target'], $name === '335-second' ? $known : []);
            $row['protected_url_count'] = count($invoke('url_tokens_in_order', $p['payload']));
            $row['strict_protected_replay'] = show_result($invoke('validate_exact_urls', $p['payload'], $replayed));
            $row['full_offline_candidate'] = $invoke('history_url_candidate_valid', $source, $p, $replayed, 'ja');
            ensure($row['strict_protected_replay'] === true, 'historical proven URL preservation must pass protected comparison: ' . $name);
            ensure($row['full_offline_candidate'], 'full old-response simulation failed: ' . $name);
        }
    } elseif ($c['kind'] === 'controlled') {
        if ($c['ground_truth'] === 'tampered') { ensure($strict !== true, 'real URI mutation was accepted: ' . $name); }
        elseif (in_array($name, ['clear-url-preserved','japanese-prefix-only-preserved','curly-quote-two-urls-preserved','javascript-comment-not-url','iri-preserved'], true)) { ensure($strict === true, 'unambiguous literal preservation must pass: ' . $name); }
    } elseif ($c['kind'] === 'archived_persisted_paragraph') {
        if ($name !== '335-stored-en-mysql-download') { ensure($strict === true, 'historical paragraph URL values must pass: ' . $name); }
    }
    report($row);
}

// Explicit token-protected replay of the punctuation/adjacency false rejects,
// with native Gutenberg paragraphs and the complete existing strict checks.
foreach (['english-comma-preserved'=>',','japanese-prefix-suffix-preserved'=>'です','335-stored-en-mysql-download'=>','] as $name=>$suffix) {
    $c=$cases[$name];$html='<!-- wp:paragraph -->'.$c['source'].'<!-- /wp:paragraph -->';
    $p=$invoke('protect_content',$html,false,$c['lang']);ensure(!is_wp_error($p),'clear bare source protection');
    $m=array_filter($p['map'],static fn($k)=>str_starts_with($k,'SWQURL'),ARRAY_FILTER_USE_KEY);ensure(count($m)===1,'single complete URL');
    $target=str_replace(array_values($m)[0],array_keys($m)[0],$c['target']);
    $run=$p['paragraph_runs'][0];$target=$run['start_token']."\n".$target."\n".$run['stop_token'];
    ensure($invoke('history_url_candidate_valid',$html,$p,$target,$c['lang']),'known punctuation/adjacency protected replay must succeed: '.$name);
    report(['case'=>$name,'kind'=>'protected_replay','full_offline_candidate'=>true]);
}

// The archived English article predates strict URL comparison. This is a
// complete URL-only counterfactual projection of the saved historical pair,
// not a recovered historical API response or an article publication check.
$archived = $cases['335-stored-en-full']; $archive_map = [];
$archive_payload = (new ReflectionMethod(SWQ_AI_Translation_Pipeline::class,'protect_urls'))->invokeArgs(null,[$archived['source'], &$archive_map]);
ensure(!is_wp_error($archive_payload),'historical complete English source URI preflight');
$archive_output = $simulate(['payload'=>$archive_payload,'map'=>$archive_map],$archived['source'],$archived['target'],[
    'http://mirrors.hust.edu.cn/apache/httpd/binaries/win32/'=>',',
    'http://windows.php.net/downloads/releases/archives/'=>',',
    'http://dev.mysql.com/downloads/file.php?id=409777'=>',',
    'http://www.phpmyadmin.net/home_page/downloads.php'=>',',
]);
ensure(true===$invoke('validate_exact_urls',$archive_payload,$archive_output) && !is_wp_error($invoke('restore_checked_urls',$archive_output,$archive_map)),'historical complete English URL protection projection');
report(['case'=>'335-stored-en-full','kind'=>'archived_full_url_projection','exact_uri_count'=>count($archive_map),'url_roundtrip'=>true]);

// Strong integrity guards: new URI tokens are fixed, unique and cannot be
// repaired from altered numbering. The adjacent prose never defines their value.
$source='<!-- wp:paragraph --><p>参考 https://example.test/first?a=1 和 https://example.test/second#fragment ，保存原始地址。</p><!-- /wp:paragraph -->';
$p=$invoke('protect_content',$source,false,'ja');ensure(!is_wp_error($p),'two complete URI tokens');
$tokens=$invoke('url_tokens_in_order',$p['payload']);ensure(count($tokens)===2,'two exact ordered URI tokens');
$target=strtr($p['payload'],['参考'=>'参照','和'=>'と','保存原始地址'=>'元のアドレスを保持します']);
foreach (['missing'=>str_replace($tokens[0],'',$target),'duplicate'=>str_replace($tokens[0],$tokens[0].' '.$tokens[0],$target),'tampered'=>str_replace($tokens[0],'SWQURL999999END',$target),'reorder'=>strtr($target,[$tokens[0]=>$tokens[1],$tokens[1]=>$tokens[0]]),'addition'=>str_replace('</p>',' https://extra.example/test</p>',$target),'literal_mutation'=>str_replace($tokens[0],'http://example.test/first?a=2',$target),'malformed_extra'=>$target.' SWQURLbadEND','lowercase_extra'=>$target.' swqurl000001end'] as $label=>$bad) {
    ensure(is_wp_error($invoke('validate_exact_urls',$p['payload'],$bad)),'must reject token/URI mutation: '.$label);
    report(['case'=>'token-'.$label,'kind'=>'controlled','rejected'=>true]);
}
// Two candidate IRIs that remain structurally ambiguous are not guessed.
foreach (['访问https://example.test/学习说明。','参考 //intranet/path 说明','下载 https://example.test/path, 下一段','参考 https://example.test/日本、語?x=1 说明','访问https://example.test/学习PHP'] as $text) {
    $p=$invoke('protect_content','<!-- wp:paragraph --><p>'.$text.'</p><!-- /wp:paragraph -->',false,'ja');
    ensure(is_wp_error($p)&&'swq_url_source_boundary_ambiguous'===$p->get_error_code(),'ambiguous source must block');
    report(['case'=>'ambiguous-source','kind'=>'controlled','preflight'=>$p->get_error_code()]);
}

// Explicit structured delimiters preserve legal internationalized URI bytes,
// including punctuation, IPv6, case, ports, percent escapes and tracking order.
$iris = ['https://例え.test/日本、語?aff=123&x=%2F#節','http://[::1]:8080/path?a=1&a=2','//cdn.example.test:8443/a%2Fb?z=2&z=1#part'];
foreach ($iris as $iri) {
    $html='<!-- wp:paragraph --><p>参考“'.$iri.'”以及 <a href="'.$iri.'">说明</a></p><!-- /wp:paragraph -->';
    $p=$invoke('protect_content',$html,false,'ja');ensure(!is_wp_error($p),'quoted IRI with all exact characters');
    $m=array_filter($p['map'],static fn($k)=>str_starts_with($k,'SWQURL'),ARRAY_FILTER_USE_KEY);ensure(array_values($m)===[$iri],'complete IRI byte token');
    ensure(is_wp_error($invoke('validate_client_content',$html,str_replace($iri,$iri.'x',$html),'ja')),'client cannot bypass exact URI map');
    report(['kind'=>'controlled','case'=>'quoted-iri-and-href','exact_uri_preserved'=>true,'changed_client_rejected'=>true]);
}
$html='<!-- wp:shortcode -->[video src="https://cdn.example.test/a.mp4?a=1&amp;aff=22"]<!-- /wp:shortcode -->';
$p=$invoke('protect_content',$html,false,'ja');ensure(!is_wp_error($p),'registered shortcode with URI');
ensure($invoke('history_url_candidate_valid',$html,$p,$p['payload'],'ja'),'registered shortcode URI exact restoration');
report(['kind'=>'controlled','case'=>'registered-shortcode-uri','exact_uri_preserved'=>true]);
