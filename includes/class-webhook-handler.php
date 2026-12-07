<?php
/**
 * Receives signed webhooks from ReturnFlow.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ontvangt webhooks van ReturnFlow.
 *
 * Headers: X-RF-Signature ("sha256=<hex>"), X-RF-Event, X-RF-Delivery-Id, X-RF-Timestamp.
 * De handtekening is HMAC-SHA256 over de ruwe request-body met het webhook-secret (whsec_...).
 * Body: {"id": <delivery-id>, "event": "...", "ts": "...", "data": {...}}.
 */
class ReturnFlow_WC_Webhook_Handler {

	/**
	 * Registers the REST route.
	 */
	public function __construct() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * POST /wp-json/returnflow/v1/webhook. Access is decided by the signature check.
	 */
	public function register_routes() {
		register_rest_route(
			'returnflow/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'handle_webhook' ),
				'permission_callback' => array( $this, 'verify_webhook' ),
			)
		);
	}

	/**
	 * Verifies the HMAC signature (permission callback).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function verify_webhook( $request ) {
		$secret = trim( (string) get_option( 'returnflow_webhook_secret', '' ) );
		if ( '' === $secret ) {
			return new WP_Error( 'returnflow_no_secret', __( 'Webhook secret is not set', 'returnflow-for-woocommerce' ), array( 'status' => 401 ) );
		}

		$header = $request->get_header( 'X-RF-Signature' );
		if ( ! is_string( $header ) || '' === $header ) {
			return new WP_Error( 'returnflow_no_signature', __( 'Signature is missing', 'returnflow-for-woocommerce' ), array( 'status' => 401 ) );
		}

		$expected = 'sha256=' . hash_hmac( 'sha256', $request->get_body(), $secret );
		if ( ! hash_equals( $expected, trim( $header ) ) ) {
			return new WP_Error( 'returnflow_bad_signature', __( 'Invalid signature', 'returnflow-for-woocommerce' ), array( 'status' => 401 ) );
		}

		return true;
	}

	/**
	 * Handles a verified webhook.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_webhook( $request ) {
		$payload = json_decode( $request->get_body(), true );
		if ( ! is_array( $payload ) ) {
			return new WP_REST_Response( array( 'received' => false ), 400 );
		}

		$event       = isset( $payload['event'] ) ? (string) $payload['event'] : '';
		$data        = isset( $payload['data'] ) && is_array( $payload['data'] ) ? $payload['data'] : array();
		$delivery_id = isset( $payload['id'] ) ? preg_replace( '/[^0-9A-Za-z_-]/', '', (string) $payload['id'] ) : '';

		// ReturnFlow probeert opnieuw bij een fout: dezelfde levering niet twee keer verwerken.
		$seen_key = '' !== $delivery_id ? 'returnflow_wh_' . $delivery_id : '';
		if ( '' !== $seen_key && get_transient( $seen_key ) ) {
			return new WP_REST_Response(
				array(
					'received'  => true,
					'duplicate' => true,
				),
				200
			);
		}

		switch ( $event ) {
			case 'return_request.created':
			case 'return_request.status_changed':
				$this->handle_return_request( $event, $data );
				break;
			case 'sales_order.shipped':
			case 'sales_order.cancelled':
				ReturnFlow_WC_Second_Chance_Orders::handle_webhook( $event, $data );
				break;
		}

		// Voor eigen aanpassingen: alle events, ook de events die de plugin zelf niet verwerkt.
		do_action( 'returnflow_webhook_event', $event, $data, $payload );

		if ( '' !== $seen_key ) {
			set_transient( $seen_key, 1, DAY_IN_SECONDS );
		}

		// Voor de instellingenpagina: zo ziet de beheerder dat de webhook werkt.
		update_option(
			'returnflow_last_webhook',
			array(
				'at'    => time(),
				'event' => sanitize_text_field( $event ),
			),
			false
		);

		return new WP_REST_Response( array( 'received' => true ), 200 );
	}

	/**
	 * Payload: id, request_code, status, previous_status, order_number, is_test,
	 * created_at, updated_at. Het ordernummer is het nummer dat deze plugin bij het
	 * doorgeven van de order meestuurde (get_order_number).
	 *
	 * @param string $event Event name.
	 * @param array  $data  Event data.
	 */
	private function handle_return_request( $event, $data ) {
		$order = $this->find_order( isset( $data['order_number'] ) ? (string) $data['order_number'] : '' );
		if ( ! $order ) {
			return;
		}

		$code     = isset( $data['request_code'] ) ? sanitize_text_field( (string) $data['request_code'] ) : '';
		$status   = isset( $data['status'] ) ? sanitize_text_field( (string) $data['status'] ) : '';
		$previous = isset( $data['previous_status'] ) ? sanitize_text_field( (string) $data['previous_status'] ) : '';
		$test     = ! empty( $data['is_test'] ) ? __( ' (test request)', 'returnflow-for-woocommerce' ) : '';
		if ( '' !== $code ) {
			/* translators: %s: return request code */
			$label = sprintf( __( 'return request %s', 'returnflow-for-woocommerce' ), $code );
		} else {
			$label = __( 'return request', 'returnflow-for-woocommerce' );
		}

		if ( 'return_request.created' === $event ) {
			/* translators: 1: return request label, 2: optional test marker */
			$note = sprintf( __( 'ReturnFlow: %1$s submitted%2$s.', 'returnflow-for-woocommerce' ), $label, $test );
		} elseif ( '' !== $previous ) {
			/* translators: 1: return request label, 2: previous status, 3: new status, 4: optional test marker */
			$note = sprintf( __( 'ReturnFlow: status of %1$s changed from "%2$s" to "%3$s"%4$s.', 'returnflow-for-woocommerce' ), $label, $previous, $status, $test );
		} else {
			/* translators: 1: return request label, 2: new status, 3: optional test marker */
			$note = sprintf( __( 'ReturnFlow: status of %1$s is now "%2$s"%3$s.', 'returnflow-for-woocommerce' ), $label, $status, $test );
		}

		$order->add_order_note( $note );
	}

	/**
	 * Finds the order for an order number.
	 *
	 * @param string $order_number Order number.
	 * @return WC_Order|null
	 */
	private function find_order( $order_number ) {
		if ( '' === $order_number || ! ctype_digit( $order_number ) ) {
			return null;
		}

		$order = wc_get_order( (int) $order_number );
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return null;
		}

		// Alleen een bestelling waarvan het ordernummer echt overeenkomt (kan afwijken bij nummer-plugins).
		if ( (string) $order->get_order_number() !== $order_number ) {
			return null;
		}

		return $order;
	}
}
