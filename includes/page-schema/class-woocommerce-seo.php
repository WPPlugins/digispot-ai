<?php
/**
 * WooCommerce SEO Module
 *
 * Adds advanced product identifiers (GTIN, MPN, ISBN) to WooCommerce products
 * and integrates them into the schema markup, mimicking Rank Math PRO functionality.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/page-schema
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Digispot_WooCommerce_SEO {

	/**
	 * Initialize the module
	 */
	public function __construct() {
		// Only run if WooCommerce is active
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		// Add custom fields to WooCommerce Product Data metabox (Inventory tab)
		add_action( 'woocommerce_product_options_inventory_product_data', array( $this, 'add_product_identifiers' ) );
		
		// Save custom fields
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_identifiers' ) );
	}

	/**
	 * Add custom product identifier fields to the WooCommerce product data meta box.
	 */
	public function add_product_identifiers() {
		global $woocommerce, $post;

		echo '<div class="options_group digispot_product_identifiers">';
		echo '<p class="form-field"><strong>' . esc_html__( 'Digispot AI SEO Identifiers', 'digispot-ai' ) . '</strong></p>';

		// GTIN
		woocommerce_wp_text_input(
			array(
				'id'          => '_digispot_gtin',
				'label'       => __( 'GTIN, UPC, EAN, or ISBN', 'digispot-ai' ),
				'placeholder' => __( 'e.g. 1234567890123', 'digispot-ai' ),
				'description' => __( 'Global Trade Item Number. Required by Google Merchant Center.', 'digispot-ai' ),
				'desc_tip'    => true,
			)
		);

		// MPN
		woocommerce_wp_text_input(
			array(
				'id'          => '_digispot_mpn',
				'label'       => __( 'MPN', 'digispot-ai' ),
				'placeholder' => __( 'e.g. BRAND-PART-123', 'digispot-ai' ),
				'description' => __( 'Manufacturer Part Number. Highly recommended for Google Shopping.', 'digispot-ai' ),
				'desc_tip'    => true,
			)
		);

		// Brand
		woocommerce_wp_text_input(
			array(
				'id'          => '_digispot_brand',
				'label'       => __( 'Brand', 'digispot-ai' ),
				'placeholder' => __( 'e.g. Apple', 'digispot-ai' ),
				'description' => __( 'The brand of the product.', 'digispot-ai' ),
				'desc_tip'    => true,
			)
		);

		echo '</div>';
	}

	/**
	 * Save the custom product identifiers.
	 *
	 * @param int $post_id The post ID.
	 */
	public function save_product_identifiers( $post_id ) {
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		if (
			! isset( $_POST['woocommerce_meta_nonce'] )
			|| ! wp_verify_nonce(
				sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) ),
				'woocommerce_save_data'
			)
		) {
			return;
		}

		if ( isset( $_POST['_digispot_gtin'] ) ) {
			update_post_meta( $post_id, '_digispot_gtin', sanitize_text_field( wp_unslash( $_POST['_digispot_gtin'] ) ) );
		}
		if ( isset( $_POST['_digispot_mpn'] ) ) {
			update_post_meta( $post_id, '_digispot_mpn', sanitize_text_field( wp_unslash( $_POST['_digispot_mpn'] ) ) );
		}
		if ( isset( $_POST['_digispot_brand'] ) ) {
			update_post_meta( $post_id, '_digispot_brand', sanitize_text_field( wp_unslash( $_POST['_digispot_brand'] ) ) );
		}
	}
}
