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

require_once __DIR__ . '/abstract-importer.php';

class Digispot_RankMath_Importer extends Digispot_Importer_Base {

	/** Rank Math key => Digispot key, and how the value is cleaned. */
	const FIELD_MAP = array(
		'rank_math_title'                => array( '_digispot_meta_title', 'text' ),
		'rank_math_description'          => array( '_digispot_meta_description', 'textarea' ),
		'rank_math_canonical_url'        => array( '_digispot_canonical_url', 'url' ),
		'rank_math_facebook_title'       => array( '_digispot_og_title', 'text' ),
		'rank_math_facebook_description' => array( '_digispot_og_description', 'textarea' ),
	);

	/** Twitter fields: Rank Math prints them only when "use Facebook data" is off. */
	const TWITTER_MAP = array(
		'rank_math_twitter_title'       => array( '_digispot_twitter_title', 'text' ),
		'rank_math_twitter_description' => array( '_digispot_twitter_description', 'textarea' ),
	);

	public function id(): string {
		return 'rankmath';
	}

	public function label(): string {
		return 'Rank Math';
	}

	public function plugin_files(): array {
		return array( 'seo-by-rank-math/rank-math.php', 'seo-by-rank-math-pro/rank-math-pro.php' );
	}

	public function active_constant(): string {
		return 'RANK_MATH_VERSION';
	}

	protected function settings_values(): array {
		$titles  = get_option( 'rank-math-options-titles', array() );
		$titles  = is_array( $titles ) ? $titles : array();
		$general = get_option( 'rank-math-options-general', array() );
		$general = is_array( $general ) ? $general : array();

		$values = array(
			'home_title'          => (string) ( $titles['homepage_title'] ?? '' ),
			'home_description'    => (string) ( $titles['homepage_description'] ?? '' ),
			'meta_description'    => (string) ( $titles['homepage_description'] ?? '' ),
			'google_verification' => (string) ( $general['google_verify'] ?? '' ),
		);
		return array_filter( $values, 'strlen' );
	}

	/**
	 * SQL condition matching only the meta keys this importer actually
	 * migrates. LIKE 'rank_math_%' counted internal bookkeeping keys
	 * (seo_score, internal_links_processed, …) present on nearly every post
	 * and inflated the progress totals.
	 */
	protected function source_meta_condition(): string {
		// Rank Math saves an empty robots list (a:1:{i:0;s:0:"";}) on every
		// post it touches; those rows hold nothing to import.
		return '(' . $this->keys_condition() . " AND meta_value <> '' AND meta_value NOT IN ('a:0:{}', 'a:1:{i:0;s:0:\"\";}'))";
	}

	/**
	 * The fingerprint keeps hashing every row of these keys, as it did when
	 * past imports saved theirs, so they don't all read as "changed since".
	 */
	protected function post_fingerprint(): string {
		global $wpdb;
		$condition = $this->keys_condition();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- condition is built from literal meta keys via esc_sql().
		$row = $wpdb->get_row( "SELECT COUNT(*) AS n, COALESCE(SUM(CRC32(meta_value)), 0) AS c FROM {$wpdb->postmeta} WHERE {$condition}", ARRAY_A );
		return is_array( $row ) ? $row['n'] . ':' . $row['c'] : '';
	}

	private function keys_condition(): string {
		$keys   = array_merge( array_keys( self::FIELD_MAP ), array_keys( self::TWITTER_MAP ) );
		$keys[] = 'rank_math_facebook_image';
		$keys[] = 'rank_math_facebook_image_id';
		$keys[] = 'rank_math_twitter_image';
		$keys[] = 'rank_math_twitter_image_id';
		$keys[] = 'rank_math_focus_keyword';
		$keys[] = 'rank_math_robots';
		$keys[] = 'rank_math_primary_category';
		$keys[] = 'rank_math_primary_product_cat';
		$in     = "'" . implode( "','", array_map( 'esc_sql', $keys ) ) . "'";
		return "(meta_key IN ({$in}) OR meta_key LIKE 'rank\\_math\\_schema\\_%')";
	}

