<?php
/**
 * WooCommerce base-slug removal
 *
 * Optional (off by default, settings in `digispot_woocommerce`):
 *  - product URLs without the product base: /product/blue-hoodie/ → /blue-hoodie/
 *  - category URLs without the category base: /product-category/clothing/hoodies/ → /clothing/hoodies/
 *
 * No rewrite rules are added. Links are rewritten with post_type_link /
 * term_link, and a short URL is resolved in the `request` filter only when
 * WordPress found no page or post at that path, so an existing page always
 * wins a slug clash. Old URLs keep resolving through WooCommerce's own rules
 * and get a 301 to the short URL.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/commerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_WooCommerce_Permalinks {

	/** @var array */
	private static $settings = array();

	/** Query vars WordPress sets when a short URL matched only its catch-all rules. */
	const CATCH_ALL_VARS = array( 'name', 'pagename', 'attachment', 'page', 'cpage', 'feed', 'embed', 'paged', 'error' );

	public static function init( array $settings ): void {
		self::$settings = $settings;
		if ( ! get_option( 'permalink_structure' ) ) {
			return; // Plain permalinks have no bases to remove.
		}
		$product  = self::removes_product_base();
		$category = ! empty( $settings['remove_category_base'] ) && '' !== self::category_base();
		if ( ! $product && ! $category ) {
			return;
		}
		if ( $product ) {
			add_filter( 'post_type_link', array( __CLASS__, 'product_link' ), 20, 2 );
		}
		if ( $category ) {
			add_filter( 'term_link', array( __CLASS__, 'category_link' ), 20, 3 );
		}
		if ( ! is_admin() ) {
			add_filter( 'request', array( __CLASS__, 'request' ), 11 );
			add_action( 'template_redirect', array( __CLASS__, 'redirect_old_url' ), 2 );
		}
	}

	private static function removes_product_base(): bool {
		return ! empty( self::$settings['remove_product_base'] ) && self::can_remove_product_base();
	}

	private static function removes_category_base(): bool {
		return ! empty( self::$settings['remove_category_base'] ) && '' !== self::category_base();
	}

	public static function product_base(): string {
		$structure = function_exists( 'wc_get_permalink_structure' ) ? wc_get_permalink_structure() : array();
		return isset( $structure['product_rewrite_slug'] ) ? trim( (string) $structure['product_rewrite_slug'], '/' ) : '';
	}

	public static function category_base(): string {
		$structure = function_exists( 'wc_get_permalink_structure' ) ? wc_get_permalink_structure() : array();
		return isset( $structure['category_rewrite_slug'] ) ? trim( (string) $structure['category_rewrite_slug'], '/' ) : '';
	}

	/** A base with %product_cat% in it carries the category path, so it stays. */
	public static function can_remove_product_base(): bool {
		$base = self::product_base();
		return '' !== $base && false === strpos( $base, '%' );
	}

	/* ------------------------------------------------------------ links */

	public static function product_link( $link, $post ) {
		if ( ! $post instanceof WP_Post || 'product' !== $post->post_type || '' === $post->post_name || false !== strpos( $link, '?' ) ) {
			return $link;
		}
		// A page or post already at the short address wins it, so this
		// product keeps its /product/ link instead of becoming unreachable.
		if ( self::short_path_taken( $post->post_name ) ) {
			return $link;
		}
		return home_url( user_trailingslashit( $post->post_name ) );
	}

	public static function category_link( $link, $term, $taxonomy ) {
		if ( 'product_cat' !== $taxonomy || ! $term instanceof WP_Term || false !== strpos( $link, '?' ) ) {
			return $link;
		}
		$path = self::term_path( $term );
		if ( self::short_path_taken( $path ) ) {
			return $link;
		}
		return home_url( user_trailingslashit( $path, 'category' ) );
	}

	/** @var array<string,bool> Short paths already used by a page or post (per request). */
	private static $taken = array();

	/** Is a page or post already published at this short path? (pages win). */
	public static function short_path_taken( string $path ): bool {
		$path = trim( $path, '/' );
		if ( '' === $path ) {
			return false;
		}
		if ( ! array_key_exists( $path, self::$taken ) ) {
			$found               = get_page_by_path( $path, OBJECT, array( 'page', 'post' ) );
			self::$taken[ $path ] = $found instanceof WP_Post && 'publish' === $found->post_status;
		}
		return self::$taken[ $path ];
	}

	/** parent/child/grandchild slugs of a product category. */
	public static function term_path( WP_Term $term ): string {
		$slugs = array( $term->slug );
		foreach ( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, 'product_cat' );
			if ( $ancestor instanceof WP_Term ) {
				array_unshift( $slugs, $ancestor->slug );
			}
		}
		return implode( '/', $slugs );
	}

	/* ------------------------------------------------------ resolution */

	/**
	 * Map a short URL to its product or category when nothing else claims it.
	 *
	 * @param array $vars Query vars WordPress matched.
	 * @return array
	 */
	public static function request( $vars ) {
		global $wp;
		$path = ( $wp instanceof WP ) ? trim( (string) $wp->request, '/' ) : '';
		if ( '' === $path || ! is_array( $vars ) || array_diff( array_keys( $vars ), self::CATCH_ALL_VARS ) ) {
			return $vars;
		}

		$extra = array();
		if ( preg_match( '#^(.+)/feed(?:/(feed|rss|rss2|atom|rdf))?$#', $path, $m ) ) {
			$path          = $m[1];
			$extra['feed'] = ! empty( $m[2] ) ? $m[2] : 'feed';
		}
		if ( preg_match( '#^(.+)/page/(\d+)$#', $path, $m ) ) {
			$path           = $m[1];
			$extra['paged'] = (int) $m[2];
		}
		if ( preg_match( '#^(.+)/comment-page-(\d+)$#', $path, $m ) ) {
			$path           = $m[1];
			$extra['cpage'] = (int) $m[2];
		}

		// An existing page or post at this path always wins.
		if ( get_page_by_path( $path, OBJECT, array( 'page', 'post' ) ) ) {
			return $vars;
		}

		if ( self::removes_product_base() && false === strpos( $path, '/' ) && empty( $extra['paged'] ) && get_page_by_path( $path, OBJECT, 'product' ) ) {
			return array_merge(
				array(
					'product'   => $path,
					'post_type' => 'product',
					'name'      => $path,
				),
				array_intersect_key( $extra, array_flip( array( 'feed', 'cpage' ) ) )
			);
		}

		if ( self::removes_category_base() ) {
			$term = get_term_by( 'slug', basename( $path ), 'product_cat' );
			if ( $term instanceof WP_Term && self::term_path( $term ) === $path ) {
				return array_merge( array( 'product_cat' => $term->slug ), array_intersect_key( $extra, array_flip( array( 'feed', 'paged' ) ) ) );
			}
		}
		return $vars;
	}

	/** 301 from the old /product/… or /product-category/… URL to the short one. */
	public static function redirect_old_url(): void {
		global $wp;
		if ( ! $wp instanceof WP || is_preview() || isset( $_GET['elementor-preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only check.
			return;
		}
		$path = '/' . trim( (string) $wp->request, '/' ) . '/';
		$base = '';
		if ( self::removes_product_base() && function_exists( 'is_product' ) && is_product() ) {
			$base = self::product_base();
		} elseif ( self::removes_category_base() && function_exists( 'is_product_category' ) && is_product_category() ) {
			$base = self::category_base();
		}
		if ( '' === $base || 0 !== strpos( $path, '/' . $base . '/' ) ) {
			return;
		}
		$short = trim( substr( $path, strlen( $base ) + 1 ), '/' );
		// The short address belongs to a page: keep serving the product here.
		if ( self::short_path_taken( $short ) ) {
			return;
		}
		$target = home_url( user_trailingslashit( $short ) );
		if ( ! empty( $_SERVER['QUERY_STRING'] ) ) {
			$target .= '?' . sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) );
		}
		wp_safe_redirect( $target, 301, 'Digispot AI' );
		exit;
	}

	/* ------------------------------------------------------- conflicts */

	/**
	 * Slugs that would clash once a base is removed (the page or post keeps
	 * the URL; the product or category would be unreachable at its short URL).
	 *
	 * @return array{products:string[], categories:string[]}
	 */
	public static function conflicts(): array {
		global $wpdb;
		$products   = $wpdb->get_col(
			"SELECT DISTINCT p.post_name FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->posts} q ON q.post_name = p.post_name AND q.post_type IN ('page','post') AND q.post_status = 'publish'
			 WHERE p.post_type = 'product' AND p.post_status = 'publish' AND p.post_name <> '' LIMIT 5"
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only, no user input.
		$categories = $wpdb->get_col(
			"SELECT DISTINCT t.slug FROM {$wpdb->terms} t
			 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = 'product_cat' AND tt.parent = 0
			 INNER JOIN {$wpdb->posts} q ON q.post_name = t.slug AND q.post_type IN ('page','post','product') AND q.post_status = 'publish'
			 LIMIT 5"
		); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- read-only, no user input.
		return array(
			'products'   => array_map( 'strval', (array) $products ),
			'categories' => array_map( 'strval', (array) $categories ),
		);
	}
}
