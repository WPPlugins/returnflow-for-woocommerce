<?php
/**
 * Plugin Name: ReturnFlow for WooCommerce
 * Plugin URI: https://returnflow.nl/integraties/woocommerce
 * Description: Connect your WooCommerce store to ReturnFlow: send orders, show a return button, get return notes and sell graded second-chance products that ReturnFlow ships.
 * Version: 1.4.0
 * Author: ReturnFlow
 * Author URI: https://returnflow.nl
 * Text Domain: returnflow-for-woocommerce
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * WC requires at least: 5.0
 * WC tested up to: 11.3
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'RETURNFLOW_VERSION', '1.4.0' );
define( 'RETURNFLOW_PLUGIN_FILE', __FILE__ );
define( 'RETURNFLOW_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'RETURNFLOW_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'RETURNFLOW_DEFAULT_API_URL', 'https://api.returnflow.nl/functions/v1/customer-api' );
define( 'RETURNFLOW_DEFAULT_PORTAL_URL', 'https://returnflow.nl' );

// Autoload classes: ReturnFlow_WC_Api_Client => includes/class-api-client.php.
spl_autoload_register(
	function ( $class_name ) {
		$prefix = 'ReturnFlow_WC_';
		if ( strpos( $class_name, $prefix ) !== 0 ) {
			return;
		}
		$file = RETURNFLOW_PLUGIN_DIR . 'includes/class-' . strtolower( str_replace( '_', '-', substr( $class_name, strlen( $prefix ) ) ) ) . '.php';
		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Bootstrap of the plugin.
 */
final class ReturnFlow_WC_Plugin {

	/**
	 * Single instance.
	 *
	 * @var ReturnFlow_WC_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Returns the single instance.
	 *
	 * @return ReturnFlow_WC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Starts the plugin on plugins_loaded, unless the old plugin is active or WooCommerce is missing.
	 */
	public static function boot() {
		ReturnFlow_WC_Notices::init();

		if ( ReturnFlow_WC_Legacy::old_plugin_active() ) {
			add_action( 'admin_notices', array( 'ReturnFlow_WC_Legacy', 'render_conflict_notice' ) );
			return;
		}

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( __CLASS__, 'render_missing_woocommerce_notice' ) );
			return;
		}

		ReturnFlow_WC_Legacy::migrate_options();
		ReturnFlow_WC_Legacy::register_aliases();
		self::instance();
	}

	/**
	 * Sets default options on activation (after copying options of the old plugin).
	 */
	public static function activate() {
		ReturnFlow_WC_Legacy::migrate_options();
		if ( ! get_option( 'returnflow_api_url' ) ) {
			update_option( 'returnflow_api_url', RETURNFLOW_DEFAULT_API_URL );
		}
		if ( ! get_option( 'returnflow_portal_url' ) ) {
			update_option( 'returnflow_portal_url', RETURNFLOW_DEFAULT_PORTAL_URL );
		}
	}

	/**
	 * Removes the scheduled actions of the plugin on deactivation. Products and orders stay.
	 */
	public static function deactivate() {
		ReturnFlow_WC_Second_Chance::unschedule_all();
	}

	/**
	 * Admin notice when WooCommerce is not active.
	 */
	public static function render_missing_woocommerce_notice() {
		ReturnFlow_WC_Notices::render(
			'woocommerce',
			'error',
			__( '<strong>ReturnFlow:</strong> WooCommerce is required. Install and activate WooCommerce.', 'returnflow-for-woocommerce' )
		);
	}

	/**
	 * Private constructor: use instance().
	 */
	private function __construct() {
		new ReturnFlow_WC_Settings();
		new ReturnFlow_WC_Return_Portal();
		new ReturnFlow_WC_Webhook_Handler();
		new ReturnFlow_WC_Order_Sync();
		ReturnFlow_WC_Second_Chance::init();
		new ReturnFlow_WC_Second_Chance_Sync();
		new ReturnFlow_WC_Second_Chance_Orders();
		new ReturnFlow_WC_Second_Chance_Frontend();
	}
}

// The plugin only reads orders through wc_get_order and the order methods, so it works with
// the WooCommerce order tables (HPOS). Without this declaration WooCommerce shows a warning.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		}
	}
);

add_action( 'plugins_loaded', array( 'ReturnFlow_WC_Plugin', 'boot' ), 20 );

register_activation_hook( __FILE__, array( 'ReturnFlow_WC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ReturnFlow_WC_Plugin', 'deactivate' ) );
