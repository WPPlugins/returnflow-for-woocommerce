<?php
/**
 * Sends orders to ReturnFlow.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Order synchronisation (POST /orders).
 */
class ReturnFlow_WC_Order_Sync {

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'sync_order_by_id' ) );
		add_action( 'woocommerce_order_status_changed', array( $this, 'sync_order_status_change' ), 10, 1 );
		add_action( 'returnflow_sync_order', array( $this, 'sync_order_by_id' ) );
	}

	/**
	 * Status change: send the order again.
	 *
	 * @param int $order_id Order id.
	 */
	public function sync_order_status_change( $order_id ) {
		$this->sync_order_by_id( $order_id );
	}

	/**
	 * Sends one order to ReturnFlow.
	 *
	 * @param int $order_id Order id.
	 */
	public function sync_order_by_id( $order_id ) {
		if ( ! $order_id ) {
			return;
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}

		$api = new ReturnFlow_WC_Api_Client();
		if ( ! $api->has_key() ) {
			return;
		}
		$payload = $this->build_order_payload( $order );

		// Meerdere hooks (afrekenen, statuswijziging, de bestelpagina van de klant) vragen om
		// dezelfde order. Is de inhoud het laatste uur al goed doorgegeven, dan niet opnieuw sturen.
		$sent_key = 'returnflow_sent_' . md5( wp_json_encode( $payload ) );
		if ( get_transient( $sent_key ) ) {
			return;
		}

		$result = $api->request(
			'POST /orders',
			array(
				'source' => 'woocommerce',
				'order'  => $payload,
			)
		);

		if ( empty( $result['success'] ) ) {
			wc_get_logger()->error(
				'Order sync failed for order ' . $order_id . ': ' . wp_json_encode( $result ),
				array( 'source' => 'returnflow-for-woocommerce' )
			);
			return;
		}

		set_transient( $sent_key, 1, HOUR_IN_SECONDS );
	}

	/**
	 * Builds the order payload for the API.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private function build_order_payload( $order ) {
		$line_items = array();

		// De API accepteert maximaal 200 orderregels per order.
		$items = array_slice( array_values( $order->get_items() ), 0, 200 );

		foreach ( $items as $item ) {
			$product   = $item->get_product();
			$meta_data = array();

			if ( $product ) {
				$ean = $product->get_meta( '_ean' ) ? $product->get_meta( '_ean' ) : $product->get_meta( 'ean' );
				if ( $ean ) {
					$meta_data[] = array(
						'key'   => 'ean',
						'value' => $ean,
					);
				}
			}

			// De API verwacht quantity als geheel getal >= 1 en price als prijs PER STUK
			// (excl. btw, net als get_total). Dus: regeltotaal gedeeld door het aantal.
			$quantity   = max( 1, (int) $item->get_quantity() );
			$unit_price = max( 0, round( ( (float) $item->get_total() ) / $quantity, 4 ) );

			$line_items[] = array(
				'id'        => $item->get_id(),
				'name'      => $item->get_name(),
				'sku'       => $product ? $product->get_sku() : '',
				'quantity'  => $quantity,
				'price'     => $unit_price,
				'meta_data' => $meta_data,
			);
		}

		return array(
			'id'           => $order->get_id(),
			'number'       => $order->get_order_number(),
			'order_key'    => $order->get_order_key(),
			'status'       => $order->get_status(),
			'currency'     => $order->get_currency(),
			'total'        => $order->get_total(),
			'date_created' => $order->get_date_created() ? $order->get_date_created()->date( 'c' ) : null,
			'billing'      => array(
				'email'    => $order->get_billing_email(),
				'postcode' => $order->get_billing_postcode(),
				'country'  => $order->get_billing_country(),
			),
			'shipping'     => array(
				'postcode' => $order->get_shipping_postcode(),
				'country'  => $order->get_shipping_country(),
			),
			'line_items'   => $line_items,
		);
	}
}
