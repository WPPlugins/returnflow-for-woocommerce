<?php
/**
 * Shared helpers of the second-chance feature.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Constants and helpers: grades, SKUs, price conversion, product lookups, scheduling, logging.
 * Everything here reads local data only (no remote calls).
 */
class ReturnFlow_WC_Second_Chance {

	/**
	 * Grades that are sold as second chance (G5 is a defective grade and is not sold).
	 */
	const GRADES = array( 'G1', 'G2', 'G3', 'G4' );

	/**
	 * Action Scheduler group of all actions of the plugin.
	 */
	const GROUP = 'returnflow';

	const HOOK_SYNC     = 'returnflow_second_chance_sync';
	const HOOK_CONTINUE = 'returnflow_second_chance_sync_continue';
	const HOOK_SEND     = 'returnflow_second_chance_send_order';
	const HOOK_CANCEL   = 'returnflow_second_chance_cancel_order';
	const HOOK_POLL     = 'returnflow_second_chance_poll';

	/**
	 * Registers the product query variables used by the lookups below.
	 */
	public static function init() {
		add_filter( 'woocommerce_product_data_store_cpt_get_products_query', array( __CLASS__, 'filter_products_query' ), 10, 2 );
	}

	/**
	 * Lets wc_get_products() filter on the plugin's own meta keys.
	 *
	 * @param array $query      WP_Query arguments.
	 * @param array $query_vars wc_get_products() arguments.
	 * @return array
	 */
	public static function filter_products_query( $query, $query_vars ) {
		$map = array(
			'returnflow_ean'     => '_returnflow_ean',
			'returnflow_managed' => '_returnflow_managed',
			'returnflow_gtin'    => '_global_unique_id',
		);
		foreach ( $map as $var => $meta_key ) {
			if ( ! empty( $query_vars[ $var ] ) ) {
				$query['meta_query'][] = array(
					'key'   => $meta_key,
					'value' => esc_attr( (string) $query_vars[ $var ] ),
				);
			}
		}
		return $query;
	}

	/**
	 * Whether the second-chance feature is switched on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return '1' === get_option( 'returnflow_sc_enabled', '0' );
	}

	/**
	 * Grades that are sold, filterable.
	 *
	 * @return string[]
	 */
	public static function grades() {
		$grades = apply_filters( 'returnflow_second_chance_grades', self::GRADES );
		$grades = is_array( $grades ) ? $grades : self::GRADES;
		return array_values( array_intersect( self::GRADES, array_map( 'strval', $grades ) ) );
	}

	/**
	 * Display name of a grade (G1 New, G2 Like new, G3 Good, G4 Fair).
	 *
	 * @param string $grade Grade bucket such as G2.
	 * @return string
	 */
	public static function grade_label( $grade ) {
		switch ( $grade ) {
			case 'G1':
				return __( 'New', 'returnflow-for-woocommerce' );
			case 'G2':
				return __( 'Like new', 'returnflow-for-woocommerce' );
			case 'G3':
				return __( 'Good', 'returnflow-for-woocommerce' );
			case 'G4':
				return __( 'Fair', 'returnflow-for-woocommerce' );
		}
		return (string) $grade;
	}

	/**
	 * SKU of a second-chance variation.
	 *
	 * @param string $ean   EAN (digits).
	 * @param string $grade Grade bucket.
	 * @return string
	 */
	public static function sku( $ean, $grade ) {
		return 'RF-' . $ean . '-' . $grade;
	}

	/**
	 * Keeps digits only and accepts EAN/GTIN lengths 8 to 14.
	 *
	 * @param mixed $value Raw value.
	 * @return string Empty when it is not an EAN.
	 */
	public static function clean_ean( $value ) {
		$digits = preg_replace( '/\D/', '', (string) $value );
		$length = strlen( (string) $digits );
		return ( $length >= 8 && $length <= 14 ) ? (string) $digits : '';
	}

	/**
	 * Writes to the WooCommerce log (source returnflow-for-woocommerce).
	 *
	 * @param string $level   error, warning, info or debug.
	 * @param string $message Message.
	 */
	public static function log( $level, $message ) {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log( $level, $message, array( 'source' => 'returnflow-for-woocommerce' ) );
	}

	/**
	 * Whether a product (or variation) was created by this plugin.
	 *
	 * @param WC_Product|false|null $product Product.
	 * @return bool
	 */
	public static function is_managed( $product ) {
		return $product && is_a( $product, 'WC_Product' ) && 'yes' === $product->get_meta( '_returnflow_managed' );
	}

