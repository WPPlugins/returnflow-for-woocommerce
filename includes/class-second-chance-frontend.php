<?php
/**
 * Second chance: storefront block and shortcode.
 *
 * @package ReturnFlow_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * "Also available as second chance" block on the page of the shop's own new product, and the
 * [returnflow_second_chance] shortcode. Only local product data is read: no remote call is
 * made while a page loads.
 */
class ReturnFlow_WC_Second_Chance_Frontend {

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'render_product_block' ) );
		add_shortcode( 'returnflow_second_chance', array( $this, 'render_shortcode' ) );
		// Block themes: the Add to Cart Form block does not fire woocommerce_after_add_to_cart_form.
		add_filter( 'render_block', array( $this, 'append_to_add_to_cart_block' ), 10, 3 );
	}

	/**
	 * Products for which the block was already printed in this request (prevents a double block
	 * when the add-to-cart block does fire the classic hook).
	 *
	 * @var array
	 */
	private $printed = array();

	/**
	 * Loads the stylesheet, only where a block or list is shown.
	 */
	private function enqueue_styles() {
		wp_enqueue_style(
			'returnflow-second-chance',
			RETURNFLOW_PLUGIN_URL . 'assets/css/returnflow-second-chance.css',
			array(),
			RETURNFLOW_VERSION
		);
	}

	/**
	 * Summary of the sellable variations of a second-chance product: how many items, which
	 * grades and which variation is the cheapest. Cached for five minutes; the price itself is
	 * calculated when the page is rendered so the tax display of the visitor is respected.
	 *
	 * @param int $parent_id Parent product id.
	 * @return array count, grades and cheapest (variation id), empty when nothing is in stock.
	 */
	private function summary( $parent_id ) {
		$key    = 'returnflow_sc_sum_' . (int) $parent_id;
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$summary = array();
		$parent  = wc_get_product( $parent_id );
		if ( $parent && is_a( $parent, 'WC_Product_Variable' ) && ReturnFlow_WC_Second_Chance::is_managed( $parent ) ) {
			$count    = 0;
			$grades   = array();
			$cheapest = 0;
			$lowest   = null;
			foreach ( $parent->get_children() as $child_id ) {
				$child = wc_get_product( $child_id );
				if ( ! ReturnFlow_WC_Second_Chance::is_managed( $child ) || ! $child->is_in_stock() ) {
					continue;
				}
				$quantity = $child->managing_stock() ? (int) $child->get_stock_quantity() : 1;
				if ( $quantity < 1 || '' === (string) $child->get_price() ) {
					continue;
				}
				$count += $quantity;
				$grades[ (string) $child->get_meta( '_returnflow_grade' ) ] = true;
				if ( null === $lowest || (float) $child->get_price() < $lowest ) {
					$lowest   = (float) $child->get_price();
					$cheapest = (int) $child->get_id();
				}
			}
			if ( $count > 0 && $cheapest ) {
				$ordered = array();
				foreach ( ReturnFlow_WC_Second_Chance::GRADES as $grade ) {
					if ( isset( $grades[ $grade ] ) ) {
						$ordered[] = $grade;
					}
				}
				$summary = array(
					'count'    => $count,
					'grades'   => $ordered,
					'cheapest' => $cheapest,
				);
			}
		}
		set_transient( $key, $summary, 5 * MINUTE_IN_SECONDS );
		return $summary;
	}

	/**
	 * Names of the grades, for display.
	 *
	 * @param array $grades Grade buckets.
	 * @return string
	 */
	private function grade_names( $grades ) {
		$names = array();
		foreach ( $grades as $grade ) {
			$names[] = ReturnFlow_WC_Second_Chance::grade_label( $grade );
		}
		return implode( ', ', $names );
	}

	/**
	 * Text with the number of items.
	 *
	 * @param int $count Number of items.
	 * @return string
	 */
	private function count_text( $count ) {
		if ( 1 === (int) $count ) {
			return __( 'Only 1 item available', 'returnflow-for-woocommerce' );
		}
		/* translators: %d: number of items */
		return sprintf( __( '%d items available', 'returnflow-for-woocommerce' ), (int) $count );
	}

	/**
	 * Lowest price of a summary as HTML, with the tax display of the shop.
	 *
	 * @param array $summary Summary.
	 * @return string
	 */
	private function price_html( $summary ) {
		$variation = wc_get_product( (int) $summary['cheapest'] );
		if ( ! $variation ) {
			return '';
		}
		return wc_price( wc_get_price_to_display( $variation ) );
	}

	/**
	 * Block on the single product page, after the add-to-cart form. Matches the EAN of the
	 * shop's own product (GTIN field, then filtered meta or attribute, then SKU).
	 */
	public function render_product_block() {
		global $product;
		echo $this->product_block_html( $product ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped when built.
	}

	/**
	 * Block themes: appends the block after the Add to Cart Form (or Add to Cart with Options)
	 * block of the product page, unless the classic hook already printed it.
	 *
	 * @param string       $content Rendered block.
	 * @param array        $block   Parsed block.
	 * @param WP_Block|null $instance Block instance.
	 * @return string
	 */
	public function append_to_add_to_cart_block( $content, $block, $instance = null ) {
		$name = isset( $block['blockName'] ) ? (string) $block['blockName'] : '';
		if ( 'woocommerce/add-to-cart-form' !== $name && 'woocommerce/add-to-cart-with-options' !== $name ) {
			return $content;
		}
		if ( ! function_exists( 'is_product' ) || ! is_product() ) {
			return $content;
		}
		$post_id = ( $instance && is_object( $instance ) && isset( $instance->context['postId'] ) ) ? (int) $instance->context['postId'] : 0;
		// Only the main product of this page, not blocks in related-product loops.
		if ( ! $post_id || get_queried_object_id() !== $post_id ) {
			return $content;
		}
		$current = wc_get_product( $post_id );
		if ( ! $current ) {
			return $content;
		}
		return $content . $this->product_block_html( $current );
	}

	/**
	 * Builds the block for a product (empty string when it does not apply).
	 *
	 * @param WC_Product|mixed $product Product.
	 * @return string
	 */
	private function product_block_html( $product ) {
		if ( ! $product || ! is_a( $product, 'WC_Product' ) || ReturnFlow_WC_Second_Chance::is_managed( $product ) ) {
			return '';
		}
		if ( isset( $this->printed[ $product->get_id() ] ) ) {
			return '';
		}
		$ean = ReturnFlow_WC_Second_Chance::ean_of_product( $product );
		if ( '' === $ean ) {
			return '';
		}
		$second_id = ReturnFlow_WC_Second_Chance::find_second_chance_id( $ean, array( 'publish' ) );
		if ( ! $second_id ) {
			return '';
		}
		$summary = $this->summary( $second_id );
		if ( empty( $summary ) ) {
			return '';
		}

		$this->enqueue_styles();
		$this->printed[ $product->get_id() ] = true;
		ob_start();
		?>
		<div class="returnflow-second-chance">
			<h3 class="returnflow-second-chance__title"><?php esc_html_e( 'Also available as second chance', 'returnflow-for-woocommerce' ); ?></h3>
			<p class="returnflow-second-chance__price">
				<?php
				echo esc_html__( 'From', 'returnflow-for-woocommerce' ) . ' ';
				echo wp_kses_post( $this->price_html( $summary ) );
				?>
			</p>
			<p class="returnflow-second-chance__meta">
				<?php
				echo esc_html( $this->count_text( $summary['count'] ) );
				echo ' - ';
				echo esc_html__( 'Condition:', 'returnflow-for-woocommerce' ) . ' ' . esc_html( $this->grade_names( $summary['grades'] ) );
				?>
			</p>
			<a class="button returnflow-second-chance__button" href="<?php echo esc_url( get_permalink( $second_id ) ); ?>"><?php esc_html_e( 'View second-chance offer', 'returnflow-for-woocommerce' ); ?></a>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Shortcode [returnflow_second_chance limit="12" columns="4"]: all second-chance products in stock.
	 *
	 * @param array $atts Attributes.
	 * @return string
	 */
	public function render_shortcode( $atts ) {
		$atts    = shortcode_atts(
			array(
				'limit'   => '12',
				'columns' => '4',
			),
			$atts,
			'returnflow_second_chance'
		);
		$limit   = min( 48, max( 1, absint( $atts['limit'] ) ) );
		$columns = min( 6, max( 1, absint( $atts['columns'] ) ) );

		$ids = wc_get_products(
			array(
				'limit'              => $limit,
				'return'             => 'ids',
				'status'             => 'publish',
				'type'               => 'variable',
				'stock_status'       => 'instock',
				'orderby'            => 'date',
				'order'              => 'DESC',
				'returnflow_managed' => 'yes',
			)
		);

		$this->enqueue_styles();
		$items = '';
		foreach ( $ids as $id ) {
			$summary = $this->summary( (int) $id );
			if ( empty( $summary ) ) {
				continue;
			}
			$item = wc_get_product( (int) $id );
			if ( ! $item ) {
				continue;
			}
			$items .= '<li class="returnflow-second-chance-list__item">';
			$items .= '<a href="' . esc_url( get_permalink( $item->get_id() ) ) . '">' . wp_kses_post( $item->get_image( 'woocommerce_thumbnail' ) ) . '</a>';
			$items .= '<a class="returnflow-second-chance-list__title" href="' . esc_url( get_permalink( $item->get_id() ) ) . '">' . esc_html( $item->get_name() ) . '</a>';
			$items .= '<p class="returnflow-second-chance-list__price">' . esc_html__( 'From', 'returnflow-for-woocommerce' ) . ' ' . wp_kses_post( $this->price_html( $summary ) ) . '</p>';
			$items .= '<p class="returnflow-second-chance-list__meta">' . esc_html( $this->count_text( $summary['count'] ) ) . ' - ' . esc_html( $this->grade_names( $summary['grades'] ) ) . '</p>';
			$items .= '</li>';
		}

		if ( '' === $items ) {
			return '<p class="returnflow-second-chance-empty">' . esc_html__( 'No second-chance products are available right now.', 'returnflow-for-woocommerce' ) . '</p>';
		}
		return '<ul class="returnflow-second-chance-list returnflow-second-chance-list--cols-' . esc_attr( (string) $columns ) . '">' . $items . '</ul>';
	}
}
