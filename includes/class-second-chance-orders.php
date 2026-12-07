<?php
/**
 * Second chance: orders, shipment feedback and cancellation.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Sends the second-chance lines of a paid order to ReturnFlow (POST /sales-orders, idempotent
 * on the order reference), processes shipments and cancels before shipment.
 *
 * Order meta (HPOS safe, only through the order object):
 * _returnflow_sales_status: queued, accepted, partially_shipped, shipped, cancelling, cancelled,
 * rejected or failed. _returnflow_sales_ref, _returnflow_sales_id, _returnflow_sc_tracking.
 */
class ReturnFlow_WC_Second_Chance_Orders {

	/**
	 * Statuses in which an order is not sent (again) automatically.
	 */
	const FINAL_STATUSES = array( 'queued', 'accepted', 'partially_shipped', 'shipped', 'cancelling', 'cancelled', 'rejected', 'failed' );

	/**
	 * The registered instance (used by the webhook handler).
	 *
	 * @var ReturnFlow_WC_Second_Chance_Orders|null
	 */
	private static $instance = null;

	/**
	 * Registers the hooks. Orders are handled even when the sync is switched off: items that
	 * were sold must still be shipped.
	 */
	public function __construct() {
		self::$instance = $this;
		add_action( 'woocommerce_order_status_processing', array( $this, 'on_paid' ), 10, 1 );
		add_action( 'woocommerce_order_status_completed', array( $this, 'on_paid' ), 10, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_cancelled' ), 10, 1 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_cancelled' ), 10, 1 );
		add_action( 'woocommerce_order_fully_refunded', array( $this, 'on_cancelled' ), 10, 1 );
		add_action( 'woocommerce_order_partially_refunded', array( $this, 'on_partially_refunded' ), 10, 1 );
		add_action( ReturnFlow_WC_Second_Chance::HOOK_SEND, array( $this, 'send_order' ), 10, 2 );
		add_action( ReturnFlow_WC_Second_Chance::HOOK_CANCEL, array( $this, 'cancel_order' ), 10, 2 );
		add_action( ReturnFlow_WC_Second_Chance::HOOK_POLL, array( $this, 'poll' ) );
		add_action( 'action_scheduler_init', array( $this, 'maybe_restart_poll' ) );
		add_filter( 'woocommerce_order_actions', array( $this, 'add_order_action' ) );
		add_action( 'woocommerce_order_action_returnflow_send_second_chance', array( $this, 'handle_order_action' ) );
	}

	/**
	 * Orders with a given value of an order meta key. Uses meta_key and meta_value: WooCommerce
	 * ignores meta_query for orders that are stored as posts (classic storage), which would
	 * return the newest order of the shop whatever was asked.
	 *
	 * @param string $key      Meta key.
	 * @param string $value    Meta value.
	 * @param int    $limit    Maximum number of orders.
	 * @param string $order    ASC or DESC (by modification date).
	 * @param string $return   objects or ids.
	 * @return array
	 */
	private static function orders_with_meta( $key, $value, $limit = 10, $order = 'ASC', $return = 'objects' ) {
		$found = wc_get_orders(
			array(
				'limit'      => max( 1, (int) $limit ),
				'orderby'    => 'modified',
				'order'      => $order,
				'return'     => $return,
				'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		if ( 'ids' === $return ) {
			return is_array( $found ) ? $found : array();
		}
		$orders = array();
		foreach ( (array) $found as $candidate ) {
			// Never trust the query alone: the order must really carry this value.
			if ( is_a( $candidate, 'WC_Order' ) && (string) $candidate->get_meta( $key ) === (string) $value ) {
				$orders[] = $candidate;
			}
		}
		return $orders;
	}

	/**
	 * Orders with one of the given second-chance statuses.
	 *
	 * @param string[] $statuses Statuses.
	 * @param int      $limit    Maximum number of orders.
	 * @param string   $return   objects or ids.
	 * @return array
	 */
	private static function orders_with_status( $statuses, $limit = 25, $return = 'objects' ) {
		$all = array();
		foreach ( $statuses as $status ) {
			foreach ( self::orders_with_meta( '_returnflow_sales_status', $status, $limit, 'ASC', $return ) as $found ) {
				$all[] = $found;
			}
		}
		if ( 'objects' === $return ) {
			usort(
				$all,
				function ( $a, $b ) {
					return (int) $a->get_meta( '_returnflow_sc_polled' ) <=> (int) $b->get_meta( '_returnflow_sc_polled' );
				}
			);
		}
		return array_slice( $all, 0, max( 1, (int) $limit ) );
	}

	/**
	 * Second-chance lines of an order, grouped per EAN and grade.
	 *
	 * @param WC_Order $order Order.
	 * @return array List of ean, grade, sku, name, quantity and total (gross, as paid).
	 */
	private function second_chance_lines( $order ) {
		$lines = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				continue;
			}
			$product = $item->get_product();
			if ( ! ReturnFlow_WC_Second_Chance::is_managed( $product ) ) {
				continue;
			}
			$ean   = ReturnFlow_WC_Second_Chance::clean_ean( $product->get_meta( '_returnflow_ean' ) );
			$grade = strtoupper( (string) $product->get_meta( '_returnflow_grade' ) );
			if ( '' === $ean || '' === $grade ) {
				continue;
			}
			$key = $ean . '|' . $grade;
			if ( ! isset( $lines[ $key ] ) ) {
				$lines[ $key ] = array(
					'ean'      => $ean,
					'grade'    => $grade,
					'sku'      => ReturnFlow_WC_Second_Chance::sku( $ean, $grade ),
					'name'     => $item->get_name(),
					'quantity' => 0,
					'total'    => 0.0,
				);
			}
			$lines[ $key ]['quantity'] += max( 1, (int) $item->get_quantity() );
			// Price per unit including VAT, as the customer paid it (after discounts).
			$lines[ $key ]['total'] += (float) $item->get_total() + (float) $item->get_total_tax();
		}
		return array_values( $lines );
	}

	/**
	 * Whether every product line of the order is a second-chance line.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	private function only_second_chance( $order ) {
		$all = 0;
		$own = 0;
		foreach ( $order->get_items() as $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) ) {
				continue;
			}
			++$all;
			if ( ReturnFlow_WC_Second_Chance::is_managed( $item->get_product() ) ) {
				++$own;
			}
		}
		return $all > 0 && $all === $own;
	}

	/**
	 * Reference that identifies the order at ReturnFlow: the shop's order number, limited to the
	 * characters the API accepts (letters, digits and . _ -), at most 64 characters.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function order_ref( $order ) {
		$ref = preg_replace( '/[^A-Za-z0-9._-]/', '-', (string) $order->get_order_number() );
		$ref = substr( (string) apply_filters( 'returnflow_second_chance_order_ref', $ref, $order ), 0, 64 );
		return '' !== $ref ? $ref : (string) $order->get_id();
	}

	/**
	 * Order paid (processing or completed): queue the second-chance lines. Never blocks checkout:
	 * the call to ReturnFlow runs in Action Scheduler.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_paid( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		if ( in_array( (string) $order->get_meta( '_returnflow_sales_status' ), self::FINAL_STATUSES, true ) ) {
			return;
		}
		$lines = $this->second_chance_lines( $order );
		if ( empty( $lines ) ) {
			return;
		}
		$api = new ReturnFlow_WC_Api_Client();
		if ( ! $api->has_key() ) {
			$order->add_order_note( __( 'ReturnFlow: this order has second-chance items but no API key is set, so it was not sent.', 'returnflow-for-woocommerce' ) );
			return;
		}

		$pending = array();
		foreach ( $lines as $line ) {
			$pending[ $line['sku'] ] = $line['quantity'];
		}
		ReturnFlow_WC_Second_Chance::add_pending( $order->get_id(), $pending );
		$order->update_meta_data( '_returnflow_sales_status', 'queued' );
		$order->save();
		ReturnFlow_WC_Second_Chance::schedule_single( ReturnFlow_WC_Second_Chance::HOOK_SEND, array( $order->get_id(), 1 ) );
		ReturnFlow_WC_Second_Chance::ensure_poll();
	}

	/**
	 * Delays (seconds) between attempts.
	 *
	 * @return int[]
	 */
	private function retry_delays() {
		$delays = apply_filters( 'returnflow_second_chance_retry_delays', array( 60, 300, 900, 3600, 21600, 86400 ) );
		return is_array( $delays ) ? array_values( array_map( 'intval', $delays ) ) : array( 60, 300, 900 );
	}

	/**
	 * Splits a street line into street and house number (Dutch style: "Hoofdstraat 12 bis").
	 *
	 * @param string $line Address line.
	 * @return array Street and house number (house number can be empty).
	 */
	private function split_address( $line ) {
		$line = trim( (string) $line );
		if ( preg_match( '/^(.+?)[\s,]+(\d+\s?[A-Za-z0-9\-\/]{0,6})$/u', $line, $m ) ) {
			return array( trim( $m[1] ), trim( $m[2] ) );
		}
		return array( $line, '' );
	}

	/**
	 * Builds the POST /sales-orders body.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $lines Second-chance lines.
	 * @return array
	 */
	private function build_payload( $order, $lines ) {
		$items = array();
		foreach ( $lines as $line ) {
			$items[] = array(
				'ean'         => $line['ean'],
				'grade_bucket' => $line['grade'],
				'quantity'    => min( 50, max( 1, (int) $line['quantity'] ) ),
				'unit_price'  => max( 0, round( $line['total'] / max( 1, (int) $line['quantity'] ), 2 ) ),
			);
		}

		// The shipping address; an order without one (no shipping) falls back to the billing address.
		$has_shipping = '' !== trim( (string) $order->get_shipping_address_1() );
		$prefix       = $has_shipping ? 'shipping' : 'billing';
		$first        = (string) $order->{'get_' . $prefix . '_first_name'}();
		$last         = (string) $order->{'get_' . $prefix . '_last_name'}();
		$street       = (string) $order->{'get_' . $prefix . '_address_1'}();
		$street2      = (string) $order->{'get_' . $prefix . '_address_2'}();
		list( $address, $number ) = $this->split_address( $street );
		if ( '' !== trim( $street2 ) ) {
			$number = trim( $number . ' ' . $street2 );
		}
		$phone = $has_shipping && method_exists( $order, 'get_shipping_phone' ) ? (string) $order->get_shipping_phone() : '';
		if ( '' === $phone ) {
			$phone = (string) $order->get_billing_phone();
		}

		$buyer = array(
			'name'         => trim( $first . ' ' . $last ),
			'company'      => (string) $order->{'get_' . $prefix . '_company'}(),
			'email'        => (string) $order->get_billing_email(),
			'phone'        => $phone,
			'address'      => $address,
			'house_number' => $number,
			'postal_code'  => (string) $order->{'get_' . $prefix . '_postcode'}(),
			'city'         => (string) $order->{'get_' . $prefix . '_city'}(),
			'country_code' => (string) $order->{'get_' . $prefix . '_country'}(),
		);

		return array(
			'order_ref' => $this->order_ref( $order ),
			'items'     => $items,
			'buyer'     => $buyer,
			'reference' => substr( (string) $order->get_order_number(), 0, 60 ),
		);
	}

	/**
	 * Action Scheduler callback: sends the order.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  Attempt number, starting at 1.
	 */
	public function send_order( $order_id, $attempt = 1 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'queued' !== (string) $order->get_meta( '_returnflow_sales_status' ) ) {
			return;
		}
		$attempt = max( 1, (int) $attempt );
		$lines   = $this->second_chance_lines( $order );
		if ( empty( $lines ) ) {
			ReturnFlow_WC_Second_Chance::remove_pending( $order->get_id() );
			$order->delete_meta_data( '_returnflow_sales_status' );
			$order->save();
			return;
		}

		$payload = $this->build_payload( $order, $lines );
		$api     = new ReturnFlow_WC_Api_Client();
		$result  = $api->request( 'POST /sales-orders', $payload );
		$http    = isset( $result['http_status'] ) ? (int) $result['http_status'] : 0;

		if ( ! empty( $result['success'] ) ) {
			$data = isset( $result['data'] ) && is_array( $result['data'] ) ? $result['data'] : array();
			$ref  = ! empty( $data['order_ref'] ) ? sanitize_text_field( (string) $data['order_ref'] ) : $payload['order_ref'];
			$order->update_meta_data( '_returnflow_sales_ref', $ref );
			if ( ! empty( $data['id'] ) ) {
				$order->update_meta_data( '_returnflow_sales_id', sanitize_text_field( (string) $data['id'] ) );
			}
			$order->update_meta_data( '_returnflow_sales_status', 'accepted' );
			$order->save();
			foreach ( $lines as $line ) {
				ReturnFlow_WC_Second_Chance::hold_sku( $line['sku'] );
			}
			ReturnFlow_WC_Second_Chance::remove_pending( $order->get_id() );
			/* translators: %s: ReturnFlow order reference */
			$order->add_order_note( sprintf( __( 'ReturnFlow: second-chance items sent as sales order %s. ReturnFlow ships them from its warehouse.', 'returnflow-for-woocommerce' ), $ref ) );
			ReturnFlow_WC_Second_Chance::ensure_poll();
			return;
		}

		$error = isset( $result['error'] ) && is_string( $result['error'] ) ? $result['error'] : __( 'unknown error', 'returnflow-for-woocommerce' );
		ReturnFlow_WC_Second_Chance::log( 'error', 'Sales order for order ' . $order->get_id() . ' failed (HTTP ' . $http . ', attempt ' . $attempt . '): ' . $error );

		if ( 409 === $http ) {
			$this->reject( $order, $lines, $result );
			return;
		}
		if ( in_array( $http, array( 400, 401, 403, 404, 422 ), true ) ) {
			$this->give_up( $order, $error );
			return;
		}

		// Network error, rate limit or server error: try again later. A time-out can mean that
		// ReturnFlow did create the order but the answer got lost, so remember that an attempt was made.
		$order->update_meta_data( '_returnflow_sc_attempted', '1' );
		$order->save();
		$delays = $this->retry_delays();
		if ( $attempt <= count( $delays ) ) {
			$delay = $delays[ $attempt - 1 ];
			if ( 429 === $http && ! empty( $result['retry_after'] ) ) {
				$delay = max( $delay, (int) $result['retry_after'] );
			}
			if ( 1 === $attempt ) {
				/* translators: %s: error message */
				$order->add_order_note( sprintf( __( 'ReturnFlow: sending the second-chance items failed (%s). The plugin tries again automatically.', 'returnflow-for-woocommerce' ), $error ) );
			}
			ReturnFlow_WC_Second_Chance::schedule_single( ReturnFlow_WC_Second_Chance::HOOK_SEND, array( $order->get_id(), $attempt + 1 ), $delay );
			return;
		}
		$this->give_up( $order, $error );
	}

	/**
	 * Mails the shop administrator when an order needs a decision (a note alone is easily missed).
	 * Switch off with the filter returnflow_second_chance_notify_admin.
	 *
	 * @param WC_Order $order   Order.
	 * @param string   $message What happened.
	 */
	private function notify_admin( $order, $message ) {
		if ( ! apply_filters( 'returnflow_second_chance_notify_admin', true, $order ) ) {
			return;
		}
		$to = (string) apply_filters( 'returnflow_second_chance_admin_email', get_option( 'admin_email' ), $order );
		if ( '' === $to ) {
			return;
		}
		/* translators: %s: order number */
		$subject = sprintf( __( 'ReturnFlow: action needed for order %s', 'returnflow-for-woocommerce' ), $order->get_order_number() );
		/* translators: %s: link to the order */
		$body = $message . "\n\n" . sprintf( __( 'Order: %s', 'returnflow-for-woocommerce' ), $order->get_edit_order_url() );
		wp_mail( $to, wp_specialchars_decode( $subject ), wp_specialchars_decode( $body ) );
	}

	/**
	 * Permanent failure: note, log, stop.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $error Error message.
	 */
	private function give_up( $order, $error ) {
		$order->update_meta_data( '_returnflow_sales_status', 'failed' );
		$order->save();
		ReturnFlow_WC_Second_Chance::remove_pending( $order->get_id() );
		/* translators: %s: error message */
		$note = sprintf( __( 'ReturnFlow: the second-chance items could not be sent (%s). Check the settings and use the order action "Send second-chance items to ReturnFlow" to try again.', 'returnflow-for-woocommerce' ), $error );
		$order->add_order_note( $note );
		$this->notify_admin( $order, $note );
	}

	/**
	 * ReturnFlow rejected a line because the item is no longer available (HTTP 409): plain
	 * order note, that variation goes to stock 0 and nothing is sent automatically.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $lines  Lines that were sent (the index matches the line number of the API).
	 * @param array    $result API result.
	 */
	private function reject( $order, $lines, $result ) {
		$index = isset( $result['line'] ) ? (int) $result['line'] - 1 : -1;
		$line  = isset( $lines[ $index ] ) ? $lines[ $index ] : null;
		if ( ! $line && ! empty( $result['ean'] ) && ! empty( $result['grade_bucket'] ) ) {
			foreach ( $lines as $candidate ) {
				if ( $candidate['ean'] === (string) $result['ean'] && $candidate['grade'] === (string) $result['grade_bucket'] ) {
					$line = $candidate;
				}
			}
		}

		$left = isset( $result['available'] ) ? (int) $result['available'] : 0;
		if ( $line ) {
			$variation_id = wc_get_product_id_by_sku( $line['sku'] );
			$variation    = $variation_id ? wc_get_product( $variation_id ) : null;
			if ( ReturnFlow_WC_Second_Chance::is_managed( $variation ) ) {
				if ( ! $variation->get_manage_stock() ) {
					$variation->set_manage_stock( true );
					$variation->save();
				}
				wc_update_product_stock( $variation, 0, 'set' );
				ReturnFlow_WC_Second_Chance::hold_sku( $line['sku'] );
				ReturnFlow_WC_Second_Chance::clear_summary_cache( (int) $variation->get_parent_id() );
			}
			/* translators: 1: product name, 2: number of items ReturnFlow still has */
			$note = sprintf( __( 'ReturnFlow could not deliver "%1$s": the item was sold elsewhere or is no longer available (ReturnFlow has %2$d left). The second-chance items of this order were not sent and the stock of this item is now 0. Contact the customer or refund this item.', 'returnflow-for-woocommerce' ), $line['name'], $left );
		} else {
			$note = __( 'ReturnFlow could not deliver one of the second-chance items: it was sold elsewhere or is no longer available. The second-chance items of this order were not sent. Contact the customer or refund this item.', 'returnflow-for-woocommerce' );
		}

		$order->update_meta_data( '_returnflow_sales_status', 'rejected' );
		$order->save();
		ReturnFlow_WC_Second_Chance::remove_pending( $order->get_id() );
		$order->add_order_note( $note );
		$this->notify_admin( $order, $note );
		do_action( 'returnflow_second_chance_line_rejected', $order, $result );
	}

	/**
	 * Order cancelled or fully refunded: cancel the sales order at ReturnFlow while nothing has shipped.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_cancelled( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$status = (string) $order->get_meta( '_returnflow_sales_status' );
		if ( 'queued' === $status || 'failed' === $status ) {
			if ( '1' === (string) $order->get_meta( '_returnflow_sc_attempted' ) ) {
				// An earlier attempt (for example one that timed out) may have reached ReturnFlow:
				// cancel the sales order there as well. ReturnFlow answers 404 when it never got it.
				$order->update_meta_data( '_returnflow_sales_ref', $this->order_ref( $order ) );
				$order->update_meta_data( '_returnflow_sales_status', 'cancelling' );
				$order->save();
				ReturnFlow_WC_Second_Chance::remove_pending( $order->get_id() );
				ReturnFlow_WC_Second_Chance::schedule_single( ReturnFlow_WC_Second_Chance::HOOK_CANCEL, array( $order->get_id(), 1 ) );
				return;
			}
			$order->update_meta_data( '_returnflow_sales_status', 'cancelled' );
			$order->save();
			ReturnFlow_WC_Second_Chance::remove_pending( $order->get_id() );
			$order->add_order_note( __( 'ReturnFlow: the order was cancelled before the second-chance items were sent. Nothing was sent to ReturnFlow.', 'returnflow-for-woocommerce' ) );
			return;
		}
		if ( 'shipped' === $status ) {
			$order->add_order_note( __( 'ReturnFlow: the second-chance items have already shipped, so the sales order cannot be cancelled.', 'returnflow-for-woocommerce' ) );
			return;
		}
		if ( ! in_array( $status, array( 'accepted', 'partially_shipped' ), true ) ) {
			return;
		}
		$order->update_meta_data( '_returnflow_sales_status', 'cancelling' );
		$order->save();
		ReturnFlow_WC_Second_Chance::schedule_single( ReturnFlow_WC_Second_Chance::HOOK_CANCEL, array( $order->get_id(), 1 ) );
	}

	/**
	 * Order partially refunded. When every second-chance item of the order has been refunded
	 * the sales order is cancelled as well (it can only be cancelled as a whole). When only
	 * some of the items were refunded, ReturnFlow still ships all of them: that gets a note.
	 *
	 * @param int $order_id Order id.
	 */
	public function on_partially_refunded( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$status = (string) $order->get_meta( '_returnflow_sales_status' );
		if ( ! in_array( $status, array( 'queued', 'accepted', 'partially_shipped' ), true ) ) {
			return;
		}
		$total    = 0;
		$refunded = 0;
		foreach ( $order->get_items() as $item_id => $item ) {
			if ( ! is_a( $item, 'WC_Order_Item_Product' ) || ! ReturnFlow_WC_Second_Chance::is_managed( $item->get_product() ) ) {
				continue;
			}
			$quantity  = max( 1, (int) $item->get_quantity() );
			$total    += $quantity;
			$refunded += min( $quantity, absint( $order->get_qty_refunded_for_item( $item_id ) ) );
		}
		if ( $total < 1 || $refunded < 1 ) {
			return;
		}
		if ( $refunded >= $total ) {
			$this->on_cancelled( $order_id );
			return;
		}
		if ( (int) $order->get_meta( '_returnflow_sc_partial_noted' ) === $refunded ) {
			return;
		}
		$order->update_meta_data( '_returnflow_sc_partial_noted', $refunded );
		$order->save();
		$order->add_order_note( __( 'ReturnFlow: only some of the second-chance items of this order were refunded. ReturnFlow can only cancel a sales order as a whole, so it still ships all of them. Ask the customer to return the refunded items, or cancel the whole order.', 'returnflow-for-woocommerce' ) );
	}

	/**
	 * Action Scheduler callback: POST /sales-orders/:ref/cancel.
	 *
	 * @param int $order_id Order id.
	 * @param int $attempt  Attempt number.
	 */
	public function cancel_order( $order_id, $attempt = 1 ) {
		$order = wc_get_order( $order_id );
		if ( ! $order || 'cancelling' !== (string) $order->get_meta( '_returnflow_sales_status' ) ) {
			return;
		}
		$ref = (string) $order->get_meta( '_returnflow_sales_ref' );
		if ( '' === $ref ) {
			return;
		}
		$attempt = max( 1, (int) $attempt );
		$api     = new ReturnFlow_WC_Api_Client();
		$result  = $api->request( 'POST /sales-orders/' . $ref . '/cancel' );
		$http    = isset( $result['http_status'] ) ? (int) $result['http_status'] : 0;

		if ( ! empty( $result['success'] ) ) {
			$order->update_meta_data( '_returnflow_sales_status', 'cancelled' );
			$order->save();
			/* translators: %s: ReturnFlow order reference */
			$order->add_order_note( sprintf( __( 'ReturnFlow: sales order %s was cancelled. The items are back in ReturnFlow stock.', 'returnflow-for-woocommerce' ), $ref ) );
			return;
		}

		$error = isset( $result['error'] ) && is_string( $result['error'] ) ? $result['error'] : __( 'unknown error', 'returnflow-for-woocommerce' );
		ReturnFlow_WC_Second_Chance::log( 'error', 'Cancelling sales order ' . $ref . ' failed (HTTP ' . $http . ', attempt ' . $attempt . '): ' . $error );

		if ( 404 === $http ) {
			// ReturnFlow never received the order (for example an earlier attempt really failed).
			$order->update_meta_data( '_returnflow_sales_status', 'cancelled' );
			$order->save();
			$order->add_order_note( __( 'ReturnFlow: there is no sales order at ReturnFlow for this order, so nothing had to be cancelled.', 'returnflow-for-woocommerce' ) );
			return;
		}
		if ( 409 === $http ) {
			$order->update_meta_data( '_returnflow_sales_status', 'accepted' );
			$order->save();
			/* translators: %s: error message */
			$order->add_order_note( sprintf( __( 'ReturnFlow: the sales order could not be cancelled because it is already being packed or has shipped (%s). Handle it as a normal return.', 'returnflow-for-woocommerce' ), $error ) );
			ReturnFlow_WC_Second_Chance::ensure_poll();
			return;
		}
		$delays = $this->retry_delays();
		if ( ! in_array( $http, array( 400, 401, 403, 404, 422 ), true ) && $attempt <= count( $delays ) ) {
			ReturnFlow_WC_Second_Chance::schedule_single( ReturnFlow_WC_Second_Chance::HOOK_CANCEL, array( $order->get_id(), $attempt + 1 ), $delays[ $attempt - 1 ] );
			return;
		}
		// The sales order still stands at ReturnFlow: keep it open, so the poll still follows it.
		$order->update_meta_data( '_returnflow_sales_status', 'accepted' );
		$order->save();
		ReturnFlow_WC_Second_Chance::ensure_poll();
		/* translators: %s: error message */
		$note = sprintf( __( 'ReturnFlow: cancelling the sales order failed (%s). Cancel it yourself in ReturnFlow if it has not shipped.', 'returnflow-for-woocommerce' ), $error );
		$order->add_order_note( $note );
		$this->notify_admin( $order, $note );
	}

	/**
	 * Finds the order that belongs to a ReturnFlow order reference.
	 *
	 * @param string $ref Order reference.
	 * @return WC_Order|null
	 */
	private static function find_order_by_ref( $ref ) {
		if ( '' === $ref ) {
			return null;
		}
		$orders = self::orders_with_meta( '_returnflow_sales_ref', $ref, 1 );
		return ! empty( $orders ) ? $orders[0] : null;
	}

	/**
	 * Webhook events sales_order.shipped and sales_order.cancelled (called by the webhook handler).
	 *
	 * @param string $event Event name.
	 * @param array  $data  Event data.
	 */
	public static function handle_webhook( $event, $data ) {
		$ref   = isset( $data['order_ref'] ) ? sanitize_text_field( (string) $data['order_ref'] ) : '';
		$order = self::find_order_by_ref( $ref );
		if ( ! $order ) {
			return;
		}
		if ( 'sales_order.cancelled' === $event ) {
			$data['status'] = 'cancelled';
		}
		if ( self::$instance ) {
			self::$instance->apply_sales_order( $order, $data );
		}
	}

	/**
	 * Applies the state of a sales order (webhook data or GET /sales-orders/:ref): tracking notes,
	 * status and, for an order with only second-chance lines, completing the order.
	 *
	 * @param WC_Order $order Order.
	 * @param array    $data  Sales order data with status and shipments.
	 */
	private function apply_sales_order( $order, $data ) {
		$status    = isset( $data['status'] ) ? sanitize_key( (string) $data['status'] ) : '';
		$shipments = isset( $data['shipments'] ) && is_array( $data['shipments'] ) ? $data['shipments'] : array();
		$known     = $order->get_meta( '_returnflow_sc_tracking' );
		$known     = is_array( $known ) ? $known : array();

		foreach ( $shipments as $shipment ) {
			if ( ! is_array( $shipment ) || empty( $shipment['tracking_number'] ) ) {
				continue;
			}
			$number = sanitize_text_field( (string) $shipment['tracking_number'] );
			if ( isset( $known[ $number ] ) ) {
				continue;
			}
			$carrier = isset( $shipment['carrier'] ) ? sanitize_text_field( (string) $shipment['carrier'] ) : '';
			$url     = isset( $shipment['tracking_url'] ) ? esc_url_raw( (string) $shipment['tracking_url'], array( 'http', 'https' ) ) : '';

			$known[ $number ] = array(
				'carrier' => $carrier,
				'number'  => $number,
				'url'     => $url,
			);
			$link = '';
			if ( '' !== $url ) {
				// Order notes are shown through wp_kses_post, so a plain escaped link works (http and https only).
				$link = '<a href="' . esc_url( $url, array( 'http', 'https' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $url ) . '</a>';
			}

			// Private note for the shop.
			/* translators: 1: carrier, 2: tracking number */
			$note = sprintf( __( 'ReturnFlow shipped second-chance items. Carrier: %1$s. Tracking number: %2$s.', 'returnflow-for-woocommerce' ), esc_html( '' !== $carrier ? $carrier : '-' ), esc_html( $number ) );
			if ( '' !== $link ) {
				/* translators: %s: tracking link */
				$note .= ' ' . sprintf( __( 'Tracking link: %s', 'returnflow-for-woocommerce' ), $link );
			}
			$order->add_order_note( $note );

			// Note for the customer: WooCommerce mails it (Customer note email) and shows it with the order.
			if ( apply_filters( 'returnflow_second_chance_notify_customer', true, $order, $shipment ) ) {
				/* translators: 1: carrier, 2: tracking number */
				$for_customer = sprintf( __( 'Your second-chance items have been shipped. Carrier: %1$s. Tracking number: %2$s.', 'returnflow-for-woocommerce' ), esc_html( '' !== $carrier ? $carrier : '-' ), esc_html( $number ) );
				if ( '' !== $link ) {
					/* translators: %s: tracking link */
					$for_customer .= ' ' . sprintf( __( 'Track your parcel: %s', 'returnflow-for-woocommerce' ), $link );
				}
				$order->add_order_note( $for_customer, 1 );
			}
		}
		$order->update_meta_data( '_returnflow_sc_tracking', $known );

		$current = (string) $order->get_meta( '_returnflow_sales_status' );
		if ( 'cancelled' === $status && 'cancelled' !== $current ) {
			$order->update_meta_data( '_returnflow_sales_status', 'cancelled' );
			if ( in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
				$order->add_order_note( __( 'ReturnFlow reports that the sales order was cancelled.', 'returnflow-for-woocommerce' ) );
			} else {
				// Cancelled on the ReturnFlow side while the customer's order is still open and paid.
				$note = __( 'ReturnFlow cancelled the sales order, so the second-chance items of this order will not be shipped. The order itself is still open: contact the customer or refund the second-chance items.', 'returnflow-for-woocommerce' );
				$order->add_order_note( $note );
				$order->save();
				$this->notify_admin( $order, $note );
				do_action( 'returnflow_second_chance_order_cancelled_by_returnflow', $order, $data );
			}
		} elseif ( 'partially_shipped' === $status ) {
			$order->update_meta_data( '_returnflow_sales_status', 'partially_shipped' );
		} elseif ( 'shipped' === $status ) {
			$order->update_meta_data( '_returnflow_sales_status', 'shipped' );
		}
		$order->update_meta_data( '_returnflow_sc_polled', time() );
		$order->save();

		// Only complete an order that is still open: never bring a cancelled or refunded order back to life.
		if ( 'shipped' === $status && $this->only_second_chance( $order ) && in_array( $order->get_status(), array( 'processing', 'on-hold' ), true ) ) {
			$order->update_status( 'completed', __( 'ReturnFlow shipped all items of this order.', 'returnflow-for-woocommerce' ) );
		}
	}

	/**
	 * Safety net behind the webhook: asks ReturnFlow for open sales orders (max 25 per run,
	 * the least recently checked first) and plans itself again while orders are open.
	 */
	public function poll() {
		$api = new ReturnFlow_WC_Api_Client();
		if ( ! $api->has_key() ) {
			return;
		}
		$orders = self::orders_with_status( array( 'accepted', 'partially_shipped' ), 25 );
		foreach ( $orders as $order ) {
			$ref = (string) $order->get_meta( '_returnflow_sales_ref' );
			if ( '' === $ref ) {
				continue;
			}
			$result = $api->request( 'GET /sales-orders/' . $ref );
			$http   = isset( $result['http_status'] ) ? (int) $result['http_status'] : 0;
			if ( 429 === $http ) {
				break;
			}
			if ( empty( $result['success'] ) || empty( $result['data'] ) || ! is_array( $result['data'] ) ) {
				ReturnFlow_WC_Second_Chance::log( 'warning', 'Polling sales order ' . $ref . ' failed (HTTP ' . $http . ').' );
				$order->update_meta_data( '_returnflow_sc_polled', time() );
				$order->save();
				continue;
			}
			$this->apply_sales_order( $order, $result['data'] );
		}

		$this->requeue_stuck();
		if ( ! empty( $orders ) || $this->has_orders_with_status( array( 'queued' ) ) ) {
			ReturnFlow_WC_Second_Chance::ensure_poll();
		}
	}

	/**
	 * Whether there is an order with one of these statuses.
	 *
	 * @param string[] $statuses Statuses.
	 * @return bool
	 */
	private function has_orders_with_status( $statuses ) {
		$ids = self::orders_with_status( $statuses, 1, 'ids' );
		return ! empty( $ids );
	}

	/**
	 * Orders that stayed queued for over an hour (for example after the plugin was deactivated
	 * and activated again) are queued again.
	 */
	private function requeue_stuck() {
		$orders = self::orders_with_status( array( 'queued' ), 10 );
		foreach ( $orders as $order ) {
			$modified = $order->get_date_modified();
			if ( $modified && $modified->getTimestamp() < time() - HOUR_IN_SECONDS ) {
				ReturnFlow_WC_Second_Chance::schedule_single( ReturnFlow_WC_Second_Chance::HOOK_SEND, array( $order->get_id(), 1 ) );
				$order->update_meta_data( '_returnflow_sc_polled', time() );
				$order->save();
			}
		}
	}

	/**
	 * Restarts the poll chain in the admin when orders are still open (after reactivation).
	 */
	public function maybe_restart_poll() {
		if ( is_admin() && $this->has_orders_with_status( array( 'queued', 'accepted', 'partially_shipped' ) ) ) {
			ReturnFlow_WC_Second_Chance::ensure_poll();
		}
	}

	/**
	 * Adds the order action to send the second-chance items again (WooCommerce checks the
	 * nonce and the capability of order actions).
	 *
	 * @param array $actions Order actions.
	 * @return array
	 */
	public function add_order_action( $actions ) {
		$actions['returnflow_send_second_chance'] = __( 'Send second-chance items to ReturnFlow', 'returnflow-for-woocommerce' );
		return $actions;
	}

	/**
	 * Order action: reset a failed or rejected order and send it again.
	 *
	 * @param WC_Order $order Order.
	 */
	public function handle_order_action( $order ) {
		if ( ! current_user_can( 'edit_shop_orders' ) || ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$status = (string) $order->get_meta( '_returnflow_sales_status' );
		if ( in_array( $status, array( 'accepted', 'partially_shipped', 'shipped', 'cancelling', 'cancelled' ), true ) ) {
			$order->add_order_note( __( 'ReturnFlow: this order was already sent or cancelled, nothing was sent again.', 'returnflow-for-woocommerce' ) );
			return;
		}
		if ( empty( $this->second_chance_lines( $order ) ) ) {
			$order->add_order_note( __( 'ReturnFlow: this order has no second-chance items.', 'returnflow-for-woocommerce' ) );
			return;
		}
		$order->delete_meta_data( '_returnflow_sales_status' );
		$order->save();
		$this->on_paid( $order->get_id() );
	}
}
