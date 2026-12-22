<?php
/**
 * Plugin Name: SWQ IndexNow
 * Description: Submit published Polylang articles through the existing WordPress Cron.
 */

defined( 'ABSPATH' ) || exit;

final class SWQ_IndexNow {

	const HOOK = 'swq_indexnow_submit_post';
	const KEY_OPTION = 'swq_indexnow_config';
	const RESULT_META = '_swq_indexnow_result';
	const LEGACY_RESULT_META = '_swq_indexnow_legacy_result';
	const ENDPOINT = 'https://api.indexnow.org/indexnow';

	private static function public_post( WP_Post $post ): bool {
		return 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password
			&& ! wp_is_post_revision( $post->ID ) && ! wp_is_post_autosave( $post->ID )
			&& ( ! function_exists( 'swq_blocked_posts_404_is_blocked' ) || ! swq_blocked_posts_404_is_blocked( $post->ID ) );
	}

	private static function valid_key( $key ): bool {
		return is_string( $key ) && 1 === preg_match( '/^[A-Za-z0-9-]{8,128}$/D', $key );
	}

	private static function static_key_exists( string $key ): bool {
		$file = ABSPATH . $key . '.txt';
		return is_readable( $file ) && trim( (string) file_get_contents( $file ) ) === $key;
	}

	private static function hosts(): array {
		if ( ! function_exists( 'pll_languages_list' ) || ! function_exists( 'pll_home_url' ) ) { return []; }
		$polylang = get_option( 'polylang', [] );
		$hosts = [];
		foreach ( pll_languages_list( [ 'fields' => 'slug' ] ) as $language ) {
			if ( 3 === (int) ( $polylang['force_lang'] ?? 0 ) && empty( $polylang['domains'][ $language ] ) ) { continue; }
			$host = wp_parse_url( pll_home_url( $language ), PHP_URL_HOST );
			if ( $host ) { $hosts[] = strtolower( $host ); }
		}
		$hosts = array_values( array_unique( $hosts ) );
		sort( $hosts, SORT_STRING );
		return $hosts;
	}

	/** One-time deployment configuration. Preserve the existing root verification files. */
	public static function initial_config(): array {
		$keys = [];
		foreach ( glob( ABSPATH . '*.txt' ) ?: [] as $file ) {
			$key = basename( $file, '.txt' );
			if ( self::valid_key( $key ) && self::static_key_exists( $key ) ) { $keys[ hash( 'sha256', $key . '.txt' ) ] = $key; }
		}
		ksort( $keys, SORT_STRING );
		$keys = array_values( $keys );
		$hosts = self::hosts();
		if ( ! $keys || ! $hosts ) { return []; }
		$legacy = [];
		foreach ( array_slice( $hosts, 0, count( $keys ) ) as $index => $host ) { $legacy[ $host ] = $keys[ $index ]; }
		return [ 'seed' => $keys[0], 'legacy' => $legacy ];
	}

	private static function key( string $host ): string {
		$config = get_option( self::KEY_OPTION, [] );
		if ( ! is_array( $config ) || ! self::valid_key( $config['seed'] ?? '' ) || ! in_array( $host, self::hosts(), true ) ) { return ''; }
		if ( isset( $config['legacy'][ $host ] ) ) {
			$key = $config['legacy'][ $host ];
			return self::valid_key( $key ) && self::static_key_exists( $key ) ? $key : '';
		}
		// IndexNow ownership is per host. New hosts get distinct, stable public verification keys.
		return hash_hmac( 'sha256', $host, $config['seed'] );
	}

	public static function serve_verification(): void {
		$path = $_SERVER['REQUEST_URI'] ?? '';
		if ( ! preg_match( '~^/[a-f0-9]{64}\.txt$~D', $path ) || ! in_array( $_SERVER['REQUEST_METHOD'] ?? '', [ 'GET', 'HEAD' ], true ) ) { return; }
		$host = strtolower( (string) wp_parse_url( 'http://' . ( $_SERVER['HTTP_HOST'] ?? '' ), PHP_URL_HOST ) );
		$config = get_option( self::KEY_OPTION, [] );
		if ( isset( $config['legacy'][ $host ] ) ) { return; }
		$key = self::key( $host );
		if ( '' === $key || '/' . $key . '.txt' !== $path ) { return; }
		status_header( 200 );
		header( 'Content-Type: text/plain; charset=UTF-8', true );
		header( 'X-Content-Type-Options: nosniff', true );
		if ( 'HEAD' !== $_SERVER['REQUEST_METHOD'] ) { echo $key; }
		exit;
	}

