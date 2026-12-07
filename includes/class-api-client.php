<?php
/**
 * Thin client for the ReturnFlow customer API.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dunne client voor de ReturnFlow klant-API (RPC-stijl: POST op de basis-URL met
 * {"endpoint": "GET /me", "params": {}}). Antwoorden hebben de vorm
 * {"success": true, "data": ...} of {"success": false, "error": "..."}.
 */
class ReturnFlow_WC_Api_Client {

	/**
	 * API key.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * API base URL.
	 *
	 * @var string
	 */
	private $api_url;

	/**
	 * Reads the key and URL from the options.
	 */
	public function __construct() {
		$this->api_key = trim( (string) get_option( 'returnflow_api_key', '' ) );
		$this->api_url = get_option( 'returnflow_api_url', RETURNFLOW_DEFAULT_API_URL );
	}

	/**
	 * Whether an API key has been entered.
	 *
	 * @return bool
	 */
	public function has_key() {
		return '' !== $this->api_key;
	}

	/**
	 * Calls one API endpoint.
	 *
	 * @param string $endpoint Endpoint such as "GET /me".
	 * @param array  $params   Parameters.
	 * @return array Decoded response with success and data or error.
	 */
	public function request( $endpoint, $params = array() ) {
		if ( ! $this->has_key() ) {
			return array(
				'success' => false,
				'error'   => __( 'No API key set', 'returnflow-for-woocommerce' ),
			);
		}

		$response = wp_remote_post(
			$this->api_url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $this->api_key,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'endpoint' => $endpoint,
						'params'   => (object) $params,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'success'     => false,
				'error'       => $response->get_error_message(),
				'http_status' => 0,
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
			return array(
				'success'     => false,
				/* translators: %d: HTTP status code */
				'error'       => sprintf( __( 'Invalid API response (HTTP %d)', 'returnflow-for-woocommerce' ), $status ),
				'http_status' => $status,
			);
		}

		// The HTTP status and the Retry-After header help callers to decide whether to retry.
		$data['http_status'] = $status;
		$retry_after         = wp_remote_retrieve_header( $response, 'retry-after' );
		if ( '' !== (string) $retry_after ) {
			$data['retry_after'] = (int) $retry_after;
		}

		return $data;
	}

	/**
	 * GET /me: geen scope nodig, geeft klantnaam en de scopes van de sleutel.
	 *
	 * @return array
	 */
	public function get_me() {
		return $this->request( 'GET /me' );
	}
}