	/**
	 * Converts a ReturnFlow consumer price (VAT included, Dutch rate) to the price the shop
	 * has to store in the product, depending on the setting "prices entered with tax".
	 *
	 * 1. net = offer price / (1 + offer VAT rate); the offer VAT rate is 21 percent (filter
	 *    returnflow_second_chance_offer_vat_rate).
	 * 2. Shop prices include tax: net + tax of the product's tax class at the shop base location.
	 *    Standard rate 21 percent in the Netherlands gives the offer price back unchanged.
	 * 3. Shop prices exclude tax: the net price.
	 * 4. Taxes switched off in the shop, or product not taxable: the offer price as it is.
	 *
	 * @param float            $gross   Offer price including VAT.
	 * @param WC_Product|false $product Product that carries the tax class.
	 * @return float
	 */
	public static function convert_price( $gross, $product ) {
		$gross    = (float) $gross;
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;
		$taxable  = $product && 'taxable' === $product->get_tax_status();
		if ( ! wc_tax_enabled() || ! $taxable ) {
			return round( $gross, $decimals );
		}
		$offer_rate = (float) apply_filters( 'returnflow_second_chance_offer_vat_rate', 21.0 );
		$net        = $gross / ( 1 + max( 0.0, $offer_rate ) / 100 );
		if ( wc_prices_include_tax() ) {
			$rates = WC_Tax::get_base_tax_rates( $product->get_tax_class() );
			$net  += array_sum( WC_Tax::calc_exclusive_tax( $net, $rates ) );
		}
		return round( $net, $decimals );
	}

	/**
	 * Id of the second-chance parent product for an EAN.
	 *
	 * @param string $ean      EAN.
	 * @param array  $statuses Post statuses to look in.
	 * @return int 0 when there is none.
	 */
	public static function find_second_chance_id( $ean, $statuses = array( 'publish', 'draft', 'pending', 'private' ) ) {
		if ( '' === $ean ) {
			return 0;
		}
		$ids = wc_get_products(
			array(
				'limit'          => 1,
				'return'         => 'ids',
				'status'         => $statuses,
				'type'           => 'variable',
				'returnflow_ean' => $ean,
			)
		);
		return empty( $ids ) ? 0 : (int) $ids[0];
	}

	/**
	 * EAN of one of the shop's own products: GTIN field first, then meta keys or attributes
	 * the site told us about by filter, then a SKU that is an EAN.
	 *
	 * @param WC_Product $product Product.
	 * @return string Empty when unknown.
	 */
	public static function ean_of_product( $product ) {
		if ( ! $product || self::is_managed( $product ) ) {
			return '';
		}
		if ( method_exists( $product, 'get_global_unique_id' ) ) {
			$ean = self::clean_ean( $product->get_global_unique_id() );
			if ( '' !== $ean ) {
				return $ean;
			}
		}
		$meta_keys = apply_filters( 'returnflow_second_chance_ean_meta_keys', array( '_ean', 'ean' ) );
		foreach ( (array) $meta_keys as $key ) {
			$ean = self::clean_ean( $product->get_meta( (string) $key ) );
			if ( '' !== $ean ) {
				return $ean;
			}
		}
		$attributes = apply_filters( 'returnflow_second_chance_ean_attributes', array() );
		foreach ( (array) $attributes as $name ) {
			$ean = self::clean_ean( $product->get_attribute( (string) $name ) );
			if ( '' !== $ean ) {
				return $ean;
			}
		}
		return self::clean_ean( $product->get_sku() );
	}

	/**
	 * Id of the shop's own (new) product with an EAN: GTIN field, then filtered meta keys, then SKU.
	 *
	 * @param string $ean EAN.
	 * @return int 0 when there is none.
	 */
	public static function find_own_product_id( $ean ) {
		if ( '' === $ean ) {
			return 0;
		}
		if ( function_exists( 'wc_get_product_id_by_global_unique_id' ) ) {
			$id = (int) wc_get_product_id_by_global_unique_id( $ean );
			if ( $id && ! self::is_managed( wc_get_product( $id ) ) ) {
				return $id;
			}
		}
		$ids = wc_get_products(
			array(
				'limit'          => 1,
				'return'         => 'ids',
				'status'         => 'publish',
				'returnflow_gtin' => $ean,
			)
		);
		if ( ! empty( $ids ) && ! self::is_managed( wc_get_product( $ids[0] ) ) ) {
			return (int) $ids[0];
		}
		foreach ( (array) apply_filters( 'returnflow_second_chance_ean_meta_keys', array( '_ean', 'ean' ) ) as $key ) {
			$found = get_posts(
				array(
					'post_type'              => array( 'product' ),
					'post_status'            => 'publish',
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'meta_query'             => array(
						array(
							'key'   => (string) $key,
							'value' => $ean,
						),
					),
				)
			);
			if ( ! empty( $found ) && ! self::is_managed( wc_get_product( $found[0] ) ) ) {
				return (int) $found[0];
			}
		}
		$id = (int) wc_get_product_id_by_sku( $ean );
		if ( $id && ! self::is_managed( wc_get_product( $id ) ) ) {
			return $id;
		}
		return 0;
	}

