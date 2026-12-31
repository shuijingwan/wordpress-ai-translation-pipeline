<?php
/**
 * Plugin Name: SWQ Multilingual Relations
 * Description: Safe Polylang translation groups, exact-name translated terms and recoverable tag merges.
 * Version: 2026.12.31.4
 */

defined( 'ABSPATH' ) || exit;

final class SWQ_Multilingual_Relations {
	private const CANONICAL_TAG_LANGUAGE = 'zh';
	private const PENDING = 'swq_ml_pending_tag_merge';
	private const ALIASES = 'swq_ml_tag_aliases';
	private const TAG_REVIEW = 'swq_ml_tag_review_';
	private static bool $locked = false;
	private const SERIES_SOURCE_ORDER = '_swq_ml_series_source_order';
	private const HISTORY_NOTICE_HOOK = 'swq_ml_history_block_notice';
	private const HISTORY_NOTICE_PREFIX = 'swq_ml_history_notice_event_';
	private const HISTORY_NOTICE_EMAIL = 'swq_ml_history_notice_email';
	private const HISTORY_NOTICE_ATTEMPTS = 3;
	private const HISTORY_NOTICE_SMTP_ADDRESS = 'admin@shuijingwanwq.com';
	private const HISTORY_NOTICE_SMTP_HOST = 'smtp.exmail.qq.com';
	private const HISTORY_NOTICE_SMTP_PORT = 465;
	private const HISTORY_NOTICE_SMTP_TIMEOUT = 10;
	private const HISTORY_NOTICE_SMTP_PASSWORD_FILE = '/etc/swq-wordpress-p9/smtp-password';
	private static array $series_orders = [];
	private static bool $ordering_series = false;
	private static array $first_publication_tags = [];

