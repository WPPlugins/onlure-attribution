<?php
/**
 * The creators' coupon codes, kept by the store itself.
 *
 * Each creator on a brand's live campaign has one code, ONLURE- and five
 * characters. Onlure keeps the list; the plugin fetches it and makes the
 * store's coupons match: it creates a listed code it doesn't have, updates one
 * whose value changed, and deletes its own coupons that are no longer listed.
 * Onlure never writes to the store.
 *
 * A coupon is the plugin's when it carries the _onlure_owned flag the plugin
 * sets, or when it has the shape versions 1.0.0 to 1.0.2 created (description
 * starting "Onlure · " AND code starting ONLURE-). A merchant's own coupon is
 * never edited or deleted, whatever its code.
 *
 * @package Onlure\Attribution
 */

defined( 'ABSPATH' ) || exit;

/**
 * The creators' coupon codes: fetched from Onlure, written by the store.
 */
class Onlure_Coupons {

	const META_OWNED  = '_onlure_owned';
	const OPT_SYNCED  = 'onlure_codes_synced_at';
	const OPT_COUNT   = 'onlure_codes_count';
	const LOCK        = 'onlure_codes_lock';
	const CHECKOUT    = 'onlure_codes_checkout_pull';
	const DESC_PREFIX = 'Onlure · ';

	/** ONLURE- and five Crockford base32 characters (no I, L, O, U). */
	const CODE_PATTERN = '/^ONLURE-[0-9A-HJKMNP-TV-Z]{5}$/';

	/** More codes than any store holds; a longer list is not trusted. */
	const MAX_CODES = 1000;

	/** Every lookup of our coupons reads at most this many. */
	const SCAN_LIMIT = 500;

	/**
	 * Register this module's hooks.
	 */
	public static function init() {
		if ( ! Onlure_Api::is_connected() ) {
			return;
		}
		add_filter( 'woocommerce_get_shop_coupon_data', array( __CLASS__, 'pull_for_new_code' ), 10, 2 );
	}

	/**
	 * A shopper entered an ONLURE- code this store does not have yet, which is
	 * what happens when a creator joined a campaign since the last pull. Pull
	 * now, at most once a minute, so the code works at checkout. The filter's
	 * value is returned untouched: WooCommerce then looks the code up as usual
	 * and finds the coupon the pull just created.
	 *
	 * @param mixed $data The coupon data other plugins supplied (false when none).
	 * @param mixed $code The code being looked up.
	 * @return mixed
	 */
	public static function pull_for_new_code( $data, $code ) {
		if ( false !== $data || ! is_string( $code ) || is_admin() ) {
			return $data;
		}
		$normalized = strtoupper( trim( $code ) );
		if ( ! preg_match( self::CODE_PATTERN, $normalized ) ) {
			return $data;
		}
		if ( wc_get_coupon_id_by_code( $normalized ) || get_transient( self::CHECKOUT ) ) {
			return $data;
		}
		set_transient( self::CHECKOUT, 1, MINUTE_IN_SECONDS );
		self::sync();
		return $data;
	}

	/**
	 * Fetch the list from Onlure and make the store's coupons match it.
	 *
	 * @return bool Whether the store now matches Onlure's list.
	 */
	public static function sync() {
		if ( ! Onlure_Api::is_connected() || ! class_exists( 'WC_Coupon' ) ) {
			return false;
		}
		// One pull at a time: a checkout pull and the scheduled one must not
		// both create the same coupon.
		if ( get_transient( self::LOCK ) ) {
			return false;
		}
		set_transient( self::LOCK, 1, 2 * MINUTE_IN_SECONDS );

		$codes = Onlure_Api::fetch_codes();
		if ( is_wp_error( $codes ) ) {
			delete_transient( self::LOCK );
			return false;
		}
		self::apply( $codes );
		update_option( self::OPT_SYNCED, time(), false );
		delete_transient( self::LOCK );
		return true;
	}