	/**
	 * Quantity on paid orders that ReturnFlow does not know about yet, per SKU. The sync
	 * subtracts it so a stock figure from ReturnFlow never raises stock that WooCommerce
	 * already reduced for a paid order.
	 *
	 * @param string $sku SKU.
	 * @return int
	 */
	public static function pending_quantity( $sku ) {
		$pending = get_option( 'returnflow_sc_pending', array() );
		$total   = 0;
		if ( is_array( $pending ) ) {
			foreach ( $pending as $lines ) {
				if ( is_array( $lines ) && isset( $lines[ $sku ] ) ) {
					$total += (int) $lines[ $sku ];
				}
			}
		}
		return $total;
	}

	/**
	 * Remembers the second-chance quantities of an order that is not yet at ReturnFlow.
	 *
	 * @param int   $order_id Order id.
	 * @param array $lines    SKU => quantity.
	 */
	public static function add_pending( $order_id, $lines ) {
		$pending = get_option( 'returnflow_sc_pending', array() );
		$pending = is_array( $pending ) ? $pending : array();

		$pending[ (int) $order_id ] = array_map( 'intval', $lines );
		update_option( 'returnflow_sc_pending', $pending, false );
	}

	/**
	 * Forgets the pending quantities of an order (sent, rejected, cancelled or given up).
	 *
	 * @param int $order_id Order id.
	 */
	public static function remove_pending( $order_id ) {
		$pending = get_option( 'returnflow_sc_pending', array() );
		if ( is_array( $pending ) && isset( $pending[ (int) $order_id ] ) ) {
			unset( $pending[ (int) $order_id ] );
			update_option( 'returnflow_sc_pending', $pending, false );
		}
	}

	/**
	 * For two minutes after an order was sent, a sync may lower the stock of this SKU but not raise it.
	 *
	 * @param string $sku SKU.
	 */
	public static function hold_sku( $sku ) {
		set_transient( 'returnflow_sc_hold_' . md5( $sku ), 1, 2 * MINUTE_IN_SECONDS );
	}

	/**
	 * Whether a SKU is on hold (see hold_sku).
	 *
	 * @param string $sku SKU.
	 * @return bool
	 */
	public static function is_held( $sku ) {
		return (bool) get_transient( 'returnflow_sc_hold_' . md5( $sku ) );
	}

	/**
	 * Forgets the cached storefront summary of one second-chance product.
	 *
	 * @param int $product_id Parent product id.
	 */
	public static function clear_summary_cache( $product_id ) {
		delete_transient( 'returnflow_sc_sum_' . (int) $product_id );
	}

	/**
	 * Schedules a one-off Action Scheduler action (falls back to WP-Cron).
	 *
	 * @param string $hook  Hook.
	 * @param array  $args  Arguments.
	 * @param int    $delay Seconds from now (0 means as soon as possible).
	 */
	public static function schedule_single( $hook, $args, $delay = 0 ) {
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( $delay > 0 ) {
				as_schedule_single_action( time() + (int) $delay, $hook, $args, self::GROUP );
			} else {
				as_enqueue_async_action( $hook, $args, self::GROUP );
			}
			return;
		}
		wp_schedule_single_event( time() + max( 5, (int) $delay ), $hook, $args );
	}

	/**
	 * Makes sure the follow-up poll for shipments is planned (single action that reschedules itself).
	 */
	public static function ensure_poll() {
		if ( function_exists( 'as_next_scheduled_action' ) && ! as_next_scheduled_action( self::HOOK_POLL, array(), self::GROUP ) ) {
			as_schedule_single_action( time() + 30 * MINUTE_IN_SECONDS, self::HOOK_POLL, array(), self::GROUP );
		}
	}

	/**
	 * Removes all scheduled actions of the plugin (deactivation and uninstall).
	 */
	public static function unschedule_all() {
		if ( ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		foreach ( array( self::HOOK_SYNC, self::HOOK_CONTINUE, self::HOOK_SEND, self::HOOK_CANCEL, self::HOOK_POLL ) as $hook ) {
			as_unschedule_all_actions( $hook );
		}
	}
}
