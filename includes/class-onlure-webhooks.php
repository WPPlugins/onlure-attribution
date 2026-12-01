<?php
/**
 * The order webhooks, registered locally with WooCommerce's own API.
 *
 * This is what makes the REST-key paste unnecessary: WooCommerce signs each
 * delivery with the secret Onlure handed us at connect, so Onlure verifies
 * deliveries exactly as it does on the key path, and never holds a credential
 * that could read or write anything else.
 *
 * The plugin decides everything about them itself: the topics are a fixed
 * list in this file, the delivery address must be Onlure's, and only the
 * webhooks this plugin created are ever re-enabled or deleted.
 *
 * @package Onlure\Attribution
 */

defined( 'ABSPATH' ) || exit;

/**
 * The order webhooks, registered LOCALLY with WC_Webhook so Onlure never holds REST keys.
 */
class Onlure_Webhooks {

	const OPT_IDS = 'onlure_webhook_ids';

	/**
	 * The only topics this plugin ever registers. Orders, and nothing else.
	 */
	const TOPICS = array( 'order.created', 'order.updated' );

	/** The topic whose webhook resends recent orders after a repair. */
	const REPLAY_TOPIC = 'order.updated';

	/** How far back a repair resends orders, and how many at most. */
	const REPLAY_WINDOW = 3 * DAY_IN_SECONDS;
	const REPLAY_LIMIT  = 50;

	/**
	 * Is this an Onlure webhook address? https, the Onlure host (or its www
	 * form), and the webhooks path. Order data is never sent anywhere else.
	 *
	 * @param mixed $url The delivery address.
	 * @return bool
	 */
	public static function is_onlure_delivery_url( $url ) {
		if ( ! is_string( $url ) || '' === $url ) {
			return false;
		}
		$parts = wp_parse_url( $url );
		$base  = wp_parse_url( Onlure_Api::base_url() );
		if ( empty( $parts['scheme'] ) || 'https' !== strtolower( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $base['host'] ) ) {
			return false;
		}
		$host = strtolower( $parts['host'] );
		$ours = strtolower( $base['host'] );
		if ( $host !== $ours && 'www.' . $ours !== $host ) {
			return false;
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '';
		return 1 === preg_match( '#^/api/woocommerce/webhooks/[0-9a-f-]{36}$#i', $path );
	}

	/**
	 * Create a webhook for each topic in self::TOPICS that we do not already
	 * have. Nothing a caller passes can add a topic.
	 *
	 * @return int How many webhooks were created.
	 */
	public static function ensure() {
		if ( ! class_exists( 'WC_Webhook' ) ) {
			return 0;
		}
		$delivery = get_option( Onlure_Api::OPT_DELIVERY_URL );
		$secret   = get_option( Onlure_Api::OPT_SECRET );
		if ( ! $delivery || ! $secret || ! self::is_onlure_delivery_url( $delivery ) ) {
			return 0;
		}

		$existing = array();
		foreach ( self::ids() as $id ) {
			$hook = wc_get_webhook( $id );
			if ( $hook && in_array( $hook->get_topic(), self::TOPICS, true ) ) {
				$existing[ $hook->get_topic() ] = $id;
			}
		}

		$created = 0;
		foreach ( self::TOPICS as $topic ) {
			if ( isset( $existing[ $topic ] ) ) {
				continue;
			}
			$hook = new WC_Webhook();
			$hook->set_name( 'Onlure · ' . $topic );
			$hook->set_topic( $topic );
			$hook->set_delivery_url( $delivery );
			$hook->set_secret( $secret );
			$hook->set_status( 'active' );
			$hook->set_api_version( 'wp_api_v3' );
			$hook->set_user_id( (int) get_option( Onlure_Api::OPT_USER_ID, get_current_user_id() ) );
			$id = $hook->save();
			if ( $id ) {
				$existing[ $topic ] = $id;
				++$created;
			}
		}

		update_option( self::OPT_IDS, array_values( array_map( 'intval', $existing ) ), false );
		return $created;
	}

	/**
	 * Re-enable OUR webhooks that WooCommerce paused after repeated delivery
	 * failures. Only ids in this plugin's own list are touched.
	 *
	 * @return int How many were re-enabled.
	 */
	public static function rearm() {
		if ( ! function_exists( 'wc_get_webhook' ) ) {
			return 0;
		}
		$rearmed = 0;
		foreach ( self::ids() as $id ) {
			$hook = wc_get_webhook( $id );
			if ( $hook && 'active' !== $hook->get_status() ) {
				$hook->set_status( 'active' );
				$hook->save();
				++$rearmed;
			}
		}
		return $rearmed;
	}

	/**
	 * Keep our webhooks running: re-enable the paused, recreate the missing.
	 *
	 * @return bool Whether anything had to be repaired.
	 */
	public static function heal() {
		if ( ! Onlure_Api::is_connected() ) {
			return false;
		}
		$rearmed = self::rearm();
		$created = self::ensure();
		return ( $rearmed + $created ) > 0;
	}

	/**
	 * After a repair, ask WooCommerce to resend the orders changed in the last
	 * three days through our order.updated webhook, so nothing sold while it
	 * was paused goes uncredited. WooCommerce queues each one and delivers it
	 * like any other update, signed with the same secret.
	 *
	 * @return int How many orders were queued.
	 */
	public static function replay_recent_orders() {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return 0;
		}
		$hook = self::hook_for( self::REPLAY_TOPIC );
		if ( ! $hook || 'active' !== $hook->get_status() ) {
			return 0;
		}
		$queued    = 0;
		$order_ids = wc_get_orders(
			array(
				'type'          => 'shop_order',
				'limit'         => self::REPLAY_LIMIT,
				'orderby'       => 'modified',
				'order'         => 'DESC',
				'date_modified' => '>' . ( time() - self::REPLAY_WINDOW ),
				'return'        => 'ids',
			)
		);
		foreach ( (array) $order_ids as $order_id ) {
			$hook->process( $order_id );
			++$queued;
		}
		return $queued;
	}

	/** What the heartbeat reports: our webhooks and the state WooCommerce has them in. */
	public static function report() {
		$out = array();
		if ( ! function_exists( 'wc_get_webhook' ) ) {
			return $out;
		}
		foreach ( self::ids() as $id ) {
			$hook = wc_get_webhook( $id );
			if ( ! $hook ) {
				continue;
			}
			$out[] = array(
				'id'     => $hook->get_id(),
				'topic'  => $hook->get_topic(),
				'status' => $hook->get_status(),
			);
		}
		return $out;
	}

	/**
	 * Delete the webhooks we created, and only those. Called on uninstall, on
	 * the merchant's disconnect, and when Onlure answers 410. Never on deactivate.
	 */
	public static function remove_all() {
		if ( function_exists( 'wc_get_webhook' ) ) {
			foreach ( self::ids() as $id ) {
				$hook = wc_get_webhook( $id );
				if ( $hook ) {
					$hook->delete( true );
				}
			}
		}
		delete_option( self::OPT_IDS );
	}

	/**
	 * Our live webhook for one topic, or null.
	 *
	 * @param string $topic The topic.
	 * @return WC_Webhook|null
	 */
	private static function hook_for( $topic ) {
		foreach ( self::ids() as $id ) {
			$hook = wc_get_webhook( $id );
			if ( $hook && $topic === $hook->get_topic() ) {
				return $hook;
			}
		}
		return null;
	}

	/**
	 * The ids of the webhooks this plugin owns.
	 */
	private static function ids() {
		$ids = get_option( self::OPT_IDS, array() );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}
}
