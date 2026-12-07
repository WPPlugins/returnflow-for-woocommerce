<?php
/**
 * Return button on customer order pages and the [returnflow_portal] shortcode.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Links customers to the ReturnFlow return portal.
 */
class ReturnFlow_WC_Return_Portal {

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		if ( '1' === get_option( 'returnflow_enable_portal', '1' ) ) {
			add_action( 'woocommerce_order_details_after_order_table', array( $this, 'add_return_button' ) );
		}
		add_shortcode( 'returnflow_portal', array( $this, 'render_portal_shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
	}

	/**
	 * Loads the stylesheet of the plugin (local file, no external resources).
	 */
	public function enqueue_styles() {
		wp_enqueue_style(
			'returnflow-portal',
			RETURNFLOW_PLUGIN_URL . 'assets/css/returnflow-portal.css',
			array(),
			RETURNFLOW_VERSION
		);
	}

	/**
	 * Shows the return button below the order table.
	 *
	 * @param WC_Order $order The order.
	 */
	public function add_return_button( $order ) {
		if ( ! $order || ! in_array( $order->get_status(), array( 'completed', 'processing' ), true ) ) {
			return;
		}

		$order_id = $order->get_id();
		do_action( 'returnflow_sync_order', $order_id );
		$order_email = $order->get_billing_email();
		?>
		<div class="rf-return-section">
			<h3><?php esc_html_e( 'Request a return', 'returnflow-for-woocommerce' ); ?></h3>
			<p><?php esc_html_e( 'Do you want to return one or more products? Request a return through our return portal.', 'returnflow-for-woocommerce' ); ?></p>
			<a href="<?php echo esc_url( $this->get_portal_url( $order_id, $order_email ) ); ?>"
				class="button rf-return-button" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Request a return', 'returnflow-for-woocommerce' ); ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Renders the [returnflow_portal] shortcode (portal in an iframe).
	 *
	 * @param array $atts Shortcode attributes: order_id and email.
	 * @return string
	 */
	public function render_portal_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'order_id' => '',
				'email'    => '',
			),
			$atts,
			'returnflow_portal'
		);
		$url  = $this->get_portal_url( sanitize_text_field( $atts['order_id'] ), sanitize_email( $atts['email'] ) );

		ob_start();
		?>
		<div class="rf-portal-embed">
			<iframe src="<?php echo esc_url( $url ); ?>" title="<?php echo esc_attr__( 'Return portal', 'returnflow-for-woocommerce' ); ?>" style="width:100%;min-height:700px;border:none;"></iframe>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Builds the portal URL with the order number and e-mail address in the query string.
	 *
	 * @param string|int $order_id Order id.
	 * @param string     $email    Billing e-mail address.
	 * @return string
	 */
	private function get_portal_url( $order_id = '', $email = '' ) {
		$portal_base = rtrim( (string) get_option( 'returnflow_portal_url', RETURNFLOW_DEFAULT_PORTAL_URL ), '/' );
		$slug        = get_option( 'returnflow_portal_slug', '' );
		if ( empty( $slug ) ) {
			return $portal_base . '/r/not-configured';
		}
		$url    = $portal_base . '/r/' . sanitize_title( $slug );
		$params = array();
		if ( $order_id ) {
			$params['order'] = $order_id;
		}
		if ( $email ) {
			$params['email'] = $email;
		}
		if ( $params ) {
			$url .= '?' . http_build_query( $params );
		}
		return $url;
	}
}
