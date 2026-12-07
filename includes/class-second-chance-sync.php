<?php
/**
 * Second chance: sync of ReturnFlow offers to WooCommerce products.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Fetches GET /offers (paged) and creates or updates ONE variable product per EAN with one
 * variation per grade. Only products with the meta _returnflow_managed are ever touched and
 * nothing is ever deleted: a grade that is no longer offered gets stock 0.
 */
class ReturnFlow_WC_Second_Chance_Sync {

	/**
	 * Seconds a single run may take before it continues in a follow-up action.
	 */
	const TIME_BUDGET = 25;

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		add_action( ReturnFlow_WC_Second_Chance::HOOK_SYNC, array( __CLASS__, 'run_scheduled' ) );
		add_action( ReturnFlow_WC_Second_Chance::HOOK_CONTINUE, array( __CLASS__, 'run_scheduled' ) );
		add_action( 'action_scheduler_init', array( __CLASS__, 'ensure_schedule' ) );
		add_action( 'add_option_returnflow_sc_enabled', array( __CLASS__, 'ensure_schedule' ) );
		add_action( 'update_option_returnflow_sc_enabled', array( __CLASS__, 'ensure_schedule' ) );
	}

	/**
	 * Plans the recurring sync (every 15 minutes) while the feature is on and removes it when it is off.
	 */
	public static function ensure_schedule() {
		if ( ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		$next = as_next_scheduled_action( ReturnFlow_WC_Second_Chance::HOOK_SYNC, array(), ReturnFlow_WC_Second_Chance::GROUP );
		if ( ReturnFlow_WC_Second_Chance::enabled() ) {
			if ( ! $next ) {
				as_schedule_recurring_action( time() + MINUTE_IN_SECONDS, 15 * MINUTE_IN_SECONDS, ReturnFlow_WC_Second_Chance::HOOK_SYNC, array(), ReturnFlow_WC_Second_Chance::GROUP );
			}
			return;
		}
		if ( $next ) {
			as_unschedule_all_actions( ReturnFlow_WC_Second_Chance::HOOK_SYNC, array(), ReturnFlow_WC_Second_Chance::GROUP );
		}
		as_unschedule_all_actions( ReturnFlow_WC_Second_Chance::HOOK_CONTINUE, array(), ReturnFlow_WC_Second_Chance::GROUP );
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run_scheduled() {
		if ( ! ReturnFlow_WC_Second_Chance::enabled() ) {
			return;
		}
		self::run();
	}

	/**
	 * Runs (or continues) a sync and stores the result for the settings page.
	 *
	 * @return array Result with at, ok, partial, message, created, updated and failed.
	 */
	public static function run() {
		$api = new ReturnFlow_WC_Api_Client();
		if ( ! $api->has_key() ) {
			return self::store_result( self::result( false, __( 'No API key set', 'returnflow-for-woocommerce' ) ) );
		}
		if ( get_transient( 'returnflow_sc_lock' ) ) {
			return self::result( false, __( 'A sync is already running. Try again in a few minutes.', 'returnflow-for-woocommerce' ) );
		}
		set_transient( 'returnflow_sc_lock', 1, 5 * MINUTE_IN_SECONDS );

		try {
			$result = self::do_run( $api );
		} catch ( \Throwable $e ) {
			ReturnFlow_WC_Second_Chance::log( 'error', 'Second-chance sync crashed: ' . $e->getMessage() );
			/* translators: %s: error message */
			$result = self::result( false, sprintf( __( 'The sync stopped with an error: %s', 'returnflow-for-woocommerce' ), $e->getMessage() ) );
		}

		delete_transient( 'returnflow_sc_lock' );
		return self::store_result( $result );
	}

	/**
	 * Builds a result array.
	 *
	 * @param bool   $ok      Whether the run went well.
	 * @param string $message Message for the settings page.
	 * @param array  $counts  created, updated and failed counters.
	 * @param bool   $partial Whether the run continues later.
	 * @return array
	 */
	private static function result( $ok, $message, $counts = array(), $partial = false ) {
		return array(
			'at'      => time(),
			'ok'      => (bool) $ok,
			'partial' => (bool) $partial,
			'message' => (string) $message,
			'created' => isset( $counts['created'] ) ? (int) $counts['created'] : 0,
			'updated' => isset( $counts['updated'] ) ? (int) $counts['updated'] : 0,
			'failed'  => isset( $counts['failed'] ) ? (int) $counts['failed'] : 0,
		);
	}

	/**
	 * Saves the result (not autoloaded).
	 *
	 * @param array $result Result.
	 * @return array
	 */
	private static function store_result( $result ) {
		update_option( 'returnflow_sc_last_sync', $result, false );
		return $result;
	}

	/**
	 * The actual work: pages of offers, then the stock-zero pass.
	 *
	 * @param ReturnFlow_WC_Api_Client $api API client.
	 * @return array
	 */
	private static function do_run( $api ) {
		$started = time();
		$state   = get_option( 'returnflow_sc_run', array() );
		if ( ! is_array( $state ) || empty( $state['started'] ) || (int) $state['started'] < time() - HOUR_IN_SECONDS ) {
			$state = array(
				'started'   => time(),
				'stage'     => 'offers',
				'page'      => 1,
				'zero_page' => 1,
				'seen'      => array(),
				'created'   => 0,
				'updated'   => 0,
				'failed'    => 0,
				'skipped'   => 0,
			);
		}

		while ( 'offers' === $state['stage'] ) {
			if ( time() - $started >= self::TIME_BUDGET ) {
				return self::pause( $state );
			}

			$response = $api->request(
				'GET /offers',
				array(
					'page'     => (int) $state['page'],
					'per_page' => 50,
				)
			);
			$http = isset( $response['http_status'] ) ? (int) $response['http_status'] : 0;

			if ( empty( $response['success'] ) ) {
				$error = isset( $response['error'] ) && is_string( $response['error'] ) ? $response['error'] : __( 'unknown error', 'returnflow-for-woocommerce' );
				ReturnFlow_WC_Second_Chance::log( 'error', 'Fetching offers failed (HTTP ' . $http . '): ' . $error );
				if ( 429 === $http ) {
					update_option( 'returnflow_sc_run', $state, false );
					return self::result( false, __( 'ReturnFlow asked us to slow down (rate limit). The sync continues on the next run.', 'returnflow-for-woocommerce' ), $state, true );
				}
				if ( 401 === $http || 403 === $http ) {
					delete_option( 'returnflow_sc_run' );
					return self::result( false, __( 'ReturnFlow refused the request. Check that the API key is correct and has the offers:read scope.', 'returnflow-for-woocommerce' ), $state );
				}
				update_option( 'returnflow_sc_run', $state, false );
				/* translators: %s: error message from the API */
				return self::result( false, sprintf( __( 'Fetching the offers failed: %s', 'returnflow-for-woocommerce' ), $error ), $state, true );
			}

			$offers = isset( $response['data'] ) && is_array( $response['data'] ) ? $response['data'] : array();
			self::process_page( $offers, $state );

			$total_pages = isset( $response['pagination']['total_pages'] ) ? (int) $response['pagination']['total_pages'] : 1;
			if ( (int) $state['page'] >= $total_pages || empty( $offers ) ) {
				$state['stage'] = 'zero';
			} else {
				$state['page'] = (int) $state['page'] + 1;
			}
			update_option( 'returnflow_sc_run', $state, false );
		}

		// Only after ALL pages were read: grades that are no longer offered get stock 0.
		while ( 'zero' === $state['stage'] ) {
			if ( time() - $started >= self::TIME_BUDGET ) {
				return self::pause( $state );
			}
			$done = self::zero_page( $state );
			if ( $done ) {
				$state['stage'] = 'done';
			} else {
				$state['zero_page'] = (int) $state['zero_page'] + 1;
			}
			update_option( 'returnflow_sc_run', $state, false );
		}

		delete_option( 'returnflow_sc_run' );
		if ( (int) $state['failed'] > 0 ) {
			ReturnFlow_WC_Second_Chance::log( 'warning', 'Second-chance sync finished with ' . (int) $state['failed'] . ' failed product(s).' );
		}
		return self::result( true, __( 'Sync finished.', 'returnflow-for-woocommerce' ), $state );
	}

	/**
	 * Saves the state, plans a follow-up action and reports a partial result.
	 *
	 * @param array $state Run state.
	 * @return array
	 */
	private static function pause( $state ) {
		update_option( 'returnflow_sc_run', $state, false );
		ReturnFlow_WC_Second_Chance::schedule_single( ReturnFlow_WC_Second_Chance::HOOK_CONTINUE, array(), 30 );
		return self::result( true, __( 'Sync is partly done and continues automatically.', 'returnflow-for-woocommerce' ), $state, true );
	}

	/**
	 * Processes one page of offers, grouped per EAN.
	 *
	 * @param array $offers Offers of the page.
	 * @param array $state  Run state (counters and seen SKUs are updated).
	 */
	private static function process_page( $offers, &$state ) {
		$by_ean = array();
		foreach ( $offers as $offer ) {
			if ( ! is_array( $offer ) ) {
				continue;
			}
			$ean   = ReturnFlow_WC_Second_Chance::clean_ean( isset( $offer['ean'] ) ? $offer['ean'] : '' );
			$grade = isset( $offer['grade_bucket'] ) ? strtoupper( (string) $offer['grade_bucket'] ) : '';
			if ( '' === $ean ) {
				// Products without an EAN cannot be matched; they are not sold as second chance.
				$state['skipped'] = (int) $state['skipped'] + 1;
				continue;
			}
			if ( ! in_array( $grade, ReturnFlow_WC_Second_Chance::grades(), true ) ) {
				continue;
			}
			$by_ean[ $ean ][ $grade ] = $offer;
		}

		foreach ( $by_ean as $ean => $grades ) {
			try {
				$outcome = self::process_ean( (string) $ean, $grades, $state );
				if ( 'created' === $outcome ) {
					$state['created'] = (int) $state['created'] + 1;
				} elseif ( 'updated' === $outcome ) {
					$state['updated'] = (int) $state['updated'] + 1;
				}
			} catch ( \Throwable $e ) {
				// One bad EAN must not stop the run.
				$state['failed'] = (int) $state['failed'] + 1;
				ReturnFlow_WC_Second_Chance::log( 'error', 'Second-chance sync failed for EAN ' . $ean . ': ' . $e->getMessage() );
			}
		}
	}

	/**
	 * Creates or updates the product of one EAN.
	 *
	 * @param string $ean    EAN.
	 * @param array  $grades Offers keyed by grade.
	 * @param array  $state  Run state (seen SKUs are added).
	 * @return string created, updated or skipped.
	 */
	private static function process_ean( $ean, $grades, &$state ) {
		$parent_id = ReturnFlow_WC_Second_Chance::find_second_chance_id( $ean );
		$parent    = $parent_id ? wc_get_product( $parent_id ) : null;
		$outcome   = 'updated';
		$first     = reset( $grades );

		if ( $parent && ( ! is_a( $parent, 'WC_Product_Variable' ) || ! ReturnFlow_WC_Second_Chance::is_managed( $parent ) ) ) {
			ReturnFlow_WC_Second_Chance::log( 'warning', 'Skipped EAN ' . $ean . ': the matching product is not managed by ReturnFlow.' );
			return 'skipped';
		}

		if ( ! $parent ) {
			$parent  = self::create_parent( $ean, $first, array_keys( $grades ) );
			$outcome = 'created';
		}

		$attr_key = (string) $parent->get_meta( '_returnflow_attr_key' );
		$added    = false;
		foreach ( ReturnFlow_WC_Second_Chance::grades() as $grade ) {
			if ( ! isset( $grades[ $grade ] ) ) {
				continue;
			}
			$sku                   = ReturnFlow_WC_Second_Chance::sku( $ean, $grade );
			$state['seen'][ $sku ] = 1;
			$result                = self::upsert_variation( $parent, $ean, $grade, $grades[ $grade ], $attr_key );
			$added                 = $added || 'created' === $result;
		}

		if ( $added ) {
			self::refresh_attribute_options( $parent->get_id(), $attr_key );
		}
		WC_Product_Variable::sync( $parent->get_id() );
		wc_delete_product_transients( $parent->get_id() );
		ReturnFlow_WC_Second_Chance::clear_summary_cache( $parent->get_id() );
		return $outcome;
	}

	/**
	 * Creates the variable parent product with the condition attribute.
	 *
	 * @param string $ean    EAN.
	 * @param array  $offer  Offer to take name, description and images from.
	 * @param array  $grades Grades that are offered.
	 * @return WC_Product_Variable
	 */
	private static function create_parent( $ean, $offer, $grades ) {
		$title = isset( $offer['title'] ) ? trim( wp_strip_all_tags( (string) $offer['title'] ) ) : '';
		if ( '' === $title ) {
			$title = $ean;
		}
		$attr_name = __( 'Condition', 'returnflow-for-woocommerce' );
		$attr_key  = sanitize_title( $attr_name );

		$labels = array();
		foreach ( $grades as $grade ) {
			$labels[] = ReturnFlow_WC_Second_Chance::grade_label( $grade );
		}

		$attribute = new WC_Product_Attribute();
		$attribute->set_id( 0 );
		$attribute->set_name( $attr_name );
		$attribute->set_options( $labels );
		$attribute->set_position( 0 );
		$attribute->set_visible( true );
		$attribute->set_variation( true );

		$product = new WC_Product_Variable();
		/* translators: %s: product name */
		$product->set_name( sprintf( __( '%s (second chance)', 'returnflow-for-woocommerce' ), $title ) );
		$product->set_status( '1' === get_option( 'returnflow_sc_publish', '0' ) ? 'publish' : 'draft' );
		$product->set_catalog_visibility( 'visible' );
		// Only at creation: take categories and texts from the shop's own product with the same
		// EAN when there is one; otherwise the description of the offer.
		$own_id = ReturnFlow_WC_Second_Chance::find_own_product_id( $ean );
		$own    = $own_id ? wc_get_product( $own_id ) : null;
		$text   = '';
		if ( $own ) {
			$product->set_category_ids( array_map( 'intval', $own->get_category_ids() ) );
			$product->set_short_description( wp_kses_post( (string) $own->get_short_description() ) );
			$text = (string) $own->get_description();
		}
		if ( '' === trim( $text ) && ! empty( $offer['product']['description'] ) ) {
			$text = (string) $offer['product']['description'];
		}
		if ( '' !== trim( $text ) ) {
			$product->set_description( wp_kses_post( $text ) );
		}
		$product->set_attributes( array( $attribute ) );
		$product->update_meta_data( '_returnflow_managed', 'yes' );
		$product->update_meta_data( '_returnflow_ean', $ean );
		$product->update_meta_data( '_returnflow_attr_key', $attr_key );
		$product->save();

		self::assign_images( $product, isset( $offer['images'] ) && is_array( $offer['images'] ) ? $offer['images'] : array(), $ean );
		return $product;
	}

	/**
	 * Featured image and a small gallery: the images of the offer, otherwise the featured
	 * image of the shop's own product with the same EAN (the same attachment is reused).
	 *
	 * @param WC_Product $product Parent product (already saved).
	 * @param array      $urls    Image URLs from the offer.
	 * @param string     $ean     EAN.
	 */
	private static function assign_images( $product, $urls, $ean ) {
		$ids = array();
		if ( ! empty( $urls ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
			foreach ( array_slice( array_values( $urls ), 0, 3 ) as $url ) {
				$url = esc_url_raw( (string) $url );
				if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
					continue;
				}
				$id = media_sideload_image( $url, $product->get_id(), null, 'id' );
				if ( is_wp_error( $id ) ) {
					ReturnFlow_WC_Second_Chance::log( 'warning', 'Image for EAN ' . $ean . ' could not be imported: ' . $id->get_error_message() );
					continue;
				}
				$ids[] = (int) $id;
			}
		}
		if ( empty( $ids ) ) {
			$own_id = ReturnFlow_WC_Second_Chance::find_own_product_id( $ean );
			$own    = $own_id ? wc_get_product( $own_id ) : null;
			if ( $own && $own->get_image_id() ) {
				$ids[] = (int) $own->get_image_id();
			}
		}
		if ( empty( $ids ) ) {
			return;
		}
		$product->set_image_id( array_shift( $ids ) );
		$product->set_gallery_image_ids( $ids );
		$product->save();
	}

	/**
	 * Creates or updates one variation.
	 *
	 * Price: the plugin stores the last price it wrote (_returnflow_last_price). It only writes
	 * a new price while the current regular price still equals that value, so a price the
	 * merchant changed by hand is kept.
	 *
	 * @param WC_Product_Variable $parent   Parent product.
	 * @param string              $ean      EAN.
	 * @param string              $grade    Grade bucket.
	 * @param array               $offer    Offer.
	 * @param string              $attr_key Attribute key of the parent.
	 * @return string created, updated or skipped.
	 */
	private static function upsert_variation( $parent, $ean, $grade, $offer, $attr_key ) {
		$sku       = ReturnFlow_WC_Second_Chance::sku( $ean, $grade );
		$existing  = wc_get_product_id_by_sku( $sku );
		$variation = null;

		if ( $existing ) {
			$candidate = wc_get_product( $existing );
			if ( ReturnFlow_WC_Second_Chance::is_managed( $candidate ) && (int) $candidate->get_parent_id() === (int) $parent->get_id() ) {
				$variation = $candidate;
			} else {
				ReturnFlow_WC_Second_Chance::log( 'warning', 'SKU ' . $sku . ' belongs to a product the plugin did not create. Left alone.' );
				return 'skipped';
			}
		}

		$quantity = isset( $offer['quantity'] ) ? max( 0, (int) $offer['quantity'] ) : 0;
		$quantity = max( 0, $quantity - ReturnFlow_WC_Second_Chance::pending_quantity( $sku ) );
		$gross    = isset( $offer['advised_price'] ) ? (float) $offer['advised_price'] : 0.0;
		$price    = $gross > 0 ? ReturnFlow_WC_Second_Chance::convert_price( $gross, $parent ) : null;

		if ( ! $variation ) {
			$variation = new WC_Product_Variation();
			$variation->set_parent_id( $parent->get_id() );
			$variation->set_sku( $sku );
			$variation->set_status( 'publish' );
			$variation->set_attributes( array( $attr_key => ReturnFlow_WC_Second_Chance::grade_label( $grade ) ) );
			$variation->set_manage_stock( true );
			$variation->set_backorders( 'no' );
			$variation->set_stock_quantity( $quantity );
			$variation->set_stock_status( $quantity > 0 ? 'instock' : 'outofstock' );
			if ( null !== $price ) {
				$variation->set_regular_price( (string) $price );
				$variation->update_meta_data( '_returnflow_last_price', (string) $price );
			}
			$variation->update_meta_data( '_returnflow_managed', 'yes' );
			$variation->update_meta_data( '_returnflow_ean', $ean );
			$variation->update_meta_data( '_returnflow_grade', $grade );
			$variation->save();
			return 'created';
		}

		$changed = false;
		if ( null !== $price ) {
			$current = (string) $variation->get_regular_price();
			$last    = (string) $variation->get_meta( '_returnflow_last_price' );
			$keep    = '' !== $current && ( '' === $last || abs( (float) $current - (float) $last ) > 0.004 );
			if ( ! $keep && ( '' === $current || abs( (float) $current - $price ) > 0.004 ) ) {
				$variation->set_regular_price( (string) $price );
				$changed = true;
			}
			if ( ! $keep && $last !== (string) $price ) {
				$variation->update_meta_data( '_returnflow_last_price', (string) $price );
				$changed = true;
			}
		}
		if ( ! $variation->get_manage_stock() ) {
			$variation->set_manage_stock( true );
			$changed = true;
		}
		if ( $changed ) {
			$variation->save();
		}

		// A fresh sale: the sync may lower the stock but not raise it for two minutes.
		$current_stock = (int) $variation->get_stock_quantity();
		if ( ReturnFlow_WC_Second_Chance::is_held( $sku ) && $quantity > $current_stock ) {
			$quantity = $current_stock;
		}
		if ( $quantity !== $current_stock ) {
			wc_update_product_stock( $variation, $quantity, 'set' );
		}
		return 'updated';
	}

	/**
	 * Rebuilds the option list of the condition attribute from the variations.
	 *
	 * @param int    $parent_id Parent id.
	 * @param string $attr_key  Attribute key.
	 */
	private static function refresh_attribute_options( $parent_id, $attr_key ) {
		$parent = wc_get_product( $parent_id );
		if ( ! $parent || '' === $attr_key ) {
			return;
		}
		$options = array();
		foreach ( $parent->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( ! $child ) {
				continue;
			}
			$attrs = $child->get_attributes();
			if ( ! empty( $attrs[ $attr_key ] ) ) {
				$options[] = (string) $attrs[ $attr_key ];
			}
		}
		$attributes = $parent->get_attributes();
		foreach ( $attributes as $attribute ) {
			if ( is_a( $attribute, 'WC_Product_Attribute' ) && sanitize_title( $attribute->get_name() ) === $attr_key ) {
				$attribute->set_options( array_values( array_unique( $options ) ) );
			}
		}
		$parent->set_attributes( $attributes );
		$parent->save();
	}

	/**
	 * Sets stock 0 on variations of managed products whose SKU was not in the offers of this run.
	 *
	 * @param array $state Run state.
	 * @return bool True when there are no more products to go through.
	 */
	private static function zero_page( $state ) {
		$ids = wc_get_products(
			array(
				'limit'              => 20,
				'page'               => max( 1, (int) $state['zero_page'] ),
				'return'             => 'ids',
				'status'             => 'any',
				'type'               => 'variable',
				'orderby'            => 'ID',
				'order'              => 'ASC',
				'returnflow_managed' => 'yes',
			)
		);
		foreach ( $ids as $id ) {
			$parent = wc_get_product( $id );
			if ( ! $parent || ! ReturnFlow_WC_Second_Chance::is_managed( $parent ) ) {
				continue;
			}
			foreach ( $parent->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( ! ReturnFlow_WC_Second_Chance::is_managed( $child ) ) {
					continue;
				}
				if ( isset( $state['seen'][ $child->get_sku() ] ) ) {
					continue;
				}
				if ( (int) $child->get_stock_quantity() > 0 || ! $child->get_manage_stock() ) {
					$child->set_manage_stock( true );
					$child->save();
					wc_update_product_stock( $child, 0, 'set' );
				}
			}
			ReturnFlow_WC_Second_Chance::clear_summary_cache( $id );
			WC_Product_Variable::sync( $id );
		}
		return count( $ids ) < 20;
	}
}
