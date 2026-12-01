<?php
/**
 * Talking to Onlure: the connect handshake, the heartbeat, the code pull and
 * the disconnect.
 *
 * Every conversation starts here, in the store. Onlure never calls into the
 * store: the plugin registers no REST route. It asks Onlure for what it needs
 * with the token it was given at connect, and acts only on its own webhooks
 * and its own coupons.
 *
 * @package Onlure\Attribution
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talking to Onlure: the connect handshake, the heartbeat, the code pull and the disconnect.
 */
class Onlure_Api {

	const OPT_TOKEN         = 'onlure_plugin_token';
	const OPT_CONNECTION_ID = 'onlure_connection_id';
	const OPT_SECRET        = 'onlure_webhook_secret';
	const OPT_DELIVERY_URL  = 'onlure_delivery_url';
	const OPT_STORE_NAME    = 'onlure_connected_store';
	const OPT_USER_ID       = 'onlure_connected_user_id';
	const OPT_SEEN_VERSION  = 'onlure_plugin_version';

	const CRON_HEARTBEAT = 'onlure_daily_heartbeat';
	const CRON_SYNC      = 'onlure_sync';
	const CRON_UPDATED   = 'onlure_after_update';
	const SCHEDULE       = 'onlure_fifteen_minutes';

	/** Where the store talks to Onlure when nothing has said otherwise. */
	const DEFAULT_BASE = 'https://onlure.ca';

	/**
	 * Register this module's hooks.
	 */
	public static function init() {
		add_action( self::CRON_HEARTBEAT, array( __CLASS__, 'heartbeat' ) );
		add_action( self::CRON_SYNC, array( __CLASS__, 'sync' ) );
		add_action( self::CRON_UPDATED, array( __CLASS__, 'after_update' ) );
		self::maybe_upgrade();
	}

