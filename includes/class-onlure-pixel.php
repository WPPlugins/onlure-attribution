<?php
/**
 * The Onlure script, and the click id the browser may not keep.
 *
 * Two jobs:
 *
 *   1. Load onlure.ca/pixel.js on every page. Unconditional on purpose: a
 *      "only when the visitor has a click id" check is invisible to a full
 *      page cache, so the first cached page would serve the script to nobody
 *      thereafter. The script itself is the honest half of that bargain — it
 *      does nothing at all for a visitor who did not arrive through an Onlure
 *      link: no cookie, no storage, no request.
 *
 *   2. Capture ?ol_click= in PHP and set the cookie server-side. A URL with a
 *      query string bypasses page caches, so this runs on exactly the request
 *      that carries the id, and the cookie then survives the script being
 *      blocked.
 *
 * @package Onlure\Attribution
 */

defined( 'ABSPATH' ) || exit;

/**
 * The tracking script, the click cookie, and the order global on the thank-you page.
 */
class Onlure_Pixel {

	const COOKIE       = '_ol_click';
	const TTL          = 2592000; // 30 days, matching Onlure's own cookie.
	const HANDLE       = 'onlure-pixel';
	const ORDER_HANDLE = 'onlure-order';

	/**
	 * Register this module's hooks.
	 */
	public static function init() {
		// Nothing is injected once the store is disconnected. The script is
		// still UNCONDITIONAL with respect to the visitor (a per-request
		// condition is invisible to page caches, which is why it was written
		// that way) — this gate is on a stored option that only changes when
		// the merchant disconnects, and a cache flush at that point is both
		// expected and harmless.
		if ( ! Onlure_Api::is_connected() ) {
			return;
		}
		add_action( 'init', array( __CLASS__, 'capture_click' ), 1 );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_script' ) );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'add_order_global' ), 5 );
	}

	/**
	 * The shape Onlure mints: clk_ plus 26 Crockford characters.
	 *
	 * @param mixed $value The raw cookie value.
	 */
	public static function is_click_id( $value ) {
		return is_string( $value ) && 1 === preg_match( '/^clk_[0-9A-HJKMNP-TV-Z]{26}$/i', $value );
	}

	/** The visitor's click id, from this request or from the cookie. */
	public static function click_id() {
		// A creator's link carries this id in the URL. It identifies a CLICK,
		// never a user or a session, it is shape-checked below, and reading it
		// changes nothing — so there is no state for a nonce to protect. The
		// ignore is on the read itself because phpcs:ignore covers one line.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only attribution id, not a state change.
		if ( isset( $_GET['ol_click'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- same read, see above.
			$candidate = sanitize_text_field( wp_unslash( $_GET['ol_click'] ) );
			if ( self::is_click_id( $candidate ) ) {
				return $candidate;
			}
		}
		if ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			$candidate = sanitize_text_field( wp_unslash( $_COOKIE[ self::COOKIE ] ) );
			if ( self::is_click_id( $candidate ) ) {
				return $candidate;
			}
		}
		return '';
	}

	/**
	 * Set the first-party cookie from the landing URL. Not HttpOnly: the
	 * Onlure script reads the same cookie, and it holds no secret — it is an
	 * opaque id for a click the visitor themselves made.
	 */
	public static function capture_click() {
		if ( is_admin() || wp_doing_cron() || headers_sent() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only attribution id.
		if ( ! isset( $_GET['ol_click'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$click = sanitize_text_field( wp_unslash( $_GET['ol_click'] ) );
		if ( ! self::is_click_id( $click ) ) {
			return;
		}
		setcookie(
			self::COOKIE,
			$click,
			array(
				'expires'  => time() + self::TTL,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ self::COOKIE ] = $click;
	}

	/**
	 * Enqueue the tracking script on every page. Async, so it never holds up
	 * the page; in the footer, where WordPress prints it.
	 */
	public static function enqueue_script() {
		wp_enqueue_script(
			self::HANDLE,
			Onlure_Api::base_url() . '/pixel.js',
			array(),
			ONLURE_PLUGIN_VERSION,
			array(
				'strategy'  => 'async',
				'in_footer' => true,
			)
		);
	}

	/**
	 * Name the order on the thank-you page. The Onlure script can already
	 * read the order id out of the URL, so this is belt and braces for themes
	 * that rewrite it — and it carries the total, which the URL does not.
	 *
	 * WooCommerce fires woocommerce_thankyou only once it has matched the
	 * order to the visitor, so the total is never shown for someone else's
	 * order.
	 * The data rides an inline script on a handle with no file, which
	 * WordPress prints in the footer.
	 *
	 * @param mixed $order_id The WooCommerce order id.
	 */
	public static function add_order_global( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$payload = wp_json_encode(
			array(
				'orderId'  => (string) $order->get_id(),
				'total'    => (string) $order->get_total(),
				'currency' => $order->get_currency(),
			)
		);
		if ( ! $payload ) {
			return;
		}
		wp_register_script( self::ORDER_HANDLE, false, array(), ONLURE_PLUGIN_VERSION, true );
		wp_enqueue_script( self::ORDER_HANDLE );
		wp_add_inline_script( self::ORDER_HANDLE, 'window.onlureWooCommerce=' . $payload . ';' );
	}
}
