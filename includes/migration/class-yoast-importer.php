<?php
/**
 * Yoast SEO Importer
 *
 * @package Digispot_AI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/abstract-importer.php';

class Digispot_Yoast_Importer extends Digispot_Importer_Base {

	/** Yoast key => Digispot key, and how the value is cleaned. */
	const FIELD_MAP = array(
		'_yoast_wpseo_title'                 => array( '_digispot_meta_title', 'text' ),
		'_yoast_wpseo_metadesc'              => array( '_digispot_meta_description', 'textarea' ),
		'_yoast_wpseo_focuskw'               => array( '_digispot_focus_keyword', 'text' ),
		'_yoast_wpseo_canonical'             => array( '_digispot_canonical_url', 'url' ),
		'_yoast_wpseo_opengraph-title'       => array( '_digispot_og_title', 'text' ),
		'_yoast_wpseo_opengraph-description' => array( '_digispot_og_description', 'textarea' ),
		'_yoast_wpseo_opengraph-image'       => array( '_digispot_og_image', 'url' ),
		'_yoast_wpseo_twitter-title'         => array( '_digispot_twitter_title', 'text' ),
		'_yoast_wpseo_twitter-description'   => array( '_digispot_twitter_description', 'textarea' ),
		'_yoast_wpseo_twitter-image'         => array( '_digispot_twitter_image', 'url' ),
	);

	public function id(): string {
		return 'yoast';
	}

	public function label(): string {
		return 'Yoast SEO';
	}

	public function plugin_files(): array {
		return array( 'wordpress-seo/wp-seo.php', 'wordpress-seo-premium/wp-seo-premium.php' );
	}

	public function active_constant(): string {
		return 'WPSEO_VERSION';
	}

	protected function settings_values(): array {
		$titles = get_option( 'wpseo_titles', array() );
		$titles = is_array( $titles ) ? $titles : array();
		$wpseo  = get_option( 'wpseo', array() );
		$wpseo  = is_array( $wpseo ) ? $wpseo : array();

		$values = array(
			'home_title'          => (string) ( $titles['title-home-wpseo'] ?? '' ),
			'home_description'    => (string) ( $titles['metadesc-home-wpseo'] ?? '' ),
			'meta_description'    => (string) ( $titles['metadesc-home-wpseo'] ?? '' ),
			'google_verification' => (string) ( $wpseo['googleverify'] ?? '' ),
		);
		return array_filter( $values, 'strlen' );
	}

	/**
	 * SQL condition matching only the meta keys this importer migrates —
	 * a LIKE '_yoast_wpseo_%' scan also counted internal keys
	 * (content_score, estimated-reading-time, …) and
	 * inflated the progress totals.
	 */
	protected function source_meta_condition(): string {
		$keys   = array_keys( self::FIELD_MAP );
		$keys[] = '_yoast_wpseo_meta-robots-noindex';
		$keys[] = '_yoast_wpseo_meta-robots-nofollow';
		$keys[] = '_yoast_wpseo_primary_category';
		$keys[] = '_yoast_wpseo_primary_product_cat';
		return "meta_key IN ('" . implode( "','", array_map( 'esc_sql', $keys ) ) . "')";
	}

	protected function import_single_post( int $post_id, Digispot_Import_Stats $stats ): void {
		foreach ( self::FIELD_MAP as $src => $dst ) {
			$this->write_meta( $post_id, $dst[0], get_post_meta( $post_id, $src, true ), $stats, $dst[1] );
		}

		$parts = array();
		if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-noindex', true ) ) {
			$parts[] = 'noindex';
		}
		if ( '1' === (string) get_post_meta( $post_id, '_yoast_wpseo_meta-robots-nofollow', true ) ) {
			$parts[] = 'nofollow';
		}
		$this->write_robots( $post_id, $parts, $stats );

		$this->write_primary_term( $post_id, 'category', get_post_meta( $post_id, '_yoast_wpseo_primary_category', true ), $stats );
		$this->write_primary_term( $post_id, 'product_cat', get_post_meta( $post_id, '_yoast_wpseo_primary_product_cat', true ), $stats );
	}

	/**
	 * Read all Yoast Premium redirects. They live in OPTIONS, not a custom
	 * table (no Yoast version creates one):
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

	public function count_redirects(): array {
		$n = count( self::read_redirect_rows() );
		return array(
			'importable' => $n,
			'total'      => $n,
		);
	}

	/**
	 * Cursor = position in the option list (1-based), so `after_id` and the
	 * legacy `offset` address the same rows.
	 */
	protected function redirect_rows( int $after_id, int $offset, int $limit ): array {
		$start = $offset > 0 ? $offset : $after_id;
		$out   = array();
		foreach ( array_slice( self::read_redirect_rows(), $start, $limit ) as $i => $row ) {
			$is_regex = 'regex' === $row['format'];
			// Yoast regexes are authored against a slash-stripped URI.
			$from  = $is_regex ? self::anchor_regex( $row['origin'] ) : self::normalize_path( $row['origin'] );
			$out[] = array(
				'cursor' => $start + $i + 1,
				'items'  => array(
					array(
						'old_url'        => $from,
						// Digispot 1.0.0 stored this same single-anchored value; the
						// full ^.*?(?:…).*$ wrap only happens at import time
						// (Digispot_Importer_Base::whole_path_regex()), so a 1.0.0
						// import's row is keyed on $from too — a re-import must
						// find it and not insert a second row next to it.
						'legacy_old_url' => $from,
						'new_url'        => $row['url'],
						'type'           => $row['type'],
						'regex'          => $is_regex,
						'hits'           => 0,
						'enabled'        => true,
						'reason'         => null,
					),
				),
			);
		}
		return $out;
	}

	protected function materialize( $value, int $post_id = 0 ) {
		return self::convert_variables( $value, $post_id );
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

		$sep          = self::separator();
		$replacements = array(
			'%%title%%'            => $post_id ? get_the_title( $post_id ) : get_bloginfo( 'name' ),
			'%%sitename%%'         => get_bloginfo( 'name' ),
			'%%sitedesc%%'         => get_bloginfo( 'description' ),
			'%%sep%%'              => $sep,
			'%%currentyear%%'      => gmdate( 'Y' ),
			'%%page%%'             => '',
			'%%excerpt%%'          => '',
			'%%primary_category%%' => '',
		);
		$value = strtr( $value, $replacements );

		// Drop any remaining unknown %%token%% placeholders.
		$value = (string) preg_replace( '/%%[a-z0-9_]+%%/i', '', $value );

		return self::trim_separators( $value, $sep );
	}

	/** Yoast's `separator` setting is a key (sc-pipe, …); the character it prints. */
	public static function separator(): string {
		$map    = array(
			'sc-dash'   => '-',
			'sc-ndash'  => '–',
			'sc-mdash'  => '—',
			'sc-colon'  => ':',
			'sc-middot' => '·',
			'sc-bull'   => '•',
			'sc-star'   => '*',
			'sc-smstar' => '⋆',
			'sc-pipe'   => '|',
			'sc-tilde'  => '~',
			'sc-laquo'  => '«',
			'sc-raquo'  => '»',
			'sc-lt'     => '<',
			'sc-gt'     => '>',
		);
		$titles = get_option( 'wpseo_titles', array() );
		$key    = is_array( $titles ) ? (string) ( $titles['separator'] ?? '' ) : '';
		return $map[ $key ] ?? '-';
	}
}