	/** Serialize our mutation paths across requests and hosts on this database. */
	public static function locked( callable $callback ) {
		global $wpdb;
		if ( self::$locked ) {
			return $callback();
		}
		$lock = 'swq_ml_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new WP_Error( 'swq_ml_busy', 'The multilingual mutation lock is unavailable; retry later.' );
		}
		self::$locked = true;
		add_filter( 'get_terms_args', [ self::class, 'uncached_terms' ], PHP_INT_MAX );
		try {
			return $callback();
		} finally {
			remove_filter( 'get_terms_args', [ self::class, 'uncached_terms' ], PHP_INT_MAX );
			self::$locked = false;
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function uncached_terms( array $args ): array {
		$args['cache_results'] = false;
		return $args;
	}

	/** Polylang's private CRUD fallback copies an untranslated name in set_object_terms. */
	public static function prevent_untranslated_copy( $term, string $taxonomy ) {
		if ( self::$locked && doing_action( 'set_object_terms' ) && function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( $taxonomy ) ) {
			return new WP_Error( 'swq_ml_untranslated_copy_blocked', 'Resolve the formal translation before assigning a translated taxonomy term.' );
		}
		return $term;
	}

	private static function model( string $kind ) {
		return function_exists( 'PLL' ) ? ( PLL()->model->$kind ?? null ) : null;
	}

	/** Read the relationship from the database; refresh only its local cache keys. */
	private static function relationship( int $id, string $taxonomy ) {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT tt.term_id, tt.description FROM {$wpdb->term_relationships} r JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = %d AND tt.taxonomy = %s",
			$id, $taxonomy
		), ARRAY_A );
		if ( ! is_array( $rows ) || $wpdb->last_error || count( $rows ) > 1 ) {
			return new WP_Error( 'swq_ml_relationship_invalid', 'A Polylang relationship could not be uniquely read.', [ 'id' => $id, 'taxonomy' => $taxonomy ] );
		}
		wp_cache_delete( $id, $taxonomy . '_relationships' );
		if ( $rows ) {
			wp_cache_delete( (int) $rows[0]['term_id'], 'terms' );
		}
		return $rows[0] ?? null;
	}

	private static function language( string $kind, int $id ) {
		$model = self::model( $kind );
		if ( ! $model ) {
			return new WP_Error( 'swq_ml_polylang_unavailable', 'Polylang is unavailable.' );
		}
		$row = self::relationship( $id, $model->get_tax_language() );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		if ( ! $row ) {
			return new WP_Error( 'swq_ml_language_missing', 'The object has no assigned language.', [ 'id' => $id ] );
		}
		$language = 'post' === $kind ? pll_get_post_language( $id ) : pll_get_term_language( $id );
		$language_object = $language ? PLL()->model->get_language( $language ) : null;
		if ( ! $language_object || (int) $language_object->get_tax_prop( $model->get_tax_language(), 'term_id' ) !== (int) $row['term_id'] ) {
			return new WP_Error( 'swq_ml_language_invalid', 'Polylang API and database language relationship disagree.', [ 'id' => $id ] );
		}
		return $language;
	}

	private static function map( array $map ): array {
		$map = array_map( 'intval', $map );
		ksort( $map );
		return $map;
	}

	/**
	 * Polylang 3.9.x caches both relationships and serialized group terms per Host.
	 * Compare its public API with the fresh group row and every member's relationship
	 * before a write. The SQL above is read-only; all mutations use WP/PLL APIs.
	 */
	public static function group( string $kind, int $id ) {
		if ( ! self::$locked ) {
			return self::locked( static fn() => self::group( $kind, $id ) );
		}
		$model = self::model( $kind );
		$language = self::language( $kind, $id );
		if ( is_wp_error( $language ) ) {
			return $language;
		}
		$object_type = 'post' === $kind ? get_post_type( $id ) : ( self::term( $id )->taxonomy ?? null );
		if ( ! $object_type ) {
			return new WP_Error( 'swq_ml_object_missing', 'The translation object does not exist.' );
		}
		$taxonomy = $model->get_tax_translations();
		$row = self::relationship( $id, $taxonomy );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$expected = [ $language => $id ];
		if ( $row ) {
			$raw = @unserialize( $row['description'], [ 'allowed_classes' => false ] );
			if ( ! is_array( $raw ) ) {
				return new WP_Error( 'swq_ml_group_invalid', 'Invalid Polylang translation group.', [ 'id' => $id ] );
			}
			$expected = array_intersect_key( $raw, array_flip( pll_languages_list( [ 'fields' => 'slug' ] ) ) );
			if ( ! isset( $expected[$language] ) || (int) $expected[$language] !== $id ) {
				return new WP_Error( 'swq_ml_group_invalid', 'The translation group does not contain its own member.', [ 'id' => $id ] );
			}
			foreach ( $expected as $lang => $member ) {
				if ( ( ! is_int( $member ) && ( ! is_string( $member ) || ! ctype_digit( $member ) ) ) || (int) $member < 1 || self::language( $kind, (int) $member ) !== $lang ) {
					return new WP_Error( 'swq_ml_group_invalid', 'A translation member has an invalid language or ID.', [ 'id' => $id, 'member' => $member ] );
				}
				$member_type = 'post' === $kind ? get_post_type( (int) $member ) : ( self::term( (int) $member )->taxonomy ?? null );
				if ( $member_type !== $object_type ) {
					return new WP_Error( 'swq_ml_group_invalid', 'The translation group includes an object of the wrong type.' );
				}
				$member_row = self::relationship( (int) $member, $taxonomy );
				if ( is_wp_error( $member_row ) || ! $member_row || (int) $member_row['term_id'] !== (int) $row['term_id'] ) {
					return new WP_Error( 'swq_ml_group_invalid', 'A translation group member has a different relationship.', [ 'id' => $id, 'member' => $member ] );
				}
			}
		}
		$actual = 'post' === $kind ? pll_get_post_translations( $id ) : pll_get_term_translations( $id );
		if ( ! is_array( $actual ) || self::map( $actual ) !== self::map( $expected ) ) {
			return new WP_Error( 'swq_ml_group_stale', 'Polylang API and database translation group disagree.', [ 'id' => $id ] );
		}
		return self::map( $expected );
	}

	/** Union both sides. A language collision must be decided before saving. */
	public static function link( string $kind, array $members ) {
		return self::locked( static function () use ( $kind, $members ) {
			$union = [];
			$type = null;
			foreach ( $members as $lang => $id ) {
				if ( self::language( $kind, (int) $id ) !== $lang ) {
					return new WP_Error( 'swq_ml_language_mismatch', 'Refusing to link a member under the wrong language.' );
				}
				if ( ( $union[$lang] ?? 0 ) === (int) $id ) {
					continue; // The first read already validated this whole group.
				}
				$group = self::group( $kind, (int) $id );
				if ( is_wp_error( $group ) ) {
					return $group;
				}
				$member_type = 'post' === $kind ? get_post_type( (int) $id ) : self::term( (int) $id )->taxonomy;
				if ( null !== $type && $type !== $member_type ) {
					return new WP_Error( 'swq_ml_group_type_conflict', 'Cannot link different object types.' );
				}
				$type = $member_type;
				foreach ( $group as $code => $member ) {
					if ( isset( $union[$code] ) && $union[$code] !== $member ) {
						return new WP_Error( 'swq_ml_group_conflict', 'Two translation groups have different members in the same language.', [ 'language' => $code, 'ids' => [ $union[$code], $member ] ] );
					}
					$union[$code] = $member;
				}
			}
			return $union ? self::save_group( $kind, $union ) : true;
		} );
	}

	private static function save_group( string $kind, array $map, bool $recover = false ) {
		$map = self::map( $map );
		// Preserve the existing group if it is already complete.
		$first = (int) reset( $map );
		$current = self::group( $kind, $first );
		if ( is_wp_error( $current ) && ! $recover ) {
			return $current;
		}
		if ( ! is_wp_error( $current ) && $current === $map ) {
			return true;
		}
		$result = 'post' === $kind ? pll_save_post_translations( $map ) : pll_save_term_translations( $map );
		if ( ! is_array( $result ) || self::map( $result ) !== $map ) {
			return new WP_Error( 'swq_ml_group_save_failed', 'Polylang did not save the complete translation group.' );
		}
		// group() checks every member's physical relationship and language.
		if ( self::group( $kind, $first ) !== $map ) {
			return new WP_Error( 'swq_ml_group_verify_failed', 'Translation group verification failed.', [ 'id' => $first ] );
		}
		do_action( 'swq_multilingual_relations_changed', $kind, array_values( $map ) );
		return true;
	}

	public static function set_post_language( int $id, string $to ) {
		return self::locked( static function () use ( $id, $to ) {
			if ( ! in_array( $to, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ) {
				return new WP_Error( 'swq_ml_language_invalid', 'Unknown target language.' );
			}
			$language = self::language( 'post', $id );
			if ( $language === $to ) {
				return true;
			}
			$map = [];
			if ( ! is_wp_error( $language ) ) {
				$map = self::group( 'post', $id );
				if ( is_wp_error( $map ) ) {
					return $map;
				}
				if ( isset( $map[$to] ) && $map[$to] !== $id ) {
					return new WP_Error( 'swq_ml_group_conflict', 'Changing the language would displace another post translation.' );
				}
				unset( $map[$language] );
			} else {
				if ( 'swq_ml_language_missing' !== $language->get_error_code() ) {
					return $language;
				}
				$row = self::relationship( $id, self::model( 'post' )->get_tax_translations() );
				if ( null !== $row ) {
					return new WP_Error( 'swq_ml_group_invalid', 'A post with a translation group has no valid language.' );
				}
			}
			pll_set_post_language( $id, $to );
			if ( self::language( 'post', $id ) !== $to ) {
				return new WP_Error( 'swq_ml_language_save_failed', 'Post language assignment failed.' );
			}
			$map[$to] = $id;
			$result = self::link( 'post', $map );
			if ( true === $result ) {
				do_action( 'swq_multilingual_relations_changed', 'post', array_values( $map ) );
			}
			return $result;
		} );
	}

	private static function option( string $key, $default = false ) {
		// Journal and alias options are non-autoloaded. Read fresh on the writer Host.
		wp_cache_delete( $key, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return get_option( $key, $default );
	}

	private static function put_option( string $key, $value ): bool {
		self::option( $key );
		update_option( $key, $value, false );
		return self::option( $key ) === $value;
	}

	public static function canonical_term( int $id ): int {
		if ( self::term( $id ) instanceof WP_Term ) {
			return $id;
		}
		$aliases = self::option( self::ALIASES, [] );
		$seen = [];
		while ( isset( $aliases[$id] ) && ! isset( $seen[$id] ) ) {
			$seen[$id] = true;
			$id = (int) $aliases[$id];
		}
		return $id;
	}

	private static function pending_error() {
		$pending = self::option( self::PENDING );
		return is_array( $pending ) ? new WP_Error( 'swq_ml_merge_pending', 'A tag merge needs to be resumed before another term mutation.', [ 'plan_id' => $pending['id'] ] ) : null;
	}

	/** The existing SlyTranslate runtime supplies model selection, prompting and validation. */
	private static function translate( string $text, string $to, string $from, string $hint, string $field, int $term_id ) {
		$fixed = apply_filters( 'swq_ml_term_translation', null, $text, $to, $from, $hint );
		if ( null !== $fixed ) {
			return $fixed;
		}
		if ( ! class_exists( 'SWQ_AI_Translation_Pipeline' ) ) {
			return new WP_Error( 'swq_ml_pipeline_required', 'Install the matching AI translation pipeline to translate new terms.' );
		}
		return SWQ_AI_Translation_Pipeline::with_automatic_term_identity( $term_id, static fn() => SWQ_AI_Translation_Pipeline::translate_auxiliary( $text, $to, $from, $field, $hint ) );
	}

	private static function term( int $id, string $taxonomy = '' ) {
		wp_cache_delete( $id, 'terms' );
		return get_term( $id, $taxonomy );
	}

	public static function stored_name( string $name, string $taxonomy ): string {
		return wp_unslash( (string) sanitize_term_field( 'name', wp_slash( trim( $name ) ), 0, $taxonomy, 'db' ) );
	}

	private static function exact_terms( string $taxonomy, string $language, string $name, int $parent ) {
		// WP_Term_Query strips slashes from its sanitized name argument. Protect
		// literal backslashes in technical identifiers and filesystem paths.
		$args = [ 'taxonomy' => $taxonomy, 'lang' => $language, 'name' => wp_slash( $name ), 'hide_empty' => false, 'cache_results' => false, 'fields' => 'ids' ];
		if ( is_taxonomy_hierarchical( $taxonomy ) ) {
			$args['parent'] = $parent;
		}
		$ids = get_terms( $args );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$matches = [];
		foreach ( $ids as $id ) {
			$term = self::term( (int) $id, $taxonomy );
			// SQL collations can match case/accent variants. Only the real stored name is identity.
			if ( $term instanceof WP_Term && $term->name === $name && self::language( 'term', (int) $id ) === $language ) {
				$matches[] = (int) $id;
			}
		}
		sort( $matches, SORT_NUMERIC );
		return $matches;
	}

	/**
	 * Core can return an existing ID as a successful wp_insert_term result after
	 * its last-minute slug uniqueness check. Only assign language if Core actually
	 * fired created_term for the returned ID. The Polylang slug filters supply the
	 * insertion context without using its unconditional language-assignment wrapper.
	 */
	private static function insert_term( string $name, string $taxonomy, string $to, int $parent, string $description, string $source_slug ) {
		$language = PLL()->model->get_language( $to );
		$language_filter = static fn( $current, $tax ) => $tax === $taxonomy ? $language : $current;
		$parent_filter = static fn( $current, $tax ) => $tax === $taxonomy ? $parent : $current;
		$created = [];
		$observe = static function ( $id, $tt_id, $tax ) use ( &$created, $taxonomy ) {
			if ( $tax === $taxonomy ) { $created[(int) $id] = true; }
		};
		add_filter( 'pll_inserted_term_language', $language_filter, PHP_INT_MAX, 2 );
		add_filter( 'pll_inserted_term_parent', $parent_filter, PHP_INT_MAX, 2 );
		add_action( 'created_term', $observe, PHP_INT_MAX, 3 );
		try {
			$args = [ 'parent' => $parent, 'description' => wp_slash( $description ) ];
			$result = wp_insert_term( wp_slash( $name ), $taxonomy, $args );
			if ( is_wp_error( $result ) && 'term_exists' === $result->get_error_code() ) {
				$matches = self::exact_terms( $taxonomy, $to, self::stored_name( $name, $taxonomy ), $parent );
				if ( is_wp_error( $matches ) || $matches ) {
					return is_wp_error( $matches ) ? $matches : $result;
				}
				// Core's name check is case-insensitive. A different exact name may
				// coexist when an unused URL slug is explicitly supplied to Core.
				$base = sanitize_title( $name );
				// Core uses a numeric slug for a punctuation-only name. Reuse the
				// source URL's slug as a base when translated text has no slug form.
				if ( '' === $base ) {
					$base = $source_slug;
				}
				if ( '' !== $base ) {
					$max_length = 200 - strlen( $to ) - 1;
					$base = function_exists( 'wp_truncate_slug' ) ? wp_truncate_slug( $base, $max_length ) : _truncate_post_slug( $base, $max_length );
					$args['slug'] = wp_unique_term_slug( $base . '-' . $to, (object) [ 'taxonomy' => $taxonomy, 'parent' => $parent, 'name' => $name ] );
					$result = wp_insert_term( wp_slash( $name ), $taxonomy, $args );
				}
			}
		} finally {
			remove_action( 'created_term', $observe, PHP_INT_MAX );
			remove_filter( 'pll_inserted_term_parent', $parent_filter, PHP_INT_MAX );
			remove_filter( 'pll_inserted_term_language', $language_filter, PHP_INT_MAX );
		}
		if ( is_wp_error( $result ) ) { return $result; }
		$id = (int) $result['term_id'];
		if ( ! isset( $created[$id] ) ) {
			return new WP_Error( 'term_exists', 'Core returned an existing term ID; only an exact name/language match may be reused.', $id );
		}
		$term = self::term( $id, $taxonomy );
		if ( ! $term instanceof WP_Term || $term->name !== self::stored_name( $name, $taxonomy ) || (int) $term->parent !== $parent ) {
			return new WP_Error( 'swq_ml_created_term_mismatch', 'The newly created term does not match the formal name and parent.', [ 'term_id' => $id ] );
		}
		$current = self::language( 'term', $id );
		if ( $current !== $to ) {
			if ( ! is_wp_error( $current ) ) {
				$group = self::group( 'term', $id );
				if ( is_wp_error( $group ) || count( $group ) !== 1 ) {
					return new WP_Error( 'swq_ml_created_term_conflict', 'A newly created term acquired another translation group unexpectedly.', [ 'term_id' => $id ] );
				}
			} elseif ( 'swq_ml_language_missing' !== $current->get_error_code() ) {
				return $current;
			}
			pll_set_term_language( $id, $to );
		}
		return self::language( 'term', $id ) === $to ? $result : new WP_Error( 'swq_ml_language_save_failed', 'The new term language was not saved.', [ 'term_id' => $id ] );
	}

	/** Resolve a term without placeholder creation. Verify-only returns 0 for unfinished work without mutation. */
	public static function resolve_term( int $id, string $to, string $from, ?string $translated_name = null, ?string $translated_description = null, bool $verify_only = false ) {
		return self::locked( static function () use ( $id, $to, $from, $translated_name, $translated_description, $verify_only ) {
			if ( $error = self::pending_error() ) {
				return $error;
			}
			$id = self::canonical_term( $id );
			$term = self::term( $id );
			if ( ! $term instanceof WP_Term || ! pll_is_translated_taxonomy( $term->taxonomy ) || self::language( 'term', $id ) !== $from || $from === $to || ! in_array( $to, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ) {
				return new WP_Error( 'swq_ml_invalid_term', 'Invalid source term, taxonomy or target language.', [ 'term_id' => $id ] );
			}
			$group = self::group( 'term', $id );
			if ( is_wp_error( $group ) ) {
				return $group;
			}
			if ( $verify_only && ! isset( $group[$to] ) ) { return 0; }
			$parent = 0;
			if ( is_taxonomy_hierarchical( $term->taxonomy ) && $term->parent ) {
				// Resolve from root to leaf; reject corrupt cycles before recursive creation.
				$ancestors = get_ancestors( $id, $term->taxonomy, 'taxonomy' );
				if ( in_array( $id, $ancestors, true ) ) {
					return new WP_Error( 'swq_ml_parent_cycle', 'A taxonomy contains a parent cycle.' );
				}
				if ( isset( $group[$to] ) ) {
					$parent_group = self::group( 'term', (int) $term->parent );
					if ( is_wp_error( $parent_group ) || ! isset( $parent_group[$to] ) ) {
						return new WP_Error( 'swq_ml_parent_mismatch', 'An existing translated child lacks a linked target parent.' );
					}
				}
				$parent = self::resolve_term( (int) $term->parent, $to, $from, null, null, $verify_only );
				if ( is_wp_error( $parent ) || ( $verify_only && ! $parent ) ) {
					return $parent;
				}
			}
			if ( isset( $group[$to] ) ) {
				$existing = self::term( $group[$to], $term->taxonomy );
				if ( ! $existing instanceof WP_Term || (int) $existing->parent !== $parent ) {
					return new WP_Error( 'swq_ml_parent_mismatch', 'The linked target term has an unexpected taxonomy or parent.' );
				}
				if ( null !== $translated_name && $existing->name !== self::stored_name( $translated_name, $term->taxonomy ) ) {
					return new WP_Error( 'swq_ml_existing_name_mismatch', 'The linked target name differs from the supplied formal translation; review the historical term before changing it.', [ 'source_id' => $id, 'target_id' => $existing->term_id ] );
				}
				return self::resolve_series_membership( $term, $group[$to], $from, $to, $verify_only );
			}
			if ( ! current_user_can( get_taxonomy( $term->taxonomy )->cap->manage_terms ) ) {
				return new WP_Error( 'swq_ml_term_forbidden', 'The current user cannot manage translated terms.' );
			}
			if ( 'series' === $term->taxonomy && function_exists( 'orgseries_group_id' ) && pll_is_translated_taxonomy( 'series_group' ) && ( $grouping = orgseries_group_id( $id, false ) ) ) {
				$series_groups = wp_get_object_terms( $grouping, 'series_group', [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ] );
				if ( is_wp_error( $series_groups ) ) { return $series_groups; }
				foreach ( $series_groups as $group_id ) {
					$mapped_group = self::resolve_term( (int) $group_id, $to, $from );
					if ( is_wp_error( $mapped_group ) ) { return $mapped_group; }
				}
			}
			$name = $translated_name ?? self::translate( $term->name, $to, $from, 'This is a taxonomy term name. Translate it concisely and return only the translated name.', $term->taxonomy, $id );
			if ( is_wp_error( $name ) ) {
				return $name;
			}
			if ( ! is_string( $name ) ) {
				return new WP_Error( 'swq_ml_invalid_term_name', 'The translation did not return a text value.' );
			}
			$raw_name = $name;
			$name = self::stored_name( $raw_name, $term->taxonomy );
			if ( '' === $name ) {
				return new WP_Error( 'swq_ml_empty_term_name', 'The translated term name is empty.' );
			}
			$matches = self::exact_terms( $term->taxonomy, $to, $name, (int) $parent );
			if ( is_wp_error( $matches ) ) {
				return $matches;
			}
			if ( ! $matches ) {
				$description = '';
				if ( '' !== trim( $term->description ) ) {
					$description = $translated_description ?? self::translate( $term->description, $to, $from, '', $term->taxonomy . '_description', $id );
					if ( is_wp_error( $description ) ) {
						return $description;
					}
				}
			$inserted = self::insert_term( $raw_name, $term->taxonomy, $to, (int) $parent, (string) $description, $term->slug );
				if ( is_wp_error( $inserted ) && 'term_exists' !== $inserted->get_error_code() ) {
					return $inserted;
				}
				// Never reassign the term_exists ID; re-query and validate real language/name.
				$matches = self::exact_terms( $term->taxonomy, $to, $name, (int) $parent );
				if ( is_wp_error( $matches ) || ! $matches ) {
					return is_wp_error( $matches ) ? $matches : new WP_Error( 'swq_ml_insert_conflict', 'The term could not be created or exactly matched in the requested language.' );
				}
			}
			if ( 'post_tag' !== $term->taxonomy && count( $matches ) !== 1 ) {
				return new WP_Error( 'swq_ml_term_ambiguous', 'Multiple matching terms require review.' );
			}
			foreach ( $matches as $match ) {
				$id = self::canonical_term( $id );
				$match = self::canonical_term( $match );
				$group = self::group( 'term', $id );
				if ( is_wp_error( $group ) ) {
					return $group;
				}
				$result = self::link( 'term', [ $from => $id, $to => $match ] );
				if ( is_wp_error( $result ) && 'swq_ml_group_conflict' === $result->get_error_code() && 'post_tag' === $term->taxonomy ) {
					$plan = self::preview_merge( $id, $match, $to, $name );
					if ( is_wp_error( $plan ) ) {
						return $plan;
					}
					$result = self::execute_plan( $plan );
				}
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			$id = self::canonical_term( $id );
			$group = self::group( 'term', $id );
			if ( is_wp_error( $group ) || ! isset( $group[$to] ) ) {
				return is_wp_error( $group ) ? $group : new WP_Error( 'swq_ml_group_verify_failed', 'Target term is missing after resolution.' );
			}
			if ( 'series' === $term->taxonomy && isset( $group[self::CANONICAL_TAG_LANGUAGE] ) && $to !== self::CANONICAL_TAG_LANGUAGE ) {
				update_term_meta( $group[$to], self::SERIES_SOURCE_ORDER, (int) $group[self::CANONICAL_TAG_LANGUAGE] );
			}
			return self::resolve_series_membership( $term, $group[$to], $from, $to );
		} );
	}

	/** PublishPress Series stores series categories on a private grouping post, not on articles. */
	private static function resolve_series_membership( WP_Term $source, int $target, string $from, string $to, bool $verify_only = false ) {
		if ( ! function_exists( 'ppseries_get_series_slug' ) || ! function_exists( 'orgseries_group_id' )
			|| $source->taxonomy !== ppseries_get_series_slug() || ! pll_is_translated_taxonomy( 'series_group' ) ) {
			return $target;
		}
		$source_group = orgseries_group_id( $source->term_id, false );
		if ( ! $source_group ) {
			return $target;
		}
		$args = [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ];
		$source_ids = wp_get_object_terms( $source_group, 'series_group', $args );
		if ( is_wp_error( $source_ids ) || ! $source_ids ) {
			return is_wp_error( $source_ids ) ? $source_ids : $target;
		}
		$mapped = [];
		foreach ( $source_ids as $id ) {
			$translated = self::resolve_term( (int) $id, $to, $from, null, null, $verify_only );
			if ( is_wp_error( $translated ) || ( $verify_only && ! $translated ) ) {
				return $translated;
			}
			$mapped[] = $translated;
		}
		$group = orgseries_group_id( $target, false );
		if ( $verify_only && ! $group ) { return 0; }
		if ( ! $group && current_user_can( get_taxonomy( 'series_group' )->cap->assign_terms ) ) {
			$group = orgseries_group_id( $target );
		}
		if ( ! $group || 'series_grouping' !== get_post_type( $group ) ) {
			return new WP_Error( 'swq_ml_series_group_missing', 'PublishPress could not resolve the target series grouping post.' );
		}
		// Preserve any target-language categories already assigned by an editor.
		$existing = wp_get_object_terms( $group, 'series_group', $args );
		if ( is_wp_error( $existing ) ) {
			return $existing;
		}
		foreach ( $existing as $category ) {
			if ( $to !== self::language( 'term', (int) $category ) ) {
				return new WP_Error( 'swq_ml_series_group_language_conflict', 'An existing target series category is assigned to another language.', [ 'series_id' => $target, 'category_id' => $category ] );
			}
		}
		$missing = array_diff( $mapped, $existing );
		if ( $verify_only ) { return $missing ? 0 : $target; }
		if ( $missing ) {
			if ( ! current_user_can( get_taxonomy( 'series_group' )->cap->assign_terms ) ) {
				return new WP_Error( 'swq_ml_series_group_forbidden', 'The current user cannot assign series categories.' );
			}
			$assigned = wp_add_object_terms( $group, array_values( $missing ), 'series_group' );
			if ( is_wp_error( $assigned ) ) {
				return $assigned;
			}
		}
		$actual = wp_get_object_terms( $group, 'series_group', $args );
		if ( is_wp_error( $actual ) || array_diff( array_merge( $existing, $mapped ), $actual ) ) {
			return is_wp_error( $actual ) ? $actual : new WP_Error( 'swq_ml_series_group_verify_failed', 'Target series categories did not retain all expected members.' );
		}
		return $target;
	}

	private static function post_tags( int $post_id ) {
		$ids = wp_get_object_terms( $post_id, 'post_tag', [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ] );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$ids = array_map( 'intval', $ids );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/** Preserve the source series order when historical translations are published out of order. */
	public static function series_order( int $source, string $target_language, string $approved_plan = '' ) {
		return self::locked( static function () use ( $source, $target_language, $approved_plan ) {
			if ( ! function_exists( 'ppseries_get_numbered_series_post_ids' ) || ! function_exists( 'set_series_order' ) || ! function_exists( 'ppseries_is_counted_series_post' ) ) {
				return new WP_Error( 'swq_ml_series_unavailable', 'PublishPress Series ordering is unavailable.' );
			}
			$taxonomy = ppseries_get_series_slug();
			$group = self::group( 'term', $source );
			if ( is_wp_error( $group ) ) { return $group; }
			$target = $group[$target_language] ?? 0;
			if ( ! $target || $source === $target || ! self::term( $source, $taxonomy ) || ! self::term( $target, $taxonomy ) ) {
				return new WP_Error( 'swq_ml_series_target_invalid', 'Select a source series and its distinct translated series.' );
			}
			$source_posts = get_objects_in_term( $source, $taxonomy );
			$target_posts = get_objects_in_term( $target, $taxonomy );
			if ( is_wp_error( $source_posts ) || is_wp_error( $target_posts ) ) {
				return is_wp_error( $source_posts ) ? $source_posts : $target_posts;
			}
			$source_posts = array_values( array_filter( array_map( 'intval', $source_posts ), 'ppseries_is_counted_series_post' ) );
			$target_posts = array_values( array_filter( array_map( 'intval', $target_posts ), 'ppseries_is_counted_series_post' ) );
			$ordered_source = ppseries_get_numbered_series_post_ids( $source );
			$source_key = apply_filters( 'orgseries_part_key', SERIES_PART_KEY, $source );
			$parts = array_map( static fn( $id ) => (string) get_post_meta( $id, $source_key, true ), $ordered_source );
			$valid_parts = array_filter( $parts, static fn( $part ) => ctype_digit( $part ) && (int) $part > 0 );
			$numbered_members_match = count( $source_posts ) === count( $ordered_source ) && ! array_diff( $source_posts, $ordered_source );
			$unique_parts = array_unique( array_map( 'intval', $parts ) );
			if ( ! $numbered_members_match || count( $valid_parts ) !== count( $parts ) || count( $parts ) !== count( $unique_parts ) ) {
				return new WP_Error( 'swq_ml_series_source_order_invalid', 'Source series has incomplete or duplicate numbering; review it first.' );
			}
			$expected = [];
			foreach ( $ordered_source as $id ) {
				$translations = self::group( 'post', $id );
				if ( is_wp_error( $translations ) ) { return $translations; }
				$translated = $translations[$target_language] ?? 0;
				if ( $translated && ppseries_is_counted_series_post( $translated ) ) {
					if ( ! in_array( $translated, $target_posts, true ) ) {
						return new WP_Error( 'swq_ml_series_membership_missing', 'A published translation is missing the target series relationship.', [ 'post_id' => $translated ] );
					}
					$expected[] = $translated;
				}
			}
			if ( count( $expected ) !== count( $target_posts ) || array_diff( $target_posts, $expected ) ) {
				return new WP_Error( 'swq_ml_series_membership_conflict', 'Target contains counted posts outside the source translation sequence.' );
			}
			$key = apply_filters( 'orgseries_part_key', SERIES_PART_KEY, $target );
			$current = [];
			foreach ( $expected as $id ) { $current[$id] = get_post_meta( $id, $key, true ); }
			$plan = [ 'source' => $source, 'target' => $target, 'source_order' => $ordered_source, 'expected' => $expected, 'current_parts' => $current ];
			$plan['id'] = hash( 'sha256', wp_json_encode( $plan ) );
			$plan['status'] = 'preview';
			if ( '' === $approved_plan ) { return $plan; }
			if ( ! hash_equals( $plan['id'], $approved_plan ) ) {
				return new WP_Error( 'swq_ml_series_plan_changed', 'Series order changed; obtain a new preview.' );
			}
			$changed = false;
			foreach ( $expected as $position => $id ) {
				if ( (int) get_post_meta( $id, $key, true ) === $position + 1 ) { continue; }
				$changed = true;
				if ( ! set_series_order( $target, $id, $position + 1, true ) ) {
					return new WP_Error( 'swq_ml_series_order_failed', 'PublishPress could not set the series part; obtain a new preview to resume.', [ 'post_id' => $id ] );
				}
			}
			foreach ( $expected as $position => $id ) {
				if ( (int) get_post_meta( $id, $key, true ) !== $position + 1 ) {
					return new WP_Error( 'swq_ml_series_order_verify_failed', 'Series numbering did not match the source sequence; preview again.' );
				}
			}
			if ( $changed ) {
				do_action( 'swq_multilingual_relations_changed', 'post', $expected );
			}
			$plan['status'] = 'verified';
			return $plan;
		} );
	}

	/** Changes to native Series parts are collected once per request, after all native edits. */
	public static function queue_series_order( int $series_id ): void {
		if ( self::$ordering_series || ! function_exists( 'pll_get_term_translations' ) || 'series' !== ( get_term( $series_id )->taxonomy ?? '' ) ) {
			return;
		}
		$members = pll_get_term_translations( $series_id );
		$source = (int) ( $members[self::CANONICAL_TAG_LANGUAGE] ?? 0 );
		if ( ! $source ) {
			return;
		}
		foreach ( $members as $language => $member ) {
			if ( (int) $member !== $source && (int) get_term_meta( $member, self::SERIES_SOURCE_ORDER, true ) === $source ) {
				self::$series_orders[$source][$language] = true;
			}
		}
	}

	public static function series_part_changed( $meta_id, int $post_id, string $key ): void {
		if ( self::auto_configured() ) { return; }
		if ( preg_match( '/^_series_part_([1-9][0-9]*)$/D', $key, $matches ) ) {
			self::queue_series_order( (int) $matches[1] );
		}
	}

	public static function series_visibility_changed( string $new, string $old, WP_Post $post ): void {
		if ( ( self::auto_configured() && pll_get_post_language( $post->ID ) === self::CANONICAL_TAG_LANGUAGE ) || $new === $old || 'post' !== $post->post_type || ! function_exists( 'ppseries_is_counted_series_post' ) ) {
			return;
		}
		$terms = wp_get_object_terms( $post->ID, 'series', [ 'fields' => 'ids', 'lang' => '' ] );
		foreach ( is_array( $terms ) ? $terms : [] as $id ) {
			if ( is_numeric( $id ) ) {
				self::queue_series_order( (int) $id );
			}
		}
	}

	public static function synchronize_series_orders(): void {
		if ( self::$ordering_series || ! self::$series_orders ) {
			return;
		}
		self::$ordering_series = true;
		try {
			foreach ( self::$series_orders as $source => $languages ) {
				foreach ( array_keys( $languages ) as $language ) {
					$preview = self::series_order( (int) $source, $language );
					$result = is_wp_error( $preview ) ? $preview : self::series_order( (int) $source, $language, $preview['id'] );
					if ( is_wp_error( $result ) ) {
						error_log( sprintf( 'SWQ series order needs review: source=%d language=%s code=%s', $source, $language, $result->get_error_code() ) );
					}
				}
			}
		} finally {
			self::$series_orders = [];
			self::$ordering_series = false;
		}
	}

	/** Keep publication dates independent during managed translation saves. */
	public static function run_without_date_sync( callable $callback ) {
		$options = PLL()->options;
		$sync = (array) $options['sync'];
		if ( ! in_array( 'post_date', $sync, true ) ) {
			return $callback();
		}
		$options->set( 'sync', array_values( array_diff( $sync, [ 'post_date' ] ) ) );
		try {
			return $callback();
		} finally {
			$options->set( 'sync', $sync );
		}
	}

	/** Scope the native date synchronization to protect generated target posts when published. */
	public static function protect_generated_post_dates(): void {
		$sync = function_exists( 'PLL' ) ? ( PLL()->sync ?? null ) : null;
		if ( ! is_object( $sync ) || 10 !== has_action( 'pll_save_post', [ $sync, 'pll_save_post' ] ) ) {
			return;
		}
		remove_action( 'pll_save_post', [ $sync, 'pll_save_post' ], 10 );
		add_action( 'pll_save_post', static function ( $id, $post, $translations ) use ( $sync ) {
			$save = static fn() => $sync->pll_save_post( $id, $post, $translations );
			if ( 'post' === $post->post_type && ( self::$locked || ( pll_get_post_language( $id ) !== self::CANONICAL_TAG_LANGUAGE && get_post_meta( $id, '_slytranslate_generated', true ) ) ) ) {
				return self::run_without_date_sync( $save );
			}
			return $save();
		}, 10, 3 );
	}

	/** Deterministic production history preview, using the original source language and actual groups. */
	public static function history_preview( string $target, int $limit = 50 ) {
		$source = self::CANONICAL_TAG_LANGUAGE;
		if ( $target === $source || ! in_array( $target, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ) {
			return new WP_Error( 'swq_history_language', 'Specify a registered target language other than the canonical original.' );
		}
		$ids = get_posts( [ 'post_type' => 'post', 'post_status' => 'publish', 'has_password' => false, 'lang' => $source, 'posts_per_page' => -1, 'fields' => 'ids', 'orderby' => [ 'date' => 'ASC', 'ID' => 'ASC' ], 'update_post_meta_cache' => false, 'update_post_term_cache' => false ] );
		$pending = [];
		$anomalies = [];
		$complete = 0;
		$unpublished = [];
		$generated_sources = 0;
		$blocked_sources = 0;
		foreach ( $ids as $id ) {
			// The site maintains an explicit public-access policy for some published originals.
			if ( function_exists( 'swq_blocked_posts_404_is_blocked' ) && swq_blocked_posts_404_is_blocked( $id ) ) {
				++$blocked_sources;
				continue;
			}
			if ( get_post_meta( $id, '_slytranslate_generated', true ) ) {
				++$generated_sources;
				continue;
			}
			$group = self::group( 'post', (int) $id );
			if ( is_wp_error( $group ) ) {
				$anomalies[(int) $id] = $group->get_error_code();
				continue;
			}
			if ( isset( $group[$target] ) ) {
				$target_post = get_post( $group[$target] );
				$valid = $target_post instanceof WP_Post && ( '' === trim( get_post_field( 'post_content', $id, 'raw' ) ) || '' !== trim( $target_post->post_content ) )
					&& ( '' === trim( get_post_field( 'post_title', $id, 'raw' ) ) || '' !== trim( $target_post->post_title ) );
				if ( $valid && 'publish' === $target_post->post_status ) { ++$complete; }
				elseif ( $valid && in_array( $target_post->post_status, [ 'draft', 'pending', 'future', 'private' ], true ) ) { $unpublished[(int) $id] = [ 'id' => $target_post->ID, 'status' => $target_post->post_status ]; }
				else { $anomalies[(int) $id] = 'existing_target_unavailable'; }
				continue;
			}
			$pending[] = (int) $id;
		}
		$job = self::history_job_status( $target );
		$plan = [ 'source' => $source, 'target' => $target, 'source_count' => count( $ids ) - $generated_sources - $blocked_sources, 'excluded_generated_sources' => $generated_sources, 'excluded_blocked_sources' => $blocked_sources, 'completed' => $complete, 'existing_unpublished' => $unpublished, 'pending_count' => count( $pending ), 'post_ids' => 0 === $limit ? $pending : array_slice( $pending, 0, max( 1, min( 50, $limit ) ) ), 'anomalies' => $anomalies, 'last_job' => $job ];
		$plan['id'] = hash( 'sha256', wp_json_encode( $plan ) );
		return $plan;
	}

	private static function history_job_status( string $target ): ?array {
		$key = 'swq_ml_history_job_' . $target;
		wp_cache_delete( $key, 'options' );
		$job_id = get_option( $key );
		if ( ! is_string( $job_id ) || '' === $job_id ) { return null; }
		wp_cache_delete( 'slytranslate_queue_job_' . $job_id, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		$job = SlyTranslate\TranslationQueue::get_job_status( $job_id );
		if ( ! $job ) { return [ 'job_id' => $job_id, 'status' => 'unknown' ]; }
		return array_intersect_key( $job, array_flip( [ 'job_id', 'status', 'total', 'processed', 'succeeded', 'failed', 'skipped' ] ) );
	}

	/** A scheduled event is evidence of occupancy only if its native job
	 * owns that source and is still executable. Missing pointers fail closed. */
	private static function native_occupancy( string $target ) {
		global $wpdb;
		$busy = false;
		$scheduled = [];
		foreach ( _get_cron_array() as $hooks ) {
			foreach ( $hooks[SlyTranslate\TranslationQueue::WORKER_HOOK] ?? [] as $event ) {
				[ $id, $source ] = $event['args'] + [ null, null ];
				$job = is_string( $id ) && '' !== $id ? self::history_native_job( $id ) : null;
				if ( ! $job ) { return new WP_Error( 'history_job_missing_or_cancelled', 'A scheduled native job is missing.' ); }
				if ( $job['target_language'] !== $target || 'completed' === $job['status'] ) { continue; }
				if ( 'cancelled' === $job['status'] ) { return new WP_Error( 'history_job_missing_or_cancelled', 'The scheduled native job was cancelled.' ); }
				if ( ! in_array( $job['status'], [ 'queued', 'running' ], true ) || $job['id'] !== $id || ! in_array( $source, $job['post_ids'], true ) ) {
					return new WP_Error( 'swq_history_job_identity', 'A scheduled worker does not match its native job.' );
				}
				$scheduled[$id][$source] = true;
				$busy = true;
			}
		}
		// WP-Cron removes the event before invoking the worker. During that
		// interval the job option and the item's existing mutex are authoritative.
		$keys = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND (option_value LIKE %s OR option_value LIKE %s)",
			$wpdb->esc_like( 'slytranslate_queue_job_' ) . '%', '%s:6:"queued";%', '%s:7:"running";%'
		) );
		if ( $wpdb->last_error ) { return new WP_Error( 'swq_history_job_identity', 'The native queue could not be verified.' ); }
		foreach ( $keys as $key ) {
			$job = self::option( $key );
			if ( ! is_array( $job ) || ( $job['target_language'] ?? '' ) !== $target || ! in_array( $job['status'] ?? '', [ 'queued', 'running' ], true ) ) { continue; }
			if ( $key !== 'slytranslate_queue_job_' . $job['id'] || empty( $job['post_ids'] ) ) {
				return new WP_Error( 'swq_history_job_identity', 'The native queue identity is invalid.' );
			}
			foreach ( array_diff( $job['post_ids'], array_column( $job['results'], 'source_post_id' ) ) as $source ) {
				if ( isset( $scheduled[$job['id']][$source] ) ) { continue; }
				$lock = 'swq_item_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':' . $key . ':' . $source ), 0, 48 );
				if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT IS_USED_LOCK(%s)', $lock ) ) ) {
					return new WP_Error( 'history_job_missing_or_cancelled', 'An unfinished native item has neither an event nor a running worker.' );
				}
				$busy = true;
			}
		}
		return $busy;
	}

	public static function history_enqueue( string $target, int $limit, string $approved_plan, bool $retry_failed = false, string $history_plan = '' ) {
		return self::locked( static function () use ( $target, $limit, $approved_plan, $retry_failed, $history_plan ) {
			$active_run = self::option( 'swq_ml_history_run_' . $target, [] );
			if ( ( $active_run && 'completed' !== $active_run['status'] && $history_plan !== $active_run['plan'] ) || $limit < 1 ) { return new WP_Error( 'swq_history_coordinator_active', 'Use the active history coordinator rather than a second queue.' ); }
			if ( '' !== $history_plan ) {
				// The complete production scope is already frozen. Do not rescan thousands
				// of source groups twice for every single native queue item.
				$id = $active_run['ids'][ $active_run['cursor'] ] ?? 0;
				$source = get_post( $id );
				if ( ! $active_run || 'running' !== $active_run['status'] || 1 !== $limit || $active_run['plan'] !== $history_plan || ! $source instanceof WP_Post || ! hash_equals( $active_run['source_hash'], self::history_source_identity( $source ) ) || pll_get_post( $id, $target ) ) { return new WP_Error( 'swq_history_scope_changed', 'The next source no longer matches the approved immutable scope.' ); }
				$plan = [ 'id' => $history_plan, 'target' => $target, 'source' => self::CANONICAL_TAG_LANGUAGE, 'post_ids' => [ $id ], 'last_job' => self::history_job_status( $target ) ];
			} else {
				$plan = self::history_preview( $target, $limit );
				if ( is_wp_error( $plan ) ) { return $plan; }
			}
			if ( ! hash_equals( $plan['id'], $approved_plan ) || ! $plan['post_ids'] || 'wp_cron' !== SlyTranslate\TranslationQueue::get_transport() ) { return new WP_Error( 'swq_history_plan_invalid', 'An approved current plan, eligible posts and the serialized WP-Cron transport are required.' ); }
			$job = $plan['last_job'];
			if ( $job && ! in_array( $job['status'], [ 'completed', 'cancelled' ], true ) ) { return new WP_Error( 'swq_history_active_job', 'The previous history queue remains active or needs recovery.' ); }
			if ( $job && ( 'cancelled' === $job['status'] || ! empty( $job['failed'] ) || ! empty( $job['skipped'] ) ) && ! $retry_failed ) { return new WP_Error( 'swq_history_retry_confirmation', 'Review the previous native job results before explicitly resuming.' ); }
			$occupied = self::native_occupancy( $target );
			if ( is_wp_error( $occupied ) ) { return $occupied; }
			if ( $occupied ) { return new WP_Error( 'swq_history_queue_busy', 'A valid native task is waiting or running.' ); }
			$result = SWQ_AI_Translation_Pipeline::enqueue_coordinated( $plan['post_ids'], $target, [ 'source_language' => $plan['source'], 'model_slug' => 'gpt-6.2-sol', 'history_plan' => $history_plan ] );
			if ( is_wp_error( $result ) ) { return $result; }
			if ( empty( $result['queued'] ) || empty( $result['job_id'] ) ) { return new WP_Error( 'swq_history_queue_missing', 'Native background queue did not confirm the job.' ); }
			if ( ! self::put_option( 'swq_ml_history_job_' . $target, $result['job_id'] ) ) { return new WP_Error( 'swq_history_job_record_failed', 'Native queue was created; retain the job ID before resuming.', [ 'job_id' => $result['job_id'] ] ); }
			return $plan + [ 'queue' => $result ];
		} );
	}

	/** A fixed, ordered production scope; the existing native queue receives one item at a time. */
	public static function history_run_status( string $target ): array {
		$run = self::option( 'swq_ml_history_run_' . $target, [] );
		if ( ! $run ) { return [ 'status' => 'not_started', 'target' => $target ]; }
		$run['total'] = count( $run['ids'] );
		$run['next_source'] = $run['ids'][ $run['cursor'] ] ?? null;
		$run['remaining'] = $run['total'] - $run['cursor'];
		$run['completed'] = count( $run['published'] );
		$run['native_job'] = self::history_job_status( $target );
		unset( $run['ids'], $run['published'] );
		return $run;
	}

	public static function history_run_start( string $target, string $approved_plan ) {
		return self::locked( static function () use ( $target, $approved_plan ) {
			$plan = self::history_preview( $target, 0 );
			if ( is_wp_error( $plan ) ) { return $plan; }
			$key = 'swq_ml_history_run_' . $target;
			if ( ! current_user_can( 'publish_posts' ) || ! hash_equals( $plan['id'], $approved_plan ) || $plan['anomalies'] || $plan['existing_unpublished'] || ! $plan['post_ids'] || self::option( $key ) || $plan['last_job'] ) {
				return new WP_Error( 'swq_history_start_invalid', 'A current clean full preview, publishing capability and no prior run are required.' );
			}
			$run = [ 'target' => $target, 'status' => 'running', 'plan' => $approved_plan, 'ids' => $plan['post_ids'], 'initial_completed' => $plan['completed'], 'cursor' => 0, 'published' => [], 'reused' => [], 'job_id' => '', 'actor' => get_current_user_id(), 'started_at' => gmdate( 'c' ), 'error' => null ];
			if ( ! self::put_option( $key, $run ) ) { return new WP_Error( 'swq_history_run_save', 'Could not persist the history scope.' ); }
			if ( ! self::schedule_history_run( $target ) ) { return self::history_block( $key, $run, 'history_schedule_failed' ); }
			self::history_tick( $target );
			return self::history_run_status( $target );
		} );
	}

	private static function schedule_history_run( string $target ): bool {
		return (bool) wp_next_scheduled( 'swq_ml_history_tick', [ $target ] ) || true === wp_schedule_event( time() + 60, 'swq_ml_history_five_minutes', 'swq_ml_history_tick', [ $target ], true );
	}

	private static function history_block( string $key, array $run, string $code ): WP_Error {
		$run['status'] = 'blocked';
		$run['error'] = [ 'code' => $code, 'source_id' => $run['ids'][ $run['cursor'] ] ?? null, 'time' => gmdate( 'c' ), 'event_id' => wp_generate_uuid4() ];
		if ( self::put_option( $key, $run ) ) { self::history_notice_ensure( $run ); }
		return new WP_Error( $code, 'History run stopped at its current source; inspect the durable native job and request receipts.' );
	}

	/** The native error message may contain model output or transport details. Only
	 * send an actual error identifier and controlled, human-readable explanations. */
	private static function history_notice_diagnostic( array $run ): array {
		$code = (string) ( $run['error']['code'] ?? 'history_unknown' );
		$native = '';
		$detail = '';
		$diagnosis = [];
		$explanations = [
			'swq_openai_url_drift' => '译后 URL 完整性校验失败，请核对回执和结构边界。',
			'swq_auto_actor_forbidden' => '记录的执行用户没有发布文章的权限。',
			'swq_auto_save_failed' => '原生派发前未能保存源文身份。',
			'swq_auto_schedule_failed' => '翻译调度未确认，请核对任务状态及是否已经派发。',
			'swq_auto_exception' => '执行发生异常，须核实原生队列和请求回执。',
			'swq_auto_transport' => '原生 WP-Cron 队列不可用。',
			'swq_auto_enqueue_unconfirmed' => '派发未确认，必须先核实原生队列，不能直接恢复。',
			'swq_auto_source_changed' => '原文、目标或自动翻译资格发生变化，请核对最新任务。',
			'swq_auto_empty_source' => '原文标题或正文为空，已保留现有译文。请核实并修正原文。',
			'swq_auto_job_missing' => '原生任务丢失或已取消。',
			'swq_auto_job_identity' => '原生任务身份不匹配。',
			'swq_auto_existing_target' => '目标译文已存在，须先人工核实。',
			'swq_auto_term_incomplete' => '未能确认目标术语关联。',
			'history_public_http' => '发布后源站 HTTP 验收失败，请先检查已有译文和回执。',
			'history_public_canonical' => '发布后规范地址与正式链接不符。',
			'swq_url_source_boundary_ambiguous' => '原文 URI 边界不明确，翻译前安全阻断。',
			'swq_openai_markup_drift' => '原文 HTML 或短代码结构校验失败。',
			'swq_full_article_token_validation_failed' => '受保护内容标记的完整性校验失败。',
			'swq_openai_tail_guard_invalid' => '模型未返回完整的正文结束标记。',
			'swq_openai_output_truncated' => '模型输出达到完成令牌上限。',
			'swq_openai_http_error' => '模型 API 返回非成功 HTTP 状态。',
			'prompt_network_error' => '模型请求发生网络错误。先核对连接诊断和回执，尚未确认的请求须单独审核，不能直接重发。',
			'swq_history_api_unconfirmed' => '原付费请求没有已核实的响应，需要检查回执后才能恢复。',
			'swq_history_api_receipt_failed' => '无法持久化或验证 API 请求回执。',
			'swq_article_not_reserved' => '当前单元在本地预约前停止，未发送。请核对任务、文章身份和既有回执后再恢复。',
			'swq_field_translation_failed' => '标题、摘要或其他单字段翻译校验失败。',
			'history_source_changed' => '原文内容身份或发布资格发生变化。',
			'history_publish_identity' => '发布前核对失败，请检查源文和译文的发布资格、密码、语言关联和回执。',
			'history_job_missing_or_cancelled' => '原生后台任务缺失或已取消。',
			'history_existing_target_requires_review' => '已存在的目标语言文章需要人工检查。',
		];
		if ( in_array( $code, [ 'history_native_item_failed', 'swq_auto_native_failed' ], true ) && ! empty( $run['job_id'] ) ) {
			$job = self::history_native_job( $run['job_id'] );
			foreach ( $job['results'] ?? [] as $result ) {
				if ( (int) $result['source_post_id'] !== (int) $run['error']['source_id'] || ! in_array( $result['status'], [ 'failed', 'skipped' ], true ) ) { continue; }
				$native = (string) ( $result['error_code'] ?? '' );
				// Older receipts contain only an error message. Recognize exact known
				// messages; never guess a code from an arbitrary provider response.
				if ( '' === $native ) {
					$native = [
						'URL integrity verification failed. Review the recorded evidence.' => 'swq_openai_url_drift',
						'One or more original URLs or query parameters changed during translation.' => 'swq_openai_url_drift',
						'Original HTML tags or shortcodes changed during translation.' => 'swq_openai_markup_drift',
					][ $result['error'] ?? '' ] ?? '';
				}
				if ( in_array( $run['notice_kind'] ?? '', [ 'post', 'overwrite' ], true ) && self::connection_failure( $result ) ) {
					$diagnosis['connection'] = 'not_submitted' === ( $result['connection_failure']['classification'] ?? '' ) ? 'not_submitted' : 'uncertain';
					$detail = 'not_submitted' === $diagnosis['connection']
						? ' 连接失败发生在提交前，已停止自动重试。'
						: ' 请求是否提交尚未确认，禁止自动重发。';
				} elseif ( 'swq_openai_http_error' === $native && preg_match( '/\AGPT-6\.2 Sol returned HTTP ([1-5][0-9]{2})\.\z/', $result['error'] ?? '', $match ) ) {
					$detail = ' HTTP ' . $match[1] . '。';
				} elseif ( 'swq_field_translation_failed' === $native && preg_match( '/\breason=([a-z0-9_]{1,100})\./D', $result['error'] ?? '', $match ) ) {
					$detail = ' 校验原因代码：' . $match[1] . '。';
				}
				if ( in_array( $native, [ 'swq_openai_url_drift', 'swq_url_source_boundary_ambiguous' ], true ) ) {
					$diagnosis = $result['history_diagnosis'] ?? [];
				}
				break;
			}
		}
		$native = preg_match( '/\A[a-zA-Z0-9_.-]{1,100}\z/', $native ) ? $native : '';
		$code = preg_match( '/\A[a-zA-Z0-9_.-]{1,100}\z/', $code ) ? $code : 'history_unknown';
		return [ $code, $native, ( $explanations[ $native ?: $code ] ?? '请查看原生任务及翻译日志中的实际诊断信息。' ) . $detail, $diagnosis ];
	}

	private static function history_notice_schedule( string $id, int $when ): void {
		if ( ! wp_next_scheduled( self::HISTORY_NOTICE_HOOK, [ $id ] ) && true !== wp_schedule_single_event( max( time(), $when ), self::HISTORY_NOTICE_HOOK, [ $id ], true ) ) {
			error_log( 'SWQ history notice scheduling failed: ' . $id );
		}
	}

	/** Persist a notification independently of the history plan, before returning
	 * from a blocked transition. Existing blocked runs use the same durable key. */
	private static function history_notice_ensure( array $run ): void {
		try {
			$is_task = isset( $run['task_key'] );
			if ( ( ! $is_task && 'blocked' !== ( $run['status'] ?? '' ) ) || self::HISTORY_NOTICE_SMTP_ADDRESS !== self::option( self::HISTORY_NOTICE_EMAIL, '' ) ) { return; }
			$id = hash( 'sha256', serialize( [ $run['target'], $run['task_key'] ?? $run['plan'], $run['cursor'] ?? 0, $run['job_id'], $run['error'] ] ) );
			$key = self::HISTORY_NOTICE_PREFIX . $id;
			$notice = self::option( $key, [] );
			if ( ! $notice ) {
				$source_id = (int) ( $run['error']['source_id'] ?? 0 );
				$kind = $run['notice_kind'] ?? 'history';
				$term = 'term' === $kind ? get_term( $source_id ) : null;
				$source = $source_id && 'term' !== $kind ? get_post( $source_id ) : null;
				[ $code, $native, $explanation, $diagnosis ] = self::history_notice_diagnostic( $run );
				$time = strtotime( $run['error']['time'] ?? '' );
				$notice = [
					'target' => $run['target'], 'source_id' => $source_id,
					'time' => $time ?: time(), 'title' => $source instanceof WP_Post ? wp_strip_all_tags( $source->post_title ) : '原文不存在',
					'url' => $source instanceof WP_Post ? (string) get_permalink( $source ) : '',
					'edit_url' => $source_id ? admin_url( 'post.php?post=' . $source_id . '&action=edit' ) : '',
					'completed' => $is_task ? 0 : count( $run['published'] ), 'remaining' => $is_task ? 1 : count( $run['ids'] ) - $run['cursor'],
					'kind' => $kind, 'job_id' => $run['job_id'] ?? '',
					'code' => $code, 'native_code' => $native, 'explanation' => $explanation,
					'status' => 'pending', 'attempts' => 0, 'next_at' => time(),
				];
				if ( $is_task ) {
					$notice['task_key'] = $run['task_key'];
					$notice['event_id'] = $run['error']['event_id'];
					$notice['term_id'] = $run['term_id'];
					if ( isset( $diagnosis['connection'] ) ) { $notice['connection'] = $diagnosis['connection']; }
				}
				if ( 'term' === $kind ) {
					$link = $term instanceof WP_Term ? get_term_link( $term ) : '';
					$notice['title'] = $term instanceof WP_Term ? wp_strip_all_tags( $term->name ) : '术语不存在';
					$notice['url'] = is_string( $link ) ? $link : '';
					$notice['edit_url'] = $term instanceof WP_Term ? admin_url( 'term.php?taxonomy=' . $term->taxonomy . '&tag_ID=' . $source_id ) : '';
				}
				if ( $source instanceof WP_Post && ( $run['source_hash'] ?? '' ) === self::history_source_identity( $source )
					&& ( $diagnosis['body_sha256'] ?? '' ) === hash( 'sha256', $source->post_content )
					&& ( $diagnosis['target'] ?? '' ) === $run['target'] && ! empty( $diagnosis['lines'] ) ) {
					$notice['diagnosis_lines'] = $diagnosis['lines'];
					$notice['diagnosis_source_hash'] = $run['source_hash'];
				}
				// Never reset a delivery that another process already claimed.
				if ( ! add_option( $key, $notice, '', false ) ) { return; }
			}
			if ( in_array( $notice['status'], [ 'pending', 'sending' ], true ) ) { self::history_notice_schedule( $id, $notice['next_at'] ); }
		} catch ( Throwable $e ) {
			// Notification storage and scheduling must never change a translation result.
			error_log( 'SWQ history notice could not be queued.' );
		}
	}

	/** Only transitions recorded by this version carry an event. A later
	 * coordinator can finish scheduling the same failure without backfilling. */
	private static function auto_notice_ensure( string $key, array $task, string $target ): void {
		$entry = $task['targets'][$target];
		if ( 'failed' !== $entry['status'] || empty( $entry['failure_event'] ) ) { return; }
		$kind = $task['kind'];
		if ( 'ordinary' === $kind && ! empty( $task['options']['overwrite'] ) ) { $kind = 'overwrite'; }
		self::history_notice_ensure( [
			'task_key' => $key, 'target' => $target, 'notice_kind' => $kind, 'term_id' => $task['term_id'] ?? 0,
			'job_id' => $entry['job_id'] ?? '', 'source_hash' => $entry['source_hash'] ?? '',
			'error' => [ 'source_id' => $task['source_id'], 'code' => $entry['error'] ] + $entry['failure_event'],
		] );
	}

	/** A private, non-symlink, owner-only password file outside the web root. */
	private static function history_notice_smtp_password( string $path ): ?string {
		$directory = dirname( $path );
		clearstatcache( true, $path );
		if ( ! function_exists( 'posix_geteuid' ) || realpath( $path ) !== $path || ! is_file( $path ) || realpath( $directory ) !== $directory ) { return null; }
		$uid = posix_geteuid();
		if ( fileowner( $path ) !== $uid || fileowner( $directory ) !== $uid || ( fileperms( $path ) & 0777 ) !== 0600 || ( fileperms( $directory ) & 0777 ) !== 0700 ) { return null; }
		$password = @file_get_contents( $path, false, null, 0, 1025 );
		if ( ! is_string( $password ) || '' === $password || strlen( $password ) > 1024 || preg_match( '/[\x00\r\n]/', $password ) ) { return null; }
		return $password;
	}

	/** Use the WordPress-bundled PHPMailer in an independent SMTP instance.
	 * No wp_mail filters, shared mailer, local sendmail or alternative transport. */
	private static function history_notice_smtp_mailer( #[\SensitiveParameter] string $password, string $to, string $subject, string $body ): PHPMailer\PHPMailer\PHPMailer {
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\PHPMailer' ) ) { require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php'; }
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\SMTP' ) ) { require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php'; }
		if ( ! class_exists( 'PHPMailer\\PHPMailer\\Exception' ) ) { require_once ABSPATH . WPINC . '/PHPMailer/Exception.php'; }
		$mailer = new PHPMailer\PHPMailer\PHPMailer( false );
		$mailer->isSMTP();
		$mailer->Host = self::HISTORY_NOTICE_SMTP_HOST;
		$mailer->Port = self::HISTORY_NOTICE_SMTP_PORT;
		$mailer->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
		$mailer->SMTPAutoTLS = false;
		$mailer->SMTPAuth = true;
		$mailer->Username = self::HISTORY_NOTICE_SMTP_ADDRESS;
		$mailer->Password = $password;
		$mailer->SMTPDebug = 0;
		$mailer->SMTPKeepAlive = false;
		$mailer->Timeout = self::HISTORY_NOTICE_SMTP_TIMEOUT;
		$smtp = $mailer->getSMTPInstance();
		$smtp->setTimeout( self::HISTORY_NOTICE_SMTP_TIMEOUT );
		$smtp->Timelimit = self::HISTORY_NOTICE_SMTP_TIMEOUT;
		$mailer->SMTPOptions = [ 'ssl' => [ 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false, 'peer_name' => self::HISTORY_NOTICE_SMTP_HOST ] ];
		$mailer->CharSet = 'UTF-8';
		$mailer->isHTML( false );
		$mailer->setFrom( self::HISTORY_NOTICE_SMTP_ADDRESS, '博客历史翻译通知' );
		$mailer->addAddress( $to );
		$mailer->Subject = $subject;
		$mailer->Body = $body;
		return $mailer;
	}

	/** Return only a controlled delivery status; never log SMTP replies or secrets. */
	private static function history_notice_smtp_send( string $to, string $subject, string $body ): string {
		$password = self::history_notice_smtp_password( self::HISTORY_NOTICE_SMTP_PASSWORD_FILE );
		if ( null === $password || self::HISTORY_NOTICE_SMTP_ADDRESS !== $to ) { return 'configuration_error'; }
		$mailer = self::history_notice_smtp_mailer( $password, $to, $subject, $body );
		unset( $password );
		try {
			return $mailer->send() ? 'accepted' : 'failed';
		} finally {
			$mailer->Password = '';
			$mailer->smtpClose();
		}
	}

	/** A separate, explicitly invoked CLI acceptance test, with no translation writes. */
	public static function history_notice_smtp_test() {
		if ( PHP_SAPI !== 'cli' || ! current_user_can( 'manage_options' ) ) { return new WP_Error( 'swq_history_notice_forbidden', 'The SMTP test requires an authorized CLI administrator.' ); }
		try {
			$result = self::history_notice_smtp_send( self::HISTORY_NOTICE_SMTP_ADDRESS, '[博客历史翻译通知] SMTP 投递测试', '这是一封 P9 独立 SMTP 投递测试邮件，请确认实际收到。' );
		} catch ( Throwable $e ) {
			$result = 'uncertain';
		}
		return 'accepted' === $result ? [ 'status' => 'accepted', 'recipient' => self::HISTORY_NOTICE_SMTP_ADDRESS ] : new WP_Error( 'swq_history_notice_smtp_' . $result, 'The SMTP test was not confirmed accepted. Check credentials and transport settings locally.' );
	}

	/** Separate CLI Cron event, never a mail request under the translation mutex.
	 * Persist the claim before SMTP. An interrupted send is ambiguous and is
	 * recorded for review rather than automatically risking a duplicate message. */
	public static function history_notice_send( string $id, ?callable $deliver = null ): void {
		if ( PHP_SAPI !== 'cli' || self::$locked || ! preg_match( '/\A[a-f0-9]{64}\z/', $id ) ) { return; }
		global $wpdb;
		$lock = 'swq_notice_' . substr( hash( 'sha256', $wpdb->dbname . ':' . $wpdb->prefix . ':' . $id ), 0, 48 );
		if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) { return; }
		$key = self::HISTORY_NOTICE_PREFIX . $id;
		try {
			$notice = self::option( $key, [] );
			if ( ! $notice || ! in_array( $notice['status'], [ 'pending', 'sending' ], true ) ) { return; }
			if ( 'sending' === $notice['status'] ) {
				$notice['status'] = 'uncertain';
				if ( self::put_option( $key, $notice ) ) { wp_clear_scheduled_hook( self::HISTORY_NOTICE_HOOK, [ $id ] ); }
				return;
			}
			if ( $notice['next_at'] > time() ) { self::history_notice_schedule( $id, $notice['next_at'] ); return; }
			if ( isset( $notice['task_key'], $notice['event_id'] ) ) {
				$task = self::option( $notice['task_key'], [] );
				$current = $task['targets'][$notice['target']] ?? [];
				if ( 'failed' !== ( $current['status'] ?? '' ) || $notice['event_id'] !== ( $current['failure_event']['event_id'] ?? '' ) ) {
					$notice['status'] = 'superseded';
					if ( self::put_option( $key, $notice ) ) { wp_clear_scheduled_hook( self::HISTORY_NOTICE_HOOK, [ $id ] ); }
					return;
				}
			}
			$to = self::option( self::HISTORY_NOTICE_EMAIL, '' );
			if ( self::HISTORY_NOTICE_SMTP_ADDRESS !== $to ) { return; }
			++$notice['attempts'];
			$notice['status'] = 'sending';
			$notice['last_attempt_at'] = time();
			$notice['next_at'] = time() + ( 1 === $notice['attempts'] ? 300 : 900 );
			if ( ! self::put_option( $key, $notice ) ) { return; }
			// A durable follow-up also handles a process interruption before the
			// result is saved. Completed events make this callback a no-op.
			self::history_notice_schedule( $id, $notice['next_at'] );
			// Older pending ordinary/history notices predate the explicit kind.
			$kind = $notice['kind'] ?? ( isset( $notice['task_key'] ) ? 'ordinary' : 'history' );
			$label = [
				'history' => '历史文章翻译', 'post' => '新文章自动翻译', 'ordinary' => '普通文章翻译',
				'overwrite' => '覆盖翻译', 'term' => '术语自动翻译', 'tag' => '文章标签自动翻译',
			][$kind];
			$lines = [
				$label . '失败，请核实后按正式流程处理。',
				'目标语言：' . $notice['target'],
				'失败时间（北京时间）：' . wp_date( 'Y-m-d H:i:s', $notice['time'], new DateTimeZone( 'Asia/Shanghai' ) ),
				( 'term' === $kind ? '中文术语 ID：' : '中文文章 ID：' ) . $notice['source_id'],
				( 'term' === $kind ? '中文术语：' : '中文标题：' ) . $notice['title'],
				'正式访问地址：' . $notice['url'], '后台编辑地址：' . $notice['edit_url'],
			];
			if ( 'tag' === $kind ) { $lines[] = '标签 ID：' . $notice['term_id']; }
			if ( isset( $notice['task_key'] ) ) {
				$lines[] = '任务：' . $notice['task_key'];
				$resume = 'wp swq multilingual auto resume --task=' . $notice['task_key'];
			} else {
				$lines[] = '已完成：' . $notice['completed'];
				$lines[] = '剩余：' . $notice['remaining'];
				$resume = 'wp swq multilingual history-run resume';
			}
			$body = implode( "\n", array_merge( $lines, [
				'原生任务 ID：' . ( ! empty( $notice['job_id'] ) ? $notice['job_id'] : '未记录' ),
				'任务错误：' . $notice['code'],
				'底层错误：' . ( $notice['native_code'] ?: '未记录独立的底层错误码' ),
				'说明：' . $notice['explanation'], '通知事件：' . $id,
				'先核对任务、原生队列、已有译文和付费回执。派发或请求未确认时禁止直接重试。',
				isset( $notice['connection'] )
					? '先进行只读审核，确认回执并获得单次授权后才能恢复。审核命令为 wp swq multilingual auto review-connection --task=' . $notice['task_key'] . ' --target=' . $notice['target']
					: '仅在满足恢复条件并获授权后使用 ' . $resume . ' --target=' . $notice['target'],
			] ) );
			if ( ! empty( $notice['diagnosis_lines'] ) ) {
				$source = get_post( $notice['source_id'] );
				if ( $source instanceof WP_Post && $notice['diagnosis_source_hash'] === self::history_source_identity( $source ) ) {
					// Pending notices from earlier releases may include a literal source URL.
					$lines = array_map( static fn( $line ) => explode( '，原始片段：', $line, 2 )[0], $notice['diagnosis_lines'] );
					$body .= "\n\n" . implode( "\n", $lines );
				} else {
					$body .= "\n\n原文身份已变化，阻断时的诊断已过期。请核实最新原文及正式恢复条件。";
				}
			} else {
				$body .= "\n\n现有证据不足以确定当前原文需要修改。请先核实原生任务、源文身份及已有回执。";
			}
			$deliver = $deliver ?? [ self::class, 'history_notice_smtp_send' ];
			try {
				$result = $deliver( $to, '[博客' . $label . '失败] ' . $notice['target'] . ' / ID ' . $notice['source_id'], $body );
				$notice['status'] = 'accepted' === $result ? 'accepted' : ( $notice['attempts'] >= self::HISTORY_NOTICE_ATTEMPTS ? 'exhausted' : 'pending' );
				if ( 'accepted' === $result ) { unset( $notice['last_failure'] ); }
				else { $notice['last_failure'] = 'configuration_error' === $result ? 'smtp_configuration_error' : 'smtp_failed'; }
			} catch ( Throwable $e ) {
				$notice['status'] = 'uncertain';
				$notice['last_failure'] = 'smtp_outcome_uncertain';
			}
			if ( self::put_option( $key, $notice ) && 'pending' !== $notice['status'] ) { wp_clear_scheduled_hook( self::HISTORY_NOTICE_HOOK, [ $id ] ); }
		} catch ( Throwable $e ) {
			error_log( 'SWQ history notice execution needs review: ' . $id );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function history_run_control( string $target, string $action ) {
		return self::locked( static function () use ( $target, $action ) {
			$key = 'swq_ml_history_run_' . $target;
			$run = self::option( $key, [] );
			if ( ! current_user_can( 'publish_posts' ) || ! $run || ! in_array( $action, [ 'pause', 'resume' ], true ) || 'completed' === $run['status'] ) { return new WP_Error( 'swq_history_control_invalid', 'No controllable history run.' ); }
			self::history_notice_ensure( $run );
			if ( 'pause' === $action ) {
				$run['status'] = 'paused';
			} else {
				if ( 'blocked' === $run['status'] && $run['job_id'] ) {
					$job = self::history_native_job( $run['job_id'] );
					if ( $job && 'completed' === $job['status'] && $job['failed'] ) {
						$id = $run['ids'][ $run['cursor'] ];
						if ( pll_get_post( $id, $target ) ) { return new WP_Error( 'swq_history_partial_target', 'A failed job has a target object; inspect it before resuming.' ); }
						$run['job_id'] = '';
						$run['retry_failed'] = true;
						$run['retry_source_id'] = $id;
					}
				}
				$run['status'] = 'running';
				$run['error'] = null;
			}
			if ( ! self::put_option( $key, $run ) ) { return new WP_Error( 'swq_history_run_save', 'Could not persist the history control.' ); }
			if ( 'resume' === $action ) {
				if ( ! self::schedule_history_run( $target ) ) { return self::history_block( $key, $run, 'history_schedule_failed' ); }
				self::history_tick( $target );
			}
			return self::history_run_status( $target );
		} );
	}

	private static function history_native_job( string $job_id ): ?array {
		$job = self::option( 'slytranslate_queue_job_' . $job_id );
		return is_array( $job ) ? $job : null;
	}

	private static function history_source_identity( WP_Post $source ): string {
		return hash( 'sha256', serialize( [ $source->ID, $source->post_status, $source->post_title, $source->post_excerpt, $source->post_content, $source->post_date, $source->post_date_gmt ] ) );
	}

	/** Public eligibility is live state, not part of a stored plan or paid request key. */
	public static function queued_source_current( int $id, string $hash ): bool {
		$source = self::fresh_post( $id );
		return $source && self::update_source( $id ) && hash_equals( $hash, self::history_source_identity( $source ) );
	}

	/** The native worker may be delivered by cron again; only this run's current job may proceed. */
	public static function history_worker_scope( string $target, string $job_id, int $source_id, string $plan ): ?array {
		$run = self::option( 'swq_ml_history_run_' . $target, [] );
		if ( '' === $plan ) { return null; }
		if ( ! $run || $plan !== $run['plan'] ) { return [ 'allowed' => false ]; }
		if ( '' === $run['job_id'] && 'running' === $run['status'] && $source_id === ( $run['ids'][ $run['cursor'] ] ?? null ) && ! empty( $run['source_hash'] ) ) {
			// Recover a native enqueue that committed just before the coordinator's job pointer.
			self::locked( static function () use ( $target, $source_id, $job_id, $plan ) {
				$key = 'swq_ml_history_run_' . $target; $fresh = self::option( $key, [] );
				if ( $fresh && '' === $fresh['job_id'] && 'running' === $fresh['status'] && $plan === $fresh['plan'] && $source_id === ( $fresh['ids'][ $fresh['cursor'] ] ?? null ) ) {
					$fresh['job_id'] = $job_id;
					self::put_option( $key, $fresh );
					self::put_option( 'swq_ml_history_job_' . $target, $job_id );
				}
			} );
			$run = self::option( 'swq_ml_history_run_' . $target, [] );
		}
		if ( $job_id !== $run['job_id'] ) { return [ 'allowed' => false ]; }
		if ( 'running' !== $run['status'] || $source_id !== ( $run['ids'][ $run['cursor'] ] ?? null ) ) { return [ 'allowed' => false ]; }
		$stale = ! self::queued_source_current( $source_id, $run['source_hash'] );
		return [ 'cursor' => $run['cursor'], 'source_group' => $run['source_group'], 'article_id' => $source_id, 'article_hash' => $run['source_hash'], 'allowed' => ! $stale, 'stale' => $stale, 'source_id' => $source_id, 'target' => $target, 'plan' => $run['plan'], 'retry_confirmed' => $source_id === ( $run['retry_source_id'] ?? 0 ) ];
	}

	/** The configured opt-in set is intersected with the currently registered languages. */
	public static function auto_configured(): bool { return (bool) self::option( 'swq_ml_auto_coordinator', '' ); }

	public static function auto_targets(): array {
		if ( ! function_exists( 'pll_languages_list' ) || ! self::option( 'swq_ml_auto_coordinator', '' ) ) { return []; }
		return array_values( array_diff( array_intersect( (array) pll_languages_list( [ 'fields' => 'slug' ] ), (array) self::option( 'swq_ml_auto_targets', [] ) ), [ self::CANONICAL_TAG_LANGUAGE ] ) );
	}

	private static function auto_enabled( string $kind ): bool {
		return (bool) self::auto_targets() && '1' === self::option( 'post' === $kind ? 'slytranslate_new_post' : 'slytranslate_translate_terms', '0' );
	}

	public static function ordinary_queue_required( string $target ): bool {
		$run = self::option( 'swq_ml_history_run_' . $target, [] );
		return in_array( $run['status'] ?? '', [ 'running', 'paused', 'blocked' ], true ) || self::ordinary_pending( $target );
	}

	/** Ordinary requests use the existing task store. An option's insertion
	 * order is stable across processes, including multiple jobs in one second. */
	public static function submit_ordinary( int $id, string $target, array $options, ?WP_Post $edit = null ) {
		return self::locked( static function () use ( $id, $target, $options, $edit ) {
			$source = self::fresh_post( $id );
			if ( $edit && ( ! $source || self::edit_hash( $source ) !== self::edit_hash( $edit ) || ! self::update_source( $id ) ) ) {
				return false; // A later editor request already owns the current bytes.
			}
			$group = self::group( 'post', $id );
			$actor = get_current_user_id();
			if ( is_wp_error( $group ) ) { return $group; }
			$existing = (int) ( $group[$target] ?? 0 );
			if ( ! $source instanceof WP_Post || ! $actor || ! current_user_can( 'edit_post', $id )
				|| ! in_array( $target, pll_languages_list( [ 'fields' => 'slug' ] ), true ) || $id === $existing ) {
				return new WP_Error( 'swq_ordinary_invalid', 'An editable source and a distinct registered target are required.' );
			}
			if ( $edit && ( ! $existing || ! self::public_post( self::fresh_post( $existing ) ) || ! current_user_can( 'edit_post', $existing ) ) ) {
				return false;
			}
			if ( ! empty( $options['overwrite'] ) && ! $existing ) { return new WP_Error( 'swq_overwrite_target_missing', 'An overwrite requires an existing linked target.' ); }
			if ( $existing && empty( $options['overwrite'] ) ) { return new WP_Error( 'translation_exists', 'A target translation already exists.' ); }
			if ( $existing && ! current_user_can( 'edit_post', $existing ) ) { return new WP_Error( 'forbidden_post', 'The target cannot be edited.' ); }
			if ( ! $edit && 'wp_cron' !== SlyTranslate\TranslationQueue::get_transport() ) { return new WP_Error( 'swq_auto_transport', 'The native queue is unavailable.' ); }
			$run = $existing ? [] : self::option( 'swq_ml_history_run_' . $target, [] );
			if ( ! $existing && in_array( $id, array_slice( $run['ids'] ?? [], $run['cursor'] ?? 0 ), true ) ) {
				return new WP_Error( 'swq_ordinary_history_conflict', 'This source is already owned by the history plan.' );
			}
			$hash = $edit ? self::edit_hash( $source ) : self::history_source_identity( $source );
			$entry = [ 'status' => 'pending', 'source_hash' => $hash, 'source_group' => $group, 'target_id' => $existing ];
			if ( $existing ) {
				$translated = self::fresh_post( $existing );
				if ( ! $translated ) { return new WP_Error( 'swq_overwrite_target_missing', 'The overwrite target is missing.' ); }
				$entry['target_hash'] = self::target_hash( $translated );
			}
			$prefix = 'swq_ml_auto_task_ordinary_' . $id . '_' . $target . '_';
			$newer = false;
			foreach ( array_reverse( self::auto_task_keys( $prefix ) ) as $key ) {
				$task = self::option( $key, [] );
				$prior = $task['targets'][$target] ?? [];
				// An older failure is audit history, not a veto on a new edit after a later request.
				if ( $edit && $newer && 'failed' === ( $prior['status'] ?? '' ) ) { continue; }
				$newer = true;
				if ( ! in_array( $prior['status'] ?? '', [ 'pending', 'queued', 'enqueuing', 'failed' ], true ) ) { continue; }
				$automatic = ! empty( $task['automatic_update'] );
				if ( $edit ) {
					// Never change an issued job, a confirmed replay or a manual request.
					if ( ! $automatic ) {
						if ( $prior['source_hash'] !== self::history_source_identity( $source ) ) { continue; }
						if ( empty( $task['options']['overwrite'] ) || $prior['target_id'] !== $existing ) {
							return new WP_Error( 'swq_ordinary_conflict', 'Check the existing request before overwrite.' );
						}
					} elseif ( 'pending' === $prior['status'] && empty( $prior['job_id'] ) && empty( $prior['retry_confirmed'] )
						&& $prior['target_hash'] === $entry['target_hash'] && ! array_diff_assoc( $prior['source_group'], $group ) ) {
						$task['targets'][$target] = $entry;
						$task['actor'] = $actor;
						if ( ! self::put_option( $key, $task ) ) { return new WP_Error( 'swq_auto_save_failed', 'Check the persisted update before retrying.' ); }
						return self::schedule_ordinary( $key, $task, $target );
					} elseif ( $prior['source_hash'] !== $entry['source_hash'] ) {
						continue; // A different revision gets an independent FIFO successor.
					}
					// Never silently accept an old failure as a new submission.
					if ( 'failed' === $prior['status'] ) {
						return new WP_Error( 'swq_ordinary_conflict', 'Review the failed task and receipts before resuming.' );
					}
					return [ 'task_key' => $key, 'status' => $prior['status'], 'job_id' => $prior['job_id'] ?? '' ];
				}
				if ( 'failed' === $prior['status'] && $prior['source_hash'] !== ( $automatic ? self::edit_hash( $source ) : $entry['source_hash'] ) ) { continue; }
				if ( ! $automatic && 'failed' !== $prior['status'] && $prior['source_hash'] === $entry['source_hash'] && $prior['source_group'] === $group && $task['options'] === $options && $task['actor'] === $actor ) {
					return [ 'task_key' => $key, 'status' => $prior['status'], 'job_id' => $prior['job_id'] ?? '' ];
				}
				return new WP_Error( 'swq_ordinary_conflict', 'Review the existing task for this source and target before submitting a different request.' );
			}
			$key = $prefix . wp_generate_uuid4();
			$task = [ 'kind' => 'ordinary', 'source_id' => $id, 'actor' => $actor, 'targets' => [ $target => $entry ], 'options' => $options, 'created_at' => gmdate( 'c' ) ];
			if ( $edit ) { $task['automatic_update'] = true; }
			if ( ! add_option( $key, $task, '', false ) ) { return new WP_Error( 'swq_auto_save_failed', 'Could not record the task.' ); }
			return self::schedule_ordinary( $key, $task, $target );
		} );
	}

	private static function schedule_ordinary( string $key, array $task, string $target ) {
		if ( self::schedule_history_run( $target ) ) { return [ 'task_key' => $key, 'status' => 'pending', 'job_id' => '' ]; }
		if ( ! empty( $task['automatic_update'] ) ) {
			// Still under the admission lock. No native job has been dispatched.
			$task['targets'][$target]['status'] = 'failed';
			$task['targets'][$target]['error'] = 'swq_auto_schedule_failed';
			$task['targets'][$target]['failure_event'] = [ 'time' => gmdate( 'c' ), 'event_id' => wp_generate_uuid4() ];
			if ( self::put_option( $key, $task ) ) { self::auto_notice_ensure( $key, $task, $target ); }
		}
		return new WP_Error( 'swq_auto_schedule_failed', 'Check the persisted task before retrying.', [ 'task_key' => $key ] );
	}

	private static function fresh_post( int $id ): ?WP_Post {
		wp_cache_delete( $id, 'posts' );
		return get_post( $id );
	}

	private static function edit_hash( WP_Post $post ): string {
		return hash( 'sha256', serialize( [ $post->post_title, $post->post_excerpt, $post->post_content ] ) );
	}

	private static function target_hash( WP_Post $post ): string {
		return hash( 'sha256', serialize( [ self::history_source_identity( $post ), $post->post_name, $post->post_author ] ) );
	}

	private static function public_post( ?WP_Post $post ): bool {
		return $post && 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password;
	}

	private static function update_source( int $id ): bool {
		return self::auto_source_valid( [ 'kind' => 'post', 'source_id' => $id ] ) && current_user_can( 'publish_posts' )
			&& ! ( function_exists( 'swq_blocked_posts_404_is_blocked' ) && swq_blocked_posts_404_is_blocked( $id ) );
	}

	private static function ordinary_identity( array $task, string $target, array $entry ): bool {
		$id = $task['source_id'];
		$source = self::fresh_post( $id );
		$existing = $entry['target_id'] ? self::fresh_post( $entry['target_id'] ) : null;
		$group = self::group( 'post', $id );
		if ( ! $source || is_wp_error( $group ) || (int) ( $group[$target] ?? 0 ) !== $entry['target_id']
			|| ! current_user_can( 'edit_post', $id ) || ( $entry['target_id'] && ! current_user_can( 'edit_post', $entry['target_id'] ) ) ) { return false; }
		if ( empty( $task['automatic_update'] ) ) {
			return $entry['source_group'] === $group && hash_equals( $entry['source_hash'], self::history_source_identity( $source ) )
				&& ( ! isset( $entry['target_hash'] ) || ( $existing && hash_equals( $entry['target_hash'], self::target_hash( $existing ) ) ) );
		}
		return self::auto_enabled( 'post' ) && in_array( $target, self::auto_targets(), true ) && self::update_source( $id )
			&& ! array_diff_assoc( $entry['source_group'], $group ) && self::public_post( $existing )
			&& hash_equals( $entry['source_hash'], self::edit_hash( $source ) ) && hash_equals( $entry['target_hash'], self::target_hash( $existing ) );
	}

	/** Recheck the authenticated worker's immutable input before transport and the actual UPDATE. */
	public static function overwrite_current( array $scope ): bool {
		$task = self::option( $scope['overwrite_key'], [] );
		$entry = $task['targets'][$scope['target']] ?? [];
		return 'queued' === ( $entry['status'] ?? '' ) && $scope['job_id'] === $entry['job_id']
			&& $task['source_id'] === $scope['source_id'] && get_current_user_id() === $task['actor']
			&& self::ordinary_identity( $task, $scope['target'], $entry );
	}

	private static function auto_updated_post( WP_Post $post, WP_Post $previous ): void {
		$id = $post->ID;
		if ( ( class_exists( 'SWQ_Internal_Link_Repair', false ) && SWQ_Internal_Link_Repair::saving( $id ) )
			|| self::$locked || ! self::public_post( $previous ) || ! self::public_post( $post )
			|| ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $id ) || wp_is_post_autosave( $id )
			|| ( $post->post_title === $previous->post_title && $post->post_excerpt === $previous->post_excerpt && $post->post_content === $previous->post_content )
			|| ! self::auto_enabled( 'post' )
			|| ! current_user_can( 'edit_post', $id ) || ! self::update_source( $id ) ) { return; }

		// Same background admission as translate_bulk. No model or native worker in this request.
		$options = [ 'source_language' => self::CANONICAL_TAG_LANGUAGE, 'overwrite' => true, 'model_slug' => 'gpt-6.2-sol' ];
		$errors = [];
		foreach ( self::auto_targets() as $target ) {
			$result = self::submit_ordinary( $id, $target, $options, $post );
			if ( is_wp_error( $result ) ) { $errors[] = $target . ' ' . $result->get_error_code(); }
		}
		if ( $errors ) {
			// wp_after_insert_post runs after the editor's write has succeeded.
			$diagnostic = implode( ', ', $errors );
			error_log( 'SWQ post saved, check multilingual auto status for post ' . $id . ': ' . $diagnostic );
			add_filter( 'rest_prepare_post', static function ( $response, $saved, $request ) use ( $id, $diagnostic ) {
				if ( $saved->ID === $id && 'edit' === $request['context'] ) { $response->header( 'X-SWQ-Translation-Error', $diagnostic ); }
				return $response;
			}, 10, 3 );
		}
	}

	/** Save only an identity during an editor request. The existing CLI coordinator does all generation. */
	private static function auto_record( string $kind, int $id, int $actor, int $term_id = 0, array $initial_tags = [] ): bool {
		if ( ! $actor || ! self::auto_enabled( $kind ) ) { return false; }
		$key = 'swq_ml_auto_task_' . $kind . '_' . $id . ( $term_id ? '_' . $term_id : '' );
		$targets = array_fill_keys( self::auto_targets(), [ 'status' => 'pending' ] );
		$task = [ 'kind' => $kind, 'source_id' => $id, 'term_id' => $term_id, 'actor' => $actor, 'targets' => $targets, 'created_at' => gmdate( 'c' ) ];
		if ( 'post' === $kind && $initial_tags ) { $task['initial_tags'] = array_map( 'intval', $initial_tags ); }
		if ( ! add_option( $key, $task, '', false ) && ! self::option( $key ) ) { error_log( 'SWQ automatic task could not be recorded: ' . $key ); return false; }
		$coordinator = (string) self::option( 'swq_ml_auto_coordinator', '' );
		if ( ! self::schedule_history_run( $coordinator ) ) { error_log( 'SWQ automatic translation schedule needs review: ' . $key ); return false; }
		return true;
	}

	/** Capture initial tags before Core assigns them, and before REST assigns them after the transition. */
	public static function auto_before_post_update( int $id, array $data ): void {
		if ( 'publish' === ( $data['post_status'] ?? '' ) && 'publish' !== get_post_status( $id ) && 'post' === ( $data['post_type'] ?? '' ) && self::auto_enabled( 'post' ) ) {
			self::$first_publication_tags[$id] ??= [];
		}
	}

	public static function auto_first_publication( string $new, string $old, WP_Post $post ): void {
		if ( 'publish' === $new && 'publish' !== $old && 'post' === $post->post_type && self::auto_enabled( 'post' ) ) {
			self::$first_publication_tags[$post->ID] ??= [];
		}
	}

	public static function auto_flush_unclaimed_tags(): void {
		foreach ( self::$first_publication_tags as $post_id => $tags ) {
			foreach ( $tags as $term_id => $actor ) { self::auto_record( 'tag', $post_id, $actor, $term_id ); }
		}
		self::$first_publication_tags = [];
	}

	public static function auto_new_post( int $id, WP_Post $post, bool $update, ?WP_Post $previous ): void {
		$initial_tags = self::$first_publication_tags[$id] ?? [];
		unset( self::$first_publication_tags[$id] );
		$covered = false;
		try {
			if ( $update && $previous && 'publish' === $previous->post_status ) {
				self::auto_updated_post( $post, $previous );
				return;
			}
			if ( ! self::auto_enabled( 'post' ) || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password || ( $previous && 'publish' === $previous->post_status ) || wp_is_post_revision( $id ) || wp_is_post_autosave( $id ) || get_post_meta( $id, SlyTranslate\AutoPublishTranslationService::GENERATED_META_KEY, true ) || ( pll_get_post_language( $id ) && pll_get_post_language( $id ) !== self::CANONICAL_TAG_LANGUAGE ) ) { return; }
			$history = self::option( 'swq_ml_history_run_' . self::option( 'swq_ml_auto_coordinator', '' ), [] );
			if ( in_array( $id, $history['ids'] ?? [], true ) ) { return; }
			$actor = get_current_user_id() ?: (int) $post->post_author;
			if ( user_can( $actor, 'edit_post', $id ) && user_can( $actor, 'publish_posts' ) ) {
				$existing = self::option( 'swq_ml_auto_task_post_' . $id );
				$recorded = self::auto_record( 'post', $id, $actor, 0, array_keys( $initial_tags ) );
				$covered = $recorded && ! $existing;
			}
		} finally {
			// Existing/re-published articles and unsuccessful post enqueue retain independent tag work.
			if ( ! $covered ) {
				foreach ( $initial_tags as $term_id => $actor ) { self::auto_record( 'tag', $id, $actor, $term_id ); }
			}
		}
	}

	public static function auto_new_term( int $id, int $tt_id, string $taxonomy ): void {
		if ( self::$locked || ! self::auto_enabled( 'term' ) || ! in_array( $taxonomy, [ 'category', 'series_group', 'series' ], true ) || ! pll_is_translated_taxonomy( $taxonomy ) ) { return; }
		$actor = get_current_user_id();
		if ( $actor && current_user_can( get_taxonomy( $taxonomy )->cap->manage_terms ) ) { self::auto_record( 'term', $id, $actor ); }
	}

	public static function auto_added_tags( int $post_id, $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ): void {
		if ( self::$locked || 'post_tag' !== $taxonomy || ! self::auto_enabled( 'tag' ) || 'post' !== get_post_type( $post_id ) || 'publish' !== get_post_status( $post_id ) || pll_get_post_language( $post_id ) !== self::CANONICAL_TAG_LANGUAGE || ! current_user_can( 'edit_post', $post_id ) ) { return; }
		foreach ( array_diff( $tt_ids, $old_tt_ids ) as $tt_id ) {
			$term = get_term_by( 'term_taxonomy_id', (int) $tt_id, 'post_tag' );
			if ( ! $term instanceof WP_Term ) { continue; }
			if ( isset( self::$first_publication_tags[$post_id] ) ) {
				self::$first_publication_tags[$post_id][$term->term_id] = get_current_user_id();
			} else { self::auto_record( 'tag', $post_id, get_current_user_id(), $term->term_id ); }
		}
	}

	private static function auto_task_keys( string $prefix = 'swq_ml_auto_task_' ): array {
		global $wpdb;
		return (array) $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like( $prefix ) . '%' ) );
	}

	public static function auto_status( int $source = 0 ): array {
		$tasks = [];
		foreach ( self::auto_task_keys() as $key ) {
			$task = self::option( $key, [] );
			// A source filter denotes a post. Term IDs share the same integer
			// space but are independent tasks, visible in the unfiltered view.
			if ( $task && ( ! $source || ( 'term' !== $task['kind'] && $source === $task['source_id'] ) ) ) { $tasks[$key] = $task; }
		}
		return [ 'targets' => self::auto_targets(), 'coordinator' => self::option( 'swq_ml_auto_coordinator', '' ), 'tasks' => $tasks ];
	}

	private static function auto_source_valid( array $task ): bool {
		$id = $task['source_id'];
		if ( 'term' === $task['kind'] ) { return self::language( 'term', $id ) === self::CANONICAL_TAG_LANGUAGE; }
		$post = get_post( $id );
		return $post instanceof WP_Post && 'post' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password && self::language( 'post', $id ) === self::CANONICAL_TAG_LANGUAGE && ! get_post_meta( $id, SlyTranslate\AutoPublishTranslationService::GENERATED_META_KEY, true );
	}

	private static function auto_scope( string $key, array $task, string $target ): array {
		return [ 'allowed' => true, 'source_id' => $task['source_id'], 'target' => $target, 'plan' => hash( 'sha256', $key ), 'receipt_prefix' => 'swq_ml_auto_api_', 'object_kind' => 'post' === $task['kind'] ? 'post' : 'term', 'coordinator' => self::option( 'swq_ml_auto_coordinator', '' ), 'retry_confirmed' => ! empty( $task['targets'][$target]['retry_confirmed'] ) ];
	}

	private static function auto_job_options( string $key, array $task ): array {
		$options = 'ordinary' === $task['kind'] ? $task['options'] : [ 'source_language' => self::CANONICAL_TAG_LANGUAGE, 'post_status' => 'draft', 'model_slug' => 'gpt-6.2-sol' ];
		return $options + [ 'auto_task' => $key ];
	}

	private static function auto_job_matches( ?array $job, string $job_id, string $key, array $task, string $target ): bool {
		$id = $task['source_id'];
		return $job && $job['id'] === $job_id && $job['post_ids'] === [ $id ] && $job['target_language'] === $target
			&& $job['user_id'] === $task['actor'] && 1 === $job['total']
			&& ( 'post' === $task['kind'] ? $key === 'swq_ml_auto_task_post_' . $id
				: 'ordinary' === $task['kind'] && str_starts_with( $key, 'swq_ml_auto_task_ordinary_' . $id . '_' . $target . '_' ) )
			&& $job['options'] === self::auto_job_options( $key, $task )
			&& ( 'completed' === $job['status'] ? 1 === $job['processed'] && 1 === count( $job['results'] ) && ( $job['results'][0]['source_post_id'] ?? 0 ) === $id
				: in_array( $job['status'], [ 'queued', 'running' ], true ) && 0 === $job['processed'] && [] === $job['results'] );
	}

	/** First publication can gain a sibling language while the operator investigates.
	 * Pin the complete current group for the retry, including any new siblings. */
	private static function connection_identity( string $key, array $task, string $target ): string {
		$id = $task['source_id'];
		$entry = $task['targets'][$target];
		$group = self::group( 'post', $id );
		if ( is_wp_error( $group ) || empty( $entry['source_hash'] ) || empty( $entry['source_group'] )
			|| array_diff_assoc( $entry['source_group'], $group ) || ! current_user_can( 'edit_post', $id ) ) { return ''; }
		if ( 'post' === $task['kind'] ) {
			if ( isset( $group[$target] ) || ! self::auto_enabled( 'post' ) || ! in_array( $target, self::auto_targets(), true )
				|| ! self::queued_source_current( $id, $entry['source_hash'] ) ) { return ''; }
		} elseif ( empty( $task['options']['overwrite'] ) || empty( $entry['target_hash'] ) || ! self::ordinary_identity( $task, $target, $entry ) ) {
			return '';
		}
		return self::connection_digest( $key, $task, $target, $group );
	}

	/** Use identical bytes for the preview and the authoritative locked comparison. */
	private static function connection_digest( string $key, array $task, string $target, array $group ): string {
		$entry = $task['targets'][$target];
		return hash( 'sha256', serialize( [ $key, $task['source_id'], $target, $task['actor'], self::auto_job_options( $key, $task ),
			$entry['source_hash'], $group, $entry['target_hash'] ?? '', ! empty( $task['automatic_update'] ), $entry['markup_source'] ?? '' ] ) );
	}

	/** Recheck the live task, actor and group immediately before persisting a retry or spending it. */
	public static function auto_connection_current( array $scope, string $identity, string $job_id ): bool {
		return true === self::locked( static function () use ( $scope, $identity, $job_id ) {
			$key = $scope['connection_task'];
			$task = self::option( $key, [] );
			$target = $scope['target'];
			$entry = $task['targets'][$target] ?? [];
			return '' !== $identity && 'queued' === ( $entry['status'] ?? '' ) && $job_id === $entry['job_id']
				&& $task['actor'] === get_current_user_id() && $task['source_id'] === $scope['source_id']
				&& ( $entry['connection_review'] ?? null ) === ( $scope['connection_review'] ?? null )
				&& self::auto_job_matches( self::history_native_job( $job_id ), $job_id, $key, $task, $target )
				&& hash_equals( $identity, self::connection_identity( $key, $task, $target ) );
		} );
	}

	/** Called only on the pinned reservation transaction. Lock the full relationship
	 * ranges, including absent relationships, before reading Polylang's group rows. */
	public static function lock_connection_inputs( mysqli $db, array $scope, array $task, array $worker ): bool {
		global $wpdb;
		$id = $scope['source_id'];
		$lang = $scope['target'];
		$auto = isset( $scope['connection_task'] );
		$entry = $auto ? $task['targets'][$lang] : $task;
		$group = $entry['source_group'] ?? [];
		// Pin the complete group used by connection_identity(), including new
		// siblings. Manual overwrites and history still require the exact snapshot.
		if ( $auto && ( 'post' === $task['kind'] || ! empty( $task['automatic_update'] ) ) ) {
			if ( ! $group || array_diff_assoc( $group, $worker['group'] ) ) { return false; }
			$group = $worker['group'];
		}
		if ( ( $group[self::CANONICAL_TAG_LANGUAGE] ?? null ) !== $id || empty( $entry['source_hash'] )
			|| ( $group[$lang] ?? 0 ) !== ( $entry['target_id'] ?? 0 ) ) { return false; }
		if ( $auto ) {
			$key = $scope['connection_task'];
			$identity = self::connection_digest( $key, $task, $lang, $group );
			if ( $task['source_id'] !== $id || 'queued' !== $entry['status'] || $identity !== $worker['source_hash'] ) { return false; }
		} elseif ( 'running' !== $task['status'] || $task['plan'] !== $scope['plan'] || $task['target'] !== $lang
			|| ( $task['ids'][$task['cursor']] ?? 0 ) !== $id || isset( $task['published'][$id] )
			|| $task['source_hash'] !== $worker['source_hash'] || $task['cursor'] !== $scope['cursor'] || $group !== $scope['source_group'] ) { return false; }

		$members = array_map( 'intval', $group );
		asort( $members, SORT_NUMERIC );
		$posts = $relations = [];
		foreach ( $members as $member ) {
			$row = $db->query( "SELECT * FROM {$wpdb->posts} WHERE ID=$member FOR UPDATE" )->fetch_object();
			if ( ! $row || 'post' !== $row->post_type ) { return false; }
			$row->ID = (int) $row->ID;
			$posts[$member] = new WP_Post( $row );
			$relations[$member] = $db->query( "SELECT term_taxonomy_id FROM {$wpdb->term_relationships} FORCE INDEX (PRIMARY) WHERE object_id=$member ORDER BY term_taxonomy_id FOR UPDATE" )->fetch_all();
		}
		$source = $posts[$id];
		$hash = ! empty( $task['automatic_update'] ) ? self::edit_hash( $source ) : self::history_source_identity( $source );
		if ( $entry['source_hash'] !== $hash || ( ( ! $auto || 'post' === $task['kind'] || ! empty( $task['automatic_update'] ) ) && ! self::public_post( $source ) ) ) { return false; }
		if ( isset( $group[$lang] ) ) {
			$target = $posts[$group[$lang]];
			if ( ( ! empty( $task['automatic_update'] ) && ! self::public_post( $target ) )
				|| ( isset( $entry['target_hash'] ) && $entry['target_hash'] !== self::target_hash( $target ) ) ) { return false; }
		}
		$shared = null;
		foreach ( $members as $language => $member ) {
			$ids = implode( ',', array_map( 'intval', array_column( $relations[$member], 0 ) ) );
			if ( '' === $ids ) { return false; }
			$rows = $db->query( "SELECT tt.term_taxonomy_id,tt.taxonomy,tt.description,t.slug FROM {$wpdb->term_taxonomy} tt JOIN {$wpdb->terms} t ON t.term_id=tt.term_id
				WHERE tt.term_taxonomy_id IN ($ids) AND tt.taxonomy IN ('language','post_translations') ORDER BY tt.term_taxonomy_id LOCK IN SHARE MODE" )->fetch_all();
			$found = $link = false;
			foreach ( $rows as [ $tt, $taxonomy, $bytes, $slug ] ) {
				if ( 'language' === $taxonomy ) {
					if ( $found || $language !== $slug ) { return false; }
					$found = true;
				} else {
					$raw = @unserialize( $bytes, [ 'allowed_classes' => false ] );
					if ( $link || ! is_array( $raw ) || self::map( $raw ) !== $group || ( null !== $shared && $shared !== $tt ) ) { return false; }
					$link = true;
					$shared = $tt;
				}
			}
			if ( ! $found || ( count( $members ) > 1 && ! $link ) ) { return false; }
		}
		if ( null !== $shared ) {
			$tt = (int) $shared;
			$links = $db->query( "SELECT object_id FROM {$wpdb->term_relationships} FORCE INDEX (term_taxonomy_id) WHERE term_taxonomy_id=$tt ORDER BY object_id FOR UPDATE" )->fetch_all();
			if ( array_map( 'intval', array_column( $links, 0 ) ) !== array_values( $members ) ) { return false; }
		}
		return true;
	}

	/** Adopt a job whose native enqueue committed immediately before its pointer was saved. */
	public static function auto_worker_scope( string $target, string $job_id, int $id, string $key ) {
		return self::locked( static function () use ( $target, $job_id, $id, $key ) {
			$task = self::option( $key, [] );
			$entry = $task['targets'][$target] ?? [];
			$job = self::history_native_job( $job_id );
			if ( ! $entry || $task['source_id'] !== $id || ! self::auto_job_matches( $job, $job_id, $key, $task, $target )
				|| 'completed' === $job['status'] ) { return [ 'allowed' => false ]; }
			if ( 'enqueuing' === ( $entry['status'] ?? '' ) && empty( $entry['job_id'] ) ) {
				$entry['job_id'] = $job_id;
				$entry['status'] = 'queued';
				$task['targets'][$target] = $entry;
				if ( ! self::put_option( $key, $task ) ) { return [ 'allowed' => false ]; }
			}
			if ( 'queued' !== ( $entry['status'] ?? '' ) || $job_id !== ( $entry['job_id'] ?? '' ) ) { return [ 'allowed' => false ]; }
			$connection = [];
			if ( 'post' === $task['kind'] || ! empty( $task['options']['overwrite'] ) ) {
				$connection = [
					'connection_task' => $key, 'connection_review' => $entry['connection_review'] ?? null,
					'connection_identity' => self::connection_identity( $key, $task, $target ),
				];
			}
			if ( 'ordinary' === $task['kind'] ) {
				$scope = $connection;
				// Pre-upgrade manual tasks have no target snapshot. Keep their original
				// identity checks, but never arm a connection retry for them.
				$current = isset( $entry['target_hash'] ) ? ! empty( $connection['connection_identity'] ) : self::ordinary_identity( $task, $target, $entry );
				if ( ! $current ) { $scope += [ 'allowed' => false, 'stale' => true ]; }
				if ( $entry['target_id'] ) {
					$scope += [ 'overwrite_key' => $key, 'job_id' => $job_id, 'automatic_update' => ! empty( $task['automatic_update'] ) ];
				}
				return $scope + [ 'allowed' => true, 'source_id' => $id, 'target' => $target, 'coordinator' => $target, 'plan' => hash( 'sha256', $key ), 'receipt_prefix' => 'swq_ml_ordinary_api_', 'retry_confirmed' => ! empty( $entry['retry_confirmed'] ) ];
			}
			$scope = self::auto_scope( $key, $task, $target ) + $connection;
			$scope += [ 'article_id' => $id, 'article_hash' => $entry['source_hash'] ];
			if ( empty( $connection['connection_identity'] ) ) {
				return [ 'allowed' => false, 'stale' => true ] + $scope;
			}
			if ( $scope['retry_confirmed'] && isset( $entry['markup_source'] ) ) {
				if ( $entry['markup_source'] !== $entry['source_hash'] ) { return [ 'allowed' => false ]; }
				$scope['markup_replay'] = true;
			}
			return $scope;
		} );
	}

	private static function auto_resolve_terms( string $key, array $task, string $target, bool $verify_only = false ) {
		$id = 'term' === $task['kind'] ? $task['source_id'] : $task['term_id'];
		if ( 'tag' === $task['kind'] ) {
			$source_tags = self::post_tags( $task['source_id'] );
			if ( is_wp_error( $source_tags ) || ! in_array( self::canonical_term( $id ), $source_tags, true ) ) { return is_wp_error( $source_tags ) ? $source_tags : new WP_Error( 'swq_auto_tag_removed', 'The tag is no longer assigned to the published source.' ); }
		}
		$resolve = static function () use ( $task, $target, $id, $verify_only ) {
			$translated = self::resolve_term( $id, $target, self::CANONICAL_TAG_LANGUAGE, null, null, $verify_only );
			if ( is_wp_error( $translated ) || ! $translated ) { return $translated; }
			if ( 'tag' === $task['kind'] ) {
				$group = self::group( 'post', $task['source_id'] );
				if ( is_wp_error( $group ) ) { return $group; }
				if ( isset( $group[$target] ) && 'publish' === get_post_status( $group[$target] ) ) {
					$tags = self::post_tags( $group[$target] );
					if ( is_wp_error( $tags ) ) { return $tags; }
					if ( ! in_array( $translated, $tags, true ) ) {
						if ( $verify_only ) { return 0; }
						add_filter( 'pll_copy_taxonomies', [ self::class, 'exclude_tag_sync' ], PHP_INT_MAX );
						try { $assigned = wp_add_object_terms( $group[$target], [ $translated ], 'post_tag' ); }
						finally { remove_filter( 'pll_copy_taxonomies', [ self::class, 'exclude_tag_sync' ], PHP_INT_MAX ); }
						$actual = self::post_tags( $group[$target] );
						if ( is_wp_error( $assigned ) || is_wp_error( $actual ) || ! in_array( $translated, $actual, true ) ) { return new WP_Error( 'swq_auto_tag_assignment', 'Could not verify the target tag association.' ); }
					}
				}
			}
			return $translated;
		};
		return $verify_only ? $resolve() : SWQ_AI_Translation_Pipeline::with_automatic_receipts( self::auto_scope( $key, $task, $target ), $resolve );
	}

	/** A reused/missing or failed article must not swallow real independent initial tag work. */
	private static function auto_record_unmet_initial_tags( array $task, string $target ) {
		if ( empty( $task['initial_tags'] ) || ! self::auto_enabled( 'tag' ) || ! self::auto_source_valid( $task ) ) { return false; }
		$source_tags = self::post_tags( $task['source_id'] );
		if ( is_wp_error( $source_tags ) ) { return $source_tags; }
		$deferred = false;
		foreach ( $task['initial_tags'] as $id ) {
			if ( ! in_array( self::canonical_term( (int) $id ), $source_tags, true ) ) { continue; }
			$tag = [ 'kind' => 'tag', 'source_id' => $task['source_id'], 'term_id' => (int) $id ];
			$resolved = self::auto_resolve_terms( '', $tag, $target, true );
			if ( is_wp_error( $resolved ) || ! $resolved ) {
				if ( ! self::auto_record( 'tag', $task['source_id'], $task['actor'], (int) $id ) ) { return new WP_Error( 'swq_auto_tag_record_failed', 'Could not retain initial tag work after the article step.' ); }
				$deferred = true;
			}
		}
		return $deferred;
	}

	private static function auto_term_step( string $key, array $task, string $target, bool &$worked ) {
		$resolved = self::auto_resolve_terms( $key, $task, $target, true );
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		if ( ! $resolved ) {
			if ( $worked ) { return null; }
			$worked = true;
			$resolved = self::auto_resolve_terms( $key, $task, $target );
		}
		if ( is_wp_error( $resolved ) ) { return $resolved; }
		return $resolved ? [ 'status' => 'completed', 'target_id' => $resolved ] : new WP_Error( 'swq_auto_term_incomplete', 'The target term could not be verified.' );
	}

	private static function auto_post_step( string $key, array $task, string $target, array $entry ) {
		$id = $task['source_id'];
		$ordinary = 'ordinary' === $task['kind'];
		if ( 'enqueuing' === $entry['status'] ) { return new WP_Error( 'swq_auto_enqueue_unconfirmed', 'A native enqueue did not record its pointer; inspect the native job before retrying.' ); }
		if ( ! empty( $entry['job_id'] ) ) {
			$job = self::history_native_job( $entry['job_id'] );
			if ( ! $job || 'cancelled' === $job['status'] ) { return new WP_Error( 'swq_auto_job_missing', 'The automatic native job is missing or cancelled.' ); }
			if ( ! self::auto_job_matches( $job, $entry['job_id'], $key, $task, $target ) ) {
				return new WP_Error( 'swq_auto_job_identity', 'The native task identity or options changed.' );
			}
			if ( 'completed' !== $job['status'] ) {
				// Only the authenticated worker may settle a stale native item.
				$args = [ $entry['job_id'], $id ];
				if ( ! wp_next_scheduled( SlyTranslate\TranslationQueue::WORKER_HOOK, $args ) && true !== wp_schedule_single_event( max( time(), (int) ( $job['swq_connect_retry']['not_before'] ?? 0 ) ), SlyTranslate\TranslationQueue::WORKER_HOOK, $args, true ) ) { return new WP_Error( 'swq_auto_schedule_failed', 'Could not reschedule the original native job.' ); }
				return $entry;
			}
			if ( 'swq_auto_source_changed' === ( $job['results'][0]['error_code'] ?? '' ) ) { return new WP_Error( 'swq_auto_source_changed', 'The queued source or target changed.' ); }
			if ( 1 !== $job['succeeded'] || $job['failed'] || $job['skipped'] ) { return new WP_Error( 'swq_auto_native_failed', $job['results'][0]['error'] ?? 'Native translation failed.' ); }
			if ( $ordinary ) {
				$receipt = $job['results'][0];
				if ( (int) ( $receipt['source_post_id'] ?? 0 ) !== $id || ( $receipt['status'] ?? '' ) !== 'success' ) {
					return new WP_Error( 'swq_ordinary_identity', 'The native result does not belong to the submitted source.' );
				}
				$target_id = (int) $receipt['translated_post_id'];
				$post = self::fresh_post( $target_id );
				$source = self::fresh_post( $id );
				$group = self::group( 'post', $id );
				if ( ! $source instanceof WP_Post || ! hash_equals( $entry['source_hash'], ! empty( $task['automatic_update'] ) ? self::edit_hash( $source ) : self::history_source_identity( $source ) )
					|| ( ! empty( $task['automatic_update'] ) && ( ! self::update_source( $id ) || ! self::public_post( $post ) ) )
					|| ! $post instanceof WP_Post || is_wp_error( $group ) || ( $group[$target] ?? 0 ) !== $target_id
					|| ( $entry['target_id'] && $entry['target_id'] !== $target_id ) || array_diff_assoc( $entry['source_group'], $group )
					|| 'sync_warning' === ( $receipt['featured_image_sync']['status'] ?? '' ) ) {
					return new WP_Error( 'swq_ordinary_identity', 'The stored translation or relationship changed.' );
				}
				foreach ( [ 'title', 'content', 'excerpt' ] as $field ) {
					$key_name = ( 'content' === $field ? 'body' : $field ) . '_sha256';
					if ( ! hash_equals( $receipt[$key_name] ?? '', hash( 'sha256', $post->{'post_' . $field} ) ) ) { return new WP_Error( 'swq_ordinary_identity', 'The stored translation differs from its receipt.' ); }
				}
				return array_merge( $entry, [ 'status' => 'completed', 'target_id' => $target_id, 'receipt' => $receipt ] );
			}
			$receipt = self::history_publish( [ 'target' => $target, 'source_hash' => $entry['source_hash'], 'source_group' => $entry['source_group'] ], $id, $job['results'][0] );
			if ( is_wp_error( $receipt ) ) { return $receipt; }
			return array_merge( $entry, [ 'status' => 'completed', 'receipt' => $receipt ] );
		}
		if ( isset( $entry['connection_review'] ) && $entry['connection_review']['source_hash'] !== self::connection_identity( $key, $task, $target ) ) {
			return new WP_Error( 'swq_auto_source_changed', 'The approved source, group or target changed before dispatch.' );
		}
		$source = get_post( $id );
		$group = self::group( 'post', $id );
		if ( is_wp_error( $group ) ) { return $group; }
		if ( $ordinary && ! self::ordinary_identity( $task, $target, $entry ) ) { return new WP_Error( 'swq_auto_source_changed', 'The submitted source or target changed.' ); }
		if ( $ordinary ) { $source = get_post( $id ); }
		if ( ! empty( $task['automatic_update'] ) && ( '' === trim( $source->post_title ) || '' === trim( $source->post_content ) ) ) {
			return new WP_Error( 'swq_auto_empty_source', 'Review the empty title or body before overwriting a published translation.' );
		}
		if ( ! $ordinary && isset( $group[$target] ) ) {
			$existing = self::fresh_post( $group[$target] );
			return self::public_post( $existing ) && ( trim( $source->post_content ) === '' || trim( $existing->post_content ) !== '' ) && ( trim( $source->post_title ) === '' || trim( $existing->post_title ) !== '' ) ? [ 'status' => 'reused', 'target_id' => $existing->ID ] : new WP_Error( 'swq_auto_existing_target', 'A target translation already exists and requires editorial review.' );
		}
		if ( 'wp_cron' !== SlyTranslate\TranslationQueue::get_transport() ) { return new WP_Error( 'swq_auto_transport', 'The configured native WP-Cron queue is unavailable.' ); }
		$source_hash = ! empty( $task['automatic_update'] ) ? $entry['source_hash'] : self::history_source_identity( $source );
		if ( isset( $entry['markup_source'] ) && $entry['markup_source'] !== $source_hash ) {
			return new WP_Error( 'swq_auto_source_changed', 'The source changed before markup recovery.' );
		}
		$entry = array_merge( $entry, [ 'status' => 'enqueuing', 'source_hash' => $source_hash, 'source_group' => $group ] );
		$task['targets'][$target] = $entry;
		if ( ! self::put_option( $key, $task ) ) { return new WP_Error( 'swq_auto_save_failed', 'Could not save source identity before enqueue.' ); }
		$queued = SWQ_AI_Translation_Pipeline::enqueue_coordinated( [ $id ], $target, self::auto_job_options( $key, $task ) );
		if ( is_wp_error( $queued ) ) { return $queued; }
		if ( empty( $queued['job_id'] ) ) { return new WP_Error( 'swq_auto_enqueue_unconfirmed', 'The native queue did not return a job ID.' ); }
		return array_merge( $entry, [ 'status' => 'queued', 'job_id' => $queued['job_id'] ] );
	}

	private static function ordinary_pending( string $target ): bool {
		foreach ( self::auto_task_keys( 'swq_ml_auto_task_ordinary_' ) as $key ) {
			$task = self::option( $key, [] );
			if ( in_array( $task['targets'][$target]['status'] ?? '', [ 'pending', 'queued', 'enqueuing' ], true ) ) { return true; }
		}
		return false;
	}

	/** Share the existing coordinator and run at a historical item boundary. A failed unrelated item does not hold the queue. */
	private static function auto_tick( string $coordinator, ?int $fifo_until = null ): bool {
		global $wpdb;
		$automatic = $coordinator === self::option( 'swq_ml_auto_coordinator', '' ) && self::auto_targets();
		$pending = [];
		$prefix = $automatic ? 'swq_ml_auto_task_' : 'swq_ml_auto_task_ordinary_';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id", $wpdb->esc_like( $prefix ) . '%' ) );
		if ( $wpdb->last_error ) { throw new RuntimeException( 'Unable to verify pending tasks.' ); }
		foreach ( $rows as $row ) {
			$key = $row->option_name;
			$task = self::option( $key, [] );
			$ordinary = 'ordinary' === ( $task['kind'] ?? '' );
			if ( ! $ordinary && ! $automatic ) { continue; }
			foreach ( $task['targets'] ?? [] as $target => $entry ) {
				if ( $ordinary && ( $target !== $coordinator || ( 'pending' === $entry['status'] && null !== $fifo_until && (int) $row->option_id > $fifo_until ) ) ) { continue; }
				if ( 'failed' === $entry['status'] ) { self::auto_notice_ensure( $key, $task, $target ); }
				if ( in_array( $entry['status'], [ 'pending', 'queued', 'enqueuing' ], true ) ) { $pending[] = [ $key, $task, $target, $entry, (int) $row->option_id ]; }
			}
		}
		// A dispatched native worker owns the boundary; then prioritize new articles and their native term preflight.
		$priority = static fn( array $item ): int => 'pending' !== $item[3]['status'] ? 0 : ( 'post' === $item[1]['kind'] ? 1 : 2 );
		usort( $pending, static fn( array $a, array $b ): int => [ $priority( $a ), $a[4] ] <=> [ $priority( $b ), $b[4] ] );
		$started = microtime( true );
		$checked = 0;
		$worked = false;
		foreach ( $pending as [ $key, $task, $target, $entry ] ) {
			// Settle inexpensive verified work together; retain one real operation per tick.
			if ( ++$checked > 128 || microtime( true ) - $started >= 20 ) { return true; }
			$task = self::option( $key, $task );
			$entry = $task['targets'][$target] ?? [];
			if ( ! in_array( $entry['status'] ?? '', [ 'pending', 'queued', 'enqueuing' ], true ) ) { continue; }
			$ordinary = 'ordinary' === $task['kind'];
			$occupied = false;
			if ( ! $ordinary && ( ! self::auto_enabled( $task['kind'] ) || ! in_array( $target, self::auto_targets(), true ) ) ) {
				// A disabled language may record a failed delivery, never publish or start work.
				if ( empty( $entry['job_id'] ) || empty( self::history_native_job( $entry['job_id'] )['failed'] ) ) { continue; }
			}
			if ( 'pending' === $entry['status'] && ( $ordinary || 'post' === $task['kind'] ) ) {
				$occupied = self::native_occupancy( $target );
				if ( true === $occupied ) { return true; }
			}
			$previous_user = get_current_user_id();
			wp_set_current_user( $task['actor'] );
			try {
				if ( is_wp_error( $occupied ) ) {
					$result = $occupied;
				} elseif ( $ordinary || ( 'post' === $task['kind'] && ! empty( $entry['job_id'] ) ) ) {
					if ( $worked ) { return true; }
					$result = self::auto_post_step( $key, $task, $target, $entry );
					$worked = ! empty( $entry['job_id'] );
				} elseif ( ! self::auto_source_valid( $task ) ) {
					$language = self::language( 'term' === $task['kind'] ? 'term' : 'post', $task['source_id'] );
					if ( is_wp_error( $language ) && 'swq_ml_language_missing' === $language->get_error_code() && empty( $entry['language_deferred'] ) ) { $result = array_merge( $entry, [ 'language_deferred' => true ] ); }
					else { $result = [ 'status' => 'skipped', 'reason' => 'Source is no longer an eligible Chinese object.' ]; }
				}
				elseif ( 'post' === $task['kind'] && ! current_user_can( 'publish_posts' ) ) { $result = new WP_Error( 'swq_auto_actor_forbidden', 'The recorded actor cannot publish articles.' ); }
				elseif ( 'post' === $task['kind'] ) {
					if ( $worked ) { return true; }
					$result = self::auto_post_step( $key, $task, $target, $entry );
					$worked = ! empty( $entry['job_id'] );
				}
				else {
					$result = self::auto_term_step( $key, $task, $target, $worked );
					if ( null === $result ) { return true; }
				}
			} catch ( Throwable $e ) { $result = new WP_Error( 'swq_auto_exception', 'Automatic translation raised an exception; inspect the native and API receipts.' ); }
			finally { wp_set_current_user( $previous_user ); }
			$deferred = false;
			if ( 'post' === $task['kind'] && ( is_wp_error( $result ) || 'reused' === ( $result['status'] ?? '' ) ) ) {
				// Retain unmet initial tag work before committing the article's terminal state.
				try { $deferred = self::auto_record_unmet_initial_tags( $task, $target ); }
				catch ( Throwable $e ) { $deferred = new WP_Error( 'swq_auto_tag_record_failed', 'Could not verify initial tag work.' ); }
				if ( is_wp_error( $deferred ) ) { error_log( 'SWQ automatic initial tag work needs review: ' . $key ); return true; }
			}
			$task = self::option( $key, $task );
			$task['updated_at'] = gmdate( 'c' );
			$task['targets'][$target] = is_wp_error( $result ) ? array_merge( $task['targets'][$target], [
				'status' => 'failed', 'error' => $result->get_error_code(), 'message' => $result->get_error_message(),
				'failure_event' => [ 'time' => $task['updated_at'], 'event_id' => wp_generate_uuid4() ],
			] ) : $result;
			if ( ! self::put_option( $key, $task ) ) { error_log( 'SWQ automatic task state persistence failed: ' . $key ); return true; }
			$status = $task['targets'][$target]['status'];
			if ( 'failed' === $status ) { self::auto_notice_ensure( $key, $task, $target ); }
			if ( in_array( $status, [ 'pending', 'queued', 'enqueuing' ], true ) ) { return true; }
			if ( $deferred ) { return true; }
		}
		return false;
	}

	private static function connection_failure( array $result ): bool {
		$code = $result['error_code'] ?? '';
		return isset( $result['connection_failure'] ) || 'prompt_network_error' === $code
			|| ( 'swq_field_translation_failed' === $code && str_contains( $result['error'] ?? '', 'reason=prompt_network_error.' ) );
	}

	/** Only V1's terminal, pre-transport prefix mismatch can move the review pointer back.
	 * The original job, unused reservation and all ordered successes are independently checked below. */
	private static function correction_origin( string $key, array $task, string $target, array $current, array $options ): ?array {
		$entry = $task['targets'][$target];
		$prior = $entry['connection_review'] ?? [];
		$failure = $current['results'][0];
		if ( 'post' !== $task['kind'] || ! isset( $options['prior'], $options['receipt'] ) || isset( $prior['review_version'] ) || isset( $prior['supersedes'] )
			|| 'swq_field_translation_failed' !== ( $failure['error_code'] ?? '' )
			|| ! preg_match( '/^Field translation failed: field=(title|excerpt), unit_id=.+, reason=prompt_network_error\./', $failure['error'] ?? '' )
			|| empty( $prior['approved_by'] ) || empty( $prior['event'] ) || empty( $prior['approved_at'] ) || true !== ( $prior['accepted_uncertainty'] ?? null )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', $prior['evidence_sha256'] ?? '' ) || empty( $prior['job'] )
			|| $current['id'] === $prior['job'] || $prior['task'] !== $key || $prior['target'] !== $target
			|| $prior['source_id'] !== $task['source_id'] || $prior['receipt'] !== $options['receipt']
			|| $prior['source_hash'] !== self::connection_identity( $key, $task, $target ) ) { return null; }
		$preview = $prior;
		unset( $preview['review_sha256'], $preview['evidence_sha256'], $preview['accepted_uncertainty'], $preview['approved_by'], $preview['approved_at'] );
		if ( ( $prior['review_sha256'] ?? '' ) !== hash( 'sha256', serialize( $preview ) ) ) { return null; }
		$origin = self::history_native_job( $prior['job'] );
		if ( ! self::auto_job_matches( $origin, $prior['job'], $key, $task, $target )
			|| hash( 'sha256', serialize( $origin ) ) !== $prior['job_sha256'] || 'completed' !== $origin['status']
			|| 1 !== $origin['failed'] || $origin['succeeded'] || $origin['skipped'] || isset( $origin['results'][0]['connection_failure'] )
			|| 'failed' !== $origin['results'][0]['status'] || 0 !== $origin['results'][0]['translated_post_id']
			|| ! self::connection_failure( $origin['results'][0] ) || $origin['created_at'] > $current['created_at'] ) { return null; }
		$proof = SWQ_AI_Translation_Pipeline::auto_connection_proof( $origin, $options );
		if ( is_wp_error( $proof ) || ! is_array( $prior['prior'] ?? null ) || $proof['prior'] === $prior['prior'] ) { return null; }
		// V1 wrapped the first refused request as prompt_network_error. Require the
		// exact first divergent field as well as unchanged receipts and zero consumption.
		$offset = 0;
		while ( isset( $proof['prior'][$offset] ) && $proof['prior'][$offset] === ( $prior['prior'][$offset] ?? null ) ) { ++$offset; }
		if ( ! isset( $proof['prior'][$offset] ) || $offset > 1
			|| ! str_contains( $failure['error'], 'field=' . ( $offset ? 'excerpt' : 'title' ) . ',' ) ) { return null; }
		foreach ( $proof as $field => $value ) {
			if ( 'prior' !== $field && ( $preview[$field] ?? null ) !== $value ) { return null; }
		}
		foreach ( $prior['prior'] as $pair ) {
			if ( ! in_array( $pair, $proof['prior'], true ) ) { return null; }
		}
		return $proof + [ 'supersedes' => $prior, 'rejected_job' => $current['id'],
			'rejected_job_sha256' => hash( 'sha256', serialize( $current ) ) ];
	}

	/** Preview only. Resume recomputes this same approval under the coordinator lock. */
	public static function auto_connection_review( string $key, string $target, array $options = [] ) {
		return self::locked( static function () use ( $key, $target, $options ) {
			$denied = new WP_Error( 'swq_auto_review_denied', 'Verify the failed task, original native job, source, target and queue before approval.' );
			if ( PHP_SAPI !== 'cli' || ! current_user_can( 'manage_options' ) || ! current_user_can( 'publish_posts' )
				|| ! str_starts_with( $key, 'swq_ml_auto_task_' ) || ! in_array( $target, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ) { return $denied; }
			$task = self::option( $key, [] );
			$entry = $task['targets'][$target] ?? [];
			if ( 'failed' !== ( $entry['status'] ?? '' ) || 'swq_auto_native_failed' !== ( $entry['error'] ?? '' )
				|| empty( $entry['job_id'] ) || empty( $entry['failure_event']['event_id'] )
				|| ( 'post' !== $task['kind'] && ( 'ordinary' !== $task['kind'] || empty( $task['options']['overwrite'] ) ) ) ) { return $denied; }
			$job = self::history_native_job( $entry['job_id'] );
			$result = $job['results'][0] ?? [];
			if ( ! self::auto_job_matches( $job, $entry['job_id'], $key, $task, $target ) || 'completed' !== $job['status']
				|| 1 !== $job['failed'] || $job['succeeded'] || $job['skipped'] || 'failed' !== ( $result['status'] ?? '' )
				|| 0 !== ( $result['translated_post_id'] ?? null )
				|| false !== self::native_occupancy( $target ) ) { return $denied; }
			$identity = self::connection_identity( $key, $task, $target );
			if ( '' === $identity ) { return $denied; }
			$previous = $entry['connection_review'] ?? null;
			if ( null !== $previous && ! isset( $result['connection_failure'] ) ) {
				$proof = self::correction_origin( $key, $task, $target, $job, $options );
				if ( ! $proof ) { return $denied; }
			} else {
				if ( ! self::connection_failure( $result ) ) { return $denied; }
				$proof = SWQ_AI_Translation_Pipeline::auto_connection_proof( $job, $options );
				if ( null !== $previous && ! is_wp_error( $proof ) ) {
					// A later unit needs its own failure proof. The spent approval must
					// be part of the exact ordered 200 prefix verified for this failure.
					if ( ! isset( $previous['receipt'], $previous['event'], $previous['job'], $previous['source_hash'], $previous['plan'],
						$previous['task'], $previous['target'], $previous['source_id'] ) ) { return $denied; }
					$name = $previous['receipt'];
					if ( ! in_array( $name, array_column( $proof['prior'], 0 ), true ) ) { return $denied; }
					$paid = self::option( $name, [] );
					if ( $name === $proof['receipt'] || $previous['event'] === $entry['failure_event']['event_id']
						|| $previous['job'] === $job['id'] || $previous['source_hash'] !== $identity || $previous['plan'] !== $proof['plan']
						|| $previous['task'] !== $key || $previous['target'] !== $target || $previous['source_id'] !== $task['source_id']
						|| empty( $paid['review']['consumed_at'] ) || ( $paid['review']['review_sha256'] ?? '' ) !== hash( 'sha256', serialize( $previous ) )
						|| ! in_array( [ $name, hash( 'sha256', serialize( $paid ) ) ], $proof['prior'], true ) ) { return $denied; }
					$proof['previous'] = $previous;
				}
			}
			if ( is_wp_error( $proof ) ) { return $proof; }
			$proof += [ 'review_version' => 2, 'task' => $key, 'target' => $target, 'source_id' => $task['source_id'], 'target_id' => $entry['target_id'] ?? 0,
				'source_hash' => $identity, 'event' => $entry['failure_event']['event_id'] ];
			return $proof + [ 'review_sha256' => hash( 'sha256', serialize( $proof ) ) ];
		} );
	}

	public static function auto_resume( string $key, string $target, array $options = [] ) {
		return self::locked( static function () use ( $key, $target, $options ) {
			if ( ! current_user_can( 'publish_posts' ) || ! str_starts_with( $key, 'swq_ml_auto_task_' ) ) { return new WP_Error( 'swq_auto_resume_invalid', 'Invalid task or target.' ); }
			$task = self::option( $key, [] );
			$entry = $task['targets'][$target] ?? [];
			$ordinary = 'ordinary' === ( $task['kind'] ?? '' );
			if ( 'failed' !== ( $entry['status'] ?? '' ) || ( $ordinary ? ! self::ordinary_identity( $task, $target, $entry ) : ( ! in_array( $target, self::auto_targets(), true ) || ! self::auto_source_valid( $task ) ) ) ) { return new WP_Error( 'swq_auto_resume_invalid', 'No eligible failed task.' ); }
			$job = ! empty( $entry['job_id'] ) ? self::history_native_job( $entry['job_id'] ) : null;
			if ( ! empty( $entry['job_id'] ) && ! self::auto_job_matches( $job, $entry['job_id'], $key, $task, $target ) ) {
				return new WP_Error( 'swq_auto_resume_unconfirmed', 'Verify the original native job before resuming.' );
			}
			// The previous native pointer is lost on requeue. Bind any review before that transition.
			$markup_source = $entry['markup_source'] ?? null;
			$result = $job['results'][0] ?? [];
			$review = $entry['connection_review'] ?? null;
			if ( $review && ( $review['source_hash'] ?? '' ) !== self::connection_identity( $key, $task, $target ) ) {
				return new WP_Error( 'swq_auto_resume_unconfirmed', 'The approved article identity has changed.' );
			}
			$network = ( 'post' === $task['kind'] || ! empty( $task['options']['overwrite'] ) ) && self::connection_failure( $result );
			if ( $network || array_intersect_key( $options, array_flip( [ 'receipt', 'prior', 'review-sha256', 'evidence-sha256', 'accept-possible-charge' ] ) ) ) {
				if ( true !== ( $options['accept-possible-charge'] ?? false ) || ! preg_match( '/^[a-f0-9]{64}$/D', $options['evidence-sha256'] ?? '' )
					|| empty( $options['review-sha256'] ) ) {
					return new WP_Error( 'swq_auto_resume_unconfirmed', 'Inspect the transport receipts with auto review-connection before authorizing a single request.' );
				}
				$review = self::auto_connection_review( $key, $target, $options );
				if ( is_wp_error( $review ) ) { return $review; }
				if ( ! is_string( $options['review-sha256'] ) || ! hash_equals( $review['review_sha256'], $options['review-sha256'] ) ) {
					return new WP_Error( 'swq_auto_review_changed', 'The reviewed request or task changed.' );
				}
				$review += [ 'evidence_sha256' => $options['evidence-sha256'], 'accepted_uncertainty' => true,
					'approved_by' => get_current_user_id(), 'approved_at' => gmdate( 'c' ) ];
			}
			if ( 'post' === $task['kind'] && 'swq_auto_native_failed' === ( $entry['error'] ?? '' )
				&& ( ! $job || 'swq_openai_markup_drift' === ( $result['error_code'] ?? '' ) || null !== $markup_source ) ) {
				if ( ! $job || 'completed' !== $job['status'] || 1 !== $job['failed'] || $job['succeeded'] || $job['skipped']
					|| 'failed' !== ( $result['status'] ?? '' ) || 0 !== ( $result['translated_post_id'] ?? null ) || empty( $entry['source_hash'] ) ) {
					return new WP_Error( 'swq_auto_resume_unconfirmed', 'Review the original native failure before markup recovery.' );
				}
				$markup_source = $entry['source_hash'];
			}
			if ( 'swq_auto_enqueue_unconfirmed' === ( $entry['error'] ?? '' ) ) { return new WP_Error( 'swq_auto_resume_unconfirmed', 'Inspect the existing native enqueue before recovery.' ); }
			if ( $job && 'completed' !== $job['status'] && 'cancelled' !== $job['status'] ) {
				if ( ! empty( $job['processed'] ) || pll_get_post( $task['source_id'], $target ) || 'swq_auto_source_changed' !== ( $entry['error'] ?? '' ) ) { return new WP_Error( 'swq_auto_resume_unconfirmed', 'Inspect the existing native job before recovery.' ); }
				// Legacy orphan: settle the original version before resuming the latest one.
				$entry['status'] = 'queued';
			} elseif ( $job && 1 === $job['succeeded'] ) { $entry['status'] = 'queued'; }
			elseif ( ! empty( $task['automatic_update'] ) && empty( $entry['job_id'] ) && in_array( $entry['error'], [ 'swq_auto_source_changed', 'swq_auto_transport', 'swq_auto_schedule_failed' ], true ) ) {
				$entry['status'] = 'pending';
			}
			elseif ( $ordinary ) {
				if ( ! $job || 'completed' !== $job['status'] || 1 !== $job['failed'] ) { return new WP_Error( 'swq_auto_resume_unconfirmed', 'Review the native task before recovery.' ); }
				unset( $entry['job_id'] );
				$entry['status'] = 'pending';
			} else {
				if ( 'post' === $task['kind'] && pll_get_post( $task['source_id'], $target ) ) { return new WP_Error( 'swq_auto_partial_target', 'A target translation exists; review it before recovery.' ); }
				$entry = [ 'status' => 'pending' ];
				if ( null !== $markup_source && $markup_source === self::history_source_identity( get_post( $task['source_id'] ) ) ) {
					$entry['markup_source'] = $markup_source;
				}
			}
			if ( $review ) {
				// Approval and pending state commit together. No separate replay queue.
				$entry['connection_review'] = $review;
				$entry['source_hash'] = $task['targets'][$target]['source_hash'];
				$entry['source_group'] = $task['targets'][$target]['source_group'];
			}
			unset( $entry['error'], $entry['message'], $entry['failure_event'] ); $entry['retry_confirmed'] = true;
			$task['targets'][$target] = $entry;
			if ( ! self::schedule_history_run( $ordinary ? $target : self::option( 'swq_ml_auto_coordinator', '' ) ) || ! self::put_option( $key, $task ) ) { return new WP_Error( 'swq_auto_resume_failed', 'Could not persist or schedule the item.' ); }
			return $task;
		} );
	}

	/** Run under the existing external CLI Cron and the existing native queue, never inside a frontend request. */
	public static function history_tick( string $target ): void {
		if ( PHP_SAPI !== 'cli' ) { return; }
		self::locked( static function () use ( $target ) {
			$key = 'swq_ml_history_run_' . $target;
			$run = self::option( $key, [] );
			self::history_notice_ensure( $run );
			if ( ! $run || 'running' !== $run['status'] ) {
				self::auto_tick( $target );
				if ( ( ! $run || 'completed' === $run['status'] ) && $target !== self::option( 'swq_ml_auto_coordinator', '' ) && ! self::ordinary_pending( $target ) ) { wp_clear_scheduled_hook( 'swq_ml_history_tick', [ $target ] ); }
				return;
			}
			$previous_user = get_current_user_id();
			wp_set_current_user( $run['actor'] );
			try {
				if ( ! current_user_can( 'publish_posts' ) ) { self::history_block( $key, $run, 'history_actor_forbidden' ); return; }
				if ( $run['job_id'] ) {
					$job = self::history_native_job( $run['job_id'] );
					$id = $run['ids'][ $run['cursor'] ];
					if ( ! $job || 'cancelled' === $job['status'] ) { self::history_block( $key, $run, 'history_job_missing_or_cancelled' ); return; }
					if ( ( $job['user_id'] ?? null ) !== $run['actor'] || ! in_array( $job['status'], [ 'queued', 'running', 'completed' ], true ) || $job['id'] !== $run['job_id'] || $job['target_language'] !== $target || $job['post_ids'] !== [ $id ] || ( $job['options']['history_plan'] ?? '' ) !== $run['plan'] ) {
						self::history_block( $key, $run, 'swq_history_job_identity' ); return;
					}
					if ( 'completed' !== $job['status'] ) {
						// Let the original worker settle a stale identity without transport.
						// A blocked run with an unfinished native item cannot be resumed.
						$args = [ $run['job_id'], $id ];
						if ( ! wp_next_scheduled( SlyTranslate\TranslationQueue::WORKER_HOOK, $args ) && true !== wp_schedule_single_event( max( time(), (int) ( $job['swq_connect_retry']['not_before'] ?? 0 ) ), SlyTranslate\TranslationQueue::WORKER_HOOK, $args, true ) ) { self::history_block( $key, $run, 'history_worker_reschedule_failed' ); }
						return;
					}
					if ( 'history_source_changed' === ( $job['results'][0]['error_code'] ?? '' ) ) { self::history_block( $key, $run, 'history_source_changed' ); return; }
					if ( 1 !== $job['succeeded'] || ! empty( $job['failed'] ) || ! empty( $job['skipped'] ) ) { self::history_block( $key, $run, 'history_native_item_failed' ); return; }
					$receipt = $job['results'][0] ?? [];
					$published = self::history_publish( $run, $id, $receipt );
					if ( is_wp_error( $published ) ) { self::history_block( $key, $run, $published->get_error_code() ); return; }
					$run['published'][$id] = $published;
					$run['last_published'] = $published;
					++$run['cursor'];
					$run['job_id'] = '';
					unset( $run['retry_source_id'] );
					if ( ! self::put_option( $key, $run ) ) { self::history_block( $key, $run, 'history_progress_save' ); return; }
				}
				// Reserve just the next history item at this boundary. Newer
				// ordinary arrivals cannot overtake it while earlier work drains.
				if ( isset( $run['ids'][$run['cursor']] ) && ! isset( $run['fifo_until'] ) ) {
					global $wpdb;
					$run['fifo_until'] = (int) $wpdb->get_var( "SELECT MAX(option_id) FROM {$wpdb->options}" );
					if ( $wpdb->last_error || ! self::put_option( $key, $run ) ) { self::history_block( $key, $run, 'history_progress_save' ); return; }
				}
				if ( self::auto_tick( $target, $run['fifo_until'] ?? null ) ) { return; }
				while ( isset( $run['ids'][ $run['cursor'] ] ) ) {
					$id = $run['ids'][ $run['cursor'] ];
					$source = self::fresh_post( $id );
					if ( ! $source || ! self::update_source( $id ) ) { self::history_block( $key, $run, 'history_source_changed' ); return; }
					$group = self::group( 'post', $id );
					if ( is_wp_error( $group ) ) { self::history_block( $key, $run, $group->get_error_code() ); return; }
					if ( ! SWQ_AI_Translation_Pipeline::history_retry_current( $run, $group, self::history_source_identity( $source ) ) ) {
						self::history_block( $key, $run, 'history_review_identity_changed' );
						return;
					}
					if ( isset( $group[$target] ) ) {
						$existing = self::fresh_post( $group[$target] );
						if ( ! self::public_post( $existing ) || ( '' !== trim( $source->post_content ) && '' === trim( $existing->post_content ) ) ) { self::history_block( $key, $run, 'history_existing_target_requires_review' ); return; }
						$run['reused'][$id] = $existing->ID;
						++$run['cursor'];
						if ( ! self::put_option( $key, $run ) ) { self::history_block( $key, $run, 'history_progress_save' ); return; }
						continue;
					}
					$run['source_hash'] = self::history_source_identity( $source );
					$run['source_group'] = $group;
					if ( ! self::put_option( $key, $run ) ) { self::history_block( $key, $run, 'history_progress_save' ); return; }
					$queued = self::history_enqueue( $target, 1, $run['plan'], ! empty( $run['retry_failed'] ), $run['plan'] );
					if ( is_wp_error( $queued ) ) {
						if ( 'swq_history_queue_busy' !== $queued->get_error_code() ) { self::history_block( $key, $run, $queued->get_error_code() ); }
						return;
					}
					$run['job_id'] = $queued['queue']['job_id'];
					unset( $run['retry_failed'], $run['fifo_until'] );
					if ( ! self::put_option( $key, $run ) ) { self::history_block( $key, $run, 'history_job_save' ); }
					return;
				}
				unset( $run['fifo_until'] );
				$run['status'] = 'completed';
				$run['completed_at'] = gmdate( 'c' );
				if ( self::put_option( $key, $run ) && $target !== self::option( 'swq_ml_auto_coordinator', '' ) && ! self::ordinary_pending( $target ) ) { wp_clear_scheduled_hook( 'swq_ml_history_tick', [ $target ] ); }
			} catch ( Throwable $e ) {
				self::history_block( $key, $run, 'history_unexpected_exception' );
			} finally {
				wp_set_current_user( $previous_user );
			}
		} );
	}

	private static function history_publish( array $run, int $id, array $receipt ) {
		$target = $run['target'];
		$target_id = (int) ( $receipt['translated_post_id'] ?? 0 );
		if ( ! self::queued_source_current( $id, $run['source_hash'] ) ) { return new WP_Error( 'history_source_changed', 'Source eligibility or content changed before publication.' ); }
		$source = get_post( $id ); $post = self::fresh_post( $target_id );
		$group = self::group( 'post', $id );
		if ( ! $post || 'post' !== $post->post_type || '' !== $post->post_password || is_wp_error( $group ) || ( $group[$target] ?? 0 ) !== $target_id || array_diff_assoc( $run['source_group'], $group ) || ! in_array( $post->post_status, [ 'draft', 'publish' ], true ) || ! current_user_can( 'edit_post', $target_id ) || 'sync_warning' === ( $receipt['featured_image_sync']['status'] ?? '' ) || ! hash_equals( (string) ( $receipt['body_sha256'] ?? '' ), hash( 'sha256', $post->post_content ) ) || ! hash_equals( (string) ( $receipt['title_sha256'] ?? '' ), hash( 'sha256', $post->post_title ) ) || ! hash_equals( (string) ( $receipt['excerpt_sha256'] ?? '' ), hash( 'sha256', $post->post_excerpt ) ) || $source->post_date !== $post->post_date || $source->post_date_gmt !== $post->post_date_gmt ) { return new WP_Error( 'history_publish_identity', 'Draft identity, source state, dates, media or language group failed verification.' ); }
		foreach ( [ 'category', 'post_tag', 'series' ] as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) { continue; }
			$source_terms = wp_get_object_terms( $id, $tax, [ 'fields' => 'ids', 'lang' => '' ] );
			$actual = wp_get_object_terms( $target_id, $tax, [ 'fields' => 'ids', 'lang' => '' ] );
			if ( is_wp_error( $source_terms ) || is_wp_error( $actual ) ) { return new WP_Error( 'history_taxonomy_read', 'Could not verify article taxonomy.' ); }
			$expected = array_map( static fn( $term ) => (int) pll_get_term( self::canonical_term( $term ), $target ), $source_terms );
			if ( in_array( 0, $expected, true ) || array_diff( $expected, $actual ) || array_diff( $actual, $expected ) ) { return new WP_Error( 'history_taxonomy_mapping', 'Target article terms differ from the source language mapping.' ); }
		}
		$primary = (int) get_post_meta( $id, '_yoast_wpseo_primary_category', true );
		if ( $primary && (int) pll_get_term( $primary, $target ) !== (int) get_post_meta( $target_id, '_yoast_wpseo_primary_category', true ) ) { return new WP_Error( 'history_primary_mapping', 'Target primary category was not mapped.' ); }
		$thumb = get_post_thumbnail_id( $id );
		if ( $thumb && ( ! pll_get_post( $thumb, $target ) || (int) pll_get_post( $thumb, $target ) !== (int) get_post_thumbnail_id( $target_id ) ) ) { return new WP_Error( 'history_media_mapping', 'Target featured media was not mapped.' ); }
		// Taxonomy/media checks can run hooks. Re-read both sides at the publish boundary.
		$current = self::fresh_post( $target_id );
		if ( ! self::queued_source_current( $id, $run['source_hash'] ) || ! $current || '' !== $current->post_password
			|| 'post' !== $current->post_type || self::target_hash( $current ) !== self::target_hash( $post ) ) {
			return new WP_Error( 'history_publish_identity', 'Article eligibility changed during publication checks.' );
		}
		if ( 'draft' === $post->post_status ) {
			$preserve = static function ( $data, $postarr ) use ( $post ) {
				if ( (int) ( $postarr['ID'] ?? 0 ) === $post->ID ) { foreach ( [ 'post_title', 'post_excerpt', 'post_content' ] as $field ) { $data[$field] = wp_slash( $post->$field ); } }
				return $data;
			};
			add_filter( 'wp_insert_post_data', $preserve, PHP_INT_MAX, 2 );
			try { $saved = wp_update_post( [ 'ID' => $target_id, 'post_status' => 'publish', 'post_date' => $source->post_date, 'post_date_gmt' => $source->post_date_gmt, 'edit_date' => true ], true ); }
			finally { remove_filter( 'wp_insert_post_data', $preserve, PHP_INT_MAX ); }
			if ( is_wp_error( $saved ) || ! $saved ) { return new WP_Error( 'history_publish_failed', 'Native publication failed.' ); }
		}
		clean_post_cache( $target_id ); $final = get_post( $target_id );
		if ( ! self::public_post( $final ) || $post->post_content !== $final->post_content || $post->post_title !== $final->post_title || $post->post_excerpt !== $final->post_excerpt || $source->post_date !== $final->post_date || $source->post_date_gmt !== $final->post_date_gmt || $group !== self::group( 'post', $id ) ) { return new WP_Error( 'history_publish_verification', 'Published article changed unexpectedly; review before proceeding.' ); }
		$series_parts = [];
		$series_ids = wp_get_object_terms( $id, 'series', [ 'fields' => 'ids', 'lang' => '' ] );
		if ( is_wp_error( $series_ids ) ) { return $series_ids; }
		foreach ( $series_ids as $series_id ) {
			$preview = self::series_order( (int) $series_id, $target );
			if ( is_wp_error( $preview ) ) { return $preview; }
			$ordered = self::series_order( (int) $series_id, $target, $preview['id'] );
			if ( is_wp_error( $ordered ) ) { return $ordered; }
			$series_parts[$series_id] = array_search( $target_id, $ordered['expected'], true ) + 1;
		}
		// Complete the existing deferred cache invalidation before the live HTTP check.
		if ( function_exists( 'polylang_w3tc_cache_compat_multilingual_invalidation' ) ) { polylang_w3tc_cache_compat_multilingual_invalidation(); }
		if ( function_exists( 'polylang_w3tc_cache_compat_deferred_configuration_groups' ) ) { polylang_w3tc_cache_compat_deferred_configuration_groups(); }
		$url = get_permalink( $target_id );
		$verified = self::verify_published_url( $url, $target );
		if ( is_wp_error( $verified ) ) { return $verified; }
		return [ 'source_id' => $id, 'target_id' => $target_id, 'url' => $url, 'date' => $final->post_date, 'date_gmt' => $final->post_date_gmt, 'body_sha256' => hash( 'sha256', $final->post_content ), 'series_parts' => $series_parts, 'verified_at' => gmdate( 'c' ) ];
	}

	/** P6 and P7 verify publication at the local HTTPS origin independently of CDN reachability. */
	private static function verify_published_url( $url, string $target ) {
		$home = in_array( $target, pll_languages_list( [ 'fields' => 'slug' ] ), true ) ? wp_parse_url( pll_home_url( $target ) ) : false;
		$parts = is_string( $url ) ? wp_parse_url( $url ) : false;
		if ( empty( $parts['host'] ) || empty( $home['host'] ) || ! in_array( $parts['scheme'] ?? '', [ 'http', 'https' ], true ) || $parts['scheme'] !== ( $home['scheme'] ?? '' ) || 0 !== strcasecmp( $parts['host'], $home['host'] ) || ( $parts['port'] ?? null ) !== ( $home['port'] ?? null ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return new WP_Error( 'history_permalink', 'Published permalink is not on the target language origin.' );
		}
		// A published post may be resumed after an interrupted public verification without regenerating it.
		$args = [ 'timeout' => 20, 'redirection' => 0, 'limit_response_size' => 262144, 'sslverify' => true ];
		if ( 'https' === $parts['scheme'] ) {
			if ( ! defined( 'CURLOPT_RESOLVE' ) || ! WpOrg\Requests\Transport\Curl::test( [ 'ssl' => true ] ) ) { return new WP_Error( 'history_public_http', 'HTTPS origin verification requires the cURL transport.' ); }
			// Match this request instance as well as its URL, even if another HTTP request runs inside a hook.
			$marker = new stdClass();
			$args['swq_publication_origin'] = $marker;
			$resolved = false;
			$resolve = static function ( $handle, $request, $request_url ) use ( $url, $parts, $marker, &$resolved ) {
				if ( $request_url !== $url || ( $request['swq_publication_origin'] ?? null ) !== $marker || 'GET' !== ( $request['method'] ?? '' ) ) { return; }
				$resolved = curl_setopt_array( $handle, [
					CURLOPT_RESOLVE => [ $parts['host'] . ':' . ( $parts['port'] ?? 443 ) . ':127.0.0.1' ],
					CURLOPT_PROXY => '',
					CURLOPT_SSL_VERIFYPEER => true,
					CURLOPT_SSL_VERIFYHOST => 2,
				] );
				if ( ! $resolved ) { throw new WpOrg\Requests\Exception( 'Could not bind publication verification to the HTTPS origin.', 'swq_origin_resolve' ); }
			};
			add_action( 'http_api_curl', $resolve, PHP_INT_MAX, 3 );
			try { $response = wp_remote_get( $url, $args ); }
			finally { remove_action( 'http_api_curl', $resolve, PHP_INT_MAX ); }
			if ( ! $resolved ) { return new WP_Error( 'history_public_http', 'HTTPS origin verification did not use the required connection.' ); }
		} else {
			$response = wp_remote_get( $url, $args );
		}
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) { return new WP_Error( 'history_public_http', 'Publication origin verification did not return HTTP 200.' ); }
		$tags = new WP_HTML_Tag_Processor( wp_remote_retrieve_body( $response ) );
		$canonical = '';
		while ( $tags->next_tag( [ 'tag_name' => 'LINK' ] ) ) {
			if ( 'canonical' === $tags->get_attribute( 'rel' ) ) { $canonical = (string) $tags->get_attribute( 'href' ); break; }
		}
		if ( $canonical !== $url ) { return new WP_Error( 'history_public_canonical', 'Public canonical URL differs from the published permalink.' ); }
		return true;
	}

	/** A preview is based only on a confirmed exact target-language name collision. */
	public static function preview_merge( int $left, int $right, string $target, string $name, int $preferred_zh = 0 ) {
		return self::locked( static function () use ( $left, $right, $target, $name, $preferred_zh ) {
			$left = self::canonical_term( $left );
			$right = self::canonical_term( $right );
			$a = self::group( 'term', $left );
			$b = self::group( 'term', $right );
			if ( is_wp_error( $a ) || is_wp_error( $b ) ) {
				return is_wp_error( $a ) ? $a : $b;
			}
			$name = self::stored_name( $name, 'post_tag' );
			if ( '' === $name || ! isset( $a[$target] ) && ! isset( $b[$target] ) ) {
				return new WP_Error( 'swq_ml_no_collision', 'At least one existing target-language tag must have the translated name.' );
			}
			$term_snapshots = [];
			foreach ( [ $a, $b ] as $group ) {
				foreach ( $group as $lang => $id ) {
					$term = self::term( $id, 'post_tag' );
					if ( ! $term instanceof WP_Term || ( $lang === $target && $term->name !== $name ) ) {
						return new WP_Error( 'swq_ml_no_collision', 'The groups are not tags with an exact matching target-language name.' );
					}
					$term_snapshots[$id] = [ 'language' => $lang, 'name' => $term->name, 'slug' => $term->slug ];
				}
			}
			ksort( $term_snapshots );
			if ( $a === $b ) {
				return [ 'status' => 'already_merged', 'keep' => $a, 'remove' => [], 'cache_urls' => [] ];
			}
			$zh = self::CANONICAL_TAG_LANGUAGE;
			if ( $preferred_zh ) {
				if ( $preferred_zh !== ( $a[$zh] ?? 0 ) && $preferred_zh !== ( $b[$zh] ?? 0 ) ) {
					return new WP_Error( 'swq_ml_canonical_invalid', 'The specified Chinese tag is not a member of either group.' );
				}
				$swap = $preferred_zh === ( $b[$zh] ?? 0 );
			} else {
				if ( ! isset( $a[$zh] ) && ! isset( $b[$zh] ) ) {
					return new WP_Error( 'swq_ml_canonical_missing', 'Neither tag group has a Chinese canonical member; manual review is required.' );
				}
				$swap = ! isset( $a[$zh] ) || ( isset( $b[$zh] ) && $b[$zh] < $a[$zh] );
			}
			if ( $swap ) {
				[ $a, $b ] = [ $b, $a ];
			}
			$plan = self::build_merge_plan( $left, $right, $target, $name, $preferred_zh, $a, $b, $term_snapshots );
			return is_wp_error( $plan ) ? $plan : self::fingerprint( $plan );
		} );
	}

	/** Both callers establish their own identity requirements before selecting the retained group. */
	private static function build_merge_plan( int $left, int $right, string $target, string $name, int $preferred_zh, array $a, array $b, array $term_snapshots ) {
		$keep = self::map( $a + $b );
		$remove = [];
		$cache_urls = [];
		$posts = [];
		foreach ( $b as $lang => $old ) {
			if ( $keep[$lang] === $old ) {
				continue;
			}
			$new = $keep[$lang];
			$remove[$old] = $new;
			// Retain the old archive URL solely for precise cache invalidation after deletion.
			$old_url = get_term_link( $old, 'post_tag' );
			if ( is_string( $old_url ) && '' !== $old_url ) {
				$cache_urls[] = $old_url;
			}
			$objects = get_objects_in_term( $old, 'post_tag' );
			if ( is_wp_error( $objects ) ) {
				return $objects;
			}
			foreach ( $objects as $post_id ) {
				$post_id = (int) $post_id;
				if ( ! isset( $posts[$post_id] ) ) {
					$tags = self::post_tags( $post_id );
					if ( is_wp_error( $tags ) ) {
						return $tags;
					}
					$posts[$post_id] = $tags;
				}
				if ( ! in_array( $old, $posts[$post_id], true ) || self::language( 'post', $post_id ) !== $lang ) {
					return new WP_Error( 'swq_ml_invalid_article_tag', 'An article/tag relationship is inconsistent and needs review.', [ 'post_id' => $post_id, 'term_id' => $old ] );
				}
				foreach ( $posts[$post_id] as $tag_id ) {
					if ( self::language( 'term', $tag_id ) !== $lang ) {
						return new WP_Error( 'swq_ml_invalid_article_tag', 'An affected article already has a foreign-language tag; review before merging.', [ 'post_id' => $post_id, 'term_id' => $tag_id ] );
					}
				}
			}
		}
		ksort( $posts );
		$plan = [ 'status' => 'prepared', 'left' => $left, 'right' => $right, 'target' => $target, 'name' => $name, 'preferred_zh' => $preferred_zh, 'a' => $a, 'b' => $b, 'keep' => $keep, 'remove' => $remove, 'terms' => $term_snapshots, 'posts' => $posts, 'cache_urls' => $cache_urls ];
		return $plan;
	}

	private static function fingerprint( array $plan ): array {
		$plan['id'] = hash( 'sha256', wp_json_encode( $plan ) );
		return $plan;
	}

	/**
	 * A separate operator provisions a reviewed record in a non-autoloaded option.
	 * The command accepts its digest, never a caller-supplied name or a review file.
	 */
	public static function correct_tag( string $review_id, string $approved_plan = '', string $approved_members = '' ) {
		return self::locked( static function () use ( $review_id, $approved_plan, $approved_members ) {
			if ( ! current_user_can( 'manage_options' ) || ! current_user_can( get_taxonomy( 'post_tag' )->cap->manage_terms ) ) {
				return new WP_Error( 'swq_ml_merge_forbidden', 'Historical corrections require an administrator with tag management rights.' );
			}
			if ( $error = self::pending_error() ) {
				return $error;
			}
			if ( ! preg_match( '/^[a-f0-9]{64}$/D', $review_id ) || ( '' !== $approved_plan && ! preg_match( '/^[a-f0-9]{64}$/D', $approved_plan ) ) ) {
				return new WP_Error( 'swq_ml_review_invalid', 'Expected SHA-256 review and plan identifiers.' );
			}
			$review = self::option( self::TAG_REVIEW . $review_id );
			if ( ! is_array( $review ) || hash( 'sha256', wp_json_encode( $review ) ) !== $review_id ||
				'approved' !== ( $review['status'] ?? '' ) || 'confirmed' !== ( $review['purpose'] ?? '' ) ||
				! is_string( $review['evidence_sha256'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $review['evidence_sha256'] ) ||
				! is_string( $review['evidence_row'] ?? null ) || '' === trim( $review['evidence_row'] ) ) {
				return new WP_Error( 'swq_ml_review_invalid', 'A trusted, approved translation review and a confirmed source purpose are required.' );
			}
			if ( '' !== $approved_plan ) {
				$completed = self::option( 'swq_ml_tag_merge_' . $approved_plan );
				if ( is_array( $completed ) && 'completed' === ( $completed['status'] ?? '' ) &&
					'historical_correction' === ( $completed['type'] ?? '' ) && $review_id === $completed['review_id'] &&
					$approved_members === $completed['member_approval'] && self::valid_correction_journal( $completed ) ) {
					return $completed;
				}
			}
			$plan = self::correction_plan( $review_id, $review );
			if ( is_wp_error( $plan ) || ( '' === $approved_plan && '' === $approved_members ) ) {
				return $plan;
			}
			if ( $approved_plan !== $plan['id'] ) {
				return new WP_Error( 'swq_ml_plan_stale', 'The correction plan differs from the approved preview.' );
			}
			if ( $approved_members !== $plan['member_approval'] ) {
				return new WP_Error( 'swq_ml_members_unapproved', 'Explicit approval of every language disposition is required.' );
			}
			return self::commit_merge( $plan );
		} );
	}

	private static function correction_plan( string $review_id, array $review ) {
		foreach ( [ 'source_id', 'old_id', 'target_id' ] as $field ) {
			if ( ! is_int( $review[$field] ?? null ) || $review[$field] < 1 ) {
				return new WP_Error( 'swq_ml_review_invalid', 'The review must identify the source, historical and target tags.' );
			}
		}
		foreach ( [ 'source_language', 'language', 'source_name', 'old_name', 'name' ] as $field ) {
			if ( ! is_string( $review[$field] ?? null ) || '' === trim( $review[$field] ) ) {
				return new WP_Error( 'swq_ml_review_invalid', 'The review must specify both languages and all three names.' );
			}
		}
		$source = $review['source_id'];
		$old = $review['old_id'];
		$target = $review['target_id'];
		$lang = $review['language'];
		$from = $review['source_language'];
		$name = $review['name'];
		$losing = self::group( 'term', $source );
		$retained = self::group( 'term', $target );
		if ( is_wp_error( $losing ) || is_wp_error( $retained ) ) {
			return is_wp_error( $losing ) ? $losing : $retained;
		}
		if ( $from === $lang || ( $losing[$from] ?? 0 ) !== $source || ( $losing[$lang] ?? 0 ) !== $old ||
			( $retained[$lang] ?? 0 ) !== $target || $losing === $retained ||
			$losing !== ( $review['source_group'] ?? null ) || $retained !== ( $review['target_group'] ?? null ) ) {
			return new WP_Error( 'swq_ml_review_identity', 'The current groups do not match the reviewed identities.' );
		}
		if ( array_keys( $retained ) !== array_keys( $losing ) ) {
			return new WP_Error( 'swq_ml_review_scope', 'Both groups must have the same languages for a whole-group correction.' );
		}
		$terms = [];
		$urls = [];
		foreach ( [ $retained, $losing ] as $group ) {
			foreach ( $group as $code => $id ) {
				$term = self::term( $id, 'post_tag' );
				$url = get_term_link( $id, 'post_tag' );
				if ( ! $term instanceof WP_Term || ! is_string( $url ) || '' === $url ) {
					return new WP_Error( 'swq_ml_review_identity', 'A reviewed tag or archive is missing.' );
				}
				$terms[$id] = [ 'language' => $code, 'name' => $term->name, 'slug' => $term->slug, 'term_taxonomy_id' => (int) $term->term_taxonomy_id ];
				$urls[$id] = $url;
			}
		}
		if ( $terms[$source]['name'] !== $review['source_name'] || $terms[$old]['name'] !== $review['old_name'] ||
			$terms[$old]['name'] === $name || $terms[$target]['name'] !== $name || self::stored_name( $name, 'post_tag' ) !== $name ) {
			return new WP_Error( 'swq_ml_review_identity', 'The stored names do not match the reviewed historical correction.' );
		}
		$matches = self::exact_terms( 'post_tag', $lang, $name, 0 );
		if ( is_wp_error( $matches ) || ! in_array( $target, $matches, true ) ) {
			return new WP_Error( 'swq_ml_review_identity', 'The selected target must be an exact match in the reviewed language.' );
		}
		if ( ( count( $matches ) > 1 || isset( $review['candidate_ids'] ) ) && ( $review['candidate_ids'] ?? null ) !== $matches ) {
			return new WP_Error( 'swq_ml_review_ambiguous', 'Review all matching target IDs and explicitly select one.' );
		}
		$groups = self::correction_groups( $retained, $losing );
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}
		ksort( $terms );
		$plan = self::build_merge_plan( $target, $old, $lang, $name, 0, $retained, $losing, $terms );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		$plan['type'] = 'historical_correction';
		$plan['review_id'] = $review_id;
		$plan['review'] = $review;
		$plan['matches'] = $matches;
		$plan['groups'] = $groups;
		$plan['urls'] = $urls;
		$plan['dispositions'] = [];
		$approval = [];
		foreach ( $losing as $code => $id ) {
			$plan['dispositions'][$code] = [ 'retire' => $id, 'keep' => $retained[$code] ];
			$approval[] = $code . ':' . $id . ':' . $retained[$code];
		}
		$plan['member_approval'] = implode( ',', $approval );
		$plan['articles'] = [];
		$plan['article_state'] = [];
		foreach ( $terms as $id => $term ) {
			$objects = get_objects_in_term( $id, 'post_tag' );
			if ( is_wp_error( $objects ) ) {
				return $objects;
			}
			$objects = array_map( 'intval', $objects );
			sort( $objects );
			$plan['articles'][$id] = $objects;
			foreach ( $objects as $post_id ) {
				$tags = $plan['posts'][$post_id] ?? self::post_tags( $post_id );
				if ( is_wp_error( $tags ) || ! in_array( $id, $tags, true ) || self::language( 'post', $post_id ) !== $term['language'] ) {
					return new WP_Error( 'swq_ml_invalid_article_tag', 'A reviewed tag has inconsistent article membership.' );
				}
				$status = get_post_status( $post_id );
				if ( 'post' !== get_post_type( $post_id ) || ! in_array( $status, [ 'publish', 'draft' ], true ) ) {
					return new WP_Error( 'swq_ml_invalid_article_tag', 'Only published and draft articles are supported for historical corrections.' );
				}
				$plan['article_state'][$post_id] = [ 'language' => $term['language'], 'status' => $status, 'tags' => $tags, 'after' => self::final_tags( $tags, $plan['remove'] ) ];
			}
		}
		// A previous correction can change a shared target even when all source tags were empty.
		$aliases = self::option( self::ALIASES, [] );
		if ( ! is_array( $aliases ) || array_intersect_key( $aliases, $terms ) ) {
			return new WP_Error( 'swq_ml_review_identity', 'A live reviewed tag is also recorded as an alias.' );
		}
		$plan['target_aliases'] = array_intersect( $aliases, $retained );
		$plan['alias_baseline'] = $aliases;
		return self::fingerprint( $plan );
	}

	/** A valid forward map alone cannot exclude a stray physical member or a third group's claim. */
	private static function correction_groups( array $retained, array $losing ) {
		$taxonomy = self::model( 'term' )->get_tax_translations();
		$groups = [];
		foreach ( array_filter( [ $retained, $losing ] ) as $map ) {
			$row = self::relationship( reset( $map ), $taxonomy );
			if ( ! is_array( $row ) || isset( $groups[$row['term_id']] ) ) {
				return new WP_Error( 'swq_ml_group_invalid', 'Expected two distinct physical groups.' );
			}
			$raw = @unserialize( $row['description'], [ 'allowed_classes' => false ] );
			$physical = get_objects_in_term( (int) $row['term_id'], $taxonomy );
			$ids = array_values( $map );
			sort( $ids );
			if ( ! is_array( $raw ) || array_diff_key( $raw, $map ) || is_wp_error( $physical ) || array_map( 'intval', $physical ) !== $ids ) {
				return new WP_Error( 'swq_ml_group_invalid', 'The physical group differs from its complete translation map.' );
			}
			$group_term = self::term( (int) $row['term_id'], $taxonomy );
			if ( ! $group_term instanceof WP_Term ) {
				return new WP_Error( 'swq_ml_group_invalid', 'The translation group term is missing.' );
			}
			$groups[$row['term_id']] = [ 'term_taxonomy_id' => (int) $group_term->term_taxonomy_id, 'members' => $map ];
		}
		$claims = self::correction_claims( array_merge( array_values( $retained ), array_values( $losing ) ) );
		if ( is_wp_error( $claims ) || count( $claims ) !== count( $groups ) || array_diff( $claims, array_keys( $groups ) ) ) {
			return new WP_Error( 'swq_ml_group_invalid', 'Another translation group claims a reviewed member.' );
		}
		return $groups;
	}

	private static function correction_claims( array $ids ) {
		global $wpdb;
		$taxonomy = self::model( 'term' )->get_tax_translations();
		$pattern = '(i:|s:[0-9]+:")(' . implode( '|', $ids ) . ')(;|";)';
		$claims = $wpdb->get_col( $wpdb->prepare( "SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND description REGEXP %s", $taxonomy, $pattern ) );
		return $wpdb->last_error ? new WP_Error( 'swq_ml_group_invalid', 'Unable to verify reverse translation claims.' ) : array_map( 'intval', $claims );
	}

	private static function valid_correction_journal( array $plan ): bool {
		if ( ! is_string( $plan['review_id'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $plan['review_id'] ) ||
			self::option( self::TAG_REVIEW . $plan['review_id'] ) !== ( $plan['review'] ?? null ) ||
			! in_array( $plan['status'] ?? '', [ 'prepared', 'migrated', 'linked', 'deleted', 'completed' ], true ) ) {
			return false;
		}
		$id = $plan['id'] ?? '';
		unset( $plan['id'] );
		$plan['status'] = 'prepared';
		return self::fingerprint( $plan )['id'] === $id;
	}

	public static function execute_plan( array $plan ) {
		return self::locked( static function () use ( $plan ) {
			if ( $error = self::pending_error() ) {
				return $error;
			}
			if ( isset( $plan['type'] ) ) {
				return new WP_Error( 'swq_ml_plan_invalid', 'Typed plans require their own approval entry point.' );
			}
			if ( 'already_merged' === ( $plan['status'] ?? '' ) ) {
				return $plan;
			}
			if ( ! isset( $plan['left'], $plan['right'], $plan['target'], $plan['name'], $plan['preferred_zh'], $plan['id'] ) ) {
				return new WP_Error( 'swq_ml_plan_invalid', 'Invalid merge plan.' );
			}
			$fresh = self::preview_merge( $plan['left'], $plan['right'], $plan['target'], $plan['name'], $plan['preferred_zh'] );
			if ( is_wp_error( $fresh ) ) {
				return $fresh;
			}
			if ( ( $fresh['id'] ?? '' ) !== $plan['id'] ) {
				return new WP_Error( 'swq_ml_plan_stale', 'The merge plan has changed; obtain a new preview.' );
			}
			return self::commit_merge( $fresh );
		} );
	}

	private static function commit_merge( array $fresh ) {
		if ( ! self::can_merge( $fresh ) ) {
			return new WP_Error( 'swq_ml_merge_forbidden', 'Insufficient permissions to merge all tags and article relationships.' );
		}
		do_action( 'swq_multilingual_tag_merge_prepared', $fresh );
		if ( ! self::put_option( self::PENDING, $fresh ) ) {
			return new WP_Error( 'swq_ml_journal_failed', 'The merge journal could not be persisted.' );
		}
		return self::apply_plan( $fresh );
	}

	public static function resume_merge( string $id ) {
		return self::locked( static function () use ( $id ) {
			$plan = self::option( self::PENDING );
			if ( ! is_array( $plan ) || $plan['id'] !== $id ) {
				$completed = preg_match( '/^[a-f0-9]{64}$/D', $id ) ? self::option( 'swq_ml_tag_merge_' . $id ) : false;
				return is_array( $completed ) ? $completed : new WP_Error( 'swq_ml_plan_missing', 'No matching pending or completed merge.' );
			}
			if ( isset( $plan['type'] ) && ( 'historical_correction' !== $plan['type'] || ! current_user_can( 'manage_options' ) || ! self::valid_correction_journal( $plan ) ) ) {
				return new WP_Error( 'swq_ml_plan_invalid', 'The correction journal failed its approval fingerprint check.' );
			}
			return self::can_merge( $plan ) ? self::apply_plan( $plan ) : new WP_Error( 'swq_ml_merge_forbidden', 'Insufficient permissions to resume the merge.' );
		} );
	}

	private static function can_merge( array $plan ): bool {
		if ( ! current_user_can( get_taxonomy( 'post_tag' )->cap->manage_terms ) ) {
			return false;
		}
		foreach ( array_keys( $plan['remove'] ) as $id ) {
			if ( self::term( $id, 'post_tag' ) instanceof WP_Term && ! current_user_can( 'delete_term', $id ) ) {
				return false;
			}
		}
		foreach ( array_keys( $plan['posts'] ) as $id ) {
			if ( ! current_user_can( 'edit_post', $id ) ) {
				return false;
			}
		}
		return true;
	}

	private static function final_tags( array $before, array $remove ): array {
		$expected = array_values( array_unique( array_map( static fn( $id ) => $remove[$id] ?? $id, $before ) ) );
		sort( $expected, SORT_NUMERIC );
		return $expected;
	}

	private static function update_stage( array &$plan, string $stage ) {
		$plan['status'] = $stage;
		return self::put_option( self::PENDING, $plan ) ? true : new WP_Error( 'swq_ml_journal_failed', 'Could not persist the merge stage.', [ 'plan_id' => $plan['id'] ] );
	}

	/** Do not let taxonomy synchronization rewrite unrelated translations during a merge. */
	public static function exclude_tag_sync( array $taxonomies ): array {
		return array_values( array_diff( $taxonomies, [ 'post_tag' ] ) );
	}

	private static function verify_articles( array $plan, bool $deleted ) {
		foreach ( $plan['posts'] as $post_id => $before ) {
			$current = self::post_tags( (int) $post_id );
			$expected = self::final_tags( $before, $plan['remove'] );
			if ( is_wp_error( $current ) || array_diff( $expected, $current ) || ( $deleted && array_intersect( array_keys( $plan['remove'] ), $current ) ) ) {
				return new WP_Error( 'swq_ml_articles_verify_failed', 'Article tag migration is incomplete.', [ 'plan_id' => $plan['id'], 'post_id' => $post_id ] );
			}
		}
		return true;
	}

	private static function verify_no_new_articles( array $plan ) {
		foreach ( $plan['remove'] as $old => $new ) {
			if ( ! self::term( $old, 'post_tag' ) instanceof WP_Term ) {
				continue;
			}
			$objects = get_objects_in_term( $old, 'post_tag' );
			if ( is_wp_error( $objects ) || array_diff( array_map( 'intval', $objects ), array_keys( $plan['posts'] ) ) ) {
				return new WP_Error( 'swq_ml_articles_changed', 'Article relationships changed after preview; stop and review the pending merge.', [ 'plan_id' => $plan['id'], 'term_id' => $old ] );
			}
			foreach ( $objects as $post_id ) {

				$tags = self::post_tags( (int) $post_id );
				if ( is_wp_error( $tags ) || ! in_array( $new, $tags, true ) ) {
					return new WP_Error( 'swq_ml_articles_verify_failed', 'A source article has not acquired the retained tag.', [ 'plan_id' => $plan['id'], 'post_id' => $post_id ] );
				}
			}
		}
		return true;
	}

	/** Check the actual progress, including the window between a mutation and its journal update. */
	private static function verify_correction_state( array $plan ) {
		$stage = $plan['status'];
		$aliases = self::option( self::ALIASES, [] );
		$baseline = $plan['alias_baseline'] ?? null;
		if ( ! is_array( $baseline ) || ! is_array( $aliases ) || array_diff_assoc( $baseline, $aliases ) ) {
			return new WP_Error( 'swq_ml_plan_changed', 'A historical alias is missing or changed.' );
		}
		$published = array_intersect_key( $aliases, $plan['remove'] );
		$linked = in_array( $stage, [ 'linked', 'deleted' ], true );
		if ( ( $published && ( ! $linked || array_diff_assoc( $plan['remove'], $published ) ) ) ||
			( 'deleted' === $stage && ! $published ) ) {
			return new WP_Error( 'swq_ml_plan_changed', 'The retirement aliases do not match the journal stage.' );
		}
		$gone = [];
		foreach ( $plan['remove'] as $old => $new ) {
			$term = self::term( $old );
			if ( null === $term ) {
				if ( ! $published || self::canonical_term( $old ) !== $new ) {
					return new WP_Error( 'swq_ml_plan_changed', 'A missing tag has no approved alias.' );
				}
				$gone[$old] = true;
			} elseif ( 'deleted' === $stage || ! $term instanceof WP_Term ) {
				return new WP_Error( 'swq_ml_plan_changed', 'A retired tag still exists or cannot be verified.' );
			}
		}
		$groups = self::verify_correction_groups( $plan, $gone );
		if ( is_wp_error( $groups ) ) {
			return $groups;
		}
		foreach ( $plan['article_state'] as $post_id => $before ) {
			wp_cache_delete( $post_id, 'posts' );
			$post = get_post( $post_id );
			$tags = self::post_tags( $post_id );
			$required = array_diff_key( array_flip( $before['tags'] ), $gone );
			if ( 'prepared' !== $stage ) {
				$required += array_flip( $before['after'] );
			}
			if ( ! $post instanceof WP_Post || (int) $post->ID !== $post_id || 'post' !== $post->post_type ||
				$before['status'] !== $post->post_status || self::language( 'post', $post_id ) !== $before['language'] ||
				is_wp_error( $tags ) || array_diff( array_keys( $required ), $tags ) || array_intersect( array_keys( $gone ), $tags ) ) {
				return new WP_Error( 'swq_ml_articles_changed', 'A reviewed article or protected tag changed.', [ 'post_id' => $post_id ] );
			}
			foreach ( array_diff( $tags, $before['tags'] ) as $added ) {
				if ( isset( $plan['remove'][$added] ) || self::language( 'term', $added ) !== $before['language'] ) {
					return new WP_Error( 'swq_ml_articles_changed', 'An unexpected retiring or foreign-language tag was added.', [ 'post_id' => $post_id ] );
				}
			}
		}
		return true;
	}

	private static function verify_correction_groups( array $plan, array $gone ) {
		// The intact target already has the approved map. Polylang removes the losing
		// group's members one at a time, so only the still-live subset may remain.
		$losing = array_diff( $plan['b'], array_keys( $gone ) );
		$expected = $plan['groups'];
		foreach ( $expected as $id => $group ) {
			if ( $group['members'] === $plan['b'] ) {
				$expected[$id]['members'] = $losing;
				if ( ! $losing ) {
					unset( $expected[$id] );
				}
			}
		}
		$claims = self::correction_claims( array_keys( $plan['terms'] ) );
		if ( is_wp_error( $claims ) || count( $claims ) !== count( $expected ) || array_diff( $claims, array_keys( $expected ) ) ) {
			return new WP_Error( 'swq_ml_group_invalid', 'Unexpected translation claims for reviewed or retired members.' );
		}
		$groups = self::correction_groups( $plan['keep'], $losing );
		if ( $groups !== $expected || self::group( 'term', $plan['left'] ) !== $plan['keep'] ||
			( $losing && self::group( 'term', reset( $losing ) ) !== $losing ) ) {
			return new WP_Error( 'swq_ml_group_invalid', 'The live groups do not match the approved retirement progress.' );
		}
		foreach ( $gone as $old => $unused ) {
			if ( null !== self::relationship( $old, self::model( 'term' )->get_tax_translations() ) ) {
				return new WP_Error( 'swq_ml_group_invalid', 'A retired member still has a physical translation group.' );
			}
		}
		return true;
	}

	/** Reject any intervening unrelated group link; a partial save may contain a subset of the journaled IDs. */
	private static function validate_plan_scope( array $plan ) {
		if ( 'historical_correction' === ( $plan['type'] ?? '' ) ) {
			$result = self::verify_correction_state( $plan );
			if ( is_wp_error( $result ) ) { return $result; }
		}
		$allowed = [];
		foreach ( [ $plan['a'], $plan['b'] ] as $group ) {
			foreach ( $group as $language => $id ) {
				$allowed[$id] = $language;
			}
		}
		$taxonomy = self::model( 'term' )->get_tax_translations();
		foreach ( $allowed as $id => $language ) {
			$term = self::term( $id, 'post_tag' );
			if ( ! $term instanceof WP_Term ) {
				if ( isset( $plan['remove'][$id] ) && in_array( $plan['status'], [ 'linked', 'deleted' ], true ) ) {
					continue;
				}
				return new WP_Error( 'swq_ml_plan_changed', 'A required tag disappeared after the merge preview.', [ 'plan_id' => $plan['id'], 'term_id' => $id ] );
			}
			if ( self::language( 'term', $id ) !== $language || $term->name !== $plan['terms'][$id]['name'] || $term->slug !== $plan['terms'][$id]['slug'] ) {
				return new WP_Error( 'swq_ml_plan_changed', 'A journaled tag changed language, name or URL slug.', [ 'plan_id' => $plan['id'], 'term_id' => $id ] );
			}
			if ( 'historical_correction' === ( $plan['type'] ?? '' ) &&
				( (int) $term->term_taxonomy_id !== $plan['terms'][$id]['term_taxonomy_id'] || get_term_link( $term, 'post_tag' ) !== $plan['urls'][$id] ) ) {
				return new WP_Error( 'swq_ml_plan_changed', 'A reviewed taxonomy identity or archive URL changed.', [ 'plan_id' => $plan['id'], 'term_id' => $id ] );
			}
			$row = self::relationship( $id, $taxonomy );
			if ( is_wp_error( $row ) ) {
				return $row;
			}
			if ( ! $row ) { continue; }
			$physical = get_objects_in_term( (int) $row['term_id'], $taxonomy );
			$raw = @unserialize( $row['description'], [ 'allowed_classes' => false ] );
			if ( is_wp_error( $physical ) || ! is_array( $raw ) || array_diff( array_map( 'intval', $physical ), array_keys( $allowed ) ) ) {
				return new WP_Error( 'swq_ml_plan_changed', 'A journaled group has an unrelated member or unreadable description.', [ 'plan_id' => $plan['id'] ] );
			}
			foreach ( array_intersect_key( $raw, array_flip( pll_languages_list( [ 'fields' => 'slug' ] ) ) ) as $code => $member ) {
				if ( ! is_numeric( $member ) || ( $allowed[(int) $member] ?? null ) !== $code ) {
					return new WP_Error( 'swq_ml_plan_changed', 'A journaled group has an unexpected language mapping.', [ 'plan_id' => $plan['id'] ] );
				}
			}
		}
		return true;
	}

	/** Recoverable forward-only merge: journal -> add -> verify -> link -> alias -> delete -> verify. */
	private static function apply_plan( array $plan ) {
		add_filter( 'pll_copy_taxonomies', [ self::class, 'exclude_tag_sync' ], PHP_INT_MAX );
		try {
			$result = self::validate_plan_scope( $plan );
			if ( is_wp_error( $result ) ) { return $result; }
			if ( 'prepared' === $plan['status'] ) {
				foreach ( $plan['posts'] as $post_id => $before ) {
					$current = self::post_tags( (int) $post_id );
					if ( is_wp_error( $current ) || array_diff( $before, $current ) ) {
						return new WP_Error( 'swq_ml_articles_changed', 'An article lost a tag after preview; review the pending journal.', [ 'plan_id' => $plan['id'], 'post_id' => $post_id ] );
					}
					$add = array_diff( self::final_tags( $before, $plan['remove'] ), $current );
					if ( $add ) {
						$result = wp_add_object_terms( (int) $post_id, array_values( $add ), 'post_tag' );
						if ( is_wp_error( $result ) ) {
							return $result;
						}
					}
				}
				$result = self::verify_articles( $plan, false );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$result = self::verify_no_new_articles( $plan );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$result = self::update_stage( $plan, 'migrated' );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			if ( 'migrated' === $plan['status'] ) {
				if ( 'historical_correction' === ( $plan['type'] ?? '' ) ) {
					$result = self::validate_plan_scope( $plan );
					if ( is_wp_error( $result ) ) { return $result; }
				}
				// The deliberate omissions here are precisely the journaled losing members.
				$result = self::save_group( 'term', $plan['keep'], true );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$result = self::update_stage( $plan, 'linked' );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			if ( 'linked' === $plan['status'] ) {
				$result = self::validate_plan_scope( $plan );
				if ( is_wp_error( $result ) ) { return $result; }
				if ( self::group( 'term', (int) reset( $plan['keep'] ) ) !== $plan['keep'] ) {
					return new WP_Error( 'swq_ml_group_verify_failed', 'Retained group changed before deletion.', [ 'plan_id' => $plan['id'] ] );
				}
				$result = self::verify_articles( $plan, false );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				$result = self::verify_no_new_articles( $plan );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
				// Persist deleted-ID aliases before any destructive operation.
				$aliases = self::option( self::ALIASES, [] );
				foreach ( $plan['remove'] as $old => $new ) {
					$aliases[$old] = $new;
				}
				if ( ! self::put_option( self::ALIASES, $aliases ) ) {
					return new WP_Error( 'swq_ml_journal_failed', 'Could not persist tag aliases before deletion.' );
				}
				foreach ( $plan['remove'] as $old => $new ) {
					if ( ! self::term( $old, 'post_tag' ) instanceof WP_Term ) {
						continue;
					}
					$result = self::verify_no_new_articles( $plan );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					$result = wp_delete_term( $old, 'post_tag', [ 'default' => $new, 'force_default' => true ] );
					if ( true !== $result || self::term( $old, 'post_tag' ) instanceof WP_Term ) {
						return is_wp_error( $result ) ? $result : new WP_Error( 'swq_ml_delete_failed', 'Could not delete the migrated tag.', [ 'plan_id' => $plan['id'], 'term_id' => $old ] );
					}
				}
				$result = self::update_stage( $plan, 'deleted' );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			$result = self::verify_articles( $plan, true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
			foreach ( $plan['keep'] as $member ) {
				if ( self::group( 'term', $member ) !== $plan['keep'] ) {
					return new WP_Error( 'swq_ml_group_verify_failed', 'Final tag group verification failed.', [ 'plan_id' => $plan['id'] ] );
				}
			}
			if ( 'historical_correction' === ( $plan['type'] ?? '' ) ) {
				$result = self::validate_plan_scope( $plan );
				if ( is_wp_error( $result ) ) { return $result; }
			}
			do_action( 'swq_multilingual_tag_merge_completed', $plan );
			if ( 'historical_correction' === ( $plan['type'] ?? '' ) ) {
				$result = self::validate_plan_scope( $plan );
				if ( is_wp_error( $result ) ) { return $result; }
			}
			$plan['status'] = 'completed';
			if ( ! self::put_option( 'swq_ml_tag_merge_' . $plan['id'], $plan ) ) {
				return new WP_Error( 'swq_ml_journal_failed', 'Could not persist the completed merge record.' );
			}
			delete_option( self::PENDING );
			if ( self::option( self::PENDING ) ) {
				return new WP_Error( 'swq_ml_journal_failed', 'Could not clear the completed pending merge.' );
			}
			return $plan;
		} finally {
			remove_filter( 'pll_copy_taxonomies', [ self::class, 'exclude_tag_sync' ], PHP_INT_MAX );
		}
	}

	/** During a managed save, Yoast's primary choice is local to each article.
	 * Polylang's normal taxonomy synchronization remains available to editors.
	 */
	public static function exclude_managed_primary_sync( array $keys ): array {
		return self::$locked ? self::exclude_primary_category_meta( $keys ) : $keys;
	}

	/** Keep language-specific taxonomy IDs out of text translation and native clearing. */
	public static function exclude_primary_category_meta( array $keys ): array {
		return function_exists( 'pll_is_translated_taxonomy' ) && pll_is_translated_taxonomy( 'category' )
			? array_values( array_diff( $keys, [ '_yoast_wpseo_primary_category' ] ) ) : $keys;
	}

	/** Primary category is a language-specific relationship, not translatable text. */
	public static function sync_yoast_primary_category( int $source_id, int $target_id, string $to, int $previous_primary = 0 ) {
		if ( ! class_exists( 'WPSEO_Primary_Term' ) || ! pll_is_translated_taxonomy( 'category' ) ) {
			return true;
		}
		return self::locked( static function () use ( $source_id, $target_id, $to, $previous_primary ) {
			$posts = self::group( 'post', $source_id );
			if ( is_wp_error( $posts ) || ( $posts[$to] ?? 0 ) !== $target_id || $source_id === $target_id ) {
				return is_wp_error( $posts ) ? $posts : new WP_Error( 'swq_ml_primary_post_mismatch', 'The target post is not the linked translation.' );
			}
			$target_primary = new WPSEO_Primary_Term( 'category', $target_id );
			$assigned = wp_get_object_terms( $target_id, 'category', [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ] );
			if ( is_wp_error( $assigned ) ) {
				return $assigned;
			}
			$is_valid = static fn( int $id ) => in_array( $id, $assigned, true ) && self::language( 'term', $id ) === $to;
			// A valid manual choice remains authoritative during overwrite, even if
			// another save hook has changed the field while updating the post.
			$current = (int) $target_primary->get_primary_term();
			if ( $is_valid( $previous_primary ) ) {
				$desired = $previous_primary;
			} elseif ( $is_valid( $current ) ) {
				return true;
			} else {
				$source_primary = ( new WPSEO_Primary_Term( 'category', $source_id ) )->get_primary_term();
				if ( ! $source_primary ) {
					return true; // No valid source primary; do not invent a category preference.
				}
				$terms = self::group( 'term', $source_primary );
				if ( is_wp_error( $terms ) ) {
					return $terms;
				}
				$desired = $terms[$to] ?? 0;
				if ( ! $is_valid( $desired ) ) {
					return new WP_Error( 'swq_ml_primary_category_missing', 'The mapped primary category is not assigned to the translated post.', [ 'translated_post_id' => $target_id ] );
				}
			}
			if ( $current !== $desired ) {
				$target_primary->set_primary_term( $desired );
			}
			return $desired === $target_primary->get_primary_term() ? true : new WP_Error( 'swq_ml_primary_category_verify_failed', 'The saved primary category could not be verified.', [ 'translated_post_id' => $target_id ] );
		} );
	}

	/** Compatible response shape for SlyTranslate's existing translate-terms ability. */
	public static function bulk( $input ) {
		$input = is_array( $input ) ? $input : [];
		if ( ! function_exists( 'pll_languages_list' ) || ! class_exists( '\\SlyTranslate\\TranslationRuntime' ) ) {
			return new WP_Error( 'swq_ml_dependencies_missing', 'Polylang and SlyTranslate are required.' );
		}
		$taxonomy = sanitize_key( $input['taxonomy'] ?? '' );
		$to = sanitize_key( $input['target_language'] ?? '' );
		$from = sanitize_key( $input['source_language'] ?? (string) pll_default_language() );
		if ( ! taxonomy_exists( $taxonomy ) || ! pll_is_translated_taxonomy( $taxonomy ) || ! in_array( $to, pll_languages_list( [ 'fields' => 'slug' ] ), true ) || ! in_array( $from, pll_languages_list( [ 'fields' => 'slug' ] ), true ) || $from === $to ) {
			return new WP_Error( 'swq_ml_invalid_input', 'A translated taxonomy and two different registered languages are required.' );
		}
		if ( ! current_user_can( get_taxonomy( $taxonomy )->cap->manage_terms ) ) {
			return new WP_Error( 'swq_ml_term_forbidden', 'Insufficient term management permission.' );
		}
		$ids = isset( $input['term_ids'] ) && is_array( $input['term_ids'] ) ? array_values( array_unique( array_map( 'absint', $input['term_ids'] ) ) ) : get_terms( [ 'taxonomy' => $taxonomy, 'lang' => $from, 'hide_empty' => false, 'fields' => 'ids', 'cache_results' => false ] );
		if ( is_wp_error( $ids ) ) {
			return $ids;
		}
		$dry = ! empty( $input['dry_run'] );
		return \SlyTranslate\TranslationRuntime::with_model_slug_override( $input, static function () use ( $ids, $taxonomy, $to, $from, $dry ) {
			$results = [];
			$totals = [ 'succeeded' => 0, 'failed' => 0, 'skipped' => 0 ];
			foreach ( $ids as $original ) {
				$id = self::canonical_term( (int) $original );
				$term = self::term( $id, $taxonomy );
				$group = $term instanceof WP_Term ? self::group( 'term', $id ) : new WP_Error( 'swq_ml_invalid_term', 'Source term does not exist in this taxonomy.' );
				$status = 'failed';
				$result = $group;
				if ( ! is_wp_error( $group ) ) {
					if ( ( $group[$from] ?? 0 ) !== $id ) {
						$result = new WP_Error( 'swq_ml_invalid_term', 'Source term is in the wrong language.' );
					} elseif ( $dry ) {
						$result = $group[$to] ?? 0;
						$status = $result ? 'skipped' : 'would_translate';
					} else {
						$result = self::resolve_term( $id, $to, $from );
						$status = is_wp_error( $result ) ? 'failed' : ( isset( $group[$to] ) ? 'skipped' : 'success' );
					}
				}
				if ( 'success' === $status ) { $totals['succeeded']++; }
				elseif ( isset( $totals[$status] ) ) { $totals[$status]++; }
				$results[] = [ 'term_id' => (int) $original, 'translated_term_id' => is_wp_error( $result ) ? 0 : (int) $result, 'status' => $status, 'error' => is_wp_error( $result ) ? $result->get_error_message() : null ];
			}
			return [ 'results' => $results, 'total' => count( $ids ), 'dry_run' => $dry ] + $totals;
		} );
	}
}

add_action( 'init', [ SWQ_Multilingual_Relations::class, 'protect_generated_post_dates' ], PHP_INT_MAX );
add_action( 'added_post_meta', [ SWQ_Multilingual_Relations::class, 'series_part_changed' ], 10, 3 );
add_action( 'updated_post_meta', [ SWQ_Multilingual_Relations::class, 'series_part_changed' ], 10, 3 );
add_action( 'deleted_post_meta', [ SWQ_Multilingual_Relations::class, 'series_part_changed' ], 10, 3 );
add_action( 'transition_post_status', [ SWQ_Multilingual_Relations::class, 'series_visibility_changed' ], PHP_INT_MAX, 3 );
add_action( 'shutdown', [ SWQ_Multilingual_Relations::class, 'synchronize_series_orders' ], 0 );
add_filter( 'pll_copy_post_metas', [ SWQ_Multilingual_Relations::class, 'exclude_managed_primary_sync' ], PHP_INT_MAX );
add_filter( 'pre_insert_term', [ SWQ_Multilingual_Relations::class, 'prevent_untranslated_copy' ], PHP_INT_MAX, 2 );

// Exclude numeric category IDs from translation and clearing, including explicit DB options.
add_filter( 'slytranslate_meta_keys_translate', [ SWQ_Multilingual_Relations::class, 'exclude_primary_category_meta' ], PHP_INT_MAX );
add_filter( 'slytranslate_meta_keys_clear', [ SWQ_Multilingual_Relations::class, 'exclude_primary_category_meta' ], PHP_INT_MAX );

/** Keep the native adapter's post creation, meta, Gutenberg and media lifecycle. */
add_filter( 'slytranslate_adapter_candidates', static function ( $candidates ) {
	foreach ( $candidates as $index => $candidate ) {
		if ( ! $candidate instanceof \SlyTranslate\PolylangAdapter ) {
			continue;
		}
		$candidates[$index] = new class extends \SlyTranslate\PolylangAdapter {
			public function get_post_translations( int $post_id ): array {
				$group = SWQ_Multilingual_Relations::group( 'post', $post_id );
				return is_wp_error( $group ) ? [] : $group;
			}

			public function set_post_language( int $post_id, string $target_language ) {
				return SWQ_Multilingual_Relations::set_post_language( $post_id, $target_language );
			}

			public function relink_post_translations( array $translations ) {
				return SWQ_Multilingual_Relations::link( 'post', $translations );
			}

			public function link_translation( int $source_post_id, int $translated_post_id, string $target_lang ): bool {
				$source = SWQ_Multilingual_Relations::group( 'post', $source_post_id );
				if ( is_wp_error( $source ) ) {
					return false;
				}
				$source_lang = array_search( $source_post_id, $source, true );
				if ( ! is_string( $source_lang ) || $source_lang === $target_lang ) {
					return false;
				}
				return true === SWQ_Multilingual_Relations::link( 'post', [ $source_lang => $source_post_id, $target_lang => $translated_post_id ] );
			}

			// Parent's static TermTranslationService fallback has no per-term extension hook.
			// Our preflight resolves terms before calling parent::create_translation().
			public function supports_term_translation(): bool {
				return false;
			}

			public function create_translation( int $source_post_id, string $target_lang, array $data ) {
				return SWQ_Multilingual_Relations::locked( function () use ( $source_post_id, $target_lang, $data ) {
					$group = SWQ_Multilingual_Relations::group( 'post', $source_post_id );
					if ( is_wp_error( $group ) ) {
						return $group;
					}
					$expected_id = (int) apply_filters( 'swq_ml_expected_translation_id', 0, $source_post_id, $target_lang );
					if ( $expected_id && ( $expected_id !== (int) ( $group[$target_lang] ?? 0 ) || ! get_post( $expected_id ) ) ) {
						return new WP_Error( 'swq_overwrite_target_changed', 'The prepared target is no longer linked. Refusing to create a replacement.' );
					}
					$from = array_search( $source_post_id, $group, true );
					if ( ! is_string( $from ) || $from === $target_lang || ! isset( $this->get_languages()[$target_lang] ) ) {
						return new WP_Error( 'swq_ml_invalid_post_language', 'Invalid source or target post language.' );
					}
					if ( isset( $group[$target_lang] ) && empty( $data['overwrite'] ) ) {
						return new WP_Error( 'translation_exists', 'The target post translation already exists.' );
					}
					$taxonomies = get_object_taxonomies( get_post_type( $source_post_id ), 'names' );
					foreach ( $taxonomies as $taxonomy ) {
						if ( ! pll_is_translated_taxonomy( $taxonomy ) ) {
							continue;
						}
						$ids = wp_get_object_terms( $source_post_id, $taxonomy, [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ] );
						if ( is_wp_error( $ids ) ) {
							return $ids;
						}
						foreach ( $ids as $id ) {
							$id = SWQ_Multilingual_Relations::canonical_term( (int) $id );
							$terms = SWQ_Multilingual_Relations::group( 'term', $id );
							if ( is_wp_error( $terms ) ) {
								return $terms;
							}
							if ( ! isset( $terms[$target_lang] ) && 'post_tag' !== $taxonomy && ! \SlyTranslate\TermTranslationService::is_enabled() ) {
								return new WP_Error( 'swq_ml_term_missing', 'Translate the missing taxonomy term before translating the post.', [ 'term_id' => $id, 'taxonomy' => $taxonomy ] );
							}
							$target = SWQ_Multilingual_Relations::resolve_term( $id, $target_lang, $from );
							if ( is_wp_error( $target ) ) {
								return $target;
							}
						}
					}
					// Refresh source sets after a tag merge may have replaced their IDs.
					$expected = [];
					foreach ( $taxonomies as $taxonomy ) {
						if ( ! pll_is_translated_taxonomy( $taxonomy ) ) {
							continue;
						}
						$ids = wp_get_object_terms( $source_post_id, $taxonomy, [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ] );
						if ( is_wp_error( $ids ) ) {
							return $ids;
						}
						foreach ( $ids as $id ) {
							$terms = SWQ_Multilingual_Relations::group( 'term', (int) $id );
							if ( is_wp_error( $terms ) || ! isset( $terms[$target_lang] ) ) {
								return is_wp_error( $terms ) ? $terms : new WP_Error( 'swq_ml_term_missing', 'The target term disappeared before post creation.' );
							}
							$expected[$taxonomy][] = $terms[$target_lang];
						}
					}
					$previous_primary = class_exists( 'WPSEO_Primary_Term' ) && isset( $group[$target_lang] )
						? (int) ( new WPSEO_Primary_Term( 'category', $group[$target_lang] ) )->get_primary_term() : 0;
					$data['meta'] = apply_filters( 'swq_ml_validated_translation_meta', (array) ( $data['meta'] ?? [] ), $source_post_id, $target_lang );
					if ( pll_is_translated_taxonomy( 'category' ) ) {
						unset( $data['meta']['_yoast_wpseo_primary_category'] );
					}
					$existing_id = (int) ( $group[$target_lang] ?? 0 );
					$date_source = get_post( $existing_id ?: ( $group['zh'] ?? $source_post_id ) );
					$managed_type = get_post_type( $source_post_id );
					$preserve_date = 'post' === $managed_type && $date_source instanceof WP_Post && '0000-00-00 00:00:00' !== $date_source->post_date_gmt && ( $existing_id || 'publish' === $date_source->post_status );
					$date_filter = static function ( $values, $postarr ) use ( $existing_id, $date_source, $managed_type, $preserve_date ) {
						if ( ! $preserve_date || $managed_type !== ( $values['post_type'] ?? '' ) ) {
							return $values;
						}
						$id = (int) ( $postarr['ID'] ?? 0 );
						if ( $existing_id ? $id === $existing_id : ( ! $id && 'draft' === $values['post_status'] ) ) {
							$values['post_date'] = $date_source->post_date;
							$values['post_date_gmt'] = $date_source->post_date_gmt;
							$values['post_modified'] = current_time( 'mysql' );
							$values['post_modified_gmt'] = current_time( 'mysql', true );
							if ( $existing_id && 'publish' === $date_source->post_status ) {
								$values['post_name'] = $date_source->post_name;
							}
						}
						return $values;
					};
					if ( $expected_id && $expected_id !== (int) pll_get_post( $source_post_id, $target_lang ) ) {
						return new WP_Error( 'swq_overwrite_target_changed', 'The target association changed before saving.' );
					}
					add_filter( 'wp_insert_post_data', $date_filter, PHP_INT_MAX, 2 );
					try {
						$save = fn() => SWQ_Multilingual_Relations::run_without_date_sync( fn() => parent::create_translation( $source_post_id, $target_lang, $data ) );
						if ( ! $expected_id && is_callable( [ SWQ_AI_Translation_Pipeline::class, 'queued_source_error' ] ) ) {
							$error = SWQ_AI_Translation_Pipeline::queued_source_error();
							if ( $error ) { return $error; }
						}
						$result = $expected_id && is_callable( [ SWQ_AI_Translation_Pipeline::class, 'save_queued_overwrite' ] )
							? SWQ_AI_Translation_Pipeline::save_queued_overwrite( $source_post_id, $existing_id, $data, $save )
							: $save();
					} finally {
						remove_filter( 'wp_insert_post_data', $date_filter, PHP_INT_MAX );
					}
					if ( ! is_wp_error( $result ) && $preserve_date ) {
						$saved = get_post( $result );
						if ( ! $saved || $saved->post_date !== $date_source->post_date || $saved->post_date_gmt !== $date_source->post_date_gmt ) {
							return new WP_Error( 'swq_ml_publication_date_drift', 'The managed target publication date differs from its required date.', [ 'translated_post_id' => $result ] );
						}
					}
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					if ( $expected_id ) { $saved = get_post( $result ); }
					if ( $expected_id && ( ! $saved || $expected_id !== (int) $result || $group !== SWQ_Multilingual_Relations::group( 'post', $source_post_id )
						|| ( 'publish' === $date_source->post_status && ( 'publish' !== $saved->post_status || $saved->post_name !== $date_source->post_name ) ) ) ) {
						return new WP_Error( 'swq_overwrite_target_changed', 'The published target identity or language group changed during save.', [ 'translated_post_id' => $result ] );
					}
					foreach ( $expected as $taxonomy => $ids ) {
						$actual = wp_get_object_terms( $result, $taxonomy, [ 'fields' => 'ids', 'lang' => '', 'cache_results' => false ] );
						$ids = array_values( array_unique( $ids ) );
						if ( is_wp_error( $actual ) || array_diff( $ids, $actual ) || array_diff( $actual, $ids ) ) {
							return new WP_Error( 'swq_ml_post_terms_verify_failed', 'The translated post taxonomy associations are incomplete.', [ 'translated_post_id' => $result, 'taxonomy' => $taxonomy ] );
						}
					}
					$primary = SWQ_Multilingual_Relations::sync_yoast_primary_category( $source_post_id, $result, $target_lang, $previous_primary );
					if ( is_wp_error( $primary ) ) {
						return $primary;
					}
					return $result;
				} );
			}
		};
		break;
	}
	return $candidates;
}, 20 );

// Keep SlyTranslate's existing ability schema, permission callback and UI/REST entry points.
add_filter( 'wp_register_ability_args', static function ( array $args, string $name ): array {
	if ( 'ai-translate/translate-terms' === $name && function_exists( 'PLL' ) ) {
		$args['execute_callback'] = [ SWQ_Multilingual_Relations::class, 'bulk' ];
		$args['output_schema']['properties']['results']['items']['properties']['error']['type'] = [ 'string', 'null' ];
	}
	return $args;
}, 20, 2 );

add_filter( 'rest_endpoints', static function ( array $endpoints ): array {
	$route = '/ai-translate/v1/ai-translate/translate-terms/run';
	if ( function_exists( 'PLL' ) && isset( $endpoints[$route] ) ) {
		foreach ( $endpoints[$route] as &$endpoint ) {
			if ( is_array( $endpoint ) && isset( $endpoint['callback'] ) ) {
				$endpoint['callback'] = static function ( WP_REST_Request $request ) {
					$input = $request->get_json_params();
					$input = is_array( $input ) ? ( $input['input'] ?? $input ) : $request->get_param( 'input' );
					return SWQ_Multilingual_Relations::bulk( $input );
				};
			}
		}
		unset( $endpoint );
	}
	return $endpoints;
}, 20 );


add_filter( 'cron_schedules', static function ( $schedules ) { $schedules['swq_ml_history_five_minutes'] = [ 'interval' => 300, 'display' => 'SWQ history coordinator' ]; return $schedules; } );
add_action( 'swq_ml_history_tick', [ SWQ_Multilingual_Relations::class, 'history_tick' ], 10, 1 );
add_action( 'swq_ml_history_block_notice', [ SWQ_Multilingual_Relations::class, 'history_notice_send' ], 10, 1 );
add_action( 'pre_post_update', [ SWQ_Multilingual_Relations::class, 'auto_before_post_update' ], 10, 2 );
add_action( 'transition_post_status', [ SWQ_Multilingual_Relations::class, 'auto_first_publication' ], 10, 3 );
add_action( 'wp_after_insert_post', [ SWQ_Multilingual_Relations::class, 'auto_new_post' ], PHP_INT_MAX, 4 );
add_action( 'created_term', [ SWQ_Multilingual_Relations::class, 'auto_new_term' ], PHP_INT_MAX, 3 );
add_action( 'set_object_terms', [ SWQ_Multilingual_Relations::class, 'auto_added_tags' ], PHP_INT_MAX, 6 );
add_action( 'shutdown', [ SWQ_Multilingual_Relations::class, 'auto_flush_unclaimed_tags' ] );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	WP_CLI::add_command( 'swq multilingual history-notice-test', static function ( $args, $options ) {
		if ( ! isset( $options['execute'] ) ) { WP_CLI::error( 'Explicit --execute is required for a real SMTP test email.' ); }
		$result = SWQ_Multilingual_Relations::history_notice_smtp_test();
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
	WP_CLI::add_command( 'swq multilingual auto', static function ( $args, $options ) {
		$key = $options['task'] ?? '';
		$target = sanitize_key( $options['target'] ?? '' );
		$result = match ( $args[0] ?? 'status' ) {
			'resume' => SWQ_Multilingual_Relations::auto_resume( $key, $target, $options ),
			'review-connection' => SWQ_Multilingual_Relations::auto_connection_review( $key, $target, $options ),
			default => SWQ_Multilingual_Relations::auto_status( (int) ( $options['source'] ?? 0 ) ),
		};
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
	WP_CLI::add_command( 'swq multilingual history', static function ( $args, $options ) {
		$plan = SWQ_Multilingual_Relations::history_preview( $options['target'] ?? '', (int) ( $options['limit'] ?? 50 ) );
		if ( is_wp_error( $plan ) ) { WP_CLI::error( $plan->get_error_message() ); }
		if ( isset( $options['execute'] ) ) {
			$result = SWQ_Multilingual_Relations::history_enqueue( $plan['target'], (int) ( $options['limit'] ?? 50 ), $options['plan'] ?? '', isset( $options['retry-failed'] ) );
			if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
			$plan = $result;
		}
		WP_CLI::line( wp_json_encode( $plan, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
	WP_CLI::add_command( 'swq multilingual history-run', static function ( $args, $options ) {
		$target = sanitize_key( $options['target'] ?? '' );
		$action = $args[0] ?? 'status';
		if ( 'start' === $action ) { $result = SWQ_Multilingual_Relations::history_run_start( $target, $options['plan'] ?? '' ); }
		elseif ( 'status' === $action ) { $result = SWQ_Multilingual_Relations::history_run_status( $target ); }
		else { $result = SWQ_Multilingual_Relations::history_run_control( $target, $action ); }
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
	WP_CLI::add_command( 'swq multilingual series-order', static function ( $args, $options ) {
		if ( count( $args ) !== 1 || empty( $options['target'] ) ) {
			WP_CLI::error( 'Provide a source series ID and --target; optionally --plan=<preview id>.' );
		}
		$result = SWQ_Multilingual_Relations::series_order( (int) $args[0], $options['target'], $options['plan'] ?? '' );
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
	// The historical maintenance tools delegate to this same implementation.
	WP_CLI::add_command( 'swq multilingual translate-terms', static function ( $args, $options ) {
		$input = [ 'taxonomy' => $options['taxonomy'] ?? 'post_tag', 'source_language' => $options['source'] ?? pll_default_language(), 'target_language' => $options['target'] ?? '', 'dry_run' => ! isset( $options['execute'] ) ];
		if ( $args ) { $input['term_ids'] = array_map( 'intval', $args ); }
		if ( isset( $options['model'] ) ) { $input['model_slug'] = $options['model']; }
		$result = SWQ_Multilingual_Relations::bulk( $input );
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
		if ( $result['failed'] ) { WP_CLI::halt( 1 ); }
	} );
	WP_CLI::add_command( 'swq multilingual correct-tag', static function ( $args, $options ) {
		if ( count( $args ) !== 1 || array_diff_key( $options, [ 'plan' => true, 'members' => true ] ) ||
			isset( $options['plan'] ) !== isset( $options['members'] ) ||
			( isset( $options['plan'] ) && ( ! is_string( $options['plan'] ) || ! is_string( $options['members'] ) || '' === $options['plan'] || '' === $options['members'] ) ) ) {
			WP_CLI::error( 'Provide a trusted review ID. To execute, also supply both --plan and --members from the approved preview.' );
		}
		$result = SWQ_Multilingual_Relations::correct_tag( $args[0], $options['plan'] ?? '', $options['members'] ?? '' );
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
	WP_CLI::add_command( 'swq multilingual merge-tags', static function ( $args, $options ) {
		if ( count( $args ) !== 2 || ! isset( $options['target'], $options['name'] ) ) {
			WP_CLI::error( 'Provide two tag IDs, --target and --name; optionally --preferred-zh and --plan=<preview id>.' );
		}
		$result = SWQ_Multilingual_Relations::preview_merge( (int) $args[0], (int) $args[1], $options['target'], $options['name'], (int) ( $options['preferred-zh'] ?? 0 ) );
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		if ( isset( $options['plan'] ) && 'already_merged' !== $result['status'] ) {
			if ( $options['plan'] !== $result['id'] ) { WP_CLI::error( 'Preview ID differs; obtain a new preview.' ); }
			$result = SWQ_Multilingual_Relations::execute_plan( $result );
			if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		}
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
	WP_CLI::add_command( 'swq multilingual resume-merge', static function ( $args ) {
		$result = SWQ_Multilingual_Relations::resume_merge( $args[0] ?? '' );
		if ( is_wp_error( $result ) ) { WP_CLI::error( $result->get_error_message() ); }
		WP_CLI::line( wp_json_encode( $result, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT ) );
	} );
}