	protected function import_single_post( int $post_id, Digispot_Import_Stats $stats ): void {
		foreach ( self::FIELD_MAP as $src => $dst ) {
			$this->write_meta( $post_id, $dst[0], get_post_meta( $post_id, $src, true ), $stats, $dst[1] );
		}

		// Images: Rank Math prints the attachment (…_image_id); the URL key is
		// only a mirror, used when the attachment id is missing.
		$this->write_meta( $post_id, '_digispot_og_image', $this->image_url( $post_id, 'facebook' ), $stats, 'url' );

		if ( 'off' === get_post_meta( $post_id, 'rank_math_twitter_use_facebook', true ) ) {
			foreach ( self::TWITTER_MAP as $src => $dst ) {
				$this->write_meta( $post_id, $dst[0], get_post_meta( $post_id, $src, true ), $stats, $dst[1] );
			}
			$this->write_meta( $post_id, '_digispot_twitter_image', $this->image_url( $post_id, 'twitter' ), $stats, 'url' );
		}

		// Rank Math stores multiple focus keywords comma-separated; the first
		// is the primary keyword, the rest become secondary keywords.
		$keywords = get_post_meta( $post_id, 'rank_math_focus_keyword', true );
		if ( is_string( $keywords ) && '' !== $keywords ) {
			$this->write_keywords( $post_id, explode( ',', $keywords ), $stats );
		}

		$robots = get_post_meta( $post_id, 'rank_math_robots', true );
		if ( is_array( $robots ) ) {
			$this->write_robots( $post_id, $robots, $stats );
		} elseif ( is_string( $robots ) && '' !== $robots ) {
			$this->write_robots( $post_id, array( $robots ), $stats );
		}

		// Schema markup (rank_math_schema_{Type} → _digispot_schema_markup).
		$schemas = array();
		foreach ( get_post_meta( $post_id ) as $key => $values ) {
			if ( ! str_starts_with( $key, 'rank_math_schema_' ) || 'rank_math_schema' === $key ) {
				continue;
			}
			$raw     = is_array( $values ) ? reset( $values ) : $values;
			$decoded = maybe_unserialize( $raw );
			if ( is_string( $decoded ) ) {
				$decoded = json_decode( $decoded, true );
			}
			if ( is_array( $decoded ) && ! empty( $decoded ) ) {
				$decoded = self::clean_schema( $decoded, (int) $post_id );
				if ( ! empty( $decoded ) ) {
					$schemas[] = $decoded;
				}
			}
		}
		$this->write_schema( $post_id, $schemas, $stats );

		$this->write_primary_term( $post_id, 'category', get_post_meta( $post_id, 'rank_math_primary_category', true ), $stats );
		$this->write_primary_term( $post_id, 'product_cat', get_post_meta( $post_id, 'rank_math_primary_product_cat', true ), $stats );
	}

	private function image_url( int $post_id, string $network ): string {
		$id = (int) get_post_meta( $post_id, "rank_math_{$network}_image_id", true );
		if ( $id > 0 ) {
			$url = wp_get_attachment_url( $id );
			if ( $url ) {
				return (string) $url;
			}
		}
		return (string) get_post_meta( $post_id, "rank_math_{$network}_image", true );
	}

	public function count_redirects(): array {
		global $wpdb;
		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( ! self::table_exists( $table ) ) {
			return array(
				'importable' => 0,
				'total'      => 0,
			);
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$n      = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(id) FROM %i', $table ) );
		$status = in_array( 'status', (array) $wpdb->get_col( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) ), true );
		$active = $status ? (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(id) FROM %i WHERE status = 'active'", $table ) ) : $n;
		// phpcs:enable
		return array(
			'importable' => $active,
			'total'      => $n,
		);
	}

	protected function redirect_rows( int $after_id, int $offset, int $limit ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'rank_math_redirections';
		if ( ! self::table_exists( $table ) ) {
			return array();
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$rows = $offset > 0
			? $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id ASC LIMIT %d OFFSET %d', $table, $limit, $offset ) )
			: $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $table, $after_id, $limit ) );
		// phpcs:enable

		$out = array();
		foreach ( (array) $rows as $row ) {
			$items   = array();
			$sources = maybe_unserialize( $row->sources );
			// Rank Math's status column: 'active' | 'inactive' | 'trashed'.
			$enabled = ! isset( $row->status ) || 'active' === $row->status;
			if ( is_array( $sources ) ) {
				foreach ( $sources as $source ) {
					$pattern = is_array( $source ) && isset( $source['pattern'] ) ? (string) $source['pattern'] : '';
					if ( '' === $pattern ) {
						continue;
					}
					$comparison = isset( $source['comparison'] ) ? (string) $source['comparison'] : 'exact';
					list( $old_url, $match_type ) = self::map_source( $pattern, $comparison );

					$items[] = array(
						'old_url'        => $old_url,
						// The exact form Digispot 1.0.0 stored for this same source rule
						// (see legacy_old_url()) — re-running the import must never
						// insert a second row next to one a 1.0.0 run already created.
						'legacy_old_url' => self::legacy_old_url( $pattern, $comparison ),
						'new_url'        => isset( $row->url_to ) ? (string) $row->url_to : '',
						'type'           => isset( $row->header_code ) ? (int) $row->header_code : 301,
						'regex'          => 'regex' === $match_type,
						'hits'           => isset( $row->hits ) ? (int) $row->hits : 0,
						'enabled'        => $enabled,
						'reason'         => null,
					);
				}
			}
			$out[] = array(
				'cursor' => (int) $row->id,
				'items'  => $items,
			);
		}
		return $out;
	}

