<?php
/**
 * The click id, written onto the order server-side.
 *
 * This is the rung that makes the plugin worth installing: the order itself
 * carries the attribution, so it rides WooCommerce's own signed webhook to
 * Onlure. No beacon, no pairing, and nothing an ad blocker or a privacy mode
 * can take away after the buyer has already paid.
 *
 * Both checkouts are hooked. The block checkout does NOT fire
 * woocommerce_checkout_create_order, which is why the Store API hook is here
 * too — a store that switched to blocks would otherwise silently lose every
 * attribution.
 *
 * Writes go through CRUD (update_meta_data/save), never straight to postmeta,
 * so HPOS stores are handled by the same code.
 *
 * @package Onlure\Attribution
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stamps the Onlure click id onto the order, on both the classic and block checkouts.
 */
class Onlure_Order_Meta {

	const META_KEY = '_onlure_click_id';

	/**
	 * Register this module's hooks.
	 */
	public static function init() {
		// A disconnected store stamps nothing: the click id would name a
		// connection that no longer exists, and Onlure would ignore it anyway.
		if ( ! Onlure_Api::is_connected() ) {
			return;
		}
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'stamp_classic' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'stamp_blocks' ), 10, 1 );
	}

	/**
	 * Classic checkout.
	 *
	 * @param mixed $order The WooCommerce order.
	 * @param mixed $data The posted checkout data.
	 */
	public static function stamp_classic( $order, $data ) {
		unset( $data );
		self::stamp( $order );
	}

	/**
	 * Block checkout (the Store API).
	 *
	 * @param mixed $order The WooCommerce order.
	 */
	public static function stamp_blocks( $order ) {
		self::stamp( $order );
	}

	/**
	 * Write the click id onto an order.
	 *
	 * @param mixed $order The WooCommerce order.
	 */
	private static function stamp( $order ) {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		if ( $order->get_meta( self::META_KEY ) ) {
			return; // Already attributed; never overwrite.
		}
		$click = Onlure_Pixel::click_id();
		if ( ! $click ) {
			return;
		}
		$order->update_meta_data( self::META_KEY, $click );
	}
}
