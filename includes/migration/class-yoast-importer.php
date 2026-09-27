<?php
/**
 * Yoast SEO Importer
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_Yoast_Importer {

	public static function migrate_settings() {
		$yoast_titles = get_option( 'wpseo_titles', array() );
		if ( ! is_array( $yoast_titles ) ) {
			$yoast_titles = array();
		}

		$digispot_settings = get_option( 'digispot_site_settings', array() );
		if ( ! is_array( $digispot_settings ) ) {
			$digispot_settings = array();
		}

		if ( ! empty( $yoast_titles['title-home-wpseo'] ) && empty( $digispot_settings['home_title'] ) ) {
			$digispot_settings['home_title'] = sanitize_text_field( self::convert_variables( $yoast_titles['title-home-wpseo'] ) );
		}
		if ( ! empty( $yoast_titles['metadesc-home-wpseo'] ) && empty( $digispot_settings['home_description'] ) ) {
			$digispot_settings['home_description'] = sanitize_textarea_field( self::convert_variables( $yoast_titles['metadesc-home-wpseo'] ) );
		}

		update_option( 'digispot_site_settings', $digispot_settings );

		return array(
			'success'   => true,
			'message'   => 'Settings migrated successfully',
			'processed' => 1,
		);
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

	private static function migrate_single_post( $post_id ) {
		$mapping = array(
			'_yoast_wpseo_title'          => '_digispot_meta_title',
			'_yoast_wpseo_metadesc'       => '_digispot_meta_description',
			'_yoast_wpseo_focuskw'        => '_digispot_focus_keyword',
			'_yoast_wpseo_canonical'      => '_digispot_canonical_url',
			'_yoast_wpseo_opengraph-title' => '_digispot_og_title',
			'_yoast_wpseo_opengraph-description' => '_digispot_og_description',
			'_yoast_wpseo_opengraph-image' => '_digispot_og_image',
			'_yoast_wpseo_twitter-title'  => '_digispot_twitter_title',
			'_yoast_wpseo_twitter-description' => '_digispot_twitter_description',
			'_yoast_wpseo_twitter-image'  => '_digispot_twitter_image',
		);

		foreach ( $mapping as $src => $dst ) {
			$val = get_post_meta( $post_id, $src, true );
			if ( '' === $val || null === $val || get_post_meta( $post_id, $dst, true ) ) {
				continue;
			}
			$val = self::convert_variables( $val, $post_id );
			if ( false !== strpos( $dst, 'description' ) ) {
				update_post_meta( $post_id, $dst, sanitize_textarea_field( $val ) );
			} elseif ( false !== strpos( $dst, 'image' ) || false !== strpos( $dst, 'canonical' ) ) {
				update_post_meta( $post_id, $dst, esc_url_raw( $val ) );
			} else {
				update_post_meta( $post_id, $dst, sanitize_text_field( $val ) );
			}
		}

		if ( ! get_post_meta( $post_id, '_digispot_meta_robots', true ) ) {
			$noindex = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true );
			$nofollow = get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true );
			$parts = array();
			if ( '1' === (string) $noindex ) {
				$parts[] = 'noindex';
			}
			if ( '1' === (string) $nofollow ) {
				$parts[] = 'nofollow';
			}
			if ( ! empty( $parts ) ) {
				update_post_meta( $post_id, '_digispot_meta_robots', implode( ',', $parts ) );
			}
		}
	}

	/**
	 * Read all Yoast Premium redirects. They live in OPTIONS, not a custom
	 * table (the previous implementation queried a `yoast_seo_redirects`
	 * table that no Yoast version creates, so redirect migration always
	 * reported "table not found" and imported nothing):
	 * - wpseo-premium-redirects-base:   [{origin, url, type, format}, …]
	 * - plain entries have format=plain; regex rules have format=regex.
	 *
	 * @return array<int, array{origin:string,url:string,type:int,format:string}>
	 */
	private static function read_redirect_rows() {
		$rows = get_option( 'wpseo-premium-redirects-base', array() );
		if ( ! is_array( $rows ) ) {
			return array();
		}
		$normalized = array();
		foreach ( $rows as $key => $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			// Older exports key the array by origin instead of carrying it —
			// but only a non-numeric string key is an origin. A list-shaped
			// row without 'origin' is malformed and must be skipped, not
			// imported as a bogus '/0' redirect.
			$origin = isset( $row['origin'] ) ? (string) $row['origin'] : ( is_string( $key ) && ! is_numeric( $key ) ? $key : '' );
			if ( '' === $origin ) {
				continue;
			}
			$normalized[] = array(
				'origin' => $origin,
				'url'    => isset( $row['url'] ) ? (string) $row['url'] : '',
				'type'   => isset( $row['type'] ) ? (int) $row['type'] : 301,
				'format' => isset( $row['format'] ) ? (string) $row['format'] : 'plain',
			);
		}
		return $normalized;
	}

	public static function migrate_redirects( $offset = 0, $limit = 50 ) {
		global $wpdb;
		$ds_table = $wpdb->prefix . 'digispot_redirects';

		$rows  = self::read_redirect_rows();
		$batch = array_slice( $rows, $offset, $limit );

		if ( empty( $batch ) ) {
			return array(
				'success'   => true,
				'processed' => 0,
				'message'   => empty( $rows ) ? 'No Yoast redirects found (Premium option absent)' : 'No more redirects to process',
			);
		}

		$processed = 0;
		foreach ( $batch as $row ) {
			$from = $row['origin'];
			if ( '' === $from ) {
				continue;
			}

			$is_regex = 'regex' === $row['format'];
			if ( $is_regex && str_starts_with( $from, '^' ) && ! str_starts_with( $from, '^/' ) ) {
				// Yoast regexes are authored against a slash-stripped URI;
				// digispot's matcher runs against a leading-slash path.
				$from = '^/' . ltrim( substr( $from, 1 ), '/' );
			}
			$old_url = $is_regex ? $from : self::normalize_path( $from );

			$exists = $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$ds_table} WHERE old_url = %s", $old_url )
			);
			if ( $exists ) {
				$processed++;
				continue;
			}

			$wpdb->insert(
				$ds_table,
				array(
					'old_url'       => $old_url,
					'new_url'       => $row['url'],
					'redirect_type' => $row['type'],
					'match_type'    => $is_regex ? 'regex' : 'exact',
					'status'        => 'active',
					'hits'          => 0,
					'created_at'    => current_time( 'mysql' ),
				),
				array( '%s', '%s', '%d', '%s', '%s', '%d', '%s' )
			);
			$processed++;
		}

		return array(
			'success'   => true,
			'processed' => $processed,
			'message'   => "Processed {$processed} redirects",
		);
	}

	/**
	 * Normalize a redirect source into the path form the runtime matcher
	 * compares against. Delegates to the single implementation in the
	 * Rank Math importer so the two can never drift apart.
	 */
	private static function normalize_path( $url ) {
		require_once __DIR__ . '/class-rankmath-importer.php';
		return Digispot_RankMath_Importer::normalize_path( $url );
	}

	/**
	 * Materialize Yoast %%template%% variables into static values at
	 * migration time — digispot has no template engine yet, so tokens left
	 * in place rendered literally on the frontend.
	 */
	public static function convert_variables( $value, $post_id = 0 ) {
		if ( ! is_string( $value ) || false === strpos( $value, '%%' ) ) {
			return $value;
		}

		$replacements = array(
			'%%title%%'        => $post_id ? get_the_title( $post_id ) : get_bloginfo( 'name' ),
			'%%sitename%%'     => get_bloginfo( 'name' ),
			'%%sitedesc%%'     => get_bloginfo( 'description' ),
			'%%sep%%'          => '-',
			'%%currentyear%%'  => gmdate( 'Y' ),
			'%%page%%'         => '',
			'%%excerpt%%'      => '',
			'%%primary_category%%' => '',
		);
		$value = strtr( $value, $replacements );

		// Drop any remaining unknown %%token%% placeholders.
		$value = (string) preg_replace( '/%%[a-z0-9_]+%%/i', '', $value );

		return trim( preg_replace( '/\s{2,}/', ' ', trim( $value ) ), " \t-|" );
	}

	/**
	 * SQL condition matching only the meta keys this importer migrates —
	 * a LIKE '_yoast_wpseo_%' scan also counted internal keys
	 * (content_score, estimated-reading-time, primary_category, …) and
	 * inflated the progress totals.
	 */
	private static function source_meta_condition() {
		$keys = array(
			'_yoast_wpseo_title',
			'_yoast_wpseo_metadesc',
			'_yoast_wpseo_focuskw',
			'_yoast_wpseo_canonical',
			'_yoast_wpseo_opengraph-title',
			'_yoast_wpseo_opengraph-description',
			'_yoast_wpseo_opengraph-image',
			'_yoast_wpseo_twitter-title',
			'_yoast_wpseo_twitter-description',
			'_yoast_wpseo_twitter-image',
			'_yoast_wpseo_meta-robots-noindex',
			'_yoast_wpseo_meta-robots-nofollow',
		);
		return "meta_key IN ('" . implode( "','", array_map( 'esc_sql', $keys ) ) . "')";
	}

	public static function get_stats() {
		global $wpdb;

		$condition = self::source_meta_condition();

		return array(
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- table name is $wpdb->prefix or a validated identifier; all values are bound via $wpdb->prepare().
			'posts'     => (int) $wpdb->get_var(
				"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE {$condition}"
			),
			'redirects' => count( self::read_redirect_rows() ),
		);
	}
}
