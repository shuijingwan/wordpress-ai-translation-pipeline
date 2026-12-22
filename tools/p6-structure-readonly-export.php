<?php
/** Production SELECT-only inventory of the remaining fixed history plan.
 * Run via remote PHP stdin and redirect stdout to a private local JSONL file.
 * Never loads WordPress, writes options, or emits credentials.
 */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
ini_set( 'display_errors', '0' );
ini_set( 'log_errors', '0' );
mysqli_report( MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT );
$stage = 'configuration';
try {
	$root = '/data/wwwroot/www.shuijingwanwq.com/';
	$config = file_get_contents( $root . 'wp-config.php' );
	$constant = static function ( string $name ) use ( $config ): string {
		if ( ! preg_match( '~define\s*\(\s*[\x27\x22]' . preg_quote( $name, '~' ) . '[\x27\x22]\s*,\s*([\x27\x22])(.*?)\1\s*\)~s', $config, $m ) ) { throw new RuntimeException(); }
		return $m[2];
	};
	if ( ! preg_match( '~\$table_prefix\s*=\s*[\x27\x22]([A-Za-z0-9_]+)[\x27\x22]~', $config, $m ) ) { throw new RuntimeException(); }
	$p = $m[1];
	$db = mysqli_init();
	$db->options( MYSQLI_OPT_CONNECT_TIMEOUT, 8 );
	$db->real_connect( $constant( 'DB_HOST' ), $constant( 'DB_USER' ), $constant( 'DB_PASSWORD' ), $constant( 'DB_NAME' ) );
	unset( $config, $constant, $m );
	$db->set_charset( 'utf8mb4' );
	$db->begin_transaction( MYSQLI_TRANS_START_READ_ONLY | MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT );
	$select = static fn( string $sql ): array => $db->query( $sql )->fetch_all( MYSQLI_ASSOC );
	$decode = static fn( string $value ) => @unserialize( $value, [ 'allowed_classes' => false ] );
	$option = static fn( string $name ): string => (string) ( $select( "SELECT option_value FROM {$p}options WHERE option_name='" . $db->real_escape_string( $name ) . "'" )[0]['option_value'] ?? '' );
	$emit = static function ( array $row ): void { echo json_encode( $row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ), "\n"; };
	$stage = 'fixed plan';
	$run = $decode( $option( 'swq_ml_history_run_ja' ) );
	if ( ! is_array( $run ) || ! is_array( $run['ids'] ?? null ) || ! is_int( $run['cursor'] ?? null ) || 'ja' !== $run['target'] ) { throw new RuntimeException(); }
	$pending = array_slice( $run['ids'], $run['cursor'] );
	if ( count( $pending ) !== count( array_unique( $pending ) ) || array_filter( $pending, static fn( $id ) => ! is_int( $id ) || $id < 1 ) ) { throw new RuntimeException(); }
	$pll = $decode( $option( 'polylang' ) );
	$emit( [ 'kind' => 'header', 'captured_utc' => gmdate( 'c' ), 'plan' => $run['plan'], 'status' => $run['status'], 'cursor' => $run['cursor'], 'completed' => count( $run['published'] ), 'total' => count( $run['ids'] ), 'remaining' => count( $pending ), 'job_id' => $run['job_id'], 'error' => $run['error'], 'pending_ids' => $pending, 'scope_sha256' => hash( 'sha256', serialize( $run['ids'] ) ), 'published_sha256' => hash( 'sha256', serialize( $run['published'] ) ), 'home' => $option( 'home' ), 'siteurl' => $option( 'siteurl' ), 'permalink_structure' => $option( 'permalink_structure' ), 'domains' => $pll['domains'] ?? [], 'mode' => 'read-only consistent snapshot' ] );
	$stage = 'source rows';
	$count = 0;
	foreach ( array_chunk( $pending, 100 ) as $ids ) {
		$list = implode( ',', $ids );
		$posts = array_column( $select( "SELECT ID,post_status,post_type,post_password<>'' AS password_protected,post_title,post_excerpt,post_content,post_date,post_date_gmt,post_modified,post_modified_gmt,post_name FROM {$p}posts WHERE ID IN ($list)" ), null, 'ID' );
		$groups = [];
		$languages = [];
		foreach ( $select( "SELECT tr.object_id,tt.taxonomy,tt.description,t.slug FROM {$p}term_relationships tr JOIN {$p}term_taxonomy tt USING(term_taxonomy_id) JOIN {$p}terms t USING(term_id) WHERE tr.object_id IN ($list) AND tt.taxonomy IN ('language','post_translations')" ) as $relation ) {
			if ( 'post_translations' === $relation['taxonomy'] ) { $groups[ (int) $relation['object_id'] ][] = $decode( $relation['description'] ); }
			else { $languages[ (int) $relation['object_id'] ][] = $relation['slug']; }
		}
		$target_ids = [];
		foreach ( $groups as $sets ) { foreach ( $sets as $group ) { if ( is_int( $group['ja'] ?? null ) && $group['ja'] > 0 ) { $target_ids[] = $group['ja']; } } }
		$targets = $target_ids ? array_column( $select( "SELECT ID,post_status,post_type FROM {$p}posts WHERE ID IN (" . implode( ',', array_unique( $target_ids ) ) . ")" ), null, 'ID' ) : [];
		foreach ( $ids as $id ) {
			$post = $posts[$id] ?? null;
			if ( ! $post ) { $emit( [ 'kind' => 'article', 'ID' => $id, 'missing' => true ] ); ++$count; continue; }
			$post['ID'] = $id;
			$post['password_protected'] = (bool) $post['password_protected'];
			$post['body_sha256'] = hash( 'sha256', $post['post_content'] );
			$post['source_identity'] = hash( 'sha256', serialize( [ $id, $post['post_status'], $post['post_title'], $post['post_excerpt'], $post['post_content'], $post['post_date'], $post['post_date_gmt'] ] ) );
			$post['language'] = $languages[$id] ?? [];
			$post['translation_groups'] = $groups[$id] ?? [];
			$post['existing_targets'] = [];
			foreach ( $post['translation_groups'] as $group ) { if ( isset( $group['ja'] ) ) { $post['existing_targets'][] = $targets[$group['ja']] ?? [ 'ID' => $group['ja'], 'missing' => true ]; } }
			$emit( [ 'kind' => 'article' ] + $post );
			++$count;
		}
	}
	$db->rollback();
	$db->close();
	$emit( [ 'kind' => 'footer', 'exported' => $count, 'completed_utc' => gmdate( 'c' ) ] );
} catch ( Throwable $e ) {
	fwrite( STDERR, 'Read-only history inventory failed in ' . $stage . '. (' . get_class( $e ) . ")\n" );
	exit( 1 );
}
