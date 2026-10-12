<?php
/**
 * Page role.
 *
 * What kind of page a post is, for checks whose expectations differ by role
 * (schema_fit's expected type, Local pack's applies_to()). A thin
 * classification on top of Digispot_Audit_Source — never a second content
 * pipeline.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

require_once __DIR__ . '/class-heading-tree.php';
require_once __DIR__ . '/class-jsonld-extractor.php';
require_once __DIR__ . '/data/localbusiness-types.php';

final class Digispot_Page_Role {

	/** @var array<int,array|null> post_id => location row (or null), memoized per request. */
	private static $location_memo = array();

	/** @var string[]|null */
	private static $local_business_types = null;

	/**
	 * @return string 'front'|'product'|'location'|'faq'|'post'|'page'
	 */
	public static function for_source( Digispot_Audit_Source $source ): string {
		$post = $source->post();
		if ( ! $post ) {
			return 'page';
		}

		$is_front = (int) get_option( 'page_on_front' ) === $post->ID && 'page' === get_option( 'show_on_front' );
		if ( $is_front ) {
			return 'front';
		}

		if ( 'product' === $post->post_type ) {
			return 'product';
		}

		if ( null !== self::location_for( $post->ID ) ) {
			return 'location';
		}

		// A blog post structured as Q&A is still a post, not an "FAQ page" --
		// FAQ role is reserved for a dedicated page (checked below), so this
		// must win before the question-heading count is even computed.
		if ( 'post' === $post->post_type ) {
			return 'post';
		}

		$html     = $source->rendered_html();
		$region   = '' !== $html ? Digispot_Audit_Source::extract_main_region( $html ) : $source->content_html();
		$headings = Digispot_Heading_Tree::from_html( $region );
		$texts    = wp_list_pluck( $headings, 'text' );
		require_once __DIR__ . '/class-text-analyzer.php';
		if ( count( Digispot_Text_Analyzer::question_headings( $texts ) ) >= 3 ) {
			return 'faq';
		}

		return 'page';
	}

	/**
	 * The digispot_local_seo_data row whose website_url path matches this
	 * post's permalink path (trailing-slash-insensitive). Memoized per post
	 * per request — several checks ask "is this a location page?".
	 *
	 * @return array|null
	 */
	public static function location_for( int $post_id ) {
		if ( array_key_exists( $post_id, self::$location_memo ) ) {
			return self::$location_memo[ $post_id ];
		}

		self::$location_memo[ $post_id ] = null;

		global $wpdb;
		$table = $wpdb->prefix . 'digispot_local_seo_data';
		if ( ! class_exists( 'Digispot_Database_Helper' ) ) {
			require_once dirname( __DIR__, 2 ) . '/class-database-helper.php';
		}
		if ( ! Digispot_Database_Helper::table_exists( $table ) ) {
			return null;
		}

		$permalink = get_permalink( $post_id );
		if ( ! $permalink ) {
			return null;
		}
		$target_path = untrailingslashit( (string) wp_parse_url( $permalink, PHP_URL_PATH ) );

		$rows = $wpdb->get_results( "SELECT * FROM {$table}", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no user input, fixed table name.
		foreach ( (array) $rows as $row ) {
			$row_path = untrailingslashit( (string) wp_parse_url( (string) ( $row['website_url'] ?? '' ), PHP_URL_PATH ) );
			if ( '' !== $row_path && $row_path === $target_path ) {
				self::$location_memo[ $post_id ] = $row;
				break;
			}
		}

		return self::$location_memo[ $post_id ];
	}

	/** @return string[] schema.org LocalBusiness subtypes Digispot recognizes. */
	public static function local_business_types(): array {
		if ( null === self::$local_business_types ) {
			$list                       = include __DIR__ . '/data/localbusiness-types.php';
			self::$local_business_types = is_array( $list ) ? $list : array( 'LocalBusiness' );
		}
		return self::$local_business_types;
	}

	/**
	 * Flatten a location's decoded phone_numbers into a plain number list.
	 * Each entry may be a plain string or an object shaped like
	 * {id, number, type} (the Local SEO admin UI's format) -- callers
	 * json_decode() the column once and pass the result here.
	 *
	 * @param array $row Decoded phone_numbers array.
	 * @return string[]
	 */
	public static function location_phones( array $row ): array {
		$out = array();
		foreach ( $row as $entry ) {
			if ( is_array( $entry ) ) {
				$out[] = (string) ( $entry['number'] ?? '' );
			} elseif ( is_scalar( $entry ) ) {
				$out[] = (string) $entry;
			}
		}
		return array_values( array_filter( $out ) );
	}

	/**
	 * Digits-only tail of a phone number, for a loose "is this the same
	 * number" comparison across formatting differences.
	 *
	 * @param string $s
	 * @param int    $n
	 * @return string
	 */
	public static function phone_tail( string $s, int $n = 8 ): string {
		return substr( preg_replace( '/\D/', '', $s ), -$n );
	}

	/**
	 * Whether the Local pack applies to this post: the Local SEO module is on
	 * AND (it matches a saved location row, OR THIS PAGE's own configured
	 * schema type names a LocalBusiness subtype). R10 — path match first,
	 * schema type second; no new meta flag to maintain.
	 *
	 * 1.0.1 fix: this must check the page's OWN schema_config(), never a
	 * blanket scan of every JSON-LD node the rendered page emits -- a site
	 * whose sitewide Organization schema is generated from a location
	 * profile (schema_source=local-seo) prints that location's LocalBusiness
	 * subtype (e.g. Dentist) on literally every page, which made every
	 * ordinary service/blog page match "true" here before this fix.
	 */
	public static function local_applies_to( Digispot_Audit_Source $source, int $post_id ): bool {
		if ( ! function_exists( 'digispot_module_enabled' ) || ! digispot_module_enabled( 'local_seo' ) ) {
			return false;
		}

		if ( null !== self::location_for( $post_id ) ) {
			return true;
		}

		$config = $source->schema_config();
		$type   = is_array( $config ) ? (string) ( $config['schema_type'] ?? '' ) : '';
		return '' !== $type && in_array( $type, self::local_business_types(), true );
	}

}
