<?php
/**
 * Uninstall: leave the store as we found it.
 *
 * Deactivation deliberately does nothing destructive — a merchant toggling
 * plugins should not lose their creators' codes. Uninstall is the explicit
 * "remove it all" action, so here the webhooks we created go, the coupons we
 * created go, every option goes, and every scheduled event goes.
 *
 * A coupon is deleted only when it is ours: the flag this plugin sets, or the
 * description prefix AND the code shape that earlier versions used. A
 * merchant's own coupon is never deleted by this.
 *
 * @package Onlure\Attribution
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// WordPress runs this file without the main plugin file, so the constants it
// defines are not there. On PHP 8 a missing constant is a fatal error, which
// would stop the cleanup below before the webhooks are removed.
if ( ! defined( 'ONLURE_API_BASE' ) ) {
	define( 'ONLURE_API_BASE', 'https://onlure.ca' );
}

require_once plugin_dir_path( __FILE__ ) . 'includes/class-onlure-api.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-onlure-webhooks.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-onlure-coupons.php';

/**
 * Everything the uninstall does, inside a function.
 *
 * An uninstall file runs at the top level, so every variable a loop needs
 * would otherwise be a GLOBAL, leaking into a request that WordPress is still
 * using. A function gives them a scope, which is also what the directory's
 * own review asks for.
 */
function onlure_attribution_uninstall() {
	// Read before the options go: the notice to Onlure needs the token.
	$was_connected = Onlure_Api::is_connected();
	$token         = Onlure_Api::token();

	// The store first. Each step is local and finishes even if Onlure cannot
	// be reached.
	Onlure_Webhooks::remove_all();
	Onlure_Coupons::remove_all();

	$options = array(
		Onlure_Api::OPT_TOKEN,
		Onlure_Api::OPT_CONNECTION_ID,
		Onlure_Api::OPT_SECRET,
		Onlure_Api::OPT_DELIVERY_URL,
		Onlure_Api::OPT_STORE_NAME,
		Onlure_Api::OPT_USER_ID,
		Onlure_Api::OPT_SEEN_VERSION,
		Onlure_Webhooks::OPT_IDS,
		Onlure_Coupons::OPT_SYNCED,
		Onlure_Coupons::OPT_COUNT,
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	Onlure_Api::unschedule();

	// Then tell Onlure, best effort: the connection closes on its side too.
	if ( $was_connected && $token ) {
		wp_remote_post(
			Onlure_Api::base_url() . '/api/woocommerce/plugin/disconnect',
			array(
				'timeout'  => 10,
				'blocking' => false,
				'headers'  => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);
	}
}

onlure_attribution_uninstall();