	/** The canonical candidate is also usable for a read-only backfill preview. */
	public static function candidate( int $post_id ): ?array {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || ! self::public_post( $post ) || ! get_option( 'blog_public' )
			|| ! function_exists( 'pll_get_post_language' ) || ! function_exists( 'pll_home_url' ) || ! function_exists( 'pll_languages_list' ) ) { return null; }
		$language = pll_get_post_language( $post_id );
		if ( ! $language || ! in_array( $language, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ) { return null; }
		$polylang = get_option( 'polylang', [] );
		if ( 3 === (int) ( $polylang['force_lang'] ?? 0 ) && empty( $polylang['domains'][ $language ] ) ) { return null; }
		$url = wp_get_canonical_url( $post_id );
		if ( ! $url ) { return null; }
		$home = wp_parse_url( pll_home_url( $language ) );
		$parts = wp_parse_url( $url );
		if ( empty( $home['host'] ) || empty( $parts['host'] ) || ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true )
			|| $parts['scheme'] !== ( $home['scheme'] ?? '' ) || 0 !== strcasecmp( $parts['host'], $home['host'] )
			|| ( $parts['port'] ?? null ) !== ( $home['port'] ?? null ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) { return null; }
		parse_str( $parts['query'] ?? '', $query );
		if ( preg_match( '~/(?:wp-admin(?:/|$)|wp-login\.php$)~', $parts['path'] ?? '' ) || array_intersect( [ 'preview', 'preview_id', 'preview_nonce' ], array_keys( $query ) ) ) { return null; }
		// Use the post's own SEO settings, not Yoast's current-page presentation context in Cron.
		$canonical = (string) get_post_meta( $post_id, '_yoast_wpseo_canonical', true );
		$robots = (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
		if ( ( '' !== $canonical && $canonical !== $url ) || '1' === $robots || ( '2' !== $robots && class_exists( 'WPSEO_Options' ) && WPSEO_Options::get( 'noindex-post', false ) ) ) { return null; }
		$terms = wp_get_object_terms( $post_id, array_values( array_filter( [ 'category', 'post_tag', 'series' ], 'taxonomy_exists' ) ), [ 'fields' => 'ids', 'orderby' => 'term_id', 'lang' => '' ] );
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) { return null; }
		// The same taxonomy membership can be returned in different orders by queries and caches.
		$terms = array_unique( array_map( 'intval', $terms ) );
		sort( $terms, SORT_NUMERIC );
		$fingerprint = hash( 'sha256', serialize( [ $language, $url, $post->post_title, $post->post_content, $post->post_excerpt, $post->post_date_gmt,
			get_post_thumbnail_id( $post_id ), $terms, get_post_meta( $post_id, '_yoast_wpseo_title', true ), get_post_meta( $post_id, '_yoast_wpseo_metadesc', true ) ] ) );
		$origin = $parts['scheme'] . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
		return [ 'post_id' => $post_id, 'language' => $language, 'url' => $url, 'host' => strtolower( $parts['host'] ), 'origin' => $origin, 'fingerprint' => $fingerprint ];
	}

