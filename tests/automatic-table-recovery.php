<?php
/** Disposable local fixture only. Use the intercepted P1 transport and native queue helpers. */
require __DIR__ . '/automatic-failure-notices.php';

$mode = 'ok';
$hint = 'Table 2 in document order must contain exactly 4 rows';
$remove = '<tr><td>Record.Beta</td><td>キャッシュ設定の説明</td></tr>';
$damage = static function ( $response ) use ( &$fault, $remove ) {
	$decoded = json_decode( $response['body'] ?? '', true );
	$text = $decoded['choices'][0]['message']['content'] ?? '';
	if ( ! str_contains( $text, $remove ) || ! $fault ) { return $response; }
	$replacement = 'cell' === $fault ? '<tr><td>Record.Beta</td></tr>' : '';
	$decoded['choices'][0]['message']['content'] = str_replace( $remove, $replacement, $text );
	$response['body'] = wp_json_encode( $decoded );
	return $response;
};
add_filter( 'http_response', $damage, -1 );
$receipts = static function ( $id ) use ( $wpdb ) {
	$found = [];
	$keys = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'swq_ml_auto_api_' ) . '%' ) );
	foreach ( $keys as $name ) {
		$v = get_option( $name );
		if ( $id === $v['post_id'] && 'ja' === $v['target'] && 'post' === $v['object_kind'] ) { $found[$name] = $v; }
	}
	return $found;
};

foreach ( [ 'success', 'still-short', 'unconfirmed', 'missing', 'cell' ] as $case ) {
	$fault = $case;
	$caption = '<tr><th>查看文档</th><th>执行命令</th></tr>';
	$rows = '';
	foreach ( [ 'Alpha', 'Beta', 'Gamma' ] as $label ) {
		$rows .= "<tr><td>Record.$label</td><td>缓存配置说明</td></tr>";
	}
	$table = static fn( $r ) => '<!-- wp:table --><figure class="wp-block-table"><table class="has-fixed-layout"><tbody>' . $r . '</tbody></table></figure><!-- /wp:table -->';
	$saved_body = $body;
	$body = $table( $caption ) . "\n\n" . $table( $caption . $rows );
	$id = source_post( 'table-' . $case );
	$body = $saved_body;
	wp_set_object_terms( $id, [], 'series' );
	$key = 'swq_ml_auto_task_post_' . $id;
	wp_update_post( [ 'ID' => $id, 'post_status' => 'publish' ] );
	$source = get_post_field( 'post_content', $id, 'raw' );
	$first = count( $requests );
	$drain( $key, $id );
	$failed = $state( $key, 'ja' );
	$job_key = 'slytranslate_queue_job_' . $failed['job_id'];
	$job = get_option( $job_key );
	$en = $state( $key, 'en' );
	check( 'completed' === $en['status'] && ! pll_get_post( $id, 'ja' ) && 'failed' === $failed['status']
		&& 'swq_openai_markup_drift' === $job['results'][0]['error_code'], "unmodified primary path rejects $case" );
	$prior = $receipts( $id );
	$body_keys = array_keys( array_filter( $prior, static fn( $r ) => str_contains( $r['response']['body'], 'Record.Alpha' ) ) );
	check( 1 === count( $body_keys ) && ! array_filter( array_slice( $requests, $first ), static fn( $r ) => str_contains( $r['prompt'], $hint ) ), "one original response $case" );
	$n = count( $requests );
	if ( 'missing' === $case ) {
		$short = array_diff( array_keys( $prior ), $body_keys );
		check( ! empty( $short ) && delete_option( reset( $short ) ), 'remove a short-field receipt in the disposable fixture' );
	}
	if ( 'unconfirmed' === $case ) {
		update_option( $job_key, array_merge( $job, [ 'target_language' => 'de' ] ), false );
		check( is_wp_error( $ml::auto_resume( $key, 'ja' ) ) && $failed === $state( $key, 'ja' ), 'wrong native identity cannot recover' );
		update_option( $job_key, $job, false );
		$sent = $prior[$body_keys[0]];
		$sent['status'] = 'sent';
		unset( $sent['response'], $sent['received_at'] );
		update_option( $body_keys[0], $sent, false );
	}
	if ( 'still-short' !== $case ) { $fault = ''; }
	good( $ml::auto_resume( $key, 'ja' ), 'explicit recovery' );
	$drain( $key, $id );
	$new = array_slice( $requests, $n );
	$ja = pll_get_post( $id, 'ja' );
	check( $en === $state( $key, 'en' ) && $source === get_post_field( 'post_content', $id, 'raw' ) && $job === get_option( $job_key ), "source, sibling and native evidence retained $case" );
	if ( in_array( $case, [ 'unconfirmed', 'missing', 'cell' ], true ) ) {
		check( ! $new && ! $ja && 'failed' === $state( $key, 'ja' )['status'], "no transport or publication for $case" );
		continue;
	}
	$after = $receipts( $id );
	check( 1 === count( $new ) && 'ja' === $new[0]['target'] && str_contains( $new[0]['prompt'], $hint )
		&& str_contains( $new[0]['source'], 'Record.Beta' ) && ! str_contains( $new[0]['source'], $hint ), "only the body receives a scoped hint $case" );
	check( 1 === count( array_diff_key( $after, $prior ) ) && $prior == array_intersect_key( $after, $prior ), "new receipt, originals unchanged $case" );
	if ( 'success' === $case ) {
		check( $ja && 'publish' === get_post_status( $ja ) && 'completed' === $state( $key, 'ja' )['status']
			&& str_contains( get_post_field( 'post_content', $ja, 'raw' ), $remove ), 'recovered document is published only after validation' );
		check( is_wp_error( $ml::auto_resume( $key, 'ja' ) ), 'successful target cannot be resumed again' );
	} else {
		check( ! $ja && 'failed' === $state( $key, 'ja' )['status'], 'repeat omission still fails closed' );
		good( $ml::auto_resume( $key, 'ja' ), 'repeat recovery' );
		$drain( $key, $id );
		check( $n + 1 === count( $requests ) && $after == $receipts( $id ) && ! pll_get_post( $id, 'ja' ), 'repeat does not create a third body identity' );
	}
}
remove_filter( 'http_response', $damage, -1 );

$validate = new ReflectionMethod( SWQ_AI_Translation_Pipeline::class, 'validate_markup' );
$plain = '<tr><td>A</td><td>B</td></tr>';
$single = '<table><tbody>' . $plain . '</tbody></table>';
$double = '<table><tbody>' . $plain . $plain . '</tbody></table>';
foreach ( [
	'normal path' => [ $double, $single, false ],
	'added row' => [ $single, $double, true ],
	'two rows' => [ $double . $double, $single . $single, true ],
	'other tag changed' => [ $double . '<p></p>', $single . '<h2></h2>', true ],
	'shortcode changed' => [ $double . '[gallery ids="1"]', $single . '[gallery ids="2"]', true ],
	'outside table' => [ $plain . $plain, $plain, true ],
	'nested table' => [ '<table>' . $double . '</table>', '<table>' . $single . '</table>', true ],
	'header row' => [ str_replace( 'td>', 'th>', $double ), str_replace( 'td>', 'th>', $single ), true ],
	'custom element' => [ str_replace( 'table>', 'table-view>', $double ), str_replace( 'table>', 'table-view>', $single ), true ],
] as $name => $args ) {
	$error = $validate->invoke( null, ...$args );
	check( is_wp_error( $error ) && 'swq_openai_markup_drift' === $error->get_error_code() && ! $error->get_error_data(), "no recovery hint for $name" );
}
echo "PASS automatic table recovery\n";
