<?php
/**
 * Admin notices of the plugin.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The plugin shows at most one notice per problem, only on the Plugins screen, and every
 * notice can be dismissed. The choice is remembered per user (user meta). Results of
 * actions on the settings page are shown on that page only (see ReturnFlow_WC_Settings).
 * The plugin never redirects on activation.
 */
class ReturnFlow_WC_Notices {

	/**
	 * Prefix of the user meta key that remembers a dismissed notice.
	 */
	const META_PREFIX = 'returnflow_dismissed_';

	/**
	 * Notice keys that can be dismissed.
	 */
	const KEYS = array( 'conflict', 'woocommerce' );

	/**
	 * Registers the dismiss handlers (one admin-post action per notice, so no request data is read).
	 */
	public static function init() {
		foreach ( self::KEYS as $key ) {
			add_action( 'admin_post_returnflow_dismiss_' . $key, array( __CLASS__, 'handle_dismiss_' . $key ) );
		}
	}

	/**
	 * Dismiss handler for the old-plugin notice.
	 */
	public static function handle_dismiss_conflict() {
		self::dismiss( 'conflict' );
	}

	/**
	 * Dismiss handler for the missing-WooCommerce notice.
	 */
	public static function handle_dismiss_woocommerce() {
		self::dismiss( 'woocommerce' );
	}

	/**
	 * Remembers the dismissal for the current user and returns to the Plugins screen.
	 *
	 * @param string $key Notice key.
	 */
	private static function dismiss( $key ) {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'returnflow-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'returnflow_dismiss_' . $key );
		update_user_meta( get_current_user_id(), self::META_PREFIX . $key, '1' );
		wp_safe_redirect( admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * Whether the current user dismissed this notice.
	 *
	 * @param string $key Notice key.
	 * @return bool
	 */
	public static function is_dismissed( $key ) {
		return '' !== (string) get_user_meta( get_current_user_id(), self::META_PREFIX . $key, true );
	}

	/**
	 * Shows a dismissible notice, only to users who can act on it and only on the Plugins screen.
	 *
	 * @param string $key          Notice key (one of KEYS).
	 * @param string $type         error, warning, info or success.
	 * @param string $message_html Translated message (limited HTML).
	 */
	public static function render( $key, $type, $message_html ) {
		if ( ! in_array( $key, self::KEYS, true ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'plugins' !== $screen->id || self::is_dismissed( $key ) ) {
			return;
		}
		$url = wp_nonce_url( admin_url( 'admin-post.php?action=returnflow_dismiss_' . $key ), 'returnflow_dismiss_' . $key );
		echo '<div class="notice notice-' . esc_attr( $type ) . '"><p>' . wp_kses_post( $message_html ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Dismiss', 'returnflow-for-woocommerce' ) . '</a></p></div>';
	}
}
