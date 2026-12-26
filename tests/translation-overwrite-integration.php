<?php
// Reuse the isolated native WordPress, Polylang, SlyTranslate and HTTP mocks.
require __DIR__ . '/p1-pipeline-integration.php';

$source_id = source_post( 'overwrite-receipt' );
$target_id = article( rest( 'translate-content', [ 'post_id' => $source_id, 'target_language' => 'ja' ] ), 'initial target' );
wp_update_post( [ 'ID' => $target_id, 'post_status' => 'publish' ] );
$before = get_post( $target_id );
$group = pll_get_post_translations( $source_id );
$url = get_permalink( $target_id );
$run = get_option( 'swq_ml_history_run_ja' );
$queue_overwrite = static function () use ( $source_id ) {
	$job = good( SWQ_AI_Translation_Pipeline::translate_bulk( [
		'post_ids' => [ $source_id ], 'target_language' => 'ja', 'background' => true,
		'overwrite' => true, 'model_slug' => 'gpt-6.2-sol',
	] ), 'native overwrite enqueue' );
	$key = $job['tasks'][$source_id]['task_key'];
	check( 'pending' === get_option( $key )['targets']['ja']['status'] && '' === $job['job_id'], 'business task waits for the coordinator' );
	SWQ_Multilingual_Relations::history_tick( 'ja' );
	$entry = get_option( $key )['targets']['ja'];
	$args = [ $entry['job_id'], $source_id ];
	$time = wp_next_scheduled( SlyTranslate\TranslationQueue::WORKER_HOOK, $args );
	check( 'queued' === $entry['status'] && $time, 'coordinator dispatched one native job' );
	wp_unschedule_event( $time, SlyTranslate\TranslationQueue::WORKER_HOOK, $args );
	do_action( SlyTranslate\TranslationQueue::WORKER_HOOK, ...$args );
	check( 'completed' === get_option( $key )['targets']['ja']['status'], 'independent completion receipt' );
	return SlyTranslate\TranslationQueue::get_job_status( $entry['job_id'] );
};
$set_block = static function ( string $language, string $text ) use ( $source_id, $body ) {
	$attrs = wp_json_encode( [ 'language' => $language, 'code' => $text, 'codeHTML' => '' ] );
	$block = '<!-- wp:kevinbatdorf/code-block-pro ' . $attrs . ' --><pre class="shiki"><code>' . esc_html( $text ) . '</code></pre><!-- /wp:kevinbatdorf/code-block-pro -->';
	wp_update_post( wp_slash( [ 'ID' => $source_id, 'post_content' => $body . $block ] ), true );
};
$set_block( 'bash', '缓存配置说明' );
$job = $queue_overwrite();
check( 1 === $job['succeeded'] && str_contains( get_post_field( 'post_content', $target_id ), '缓存配置说明' ), 'Bash protected on overwrite' );
$count = count( $requests );
$job = $queue_overwrite();
check( 1 === $job['succeeded'] && $count === count( $requests ), 'identical overwrite reuses exact receipts' );
$set_block( 'bash', '文章摘要说明' );
$job = $queue_overwrite();
check( 1 === $job['succeeded'] && count( $requests ) > $count && str_contains( get_post_field( 'post_content', $target_id ), '文章摘要说明' ), 'changed hidden block invalidates previous receipt' );
$set_block( 'plaintext', '缓存配置说明' );
$job = $queue_overwrite();
$after = get_post( $target_id );
check( 1 === $job['succeeded'] && $target_id === $job['results'][0]['translated_post_id'] && str_contains( $after->post_content, '"language":"plaintext"' ) && ! str_contains( $after->post_content, '缓存配置说明' ), 'Plaintext retranslated and saved on existing target' );
check( $after->post_status === 'publish' && $after->post_name === $before->post_name && $after->post_date === $before->post_date && $after->post_date_gmt === $before->post_date_gmt && get_permalink( $target_id ) === $url && group_is( $target_id, $group ), 'published identity and Polylang group retained' );
check( $run === get_option( 'swq_ml_history_run_ja' ), 'history plan untouched' );
$bad = source_post( 'preflight' );
wp_update_post( [ 'ID' => $bad, 'post_title' => '标题https://example.test/a中文', 'post_excerpt' => '摘要https://example.test/b中文', 'post_content' => '<!-- wp:paragraph --><p>正文https://example.test/c中文</p><!-- /wp:paragraph -->' ] );
$count = count( $requests );
$error = SWQ_AI_Translation_Pipeline::translate_article( [ 'post_id' => $bad, 'target_language' => 'ja' ] );
check( is_wp_error( $error ) && 3 === count( $error->get_error_data()['url_issues'] ) && $count === count( $requests ), 'one preflight, zero model requests' );
$error = SWQ_AI_Translation_Pipeline::translate_article( [ 'post_id' => $bad, 'target_language' => 'ja', 'overwrite' => true ] );
check( is_wp_error( $error ) && 'swq_overwrite_target_missing' === $error->get_error_code() && ! pll_get_post( $bad, 'ja' ), 'missing target never creates a replacement' );
