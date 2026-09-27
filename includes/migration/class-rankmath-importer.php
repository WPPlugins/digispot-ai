<?php
/**
 * Rank Math Importer
 *
 * Handles importing SEO metadata, settings, and redirects from Rank Math.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_RankMath_Importer {

	/**
	 * Migrate global settings.
	 *
	 * @return array
	 */
	public static function migrate_settings() {
		$rm_titles = get_option( 'rank-math-options-titles', array() );
		if ( ! is_array( $rm_titles ) ) {
			$rm_titles = array();
		}

		$digispot_settings = get_option( 'digispot_site_settings', array() );
		if ( ! is_array( $digispot_settings ) ) {
			$digispot_settings = array();
		}

		if ( ! empty( $rm_titles['homepage_title'] ) && empty( $digispot_settings['home_title'] ) ) {
			$digispot_settings['home_title'] = self::convert_variables( $rm_titles['homepage_title'] );
		}
		if ( ! empty( $rm_titles['homepage_description'] ) && empty( $digispot_settings['home_description'] ) ) {
			$digispot_settings['home_description'] = self::convert_variables( $rm_titles['homepage_description'] );
		}

		update_option( 'digispot_site_settings', $digispot_settings );

		return array(
			'success'   => true,
			'message'   => 'Settings migrated successfully',
			'processed' => 1,
		);
	}

	/**
	 * Migrate post meta in batches.
	 *
	 * @param int $offset
	 * @param int $limit
	 * @return array
	 */
	/**
	 * SQL condition matching only the meta keys this importer actually
	 * migrates. Batching/stats previously used LIKE 'rank_math_%', which
	 * counted internal bookkeeping keys (seo_score, internal_links_processed,
	 * …) present on nearly every post and inflated the progress totals.
	 */
	private static function source_meta_condition() {
		$keys = array(
			'rank_math_title',
			'rank_math_description',
			'rank_math_focus_keyword',
			'rank_math_canonical_url',
			'rank_math_facebook_title',
			'rank_math_facebook_description',
			'rank_math_facebook_image',
			'rank_math_twitter_title',
			'rank_math_twitter_description',
			'rank_math_twitter_image',
			'rank_math_robots',
		);
		$in = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";
		return "(meta_key IN ({$in}) OR meta_key LIKE 'rank\\_math\\_schema\\_%')";
	}

	public static function migrate_postmeta( $offset = 0, $limit = 50 ) {
		global $wpdb;

		$condition = self::source_meta_condition();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		$post_ids  = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT DISTINCT post_id FROM {$wpdb->postmeta}
				 WHERE {$condition}
				 ORDER BY post_id ASC
				 LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		if ( empty( $post_ids ) ) {
			return array(
				'success'   => true,
				'processed' => 0,
				'message'   => 'No more posts to process',
			);
		}

		$processed = 0;
		foreach ( $post_ids as $post_id ) {
			self::migrate_single_post( (int) $post_id );
			$processed++;
		}

		return array(
			'success'   => true,
			'processed' => $processed,
			'message'   => "Processed {$processed} posts",
		);
	}

	/**
	 * @param int $post_id
	 */
	private static function migrate_single_post( $post_id ) {
		$mapping = array(
			'rank_math_title'              => '_digispot_meta_title',
			'rank_math_description'        => '_digispot_meta_description',
			'rank_math_focus_keyword'      => '_digispot_focus_keyword',
			'rank_math_canonical_url'      => '_digispot_canonical_url',
			'rank_math_facebook_title'     => '_digispot_og_title',
			'rank_math_facebook_description' => '_digispot_og_description',
			'rank_math_facebook_image'     => '_digispot_og_image',
			'rank_math_twitter_title'      => '_digispot_twitter_title',
			'rank_math_twitter_description' => '_digispot_twitter_description',
			'rank_math_twitter_image'      => '_digispot_twitter_image',
		);

		foreach ( $mapping as $rm_key => $ds_key ) {
			$rm_val = get_post_meta( $post_id, $rm_key, true );
			if ( '' === $rm_val || null === $rm_val ) {
				continue;
			}
			if ( get_post_meta( $post_id, $ds_key, true ) ) {
				continue;
			}

			// Rank Math stores multiple focus keywords comma-separated; the
			// digispot primary keyword is a single value — keep the first and
			// preserve the rest as secondary keywords.
			if ( '_digispot_focus_keyword' === $ds_key && is_string( $rm_val ) && false !== strpos( $rm_val, ',' ) ) {
				$keywords = array_values( array_filter( array_map( 'trim', explode( ',', $rm_val ) ) ) );
				$rm_val   = array_shift( $keywords );
				if ( ! empty( $keywords ) && ! get_post_meta( $post_id, '_digispot_secondary_keywords', true ) ) {
					update_post_meta( $post_id, '_digispot_secondary_keywords', wp_json_encode( array_map( 'sanitize_text_field', $keywords ) ) );
				}
			}

			if ( false !== strpos( $ds_key, 'image' ) || false !== strpos( $ds_key, 'canonical' ) ) {
				// URL values must NOT go through convert_variables: the
				// unknown-token cleanup would eat percent-encoded spans
				// ('%20image%2024' looks like a template token).
				update_post_meta( $post_id, $ds_key, esc_url_raw( $rm_val ) );
			} elseif ( false !== strpos( $ds_key, 'description' ) ) {
				update_post_meta( $post_id, $ds_key, sanitize_textarea_field( self::convert_variables( $rm_val, $post_id ) ) );
			} else {
				update_post_meta( $post_id, $ds_key, sanitize_text_field( self::convert_variables( $rm_val, $post_id ) ) );
			}
		}

		// Robots directives.
		if ( ! get_post_meta( $post_id, '_digispot_meta_robots', true ) ) {
			$rm_robots = get_post_meta( $post_id, 'rank_math_robots', true );
			if ( is_array( $rm_robots ) && ! empty( $rm_robots ) ) {
				update_post_meta( $post_id, '_digispot_meta_robots', sanitize_text_field( implode( ',', $rm_robots ) ) );
			} elseif ( is_string( $rm_robots ) && '' !== $rm_robots ) {
				update_post_meta( $post_id, '_digispot_meta_robots', sanitize_text_field( $rm_robots ) );
			}
		}

		// Schema markup (rank_math_schema_{Type} → _digispot_schema_markup).
		if ( ! get_post_meta( $post_id, '_digispot_schema_markup', true ) ) {
			$schema_rows = get_post_meta( $post_id );
			$schemas     = array();
			foreach ( $schema_rows as $key => $values ) {
				if ( ! str_starts_with( $key, 'rank_math_schema_' ) || 'rank_math_schema' === $key ) {
					continue;
				}
				$raw = is_array( $values ) ? reset( $values ) : $values;
				$decoded = maybe_unserialize( $raw );
				if ( is_string( $decoded ) ) {
					$decoded = json_decode( $decoded, true );
				}
				if ( is_array( $decoded ) && ! empty( $decoded ) ) {
					$schemas[] = $decoded;
				}
			}
			if ( ! empty( $schemas ) ) {
				$payload = count( $schemas ) === 1 ? $schemas[0] : array( '@graph' => $schemas );
				update_post_meta( $post_id, '_digispot_schema_markup', wp_json_encode( $payload ) );
			}
		}
	}

	/**
	 * Migrate redirects in batches.
	 *
	 * @param int $offset
	 * @param int $limit
	 * @return array
	 */
	public static function migrate_redirects( $offset = 0, $limit = 50 ) {
		global $wpdb;
		$rm_table = $wpdb->prefix . 'rank_math_redirections';
		$ds_table = $wpdb->prefix . 'digispot_redirects';

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rm_table ) ) !== $rm_table ) {
			return array(
				'success'   => true,
				'processed' => 0,
				'message'   => 'Rank Math redirects table not found',
			);
		}

		$redirects = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$rm_table} ORDER BY id ASC LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		if ( empty( $redirects ) ) {
			return array(
				'success'   => true,
				'processed' => 0,
				'message'   => 'No more redirects to process',
			);
		}

		$processed = 0;
		foreach ( $redirects as $row ) {
			$sources = maybe_unserialize( $row->sources );
			if ( ! is_array( $sources ) || empty( $sources ) ) {
				// The row is still consumed by LIMIT/OFFSET — it must count,
				// otherwise a batch of only-malformed rows returns
				// processed=0 and the client loop stops mid-stream.
				$processed++;
				continue;
			}

			foreach ( $sources as $source ) {
				$pattern    = isset( $source['pattern'] ) ? $source['pattern'] : '';
				$comparison = isset( $source['comparison'] ) ? $source['comparison'] : 'exact';

				if ( '' === $pattern ) {
					continue;
				}

				list( $old_url, $match_type ) = self::map_source( $pattern, $comparison );

				$exists = $wpdb->get_var(
					$wpdb->prepare(
						"SELECT id FROM {$ds_table} WHERE old_url = %s",
						$old_url
					)
				);

				if ( $exists ) {
					continue;
				}

				$new_url = isset( $row->url_to ) ? $row->url_to : '';
				$code    = isset( $row->header_code ) ? (int) $row->header_code : 301;

				$wpdb->insert(
					$ds_table,
					array(
						'old_url'       => $old_url,
						'new_url'       => $new_url,
						'redirect_type' => $code,
						'match_type'    => $match_type,
						'status'        => 'active',
						'hits'          => isset( $row->hits ) ? (int) $row->hits : 0,
						'created_at'    => current_time( 'mysql' ),
					),
					array( '%s', '%s', '%d', '%s', '%s', '%d', '%s' )
				);
			}
			$processed++;
		}

		return array(
			'success'   => true,
			'processed' => $processed,
			'message'   => "Processed {$processed} redirect rules",
		);
	}

	/**
	 * Map a Rank Math source (pattern + comparison) onto the digispot
	 * redirect model. Digispot supports 'exact' (normalized-path equality)
	 * and 'regex' (delimiter-less pattern matched against the request path),
	 * so contains/start/end become anchored regexes — the old importer
	 * silently downgraded them to exact matches that never fired.
	 *
	 * @return array{0: string, 1: string} [old_url, match_type]
	 */
	private static function map_source( $pattern, $comparison ) {
		switch ( $comparison ) {
			case 'regex':
				// Rank Math regexes are authored against a slash-stripped URI
				// while digispot's matcher runs against a leading-slash path,
				// so a '^' anchor must become '^/' or it can never match.
				if ( str_starts_with( $pattern, '^' ) && ! str_starts_with( $pattern, '^/' ) ) {
					$pattern = '^/' . ltrim( substr( $pattern, 1 ), '/' );
				}
				return array( $pattern, 'regex' );
			case 'contains':
				return array( preg_quote( $pattern, '#' ), 'regex' );
			case 'start':
				return array( '^' . preg_quote( self::normalize_path( $pattern ), '#' ), 'regex' );
			case 'end':
				return array( preg_quote( rtrim( $pattern, '/' ), '#' ) . '/?$', 'regex' );
			case 'exact':
			default:
				return array( self::normalize_path( $pattern ), 'exact' );
		}
	}

	/**
	 * Normalize a stored source into the path form the runtime matcher
	 * compares against: leading slash, no trailing slash, no host/query.
	 * Imported values were previously inserted verbatim (sometimes full
	 * URLs or missing the leading slash) and never matched.
	 */
	public static function normalize_path( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '/';
		}
		if ( preg_match( '#^https?://#i', $url ) ) {
			$url = (string) wp_parse_url( $url, PHP_URL_PATH );
		}
		$url = '/' . ltrim( $url, '/' );
		$url = rtrim( $url, '/' );
		return '' === $url ? '/' : $url;
	}

	/**
	 * Materialize Rank Math template variables (%title%, %sitename%, …) into
	 * static values at migration time. Digispot has no template engine yet, so
	 * leaving tokens in place rendered them as literal text on the frontend.
	 */
	public static function convert_variables( $value, $post_id = 0 ) {
		if ( ! is_string( $value ) || false === strpos( $value, '%' ) ) {
			return $value;
		}

		$replacements = array(
			'%title%'       => $post_id ? get_the_title( $post_id ) : get_bloginfo( 'name' ),
			'%sitename%'    => get_bloginfo( 'name' ),
			'%sitedesc%'    => get_bloginfo( 'description' ),
			'%sep%'         => '-',
			'%currentyear%' => gmdate( 'Y' ),
			'%page%'        => '',
			'%excerpt%'     => '',
			'%seo_title%'   => $post_id ? get_the_title( $post_id ) : get_bloginfo( 'name' ),
		);
		$value = strtr( $value, $replacements );

		// Drop any remaining unknown %token% placeholders.
		$value = (string) preg_replace( '/%[a-z0-9_()]+%/i', '', $value );

		return trim( preg_replace( '/\s{2,}/', ' ', trim( $value ) ), " \t-|" );
	}

	/**
	 * @return array{posts: int, redirects: int}
	 */
	public static function get_stats() {
		global $wpdb;

		$stats = array(
			'posts'     => 0,
			'redirects' => 0,
		);

		$condition      = self::source_meta_condition();
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
		$stats['posts'] = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE {$condition}"
		);

		$rm_table = $wpdb->prefix . 'rank_math_redirections';
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $rm_table ) ) === $rm_table ) {
			$stats['redirects'] = (int) $wpdb->get_var( "SELECT COUNT(id) FROM {$rm_table}" );
		}

		return $stats;
	}
}
