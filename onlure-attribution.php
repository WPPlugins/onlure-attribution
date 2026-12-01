<?php
/**
 * Plugin Name:       Onlure Attribution for WooCommerce
 * Plugin URI:        https://onlure.ca/docs/pixel#woocommerce
 * Description:       Credit orders from creators' Onlure links and coupon codes to the right creator, server-side, refunds included.
 * Version:           1.0.3
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 * Author:            Onlure
 * Author URI:        https://onlure.ca
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       onlure-attribution
 *
 * Why this plugin exists, when Onlure can already connect over REST keys:
 *
 *   1. No keys, and no way in. A Read/Write REST key can edit products,
 *      customers and orders. This plugin registers the order webhooks itself
 *      and fetches the creators' codes itself, and it opens no route of its
 *      own: Onlure never calls into the store, so it never holds a credential
 *      that could do anything there.
 *   2. Attribution that survives the browser. The click id is read from the
 *      cookie in PHP at checkout and written onto the order, so an ad
 *      blocker, a strict privacy mode or a failed beacon cannot cost the
 *      creator their sale.
 *
 * @package Onlure\Attribution
 */

defined( 'ABSPATH' ) || exit;

define( 'ONLURE_PLUGIN_VERSION', '1.0.3' );
define( 'ONLURE_PLUGIN_FILE', __FILE__ );
define( 'ONLURE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ONLURE_API_BASE', 'https://onlure.ca' );

require_once ONLURE_PLUGIN_DIR . 'includes/class-onlure-api.php';
require_once ONLURE_PLUGIN_DIR . 'includes/class-onlure-webhooks.php';
require_once ONLURE_PLUGIN_DIR . 'includes/class-onlure-coupons.php';
require_once ONLURE_PLUGIN_DIR . 'includes/class-onlure-pixel.php';
require_once ONLURE_PLUGIN_DIR . 'includes/class-onlure-order-meta.php';
require_once ONLURE_PLUGIN_DIR . 'includes/class-onlure-settings.php';

/**
 * HPOS (custom order tables) compatibility.
 *
 * Declared before WooCommerce boots, and honest: every order read and write
 * in this plugin goes through the CRUD layer, never straight to postmeta.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ONLURE_PLUGIN_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Onlure_Pixel::init();
		Onlure_Order_Meta::init();
		Onlure_Coupons::init();
		Onlure_Settings::init();
		Onlure_Api::init();
	}
);

/*
 * The fifteen-minute schedule the creator-code pull and the webhook check run
 * on. Registered unconditionally: WP-Cron drops an event whose schedule it
 * does not know, so the schedule must exist on every request, WooCommerce or
 * not.
 */
add_filter(
	'cron_schedules',
	function ( $schedules ) {
		$schedules = is_array( $schedules ) ? $schedules : array();
		if ( ! isset( $schedules[ Onlure_Api::SCHEDULE ] ) ) {
			$schedules[ Onlure_Api::SCHEDULE ] = array(
				'interval' => 15 * MINUTE_IN_SECONDS,
				'display'  => __( 'Every 15 minutes (Onlure)', 'onlure-attribution' ),
			);
		}
		return $schedules;
	}
);

register_activation_hook( ONLURE_PLUGIN_FILE, array( 'Onlure_Api', 'schedule' ) );

register_deactivation_hook( ONLURE_PLUGIN_FILE, array( 'Onlure_Api', 'unschedule' ) );