	/** Schedule the daily heartbeat and the fifteen-minute sync, once each. */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_HEARTBEAT ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HEARTBEAT );
		}
		if ( ! wp_next_scheduled( self::CRON_SYNC ) ) {
			wp_schedule_event( time() + 5 * MINUTE_IN_SECONDS, self::SCHEDULE, self::CRON_SYNC );
		}
	}

	/** Clear every event this plugin scheduled. */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::CRON_HEARTBEAT );
		wp_clear_scheduled_hook( self::CRON_SYNC );
		wp_clear_scheduled_hook( self::CRON_UPDATED );
	}

	/**
	 * An update does not run the activation hook, so a new version notices
	 * itself here: it schedules what it needs and, when connected, checks in
	 * with Onlure from WP-Cron straight away, never inside a visitor's request.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::OPT_SEEN_VERSION ) === ONLURE_PLUGIN_VERSION ) {
			return;
		}
		update_option( self::OPT_SEEN_VERSION, ONLURE_PLUGIN_VERSION, false );
		self::schedule();
		if ( self::is_connected() && ! wp_next_scheduled( self::CRON_UPDATED ) ) {
			wp_schedule_single_event( time(), self::CRON_UPDATED );
		}
	}

	/** Right after an update: tell Onlure the new version and pull the codes. */
	public static function after_update() {
		self::heartbeat();
		self::sync();
	}

	/**
	 * The Onlure host; filterable so a staging site can point elsewhere.
	 *
	 * The constant is read only when it exists: uninstall.php runs without the
	 * main plugin file, and on PHP 8 an undefined constant is a fatal error that
	 * would stop the cleanup halfway.
	 */
	public static function base_url() {
		$base = defined( 'ONLURE_API_BASE' ) ? ONLURE_API_BASE : self::DEFAULT_BASE;
		return untrailingslashit( apply_filters( 'onlure_api_base', $base ) );
	}

	/**
	 * Is this store connected to Onlure?
	 */
	public static function is_connected() {
		return (bool) get_option( self::OPT_TOKEN );
	}

	/**
	 * The bearer token Onlure issued this store, or an empty string.
	 */
	public static function token() {
		return (string) get_option( self::OPT_TOKEN, '' );
	}

	/**
	 * Redeem a connect code. On success the plugin holds a bearer token and a
	 * webhook secret, registers the order webhooks locally and pulls the
	 * creators' codes.
	 *
	 * @param string $code The code the merchant typed.
	 * @return true|WP_Error
	 */
	public static function connect( $code ) {
		$response = wp_remote_post(
			self::base_url() . '/api/woocommerce/plugin/connect',
			array(
				'timeout' => 20,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'           => $code,
						'store_url'      => home_url(),
						'site_name'      => get_bloginfo( 'name' ),
						'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
						'wp_version'     => get_bloginfo( 'version' ),
						'php_version'    => PHP_VERSION,
						'plugin_version' => ONLURE_PLUGIN_VERSION,
						'currency'       => get_woocommerce_currency(),
						'rest_prefix'    => get_option( 'permalink_structure' ) ? '/wp-json' : '/?rest_route=',
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'onlure_unreachable', __( 'We could not reach Onlure. Check your connection and try again.', 'onlure-attribution' ) );
		}

		$status = wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( 200 !== $status || empty( $body['plugin_token'] ) ) {
			$errors = array(
				'invalid_code'            => __( 'That code does not look right — copy it again from Onlure.', 'onlure-attribution' ),
				'unknown_code'            => __( 'That code has already been used, or was never issued. Generate a new one in Onlure.', 'onlure-attribution' ),
				'expired_code'            => __( 'That code has expired. Generate a new one in Onlure.', 'onlure-attribution' ),
				'store_already_connected' => __( 'This store is already connected to another Onlure account.', 'onlure-attribution' ),
				'invalid_store_url'       => __( 'Onlure could not accept this site address. Your site must be served over https.', 'onlure-attribution' ),
				'rate_limited'            => __( 'Too many attempts — wait a minute and try again.', 'onlure-attribution' ),
			);
			$key    = isset( $body['error'] ) ? (string) $body['error'] : '';
			return new WP_Error(
				'onlure_connect_failed',
				isset( $errors[ $key ] ) ? $errors[ $key ] : __( 'Onlure could not complete the connection. Try again in a minute.', 'onlure-attribution' )
			);
		}

		// Order data only ever goes to Onlure: a delivery address anywhere else
		// is refused before anything is stored.
		$delivery = isset( $body['delivery_url'] ) ? esc_url_raw( (string) $body['delivery_url'] ) : '';
		if ( ! Onlure_Webhooks::is_onlure_delivery_url( $delivery ) ) {
			return new WP_Error( 'onlure_connect_failed', __( 'Onlure could not complete the connection. Try again in a minute.', 'onlure-attribution' ) );
		}

		update_option( self::OPT_TOKEN, sanitize_text_field( $body['plugin_token'] ), false );
		update_option( self::OPT_CONNECTION_ID, sanitize_text_field( isset( $body['connection_id'] ) ? $body['connection_id'] : '' ), false );
		update_option( self::OPT_SECRET, sanitize_text_field( isset( $body['webhook_secret'] ) ? $body['webhook_secret'] : '' ), false );
		update_option( self::OPT_DELIVERY_URL, $delivery, false );
		update_option( self::OPT_STORE_NAME, get_bloginfo( 'name' ), false );
		// The administrator who connected. WooCommerce builds each webhook's
		// payload as the webhook's user, so the order webhooks belong to them.
		update_option( self::OPT_USER_ID, get_current_user_id(), false );

		// The topics come from the plugin's own list, never from the response.
		Onlure_Webhooks::ensure();
		self::schedule();

		self::heartbeat();
		Onlure_Coupons::sync();
		return true;
	}

	/**
	 * Tell Onlure we are alive. Runs daily, and whenever the settings page is
	 * opened. The plugin then checks its own webhooks; it no longer takes a
	 * list of webhooks to change from the answer.
	 */
	public static function heartbeat() {
		if ( ! self::is_connected() ) {
			return;
		}
		$response = self::request(
			'POST',
			'/api/woocommerce/plugin/heartbeat',
			array(
				'plugin_version' => ONLURE_PLUGIN_VERSION,
				'wc_version'     => defined( 'WC_VERSION' ) ? WC_VERSION : null,
				'wp_version'     => get_bloginfo( 'version' ),
				'webhooks'       => Onlure_Webhooks::report(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return;
		}
		if ( 410 === wp_remote_retrieve_response_code( $response ) ) {
			self::revoked();
			return;
		}
		if ( Onlure_Webhooks::heal() ) {
			Onlure_Webhooks::replay_recent_orders();
		}
	}

	/**
	 * Every fifteen minutes: keep our webhooks running, and hold exactly the
	 * creator codes Onlure lists.
	 */
	public static function sync() {
		if ( ! self::is_connected() ) {
			return;
		}
		if ( Onlure_Webhooks::heal() ) {
			Onlure_Webhooks::replay_recent_orders();
		}
		Onlure_Coupons::sync();
	}

	/**
	 * The creator codes this store should hold, as Onlure lists them.
	 *
	 * @return array|WP_Error The list, or why there is none.
	 */
	public static function fetch_codes() {
		$response = self::request( 'GET', '/api/woocommerce/plugin/codes' );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$status = wp_remote_retrieve_response_code( $response );
		if ( 410 === $status ) {
			self::revoked();
			return new WP_Error( 'onlure_revoked', __( 'Onlure closed this connection.', 'onlure-attribution' ) );
		}
		if ( 200 !== $status ) {
			return new WP_Error( 'onlure_codes_unavailable', __( 'Onlure did not send the creator codes.', 'onlure-attribution' ) );
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['codes'] ) || ! is_array( $body['codes'] ) ) {
			return new WP_Error( 'onlure_codes_unreadable', __( 'Onlure sent the creator codes in a form the plugin could not read.', 'onlure-attribution' ) );
		}
		return $body['codes'];
	}

	/** Tell Onlure the plugin is going away. Best effort by design. */
	public static function notify_disconnect() {
		if ( ! self::is_connected() ) {
			return;
		}
		wp_remote_post(
			self::base_url() . '/api/woocommerce/plugin/disconnect',
			array(
				'timeout'  => 10,
				'blocking' => false,
				'headers'  => array( 'Authorization' => 'Bearer ' . self::token() ),
			)
		);
	}

	/**
	 * Onlure closed this connection (the brand disconnected on onlure.ca). Our
	 * webhooks would only send orders to a closed endpoint and our codes would
	 * credit no one, so both go before the credentials.
	 */
	public static function revoked() {
		Onlure_Webhooks::remove_all();
		Onlure_Coupons::remove_all();
		self::forget();
	}

	/** Drop every stored credential. */
	public static function forget() {
		foreach ( array( self::OPT_TOKEN, self::OPT_CONNECTION_ID, self::OPT_SECRET, self::OPT_DELIVERY_URL, self::OPT_STORE_NAME, self::OPT_USER_ID ) as $option ) {
			delete_option( $option );
		}
		Onlure_Coupons::forget_state();
	}

	/**
	 * One authenticated request from the store to Onlure.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path under the Onlure host.
	 * @param array|null $body   JSON body, when there is one.
	 * @return array|WP_Error
	 */
	private static function request( $method, $path, $body = null ) {
		$args = array(
			'method'  => $method,
			'timeout' => 15,
			'headers' => array(
				'Authorization'           => 'Bearer ' . self::token(),
				'X-Onlure-Plugin-Version' => ONLURE_PLUGIN_VERSION,
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		return wp_remote_request( self::base_url() . $path, $args );
	}
}