	/**
	 * Make the store's coupons match the list.
	 *
	 * @param array $entries The list Onlure sent.
	 * @return array Counts: created, updated, deleted, kept.
	 */
	public static function apply( $entries ) {
		$counts = array(
			'created' => 0,
			'updated' => 0,
			'deleted' => 0,
			'kept'    => 0,
		);
		if ( ! is_array( $entries ) || count( $entries ) > self::MAX_CODES ) {
			return $counts;
		}

		$wanted = array();
		foreach ( $entries as $entry ) {
			$spec = self::clean( $entry );
			if ( $spec ) {
				$wanted[ $spec['code'] ] = $spec;
			}
		}

		$ours = self::our_coupons();

		foreach ( $wanted as $code => $spec ) {
			$id = isset( $ours[ $code ] ) ? $ours[ $code ] : wc_get_coupon_id_by_code( $code );
			if ( $id ) {
				$coupon = new WC_Coupon( $id );
				if ( ! self::is_ours( $coupon ) ) {
					continue; // A merchant's coupon that happens to have our shape.
				}
				if ( null === $spec['amount'] ) {
					++$counts['kept'];
					continue; // No offer set in Onlure: the coupon stays as it is.
				}
				if ( self::fill( $coupon, $spec ) ) {
					$coupon->save();
					++$counts['updated'];
				}
				continue;
			}
			if ( null === $spec['amount'] ) {
				continue; // Nothing to create a coupon with.
			}
			$coupon = new WC_Coupon();
			$coupon->set_code( $code );
			self::fill( $coupon, $spec );
			$coupon->update_meta_data( self::META_OWNED, '1' );
			if ( $coupon->save() ) {
				++$counts['created'];
			}
		}

		foreach ( $ours as $code => $id ) {
			if ( isset( $wanted[ $code ] ) ) {
				continue;
			}
			$coupon = new WC_Coupon( $id );
			if ( self::is_ours( $coupon ) ) {
				$coupon->delete( true );
				++$counts['deleted'];
			}
		}

		update_option( self::OPT_COUNT, count( self::our_coupons() ), false );
		return $counts;
	}

	/**
	 * Is this coupon the plugin's? Its flag, or the 1.0.0 to 1.0.2 shape.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @return bool
	 */
	public static function is_ours( $coupon ) {
		if ( ! $coupon || ! $coupon->get_id() ) {
			return false;
		}
		if ( '1' === (string) $coupon->get_meta( self::META_OWNED ) ) {
			return true;
		}
		$code        = strtoupper( (string) $coupon->get_code() );
		$description = (string) $coupon->get_description();
		return 0 === strpos( $description, self::DESC_PREFIX ) && 0 === strpos( $code, 'ONLURE-' );
	}

	/**
	 * Delete every coupon the plugin owns. Uninstall and a closed connection.
	 * Plain WordPress calls, so it works when WooCommerce is not loaded.
	 *
	 * @return int How many were deleted.
	 */
	public static function remove_all() {
		$deleted = 0;
		foreach ( self::candidate_ids() as $coupon_id ) {
			if ( self::post_is_ours( $coupon_id ) ) {
				wp_delete_post( $coupon_id, true );
				++$deleted;
			}
		}
		self::forget_state();
		return $deleted;
	}

	/** Forget when we last pulled. */
	public static function forget_state() {
		delete_option( self::OPT_SYNCED );
		delete_option( self::OPT_COUNT );
		delete_transient( self::LOCK );
		delete_transient( self::CHECKOUT );
	}

	/**
	 * How many creator codes the store holds, as of the last pull.
	 *
	 * @return int
	 */
	public static function held_count() {
		return (int) get_option( self::OPT_COUNT, 0 );
	}

