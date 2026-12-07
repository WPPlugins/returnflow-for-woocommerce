<?php
/**
 * Settings page under WooCommerce > ReturnFlow.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings, connection test and webhook setup.
 */
class ReturnFlow_WC_Settings {

	/**
	 * Scopes die deze plugin nodig heeft: orders doorgeven via POST /orders.
	 */
	const REQUIRED_SCOPES = array( 'orders:write' );

	/**
	 * Extra scopes voor tweedekans (alleen nodig als die aan staat).
	 */
	const SECOND_CHANCE_SCOPES = array( 'offers:read', 'sales:write', 'sales:read' );

	/**
	 * Events waarvoor de plugin een ordernotitie schrijft.
	 */
	const WEBHOOK_EVENTS = array( 'return_request.created', 'return_request.status_changed', 'sales_order.shipped', 'sales_order.cancelled' );

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_returnflow_setup_webhook', array( $this, 'handle_setup_webhook' ) );
		add_action( 'admin_post_returnflow_test_webhook', array( $this, 'handle_test_webhook' ) );
		add_action( 'admin_post_returnflow_test_connection', array( $this, 'handle_test_connection' ) );
		add_action( 'admin_post_returnflow_sc_sync_now', array( $this, 'handle_sync_now' ) );
	}

	/**
	 * Error text of an API result.
	 *
	 * @param array $result API result.
	 * @return string
	 */
	private function api_error( $result ) {
		return isset( $result['error'] ) && is_string( $result['error'] ) ? $result['error'] : __( 'unknown error', 'returnflow-for-woocommerce' );
	}

	/**
	 * Checks permission and nonce for an admin-post action.
	 *
	 * @param string $action Nonce action.
	 */
	private function authorize( $action ) {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'returnflow-for-woocommerce' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Stores notices for the settings page and sends the administrator back there.
	 *
	 * @param array $notices List of array( type, message ).
	 */
	private function finish_with( $notices ) {
		set_transient( 'returnflow_notice_' . get_current_user_id(), $notices, 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=returnflow-settings' ) );
		exit;
	}

	/**
	 * Stores one notice and returns to the settings page.
	 *
	 * @param string $type    error, success, warning or info.
	 * @param string $message Plain text.
	 */
	private function finish( $type, $message ) {
		$this->finish_with( array( array( $type, $message ) ) );
	}

	/**
	 * Registreert de webhook bij ReturnFlow (POST /webhooks) en bewaart het secret.
	 * Een eerdere webhook voor dit adres wordt daarna verwijderd: het secret daarvan
	 * is niet opnieuw op te vragen.
	 */
	public function handle_setup_webhook() {
		$this->authorize( 'returnflow_setup_webhook' );

		$api = new ReturnFlow_WC_Api_Client();
		if ( ! $api->has_key() ) {
			$this->finish( 'error', __( 'Enter your API key first and save it.', 'returnflow-for-woocommerce' ) );
		}

		$url  = rest_url( 'returnflow/v1/webhook' );
		$hint = __( 'The key needs the webhooks:manage scope for this and your site must be reachable over https.', 'returnflow-for-woocommerce' );

		$existing = $api->request( 'GET /webhooks' );
		if ( empty( $existing['success'] ) ) {
			/* translators: 1: error message from the API, 2: hint about scope and https */
			$this->finish( 'error', sprintf( __( 'Setting up the webhook failed: %1$s. %2$s', 'returnflow-for-woocommerce' ), $this->api_error( $existing ), $hint ) );
		}

		$created = $api->request(
			'POST /webhooks',
			array(
				'url'         => $url,
				'events'      => self::WEBHOOK_EVENTS,
				'description' => 'WooCommerce-plugin',
			)
		);
		$data    = isset( $created['data'] ) && is_array( $created['data'] ) ? $created['data'] : array();
		if ( empty( $created['success'] ) || empty( $data['secret'] ) || empty( $data['id'] ) ) {
			/* translators: 1: error message from the API, 2: hint about scope and https */
			$this->finish( 'error', sprintf( __( 'Setting up the webhook failed: %1$s. %2$s', 'returnflow-for-woocommerce' ), $this->api_error( $created ), $hint ) );
		}

		update_option( 'returnflow_webhook_secret', sanitize_text_field( (string) $data['secret'] ) );
		update_option( 'returnflow_webhook_id', sanitize_text_field( (string) $data['id'] ) );

		$old = isset( $existing['data'] ) && is_array( $existing['data'] ) ? $existing['data'] : array();
		foreach ( $old as $hook ) {
			if ( ! is_array( $hook ) || empty( $hook['id'] ) || empty( $hook['url'] ) ) {
				continue;
			}
			if ( (string) $hook['id'] === (string) $data['id'] ) {
				continue;
			}
			if ( untrailingslashit( (string) $hook['url'] ) !== untrailingslashit( $url ) ) {
				continue;
			}
			if ( ! preg_match( '/^[0-9a-fA-F-]{36}$/', (string) $hook['id'] ) ) {
				continue;
			}
			$api->request( 'DELETE /webhooks/' . $hook['id'] );
		}

		$this->finish( 'success', __( 'Webhook set up. The secret has been saved; you do not need to copy anything.', 'returnflow-for-woocommerce' ) );
	}

	/**
	 * Laat ReturnFlow een testevent naar deze site sturen (POST /webhooks/:id/test).
	 */
	public function handle_test_webhook() {
		$this->authorize( 'returnflow_test_webhook' );

		$id = (string) get_option( 'returnflow_webhook_id', '' );
		if ( ! preg_match( '/^[0-9a-fA-F-]{36}$/', $id ) ) {
			$this->finish( 'error', __( 'Set up the webhook first with the Set up webhook automatically button.', 'returnflow-for-woocommerce' ) );
		}

		$api    = new ReturnFlow_WC_Api_Client();
		$result = $api->request( 'POST /webhooks/' . $id . '/test' );
		if ( empty( $result['success'] ) ) {
			/* translators: %s: error message from the API */
			$this->finish( 'error', sprintf( __( 'Sending the test event failed: %s.', 'returnflow-for-woocommerce' ), $this->api_error( $result ) ) );
		}

		$this->finish( 'success', __( 'Test event requested. It arrives within about a minute; refresh this page afterwards and check Last received.', 'returnflow-for-woocommerce' ) );
	}

	/**
	 * Controleert de API-sleutel met GET /me en meldt ontbrekende scopes.
	 */
	public function handle_test_connection() {
		$this->authorize( 'returnflow_test_connection' );

		$api    = new ReturnFlow_WC_Api_Client();
		$result = $api->get_me();

		if ( empty( $result['success'] ) ) {
			/* translators: %s: error message from the API */
			$this->finish( 'error', sprintf( __( 'Connection failed: %s. Check that you entered the complete API key (not just the beginning).', 'returnflow-for-woocommerce' ), $this->api_error( $result ) ) );
		}

		$data     = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
		$key      = isset( $data['key'] ) && is_array( $data['key'] ) ? $data['key'] : array();
		$customer = isset( $data['customer'] ) && is_array( $data['customer'] ) ? $data['customer'] : array();
		$scopes   = isset( $key['scopes'] ) && is_array( $key['scopes'] ) ? $key['scopes'] : array();
		$name     = isset( $customer['name'] ) ? (string) $customer['name'] : '';
		$missing  = array_values( array_diff( self::REQUIRED_SCOPES, $scopes ) );

		if ( '' !== $name ) {
			/* translators: %s: customer name */
			$notices = array( array( 'success', sprintf( __( 'Connection successful for %s.', 'returnflow-for-woocommerce' ), $name ) ) );
		} else {
			$notices = array( array( 'success', __( 'Connection successful.', 'returnflow-for-woocommerce' ) ) );
		}

		if ( ! empty( $key['is_admin'] ) ) {
			$notices[] = array( 'warning', __( 'This is an administrator key. Sending orders only works with a key that belongs to your own customer account. Create a regular key under Settings, API.', 'returnflow-for-woocommerce' ) );
		}

		if ( ! empty( $missing ) ) {
			/* translators: %s: list of missing API scopes */
			$notices[] = array( 'warning', sprintf( __( 'This key is missing the scope(s) %s. Without them orders are not sent. Create a new key with this scope under Settings, API.', 'returnflow-for-woocommerce' ), implode( ', ', $missing ) ) );
		} else {
			/* translators: %s: list of API scopes */
			$notices[] = array( 'info', sprintf( __( 'The key has all the scopes the plugin needs (%s).', 'returnflow-for-woocommerce' ), implode( ', ', self::REQUIRED_SCOPES ) ) );
		}

		$sc_missing = array_values( array_diff( self::SECOND_CHANCE_SCOPES, $scopes ) );
		if ( empty( $sc_missing ) ) {
			/* translators: %s: list of API scopes */
			$notices[] = array( 'info', sprintf( __( 'The key also has the scopes second chance needs (%s).', 'returnflow-for-woocommerce' ), implode( ', ', self::SECOND_CHANCE_SCOPES ) ) );
		} elseif ( ReturnFlow_WC_Second_Chance::enabled() ) {
			/* translators: %s: list of missing API scopes */
			$notices[] = array( 'warning', sprintf( __( 'Second chance is on, but this key is missing the scope(s) %s. Without them second-chance products and orders do not work. Create a new key with these scopes under Settings, API.', 'returnflow-for-woocommerce' ), implode( ', ', $sc_missing ) ) );
		} else {
			/* translators: 1: list of scopes second chance needs, 2: list of missing scopes */
			$notices[] = array( 'info', sprintf( __( 'Second chance is off. If you turn it on, the key needs the scopes %1$s. Missing now: %2$s.', 'returnflow-for-woocommerce' ), implode( ', ', self::SECOND_CHANCE_SCOPES ), implode( ', ', $sc_missing ) ) );
		}

		$this->finish_with( $notices );
	}

	/**
	 * Runs the second-chance sync right now (Sync now button).
	 */
	public function handle_sync_now() {
		$this->authorize( 'returnflow_sc_sync_now' );

		if ( ! ReturnFlow_WC_Second_Chance::enabled() ) {
			$this->finish( 'error', __( 'Turn on second chance and save the settings first.', 'returnflow-for-woocommerce' ) );
		}

		$result = ReturnFlow_WC_Second_Chance_Sync::run();
		if ( empty( $result['ok'] ) ) {
			/* translators: %s: error message */
			$this->finish( 'error', sprintf( __( 'Sync failed: %s', 'returnflow-for-woocommerce' ), (string) $result['message'] ) );
		}
		if ( ! empty( $result['partial'] ) ) {
			$this->finish( 'info', (string) $result['message'] );
		}
		/* translators: 1: number of products created, 2: number updated, 3: number failed */
		$this->finish( 'success', sprintf( __( 'Sync finished: %1$d created, %2$d updated, %3$d failed.', 'returnflow-for-woocommerce' ), (int) $result['created'], (int) $result['updated'], (int) $result['failed'] ) );
	}

	/**
	 * Last sync time and result.
	 */
	private function render_second_chance_status() {
		$last = get_option( 'returnflow_sc_last_sync', array() );
		echo '<p><strong>' . esc_html__( 'Last sync:', 'returnflow-for-woocommerce' ) . '</strong> ';
		if ( ! is_array( $last ) || empty( $last['at'] ) ) {
			echo esc_html__( 'not run yet.', 'returnflow-for-woocommerce' ) . '</p>';
			return;
		}
		echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['at'] ) ) . '. ';
		echo esc_html( isset( $last['message'] ) ? (string) $last['message'] : '' );
		if ( ! empty( $last['ok'] ) ) {
			/* translators: 1: number of products created, 2: number updated, 3: number failed */
			echo ' ' . esc_html( sprintf( __( '%1$d created, %2$d updated, %3$d failed.', 'returnflow-for-woocommerce' ), (int) $last['created'], (int) $last['updated'], (int) $last['failed'] ) );
		}
		echo '</p>';
	}

	/**
	 * Shows (and removes) the notices stored for the current user.
	 */
	private function render_notices() {
		$key     = 'returnflow_notice_' . get_current_user_id();
		$notices = get_transient( $key );
		if ( ! is_array( $notices ) ) {
			return;
		}
		delete_transient( $key );
		$classes = array(
			'success' => 'notice-success',
			'warning' => 'notice-warning',
			'info'    => 'notice-info',
		);
		foreach ( $notices as $notice ) {
			if ( ! is_array( $notice ) || count( $notice ) < 2 ) {
				continue;
			}
			$class = isset( $classes[ $notice[0] ] ) ? $classes[ $notice[0] ] : 'notice-error';
			echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( (string) $notice[1] ) . '</p></div>';
		}
	}

	/**
	 * Webhook status line.
	 */
	private function render_webhook_status() {
		$has_secret = '' !== trim( (string) get_option( 'returnflow_webhook_secret', '' ) );
		$last       = get_option( 'returnflow_last_webhook', array() );

		echo '<p><strong>' . esc_html__( 'Status:', 'returnflow-for-woocommerce' ) . '</strong> ';
		echo $has_secret ? esc_html__( 'secret set', 'returnflow-for-woocommerce' ) : esc_html__( 'not set up yet, all webhooks are rejected', 'returnflow-for-woocommerce' );
		echo '.';
		if ( is_array( $last ) && ! empty( $last['at'] ) ) {
			echo ' <strong>' . esc_html__( 'Last received:', 'returnflow-for-woocommerce' ) . '</strong> ' . esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $last['at'] ) );
			if ( ! empty( $last['event'] ) ) {
				echo ' (' . esc_html( (string) $last['event'] ) . ')';
			}
			echo '.';
		} else {
			echo ' ' . esc_html__( 'No webhook has been received yet.', 'returnflow-for-woocommerce' );
		}
		echo '</p>';
	}

	/**
	 * Adds the submenu under WooCommerce.
	 */
	public function add_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'ReturnFlow Settings', 'returnflow-for-woocommerce' ),
			__( 'ReturnFlow', 'returnflow-for-woocommerce' ),
			'manage_woocommerce',
			'returnflow-settings',
			array( $this, 'render_page' )
		);
	}

	/**
	 * Registers the options.
	 */
	public function register_settings() {
		register_setting( 'returnflow_settings', 'returnflow_api_key', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'returnflow_settings', 'returnflow_webhook_secret', array( 'sanitize_callback' => 'sanitize_text_field' ) );
		register_setting( 'returnflow_settings', 'returnflow_api_url', array( 'sanitize_callback' => array( $this, 'sanitize_api_url' ) ) );
		register_setting( 'returnflow_settings', 'returnflow_portal_url', array( 'sanitize_callback' => array( $this, 'sanitize_portal_url' ) ) );
		register_setting( 'returnflow_settings', 'returnflow_portal_slug', array( 'sanitize_callback' => 'sanitize_title' ) );
		register_setting(
			'returnflow_settings',
			'returnflow_sc_enabled',
			array(
				'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
				'default'           => '0',
			)
		);
		register_setting(
			'returnflow_settings',
			'returnflow_sc_publish',
			array(
				'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
				'default'           => '0',
			)
		);
		register_setting(
			'returnflow_settings',
			'returnflow_enable_portal',
			array(
				'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
				'default'           => '1',
			)
		);
	}

	/**
	 * Empty API URL falls back to the default.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_api_url( $value ) {
		$url = esc_url_raw( trim( (string) $value ) );
		return '' !== $url ? $url : RETURNFLOW_DEFAULT_API_URL;
	}

	/**
	 * Empty portal URL falls back to the default.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_portal_url( $value ) {
		$url = esc_url_raw( trim( (string) $value ) );
		return '' !== $url ? $url : RETURNFLOW_DEFAULT_PORTAL_URL;
	}

	/**
	 * Checkbox: 1 or 0 (an unchecked box is not submitted at all).
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public function sanitize_checkbox( $value ) {
		return '1' === (string) $value ? '1' : '0';
	}

	/**
	 * Renders the settings page.
	 */
	public function render_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$webhook_url = rest_url( 'returnflow/v1/webhook' );
		$test_url    = wp_nonce_url( admin_url( 'admin-post.php?action=returnflow_test_connection' ), 'returnflow_test_connection' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'ReturnFlow Settings', 'returnflow-for-woocommerce' ); ?></h1>
			<?php $this->render_notices(); ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'returnflow_settings' ); ?>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="returnflow_api_key"><?php esc_html_e( 'API key', 'returnflow-for-woocommerce' ); ?></label></th>
						<td>
							<input type="password" id="returnflow_api_key" name="returnflow_api_key" value="<?php echo esc_attr( get_option( 'returnflow_api_key' ) ); ?>" class="regular-text" autocomplete="off" />
							<p class="description">
								<?php
								echo wp_kses_post(
									sprintf(
										/* translators: %s: API scope name */
										__( 'Enter the <strong>full</strong> API key. You only see it once, right after creating it under Settings, API in ReturnFlow. The key needs the %s scope.', 'returnflow-for-woocommerce' ),
										'<code>orders:write</code>'
									)
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="returnflow_webhook_secret"><?php esc_html_e( 'Webhook secret', 'returnflow-for-woocommerce' ); ?></label></th>
						<td>
							<input type="password" id="returnflow_webhook_secret" name="returnflow_webhook_secret" value="<?php echo esc_attr( get_option( 'returnflow_webhook_secret' ) ); ?>" class="regular-text" autocomplete="off" />
							<p class="description">
								<?php
								echo wp_kses_post(
									sprintf(
										/* translators: %s: secret prefix */
										__( 'Filled in automatically by the Set up webhook automatically button below. Manually: the secret (starts with %s) you get from POST /webhooks. Without a secret the plugin rejects all webhooks.', 'returnflow-for-woocommerce' ),
										'<code>whsec_</code>'
									)
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="returnflow_api_url"><?php esc_html_e( 'API URL', 'returnflow-for-woocommerce' ); ?></label></th>
						<td>
							<input type="url" id="returnflow_api_url" name="returnflow_api_url" value="<?php echo esc_attr( get_option( 'returnflow_api_url', RETURNFLOW_DEFAULT_API_URL ) ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'You normally do not need to change this.', 'returnflow-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="returnflow_portal_slug"><?php esc_html_e( 'Portal slug *', 'returnflow-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="returnflow_portal_slug" name="returnflow_portal_slug" value="<?php echo esc_attr( get_option( 'returnflow_portal_slug', '' ) ); ?>" class="regular-text" placeholder="<?php echo esc_attr__( 'your-company', 'returnflow-for-woocommerce' ); ?>" />
							<p class="description">
								<?php
								echo wp_kses_post(
									sprintf(
										/* translators: %s: example portal slug */
										__( '<strong>Required for the return button.</strong> Your portal slug from ReturnFlow (under Settings, Return portal). For example: %s', 'returnflow-for-woocommerce' ),
										'<code>' . esc_html__( 'your-company', 'returnflow-for-woocommerce' ) . '</code>'
									)
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="returnflow_portal_url"><?php esc_html_e( 'Portal URL', 'returnflow-for-woocommerce' ); ?></label></th>
						<td>
							<input type="url" id="returnflow_portal_url" name="returnflow_portal_url" value="<?php echo esc_attr( get_option( 'returnflow_portal_url', RETURNFLOW_DEFAULT_PORTAL_URL ) ); ?>" class="regular-text" />
							<p class="description"><?php esc_html_e( 'You normally do not need to change this.', 'returnflow-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Return portal', 'returnflow-for-woocommerce' ); ?></th>
						<td>
							<label for="returnflow_enable_portal">
								<input type="checkbox" id="returnflow_enable_portal" name="returnflow_enable_portal" value="1" <?php checked( get_option( 'returnflow_enable_portal', '1' ), '1' ); ?> />
								<?php esc_html_e( 'Show a "Request a return" button on orders', 'returnflow-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Second chance', 'returnflow-for-woocommerce' ); ?></h2>
				<p>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: 1: offers:read scope, 2: sales:write scope, 3: sales:read scope */
							__( 'Sell graded returns from the ReturnFlow warehouse in your own shop. The API key needs the scopes %1$s, %2$s and %3$s. The plugin creates products named "... (second chance)" and sends paid orders for them to ReturnFlow, which ships them.', 'returnflow-for-woocommerce' ),
							'<code>offers:read</code>',
							'<code>sales:write</code>',
							'<code>sales:read</code>'
						)
					);
					?>
				</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable second chance', 'returnflow-for-woocommerce' ); ?></th>
						<td>
							<label for="returnflow_sc_enabled">
								<input type="checkbox" id="returnflow_sc_enabled" name="returnflow_sc_enabled" value="1" <?php checked( get_option( 'returnflow_sc_enabled', '0' ), '1' ); ?> />
								<?php esc_html_e( 'Sync second-chance products every 15 minutes', 'returnflow-for-woocommerce' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'New products', 'returnflow-for-woocommerce' ); ?></th>
						<td>
							<label for="returnflow_sc_publish">
								<input type="checkbox" id="returnflow_sc_publish" name="returnflow_sc_publish" value="1" <?php checked( get_option( 'returnflow_sc_publish', '0' ), '1' ); ?> />
								<?php esc_html_e( 'Publish new second-chance products immediately', 'returnflow-for-woocommerce' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Off: new products are created as a draft so you can check them first.', 'returnflow-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>

				<?php submit_button( __( 'Save settings', 'returnflow-for-woocommerce' ) ); ?>
			</form>

			<hr />
			<h2><?php esc_html_e( 'Testing the connection', 'returnflow-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'Checks your API key and shows which scopes are missing, including the scopes for second chance. Save your settings first.', 'returnflow-for-woocommerce' ); ?></p>
			<a href="<?php echo esc_url( $test_url ); ?>" class="button"><?php esc_html_e( 'Test connection', 'returnflow-for-woocommerce' ); ?></a>

			<hr />
			<h2><?php esc_html_e( 'Second chance sync', 'returnflow-for-woocommerce' ); ?></h2>
			<?php $this->render_second_chance_status(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="returnflow_sc_sync_now" />
				<?php wp_nonce_field( 'returnflow_sc_sync_now' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Sync now', 'returnflow-for-woocommerce' ); ?></button>
			</form>

			<hr />
			<h2><?php esc_html_e( 'Set up webhook', 'returnflow-for-woocommerce' ); ?></h2>
			<p><?php esc_html_e( 'With the webhook, every return request from a consumer adds a note to the matching WooCommerce order.', 'returnflow-for-woocommerce' ); ?></p>
			<?php $this->render_webhook_status(); ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
				<input type="hidden" name="action" value="returnflow_setup_webhook" />
				<?php wp_nonce_field( 'returnflow_setup_webhook' ); ?>
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Set up webhook automatically', 'returnflow-for-woocommerce' ); ?></button>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block">
				<input type="hidden" name="action" value="returnflow_test_webhook" />
				<?php wp_nonce_field( 'returnflow_test_webhook' ); ?>
				<button type="submit" class="button"><?php esc_html_e( 'Send test event', 'returnflow-for-woocommerce' ); ?></button>
			</form>
			<p class="description">
				<?php
				echo wp_kses_post(
					sprintf(
						/* translators: 1: webhooks:manage scope, 2: orders:write scope */
						__( 'Automatic setup needs an API key with the %1$s scope (besides %2$s) and a site that is reachable over https. The plugin registers the webhook, stores the secret and replaces an earlier webhook for this site.', 'returnflow-for-woocommerce' ),
						'<code>webhooks:manage</code>',
						'<code>orders:write</code>'
					)
				);
				?>
			</p>

			<h3><?php esc_html_e( 'Prefer to do it manually?', 'returnflow-for-woocommerce' ); ?></h3>
			<p><?php esc_html_e( 'Register the webhook yourself with POST /webhooks (see the API documentation):', 'returnflow-for-woocommerce' ); ?></p>
			<ul style="list-style:disc;margin-left:20px">
				<li><?php esc_html_e( 'URL:', 'returnflow-for-woocommerce' ); ?> <code><?php echo esc_html( $webhook_url ); ?></code></li>
				<li><?php esc_html_e( 'Events:', 'returnflow-for-woocommerce' ); ?> <code><?php echo esc_html( implode( ', ', self::WEBHOOK_EVENTS ) ); ?></code></li>
				<li>
					<?php
					echo wp_kses_post(
						sprintf(
							/* translators: %s: secret prefix */
							__( 'The response contains the secret (%s). You only see it once: paste it above under Webhook secret.', 'returnflow-for-woocommerce' ),
							'<code>whsec_...</code>'
						)
					);
					?>
				</li>
			</ul>
			<p class="description"><?php esc_html_e( 'Other events are received but not turned into an order note, because they do not contain an order number. The events sales_order.shipped and sales_order.cancelled update second-chance orders.', 'returnflow-for-woocommerce' ); ?></p>
		</div>
		<?php
	}
}