	/** Install only an independently proven equivalence for the exact original accepted receipt. */
	public static function remember_legacy_receipt( int $id, array $receipt, string $fingerprint ): bool {
		$status = $receipt['status'] ?? '';
		$code = $receipt['http_status'] ?? 0;
		$original = $receipt['fingerprint'] ?? '';
		if ( ! ( ( 'submitted' === $status && 200 === $code ) || ( 'accepted' === $status && 202 === $code ) )
			|| ! is_string( $original ) || 1 !== preg_match( '/^[a-f0-9]{64}$/D', $original )
			|| 1 !== preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) || get_post_meta( $id, self::RESULT_META, true ) !== $receipt ) { return false; }
		$equivalence = [ 'receipt' => $receipt, 'fingerprint' => $fingerprint ];
		if ( metadata_exists( 'post', $id, self::LEGACY_RESULT_META ) ) {
			return get_post_meta( $id, self::LEGACY_RESULT_META, true ) === $equivalence;
		}
		return (bool) add_post_meta( $id, self::LEGACY_RESULT_META, $equivalence, true );
	}

	private static function schedule( int $id, int $delay = 10 ): void {
		if ( wp_next_scheduled( self::HOOK, [ $id ] ) ) { return; }
		$result = wp_schedule_single_event( time() + $delay, self::HOOK, [ $id ], true );
		if ( is_wp_error( $result ) && 'duplicate_event' !== $result->get_error_code() ) {
			error_log( 'SWQ IndexNow scheduling failed for post ' . $id . ': ' . $result->get_error_code() );
		}
	}

	public static function enqueue( int $id, WP_Post $post, bool $update, ?WP_Post $before ): void {
		if ( 'post' !== $post->post_type || ! get_option( self::KEY_OPTION, '' ) ) { return; }
		try {
			if ( ! self::public_post( $post ) ) {
				if ( $before && self::public_post( $before ) ) { delete_post_meta( $id, self::RESULT_META ); }
				return;
			}
			// Language, SEO and permalink are resolved after the save, in the native Cron callback.
			self::schedule( $id );
		} catch ( Throwable $e ) {
			error_log( 'SWQ IndexNow enqueue failed for post ' . $id );
		}
	}

	public static function deliver( int $id ): void {
		global $wpdb;
		// Both WP-Cron and the external CLI Cron can be invoked on this site.
		$lock = 'swq_indexnow_' . md5( DB_NAME . ':' . $wpdb->prefix . ':' . $id );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) { return; }
		try {
			$item = self::candidate( $id );
			if ( ! $item || ! get_option( self::KEY_OPTION, '' ) ) { return; }
			$previous = get_post_meta( $id, self::RESULT_META, true );
			$same = is_array( $previous ) && ( $previous['fingerprint'] ?? '' ) === $item['fingerprint'];
			if ( ! $same && is_array( $previous ) ) {
				$legacy = get_post_meta( $id, self::LEGACY_RESULT_META, true );
				$same = is_array( $legacy ) && ( $legacy['receipt'] ?? null ) === $previous && ( $legacy['fingerprint'] ?? '' ) === $item['fingerprint'];
			}
			if ( $same && ( in_array( $previous['status'] ?? '', [ 'submitted', 'accepted', 'rejected' ], true ) || (int) ( $previous['attempts'] ?? 0 ) >= 2 ) ) { return; }
			$key = self::key( $item['host'] );
			if ( '' === $key ) {
				update_post_meta( $id, self::RESULT_META, [ 'fingerprint' => $item['fingerprint'], 'url' => $item['url'], 'status' => 'key_unavailable',
					'http_status' => 0, 'error_code' => 'key_file_invalid', 'attempts' => 0, 'time' => gmdate( 'c' ) ] );
				return;
			}
			$attempt = $same ? (int) ( $previous['attempts'] ?? 0 ) + 1 : 1;
			$response = wp_remote_post( self::ENDPOINT, [
				'timeout' => 5, 'redirection' => 0, 'sslverify' => true,
				'headers' => [ 'Content-Type' => 'application/json; charset=utf-8' ],
				'body' => wp_json_encode( [ 'host' => $item['host'], 'key' => $key, 'keyLocation' => $item['origin'] . '/' . $key . '.txt', 'urlList' => [ $item['url'] ] ] ),
			] );
			$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$retry = 0 === $code || 429 === $code || $code >= 500;
			$status = 200 === $code ? 'submitted' : ( 202 === $code ? 'accepted' : ( $retry ? 'temporary_failure' : 'rejected' ) );
			update_post_meta( $id, self::RESULT_META, [ 'fingerprint' => $item['fingerprint'], 'url' => $item['url'], 'status' => $status,
				'http_status' => $code, 'error_code' => is_wp_error( $response ) ? $response->get_error_code() : '', 'attempts' => $attempt, 'time' => gmdate( 'c' ) ] );
			if ( $retry && $attempt < 2 ) {
				$delay = 300;
				if ( 429 === $code ) {
					$after = (string) wp_remote_retrieve_header( $response, 'retry-after' );
					$delay = max( 600, ctype_digit( $after ) ? (int) $after : (int) strtotime( $after ) - time() );
				}
				if ( $delay <= DAY_IN_SECONDS ) { self::schedule( $id, $delay ); }
			}
		} catch ( Throwable $e ) {
			error_log( 'SWQ IndexNow delivery failed for post ' . $id );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}
}

add_action( 'wp_after_insert_post', [ SWQ_IndexNow::class, 'enqueue' ], PHP_INT_MAX, 4 );
add_action( SWQ_IndexNow::HOOK, [ SWQ_IndexNow::class, 'deliver' ] );
add_action( 'parse_request', [ SWQ_IndexNow::class, 'serve_verification' ], 0 );