	/**
	 * Map a Rank Math source (pattern + comparison) onto the digispot
	 * redirect model. Digispot supports 'exact' (normalized-path equality)
	 * and 'regex' (delimiter-less pattern matched against the request path),
	 * so contains/start/end become anchored regexes.
	 *
	 * @return array{0: string, 1: string} [old_url, match_type]
	 */
	private static function map_source( $pattern, $comparison ) {
		switch ( $comparison ) {
			case 'regex':
				// Rank Math regexes are authored against a slash-stripped URI.
				return array( self::anchor_regex( $pattern ), 'regex' );
			// Whole-path patterns: the matcher replaces only the matched part.
			case 'contains':
				return array( '^.*' . preg_quote( $pattern, '#' ) . '.*$', 'regex' );
			case 'start':
				return array( '^' . preg_quote( self::normalize_path( $pattern ), '#' ) . '.*$', 'regex' );
			case 'end':
				return array( '^.*' . preg_quote( rtrim( $pattern, '/' ), '#' ) . '/?$', 'regex' );
			case 'exact':
			default:
				return array( self::normalize_path( $pattern ), 'exact' );
		}
	}

	/**
	 * The old_url shape Digispot 1.0.0 stored for this Rank Math source.
	 * 1.0.0's 'contains'/'start'/'end' cases downgraded to a single-sided
	 * anchor (or none at all for 'contains') that rarely matched a request
	 * path; map_source() now anchors both ends so the redirect actually
	 * fires. 'regex' and 'exact' compute the same value either way. Used
	 * only to detect a row a 1.0.0 site already imported, so a re-import
	 * never inserts a second, duplicate row next to it.
	 *
	 * @return string
	 */
	private static function legacy_old_url( $pattern, $comparison ) {
		switch ( $comparison ) {
			case 'contains':
				return preg_quote( $pattern, '#' );
			case 'start':
				return '^' . preg_quote( self::normalize_path( $pattern ), '#' );
			case 'end':
				return preg_quote( rtrim( $pattern, '/' ), '#' ) . '/?$';
			case 'regex':
			case 'exact':
			default:
				list( $old_url ) = self::map_source( $pattern, $comparison );
				return $old_url;
		}
	}

	protected function materialize( $value, int $post_id = 0 ) {
		return self::convert_variables( $value, $post_id );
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

		$sep          = self::separator();
		$replacements = array(
			'%title%'       => $post_id ? get_the_title( $post_id ) : get_bloginfo( 'name' ),
			'%sitename%'    => get_bloginfo( 'name' ),
			'%sitedesc%'    => get_bloginfo( 'description' ),
			'%sep%'         => $sep,
			'%currentyear%' => gmdate( 'Y' ),
			'%page%'        => '',
			'%excerpt%'     => '',
			'%seo_title%'   => $post_id ? get_the_title( $post_id ) : get_bloginfo( 'name' ),
		);
		$value = strtr( $value, $replacements );

		// Drop any remaining unknown %token% placeholders.
		$value = (string) preg_replace( '/%[a-z0-9_()]+%/i', '', $value );

		return self::trim_separators( $value, $sep );
	}