	/**
	 * One entry from Onlure, checked field by field. Anything that does not
	 * fit is dropped, so the list can only ever describe a creator coupon.
	 *
	 * @param mixed $entry One entry.
	 * @return array|null
	 */
	private static function clean( $entry ) {
		if ( ! is_array( $entry ) || ! isset( $entry['code'] ) || ! is_string( $entry['code'] ) ) {
			return null;
		}
		$code = strtoupper( trim( $entry['code'] ) );
		if ( ! preg_match( self::CODE_PATTERN, $code ) ) {
			return null;
		}

		$spec = array(
			'code'          => $code,
			'discount_type' => null,
			'amount'        => null,
			'description'   => null,
			'date_expires'  => null,
		);

		$amount = isset( $entry['amount'] ) ? $entry['amount'] : null;
		if ( null === $amount ) {
			return $spec;
		}

		$type = isset( $entry['discount_type'] ) ? (string) $entry['discount_type'] : '';
		if ( ! in_array( $type, array( 'percent', 'fixed_cart' ), true ) ) {
			return null;
		}
		if ( ! is_numeric( $amount ) ) {
			return null;
		}
		$value = (float) $amount;
		if ( $value <= 0 || ( 'percent' === $type && $value > 100 ) ) {
			return null;
		}

		$description = isset( $entry['description'] ) ? sanitize_text_field( (string) $entry['description'] ) : '';
		if ( 0 !== strpos( $description, self::DESC_PREFIX ) ) {
			$description = self::DESC_PREFIX . $description;
		}

		$expires = isset( $entry['date_expires'] ) ? $entry['date_expires'] : null;
		if ( null !== $expires && ( ! is_string( $expires ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $expires ) ) ) {
			return null;
		}

		$spec['discount_type'] = $type;
		$spec['amount']        = wc_format_decimal( $amount );
		$spec['description']   = substr( $description, 0, 200 );
		$spec['date_expires']  = $expires;
		return $spec;
	}

	/**
	 * Copy a spec onto a coupon.
	 *
	 * @param WC_Coupon $coupon The coupon.
	 * @param array     $spec   The checked spec.
	 * @return bool Whether anything changed.
	 */
	private static function fill( $coupon, $spec ) {
		if ( $coupon->get_id() ) {
			$expires   = $coupon->get_date_expires();
			$unchanged = $coupon->get_discount_type() === $spec['discount_type']
				&& abs( (float) $coupon->get_amount() - (float) $spec['amount'] ) < 0.000001
				&& $coupon->get_description() === $spec['description']
				&& ( $expires ? $expires->date( 'Y-m-d' ) : null ) === $spec['date_expires'];
			if ( $unchanged ) {
				return false;
			}
		}
		$coupon->set_discount_type( $spec['discount_type'] );
		$coupon->set_amount( $spec['amount'] );
		$coupon->set_description( $spec['description'] );
		$coupon->set_individual_use( false );
		$coupon->set_date_expires( $spec['date_expires'] );
		return true;
	}

	/**
	 * The plugin's coupons in this store, by upper-case code.
	 *
	 * @return array Code => coupon id.
	 */
	private static function our_coupons() {
		$out = array();
		foreach ( self::candidate_ids() as $coupon_id ) {
			if ( ! self::post_is_ours( $coupon_id ) ) {
				continue;
			}
			$code = strtoupper( (string) get_the_title( $coupon_id ) );
			if ( preg_match( self::CODE_PATTERN, $code ) ) {
				$out[ $code ] = (int) $coupon_id;
			}
		}
		return $out;
	}

	/**
	 * Coupon posts whose code starts onlure-. WooCommerce stores codes in
	 * lower case in the post title.
	 *
	 * @return int[]
	 */
	private static function candidate_ids() {
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'numberposts'    => self::SCAN_LIMIT,
				'fields'         => 'ids',
				's'              => 'onlure-',
				'search_columns' => array( 'post_title' ),
			)
		);
		return array_map( 'intval', (array) $ids );
	}

	/**
	 * The ownership rule on a coupon post, without WooCommerce's classes.
	 *
	 * @param int $coupon_id The coupon post id.
	 * @return bool
	 */
	private static function post_is_ours( $coupon_id ) {
		if ( '1' === (string) get_post_meta( $coupon_id, self::META_OWNED, true ) ) {
			return true;
		}
		$coupon_post = get_post( $coupon_id );
		if ( ! $coupon_post || 'shop_coupon' !== $coupon_post->post_type ) {
			return false;
		}
		return 0 === strpos( (string) $coupon_post->post_excerpt, self::DESC_PREFIX )
			&& 0 === strpos( strtoupper( (string) $coupon_post->post_title ), 'ONLURE-' );
	}
}
