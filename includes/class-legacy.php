<?php
/**
 * Migration from the old plugin (prefix rf_wc_, folder returnflow-woocommerce).
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Copies the options of the old plugin, keeps the old action name working and warns
 * when the old plugin is still active. The old options are only read, never changed or
 * deleted: the old plugin may still be in use (or be reactivated) on this site.
 */
class ReturnFlow_WC_Legacy {

	/**
	 * Option names (without prefix) that are copied from rf_wc_* to returnflow_*.
	 */
	const OPTIONS = array( 'api_key', 'webhook_secret', 'webhook_id', 'api_url', 'portal_url', 'portal_slug', 'enable_portal', 'last_webhook' );

	/**
	 * True when the old plugin is loaded (it defines RF_WC_VERSION and its main class).
	 *
	 * @return bool
	 */
	public static function old_plugin_active() {
		return defined( 'RF_WC_VERSION' ) || class_exists( 'ReturnFlow_WooCommerce', false );
	}

	/**
	 * Admin notice: the old plugin has to be deactivated. Only on the Plugins screen and
	 * dismissible (remembered per user), see ReturnFlow_WC_Notices.
	 */
	public static function render_conflict_notice() {
		ReturnFlow_WC_Notices::render(
			'conflict',
			'error',
			__( '<strong>ReturnFlow:</strong> the older plugin "ReturnFlow for WooCommerce" (folder returnflow-woocommerce) is still active. Deactivate it first; this plugin replaces it and takes over your settings.', 'returnflow-for-woocommerce' )
		);
	}

	/**
	 * One-time copy of rf_wc_* options to returnflow_* options. Only fills options
	 * that do not exist yet, so a new setting is never overwritten. The rf_wc_* options
	 * stay untouched.
	 */
	public static function migrate_options() {
		if ( get_option( 'returnflow_legacy_migrated' ) ) {
			return;
		}

		foreach ( self::OPTIONS as $name ) {
			$old = get_option( 'rf_wc_' . $name, null );
			$new = get_option( 'returnflow_' . $name, null );
			if ( null === $old || null !== $new ) {
				continue;
			}
			if ( 'api_url' === $name && ! self::is_usable_api_url( $old ) ) {
				continue;
			}
			update_option( 'returnflow_' . $name, $old, 'last_webhook' === $name ? false : null );
		}

		update_option( 'returnflow_legacy_migrated', 'yes' );
	}

	/**
	 * Generated downloads of the old plugin contained a project URL. A supabase.co URL that
	 * differs from the current default is treated as outdated and not copied (the default applies).
	 *
	 * @param mixed $url Old API URL.
	 * @return bool
	 */
	private static function is_usable_api_url( $url ) {
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return false;
		}
		$host         = (string) wp_parse_url( $url, PHP_URL_HOST );
		$default_host = (string) wp_parse_url( RETURNFLOW_DEFAULT_API_URL, PHP_URL_HOST );
		if ( substr( $host, -12 ) === '.supabase.co' && $host !== $default_host ) {
			return false;
		}
		return true;
	}

	/**
	 * The old action name rf_wc_sync_order keeps working for custom code.
	 */
	public static function register_aliases() {
		add_action(
			'rf_wc_sync_order',
			function ( $order_id ) {
				do_action( 'returnflow_sync_order', $order_id );
			}
		);
	}
}