	/**
	 * Rank Math stores a schema as an editor document: an internal "metadata" key plus
	 * %variables% it fills in at render time. Print-ready JSON-LD needs both gone, so
	 * resolve the variables against the post now and drop what stays empty.
	 *
	 * @param array $node    Schema node (nested arrays allowed).
	 * @param int   $post_id Post ID.
	 * @return array
	 */
	public static function clean_schema( array $node, int $post_id ): array {
		unset( $node['metadata'] );
		$out = array();
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = self::clean_schema( $value, $post_id );
				// A node left with only its type (an image with no featured image) says nothing.
				if ( empty( $value ) || array() === array_diff( array_keys( $value ), array( '@type', '@context' ) ) ) {
					continue;
				}
			} elseif ( is_string( $value ) && false !== strpos( $value, '%' ) ) {
				$value = self::schema_variables( $value, $post_id );
				if ( '' === $value ) {
					continue;
				}
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/** Fill Rank Math's schema %variables% for one post; unknown ones are removed. */
	private static function schema_variables( string $value, int $post_id ): string {
		$post      = $post_id ? get_post( $post_id ) : null;
		$protected = $post && '' !== (string) $post->post_password;
		$excerpt   = '';
		if ( $post && ! $protected ) {
			$excerpt = '' !== trim( (string) $post->post_excerpt )
				? wp_strip_all_tags( (string) $post->post_excerpt )
				: wp_trim_words( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ), 30, '...' );
		}
		$title       = (string) get_post_meta( $post_id, 'rank_math_title', true );
		$description = (string) get_post_meta( $post_id, 'rank_math_description', true );
		$replace     = array(
			'%seo_title%'       => '' !== $title ? self::convert_variables( $title, $post_id ) : ( $post ? get_the_title( $post ) : '' ),
			'%seo_description%' => '' !== $description ? self::convert_variables( $description, $post_id ) : $excerpt,
			'%excerpt%'         => $excerpt,
			'%title%'           => $post ? get_the_title( $post ) : '',
			'%url%'             => $post ? (string) get_permalink( $post ) : '',
			'%post_thumbnail%'  => $post ? (string) get_the_post_thumbnail_url( $post, 'full' ) : '',
			'%name%'            => $post ? (string) get_the_author_meta( 'display_name', (int) $post->post_author ) : '',
			'%sitename%'        => get_bloginfo( 'name' ),
			'%sitedesc%'        => get_bloginfo( 'description' ),
		);
		// One pass over the stored text, so filled-in values are never scanned again.
		// Only %name% / %name(args)% tokens match; %XX URL encoding (caf%C3%A9) and
		// plain percent signs (20%-30%) are left alone. In a value that carries URL
		// encoding (m%C3%BCller-gr%C3%BCn) an unknown "token" may be encoded bytes,
		// so it is kept as is rather than stripped.
		$encoded = (bool) preg_match( '/%[0-9a-f]{2}/i', $value );
		$value   = (string) preg_replace_callback(
			'/%(?![0-9a-f]{2}%)([a-z_][a-z0-9_\-]*)(\([^)%]*\))?%/i',
			static function ( $m ) use ( $post, $replace, $encoded ) {
				// Dates in schema are ISO 8601 whatever display format Rank Math was given.
				if ( 'date' === $m[1] || 'modified' === $m[1] ) {
					if ( ! $post ) {
						return '';
					}
					return 'modified' === $m[1] ? (string) get_post_modified_time( 'c', false, $post ) : (string) get_post_time( 'c', false, $post );
				}
				if ( empty( $m[2] ) && isset( $replace[ '%' . $m[1] . '%' ] ) ) {
					return $replace[ '%' . $m[1] . '%' ];
				}
				return $encoded ? $m[0] : '';
			},
			$value
		);
		return trim( $value );
	}

	/** Rank Math's title separator as printed ('-' when unset). */
	public static function separator(): string {
		$titles = get_option( 'rank-math-options-titles', array() );
		$sep    = is_array( $titles ) ? trim( html_entity_decode( (string) ( $titles['title_separator'] ?? '' ), ENT_QUOTES, 'UTF-8' ) ) : '';
		return '' !== $sep ? $sep : '-';
	}
}
