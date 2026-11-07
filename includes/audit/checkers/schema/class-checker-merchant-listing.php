<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
/**
 * Merchant Listing Checker (1.0.1, Schema pack, WooCommerce product pages)
 *
 * Google's merchant listings (the product grid and shopping panels) need more
 * than a valid Product: a price with currency and stock, a product identifier
 * (GTIN or MPN) and brand, the store's reviews when it has them, and shipping
 * and return facts. Also flags an out-of-stock product that stays indexable
 * with nothing to offer instead.
 *
 * @package    Digispot_AI
 * @subpackage Digispot_AI/includes/audit/checkers
 */

class Digispot_Checker_Merchant_Listing extends Digispot_Checker_Base {

	public function __construct() {
		$this->id       = 'merchant_listing';
		$this->name     = __( 'Merchant Listing', 'digispot-ai' );
		$this->category = 'technical';
		$this->weight   = 3;
	}

	public function pack() {
		return 'schema';
	}

	public function applies_to( $post_id ) {
		return 'product' === get_post_type( $post_id ) && function_exists( 'wc_get_product' );
	}

	public function check( $post_id ) {
		require_once dirname( __DIR__, 2 ) . '/lib/class-jsonld-extractor.php';

		$product = wc_get_product( $post_id );
		if ( ! $product ) {
			return $this->not_applicable( __( 'Not a WooCommerce product', 'digispot-ai' ) );
		}

		$nodes = Digispot_JsonLd_Extractor::from_html( $this->get_rendered_page_html( $post_id ) );
		$node  = null;
		foreach ( $nodes as $candidate ) {
			$types = (array) ( $candidate['@type'] ?? array() );
			if ( array_intersect( $types, array( 'Product', 'ProductGroup' ) ) ) {
				$node = $candidate;
				break;
			}
		}

		if ( ! $node ) {
			return $this->finding( array(
				'severity'       => 'warning',
				'score'          => 30,
				'message'        => __( 'No Product schema on this product page', 'digispot-ai' ),
				'recommendation' => __( 'Product pages need Product schema to appear in Google\'s shopping results. Set this page\'s schema type to Product.', 'digispot-ai' ),
			) );
		}

		$is_group = in_array( 'ProductGroup', (array) $node['@type'], true );
		$offers   = array();
		if ( $is_group ) {
			foreach ( (array) ( $node['hasVariant'] ?? array() ) as $variant ) {
				if ( is_array( $variant ) && ! empty( $variant['offers'] ) && is_array( $variant['offers'] ) ) {
					$offers[] = $variant['offers'];
				}
			}
		} elseif ( ! empty( $node['offers'] ) && is_array( $node['offers'] ) ) {
			$offers[] = isset( $node['offers']['@type'] ) ? $node['offers'] : reset( $node['offers'] );
		}
		$offer = $offers ? (array) $offers[0] : array();

		$problems = array(); // Blocks a merchant listing.
		$missing  = array(); // Recommended by Google.

		if ( ! $offer ) {
			$problems[] = __( 'no price (offers)', 'digispot-ai' );
		} else {
			$price_key = isset( $offer['lowPrice'] ) ? 'lowPrice' : 'price';
			foreach ( array( $price_key => __( 'price', 'digispot-ai' ), 'priceCurrency' => __( 'currency', 'digispot-ai' ) ) as $key => $label ) {
				if ( ! isset( $offer[ $key ] ) || '' === (string) $offer[ $key ] ) {
					$problems[] = $label;
				}
			}
			if ( 'AggregateOffer' !== ( $offer['@type'] ?? '' ) && empty( $offer['availability'] ) ) {
				$problems[] = __( 'stock status', 'digispot-ai' );
			}
			if ( empty( $offer['shippingDetails'] ) ) {
				$missing[] = __( 'shipping details', 'digispot-ai' );
			}
			if ( empty( $offer['hasMerchantReturnPolicy'] ) ) {
				$missing[] = __( 'return policy', 'digispot-ai' );
			}
		}

		$has_id = false;
		$source = $is_group ? array_merge( array( $node ), array_filter( (array) ( $node['hasVariant'] ?? array() ), 'is_array' ) ) : array( $node );
		foreach ( $source as $item ) {
			foreach ( array( 'gtin', 'gtin8', 'gtin12', 'gtin13', 'gtin14', 'mpn', 'isbn' ) as $key ) {
				if ( ! empty( $item[ $key ] ) ) {
					$has_id = true;
				}
			}
		}
		if ( ! $has_id ) {
			$missing[] = __( 'GTIN or MPN', 'digispot-ai' );
		}
		if ( empty( $node['brand'] ) ) {
			$missing[] = __( 'brand', 'digispot-ai' );
		}
		if ( $product->get_rating_count() > 0 && empty( $node['aggregateRating'] ) && empty( $node['review'] ) ) {
			$problems[] = __( 'the product\'s customer reviews', 'digispot-ai' );
		}

		// Out of stock, still indexable, and nothing on the page to buy instead.
		$robots        = (string) get_post_meta( $post_id, '_digispot_meta_robots', true );
		$out_of_stock  = ! $product->is_type( 'variable' ) && 'outofstock' === $product->get_stock_status();
		$alternatives  = array_merge( (array) $product->get_upsell_ids(), (array) $product->get_cross_sell_ids() );
		$stranded      = $out_of_stock && false === strpos( $robots, 'noindex' ) && empty( $alternatives );

		if ( ! $problems && ! $missing && ! $stranded ) {
			return $this->finding( array(
				'severity' => 'success',
				'score'    => 100,
				'message'  => __( 'Product schema has everything a merchant listing needs', 'digispot-ai' ),
			) );
		}

		$lines = array();
		if ( $problems ) {
			/* translators: %s: comma-separated list of missing product facts. */
			$lines[] = sprintf( __( 'Product schema is missing %s.', 'digispot-ai' ), implode( ', ', $problems ) );
		}
		if ( $missing ) {
			/* translators: %s: comma-separated list of recommended product facts. */
			$lines[] = sprintf( __( 'Recommended for shopping results: %s.', 'digispot-ai' ), implode( ', ', $missing ) );
		}
		if ( $stranded ) {
			$lines[] = __( 'Out of stock with no related products to offer instead.', 'digispot-ai' );
		}

		$recommendation = array();
		if ( in_array( __( 'GTIN or MPN', 'digispot-ai' ), $missing, true ) || in_array( __( 'brand', 'digispot-ai' ), $missing, true ) ) {
			$recommendation[] = __( 'Add the GTIN (barcode) or MPN and the brand in the product\'s Inventory tab.', 'digispot-ai' );
		}
		if ( in_array( __( 'shipping details', 'digispot-ai' ), $missing, true ) || in_array( __( 'return policy', 'digispot-ai' ), $missing, true ) ) {
			$recommendation[] = __( 'State your shipping cost and return terms once under Search Appearance → WooCommerce; every product picks them up.', 'digispot-ai' );
		}
		if ( $stranded ) {
			$recommendation[] = __( 'If it is coming back, add upsells so visitors have something to buy. If it is gone for good, unpublish it and redirect it to its category.', 'digispot-ai' );
		}
		if ( $problems ) {
			$recommendation[] = __( 'Check the product has a price, then preview the page schema in the editor.', 'digispot-ai' );
		}

		return $this->finding( array(
			'severity'       => ( $problems || $stranded ) ? 'warning' : 'info',
			'score'          => max( 30, 100 - 20 * count( $problems ) - 8 * count( $missing ) - ( $stranded ? 20 : 0 ) ),
			'message'        => implode( ' ', $lines ),
			'recommendation' => implode( ' ', $recommendation ),
			'evidence'       => array(
				'problems'     => $problems,
				'missing'      => $missing,
				'out_of_stock' => $stranded,
			),
			'fix'            => array( 'label' => __( 'Open WooCommerce settings', 'digispot-ai' ), 'href' => '/appearance/woocommerce' ),
		) );
	}
}
