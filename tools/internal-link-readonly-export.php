<?php
/** Standalone P6-style SELECT inventory for SSH stdin. Never bootstrap WordPress. */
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
	$stage = 'site';
	$pll = $decode( $option( 'polylang' ) );
	$emit( [
		'kind' => 'site', 'utc' => gmdate( 'c' ), 'home' => $option( 'home' ),
		'structure' => $option( 'permalink_structure' ), 'mode' => $pll['force_lang'],
		'domains' => $pll['domains'], 'source' => $pll['default_lang'],
	] );
	$stage = 'post identity';
	$posts = [];
	foreach ( $select( "SELECT ID,post_status,post_password<>'' AS locked FROM {$p}posts WHERE post_type='post' ORDER BY ID" ) as $row ) {
		$id = (int) $row['ID'];
		$posts[$id] = [
			'id' => $id, 'status' => $row['post_status'], 'locked' => (bool) $row['locked'],
			'langs' => [], 'groups' => [], 'urls' => [],
		];
	}
	$stage = 'relationships';
	foreach ( $select( "SELECT r.object_id,t.slug,tt.taxonomy,tt.term_taxonomy_id,tt.description
		FROM {$p}term_taxonomy tt JOIN {$p}term_relationships r USING(term_taxonomy_id)
		JOIN {$p}terms t USING(term_id) JOIN {$p}posts a ON a.ID=r.object_id
		WHERE a.post_type='post' AND tt.taxonomy IN ('language','post_translations')" ) as $row ) {
		$id = (int) $row['object_id'];
		if ( 'language' === $row['taxonomy'] ) {
			$posts[$id]['langs'][] = $row['slug'];
		} else {
			$posts[$id]['groups'][ (int) $row['term_taxonomy_id'] ] = $decode( $row['description'] );
		}
	}
	$stage = 'published permalink evidence';
	foreach ( $select( "SELECT i.object_id,i.permalink FROM {$p}yoast_indexable i JOIN {$p}posts a ON a.ID=i.object_id
		WHERE i.object_type='post' AND i.object_sub_type='post' AND a.post_type='post' AND a.post_status='publish' AND a.post_password=''" ) as $row ) {
		$posts[ $row['object_id'] ]['urls'][] = $row['permalink'];
	}
	$stage = 'public bodies';
	$public = array_filter( $posts, static fn( $post ) => 'publish' === $post['status'] && ! $post['locked'] );
	$needed = $public;
	foreach ( $public as $post ) {
		foreach ( $post['groups'] as $group ) {
			foreach ( (array) $group as $member ) {
				if ( is_numeric( $member ) && isset( $posts[$member] ) ) { $needed[$member] = $posts[$member]; }
			}
		}
	}
	foreach ( array_diff_key( $needed, $public ) as $post ) { $emit( $post ); }
	foreach ( array_chunk( array_keys( $public ), 100 ) as $ids ) {
		$list = implode( ',', $ids );
		foreach ( $select( "SELECT ID,post_title,post_date,post_content FROM {$p}posts WHERE ID IN ($list)
			AND post_type='post' AND post_status='publish' AND post_password='' ORDER BY ID" ) as $row ) {
			$emit( $public[ $row['ID'] ] + [ 'title' => $row['post_title'], 'date' => $row['post_date'], 'body' => $row['post_content'] ] );
		}
	}
	$db->rollback();
	$db->close();
	$emit( [ 'kind' => 'end', 'count' => count( $needed ), 'public' => count( $public ), 'utc' => gmdate( 'c' ) ] );
} catch ( Throwable $e ) {
	fwrite( STDERR, "Read-only link inventory failed at $stage.\n" );
	exit( 1 );
}
