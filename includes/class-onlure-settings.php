<?php
/**
 * WooCommerce → Onlure: one field, one button.
 *
 * The merchant pastes the connect code they see in Onlure. Everything else —
 * the token, the webhook secret, the webhooks themselves, the creators'
 * codes — is arranged by the plugin without the merchant handling a
 * credential.
 *
 * @package Onlure\Attribution
 */

defined( 'ABSPATH' ) || exit;

/**
 * The settings screen: one field, one button.
 */
class Onlure_Settings {

	const SLUG  = 'onlure-attribution';
	const NONCE = 'onlure_connect';

	/**
	 * Register this module's hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_page' ) );
		add_action( 'admin_post_onlure_connect', array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_onlure_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ONLURE_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Add a Settings link on the plugins list.
	 *
	 * @param mixed $links The existing plugin action links.
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'onlure-attribution' ) . '</a>' );
		return $links;
	}

	/**
	 * Add the Onlure screen under WooCommerce.
	 */
	public static function add_page() {
		add_submenu_page(
			'woocommerce',
			__( 'Onlure', 'onlure-attribution' ),
			__( 'Onlure', 'onlure-attribution' ),
			'manage_woocommerce',
			self::SLUG,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Render the settings screen.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage this store.', 'onlure-attribution' ) );
		}

		// Opening the page is as good a moment as any to check in.
		Onlure_Api::heartbeat();

		$connected = Onlure_Api::is_connected();
		// A display-only notice this page put in its own redirect. It is
		// unslashed and sanitized before use and never drives an action, so
		// there is nothing for a nonce to protect: the worst a forged value
		// can do is show the merchant a sentence they did not expect.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.NonceVerification.Missing
		$notice = isset( $_GET['onlure_notice'] ) ? sanitize_text_field( wp_unslash( $_GET['onlure_notice'] ) ) : '';
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Onlure Attribution', 'onlure-attribution' ); ?></h1>

			<?php if ( 'connected' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Your store is connected to Onlure. Orders from creators’ links and codes are now credited automatically.', 'onlure-attribution' ); ?></p></div>
			<?php elseif ( 'disconnected' === $notice ) : ?>
				<div class="notice notice-success"><p><?php esc_html_e( 'Disconnected from Onlure.', 'onlure-attribution' ); ?></p></div>
			<?php elseif ( $notice ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( $notice ); ?></p></div>
			<?php endif; ?>

			<?php if ( $connected ) : ?>
				<p>
					<strong><?php esc_html_e( 'Connected', 'onlure-attribution' ); ?></strong>
					&mdash;
					<?php
					printf(
						/* translators: %s: plugin version */
						esc_html__( 'Onlure Attribution v%s is running on this store.', 'onlure-attribution' ),
						esc_html( ONLURE_PLUGIN_VERSION )
					);
					?>
				</p>
				<table class="widefat striped" style="max-width:640px">
					<tbody>
						<tr>
							<th scope="row"><?php esc_html_e( 'Order webhooks', 'onlure-attribution' ); ?></th>
							<td>
								<?php
								$hooks = Onlure_Webhooks::report();
								if ( empty( $hooks ) ) {
									esc_html_e( 'None yet — they are created automatically.', 'onlure-attribution' );
								} else {
									foreach ( $hooks as $hook ) {
										echo esc_html( $hook['topic'] . ' (' . $hook['status'] . ')' ) . '<br>';
									}
								}
								?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Creator codes', 'onlure-attribution' ); ?></th>
							<td><?php echo esc_html( number_format_i18n( Onlure_Coupons::held_count() ) ); ?></td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Tracking script', 'onlure-attribution' ); ?></th>
							<td><?php esc_html_e( 'Added to every page. It does nothing for visitors who did not arrive through an Onlure link.', 'onlure-attribution' ); ?></td>
						</tr>
					</tbody>
				</table>

				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:1.5em">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="action" value="onlure_disconnect">
					<button type="submit" class="button"><?php esc_html_e( 'Disconnect from Onlure', 'onlure-attribution' ); ?></button>
					<p class="description"><?php esc_html_e( 'Stops crediting orders to creators. Your coupons and orders are left untouched.', 'onlure-attribution' ); ?></p>
				</form>
			<?php else : ?>
				<p><?php esc_html_e( 'Connect this store to your Onlure account so the sales your creators drive are credited to them.', 'onlure-attribution' ); ?></p>
				<ol>
					<li><?php esc_html_e( 'In Onlure, open Integrations → Online store.', 'onlure-attribution' ); ?></li>
					<li><?php esc_html_e( 'On the WooCommerce card, press “Connect with the Onlure plugin” to get a code.', 'onlure-attribution' ); ?></li>
					<li><?php esc_html_e( 'Type the code below. It is good for fifteen minutes.', 'onlure-attribution' ); ?></li>
				</ol>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="action" value="onlure_connect">
					<p>
						<label for="onlure_code"><strong><?php esc_html_e( 'Connect code', 'onlure-attribution' ); ?></strong></label><br>
						<input type="text" id="onlure_code" name="onlure_code" class="regular-text" placeholder="XXXX-XXXX" autocomplete="off" required>
					</p>
					<button type="submit" class="button button-primary"><?php esc_html_e( 'Connect', 'onlure-attribution' ); ?></button>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Handle the connect form submission.
	 */
	public static function handle_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( self::NONCE ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'onlure-attribution' ) );
		}
		$code   = isset( $_POST['onlure_code'] ) ? sanitize_text_field( wp_unslash( $_POST['onlure_code'] ) ) : '';
		$result = Onlure_Api::connect( $code );
		self::redirect( is_wp_error( $result ) ? $result->get_error_message() : 'connected' );
	}

	/**
	 * Handle the disconnect form submission.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! check_admin_referer( self::NONCE ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'onlure-attribution' ) );
		}
		Onlure_Api::notify_disconnect();
		Onlure_Webhooks::remove_all();
		Onlure_Api::forget();
		self::redirect( 'disconnected' );
	}

	/**
	 * Return to the settings screen carrying a notice.
	 *
	 * @param mixed $notice The notice slug to show.
	 */
	private static function redirect( $notice ) {
		wp_safe_redirect( add_query_arg( 'onlure_notice', rawurlencode( $notice ), admin_url( 'admin.php?page=' . self::SLUG ) ) );
		exit;
	}
}
