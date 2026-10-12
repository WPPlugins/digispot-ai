<?php
/**
 * Primary category: which of a post's categories represents it.
 *
 * Stored as post meta `_digispot_primary_{taxonomy}` (term id) for the
 * hierarchical taxonomies in taxonomies() — `category` for posts and
 * `product_cat` for WooCommerce products. Used by `%category%` permalinks
 * (post_link_category), breadcrumbs and Article schema. A primary term that
 * is no longer assigned to the post is ignored, so a stale value can never
 * point a post at a category it left.
 *
 * Editors pick it where they tick categories (block editor: under the
 * Categories panel via editor.PostTaxonomyType; classic editor: a select in
 * the Publish box once the post has two or more).
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Primary_Term {

	const META_PREFIX = '_digispot_primary_';
	const NONCE       = 'digispot_primary_term';

	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'register_meta' ), 20 );
		add_filter( 'post_link_category', array( __CLASS__, 'permalink_category' ), 10, 3 );
		add_filter( 'wc_product_post_type_link_product_cat', array( __CLASS__, 'product_permalink_category' ), 10, 3 );
		add_action( 'post_submitbox_misc_actions', array( __CLASS__, 'classic_picker' ) );
		add_action( 'save_post', array( __CLASS__, 'classic_save' ), 10, 2 );
	}

	/**
	 * Taxonomy => post type it applies to.
	 *
	 * @return array<string, string>
	 */
	public static function taxonomies(): array {
		$map = array( 'category' => 'post' );
		if ( taxonomy_exists( 'product_cat' ) ) {
			$map['product_cat'] = 'product';
		}
		/**
		 * Filter the taxonomies that get a primary term picker.
		 *
		 * @param array<string, string> $map Hierarchical taxonomy => post type.
		 */
		return (array) apply_filters( 'digispot_primary_term_taxonomies', $map );
	}

	public static function meta_key( string $taxonomy ): string {
		return self::META_PREFIX . sanitize_key( $taxonomy );
	}

	public static function register_meta(): void {
		foreach ( self::taxonomies() as $taxonomy => $post_type ) {
			register_post_meta(
				$post_type,
				self::meta_key( $taxonomy ),
				array(
					'show_in_rest'      => true,
					'single'            => true,
					'type'              => 'integer',
					'default'           => 0,
					'sanitize_callback' => 'absint',
					'auth_callback'     => array( 'Digispot_Role_Manager', 'rest_meta_auth' ),
				)
			);
		}
	}

	/**
	 * The post's primary term in $taxonomy, only while it is still assigned.
	 *
	 * @return WP_Term|null
	 */
	public static function get( int $post_id, string $taxonomy = 'category' ) {
		$term_id = (int) get_post_meta( $post_id, self::meta_key( $taxonomy ), true );
		if ( $term_id <= 0 || ! has_term( $term_id, $taxonomy, $post_id ) ) {
			return null;
		}
		$term = get_term( $term_id, $taxonomy );
		return $term instanceof WP_Term ? $term : null;
	}

	/**
	 * The term that represents the post: the primary one, else the first
	 * assigned (WordPress's own choice).
	 *
	 * @return WP_Term|null
	 */
	public static function main_term( int $post_id, string $taxonomy = 'category' ) {
		$primary = self::get( $post_id, $taxonomy );
		if ( $primary ) {
			return $primary;
		}
		$terms = get_the_terms( $post_id, $taxonomy );
		return is_array( $terms ) && $terms ? $terms[0] : null;
	}

	/**
	 * post_link_category: the %category% in permalinks follows the primary.
	 *
	 * @param WP_Term   $cat  Category WordPress picked.
	 * @param WP_Term[] $cats All assigned categories.
	 * @param WP_Post   $post Post.
	 */
	public static function permalink_category( $cat, $cats, $post ) {
		$primary = $post instanceof WP_Post ? self::get( (int) $post->ID, 'category' ) : null;
		return $primary ? $primary : $cat;
	}

	/**
	 * WooCommerce %product_cat% base follows the primary product category.
	 *
	 * @param WP_Term   $term  Term WooCommerce picked.
	 * @param WP_Term[] $terms All assigned terms.
	 * @param WP_Post   $post  Product.
	 */
	public static function product_permalink_category( $term, $terms, $post ) {
		$primary = $post instanceof WP_Post ? self::get( (int) $post->ID, 'product_cat' ) : null;
		return $primary ? $primary : $term;
	}

	/* ------------------------------------------------------ classic editor */

	/**
	 * Select in the classic Publish box, listing the post's categories.
	 *
	 * @param WP_Post $post Post being edited.
	 */
	public static function classic_picker( $post ): void {
		if ( ! $post instanceof WP_Post || ( function_exists( 'use_block_editor_for_post' ) && use_block_editor_for_post( $post ) ) ) {
			return;
		}
		$rendered = false;
		foreach ( self::taxonomies() as $taxonomy => $post_type ) {
			if ( $post_type !== $post->post_type ) {
				continue;
			}
			$terms = get_the_terms( $post->ID, $taxonomy );
			if ( ! is_array( $terms ) || count( $terms ) < 2 ) {
				continue;
			}
			if ( ! $rendered ) {
				wp_nonce_field( self::NONCE, self::NONCE );
				$rendered = true;
			}
			$current = self::get( (int) $post->ID, $taxonomy );
			$label   = get_taxonomy( $taxonomy )->labels->singular_name;
			echo '<div class="misc-pub-section"><label for="digispot-primary-' . esc_attr( $taxonomy ) . '">';
			/* translators: %s: taxonomy name, e.g. Category */
			echo esc_html( sprintf( __( 'Primary %s:', 'digispot-ai' ), strtolower( $label ) ) );
			echo '</label> <select id="digispot-primary-' . esc_attr( $taxonomy ) . '" name="digispot_primary[' . esc_attr( $taxonomy ) . ']">';
			echo '<option value="0">' . esc_html__( 'Automatic', 'digispot-ai' ) . '</option>';
			foreach ( $terms as $term ) {
				echo '<option value="' . (int) $term->term_id . '"' . selected( $current ? $current->term_id : 0, $term->term_id, false ) . '>' . esc_html( $term->name ) . '</option>';
			}
			echo '</select></div>';
		}
	}

	/**
	 * @param int     $post_id Post id.
	 * @param WP_Post $post    Post.
	 */
	public static function classic_save( $post_id, $post ): void {
		if ( ! isset( $_POST[ self::NONCE ], $_POST['digispot_primary'] ) || ! is_array( $_POST['digispot_primary'] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE ) || wp_is_post_revision( $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$chosen = array_map( 'absint', wp_unslash( $_POST['digispot_primary'] ) );
		foreach ( self::taxonomies() as $taxonomy => $post_type ) {
			if ( ! isset( $chosen[ $taxonomy ] ) || $post_type !== $post->post_type ) {
				continue;
			}
			if ( $chosen[ $taxonomy ] > 0 ) {
				update_post_meta( $post_id, self::meta_key( $taxonomy ), $chosen[ $taxonomy ] );
			} else {
				delete_post_meta( $post_id, self::meta_key( $taxonomy ) );
			}
		}
	}
}

Digispot_Primary_Term::init();
