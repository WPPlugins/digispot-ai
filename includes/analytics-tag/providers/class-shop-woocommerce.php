<?php
/**
 * WooCommerce shop events for the analytics tag: view_item, add_to_cart,
 * begin_checkout and purchase, with GA4's standard ecommerce fields. PHP
 * prints the data as a JSON data attribute; analytics-events.js only
 * forwards it. add_to_cart is queued in the shopper's session and sent on
 * the next page shown (covers AJAX adds too). purchase is sent once per
 * order (order meta flag). No personal data: product and order totals only.
 *
 * @package Digispot_AI
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

final class Digispot_Analytics_Shop_Woocommerce {

	const SESSION_KEY = 'digispot_ga_events';
	const ORDER_META  = '_digispot_ga_purchase_sent';

	public static function init() {
		add_action( 'woocommerce_add_to_cart', array( __CLASS__, 'queue_add_to_cart' ), 10, 4 );
		add_action( 'wp_footer', array( __CLASS__, 'print_events' ), 5 );
	}

	private static function enabled() {
		$s = Digispot_Analytics_Tag::settings();
		return ! empty( $s['events']['shop'] ) && Digispot_Analytics_Providers::shop_active();
	}

	/** GA4 item for a product. */
	public static function item( $product, $quantity = 1 ) {
		if ( ! $product instanceof WC_Product ) {
			return null;
		}
		$item = array(
			'item_id'   => (string) ( $product->get_sku() ? $product->get_sku() : $product->get_id() ),
			'item_name' => wp_strip_all_tags( $product->get_name() ),
			'price'     => (float) wc_get_price_to_display( $product ),
			'quantity'  => max( 1, (int) $quantity ),
		);
		$parent = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		$terms  = get_the_terms( $parent, 'product_cat' );
		if ( is_array( $terms ) && $terms ) {
			$item['item_category'] = wp_strip_all_tags( $terms[0]->name );
		}
		if ( $product->is_type( 'variation' ) ) {
			$item['item_variant'] = wp_strip_all_tags( implode( ', ', array_filter( $product->get_variation_attributes() ) ) );
		}
		return $item;
	}

	public static function queue_add_to_cart( $cart_item_key, $product_id, $quantity, $variation_id ) {
		if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$item = self::item( wc_get_product( $variation_id ? $variation_id : $product_id ), $quantity );
		if ( ! $item ) {
			return;
		}
		$queue   = (array) WC()->session->get( self::SESSION_KEY, array() );
		$queue[] = array(
			'name'   => 'add_to_cart',
			'params' => array(
				'currency' => get_woocommerce_currency(),
				'value'    => round( $item['price'] * $item['quantity'], 2 ),
				'items'    => array( $item ),
			),
		);
		WC()->session->set( self::SESSION_KEY, array_slice( $queue, -10 ) );
	}

	/**
	 * Events for this page view.
	 *
	 * @return array<int,array{name:string,params:array}>
	 */
	public static function events_for_request() {
		$events = array();
		if ( function_exists( 'WC' ) && WC()->session ) {
			$queued = (array) WC()->session->get( self::SESSION_KEY, array() );
			if ( $queued ) {
				$events = $queued;
				WC()->session->set( self::SESSION_KEY, array() );
			}
		}
		if ( function_exists( 'is_product' ) && is_product() ) {
			$item = self::item( wc_get_product( get_queried_object_id() ) );
			if ( $item ) {
				$events[] = array(
					'name'   => 'view_item',
					'params' => array(
						'currency' => get_woocommerce_currency(),
						'value'    => $item['price'],
						'items'    => array( $item ),
					),
				);
			}
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			$purchase = self::purchase_event();
			if ( $purchase ) {
				$events[] = $purchase;
			}
		} elseif ( function_exists( 'is_checkout' ) && is_checkout() && WC()->cart && ! WC()->cart->is_empty() ) {
			$items = array();
			foreach ( WC()->cart->get_cart() as $line ) {
				$item = self::item( $line['data'] ?? null, $line['quantity'] ?? 1 );
				if ( $item ) {
					$items[] = $item;
				}
			}
			$events[] = array(
				'name'   => 'begin_checkout',
				'params' => array(
					'currency' => get_woocommerce_currency(),
					'value'    => (float) WC()->cart->get_total( 'edit' ),
					'items'    => $items,
				),
			);
		}
		return $events;
	}

	/** purchase for the order on the thank-you page, once per order. */
	public static function purchase_event() {
		$order_id = absint( get_query_var( 'order-received' ) );
		$order    = $order_id ? wc_get_order( $order_id ) : null;
		$key      = isset( $_GET['key'] ) ? wc_clean( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- order key check, as WooCommerce does.
		if ( ! $order || ! hash_equals( (string) $order->get_order_key(), (string) $key ) || $order->get_meta( self::ORDER_META ) ) {
			return null;
		}
		$items = array();
		foreach ( $order->get_items() as $line ) {
			$item = self::item( $line->get_product(), $line->get_quantity() );
			if ( $item ) {
				$item['price'] = (float) $order->get_item_subtotal( $line, false, true );
				$items[]       = $item;
			}
		}
		$order->update_meta_data( self::ORDER_META, gmdate( 'c' ) );
		$order->save_meta_data();
		return array(
			'name'   => 'purchase',
			'params' => array(
				'transaction_id' => (string) $order->get_order_number(),
				'currency'       => $order->get_currency(),
				'value'          => (float) $order->get_total(),
				'tax'            => (float) $order->get_total_tax(),
				'shipping'       => (float) $order->get_shipping_total(),
				'items'          => $items,
			),
		);
	}

	public static function print_events() {
		if ( ! self::enabled() || '' !== Digispot_Analytics_Tag::blocked_by() ) {
			return;
		}
		$events = self::events_for_request();
		if ( $events ) {
			echo '<div hidden data-digispot-analytics="' . esc_attr( (string) wp_json_encode( $events ) ) . '"></div>' . "\n";
		}
	}
}
