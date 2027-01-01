<?php
/**
 * Product-Page Pincode Serviceability & EDD Checker.
 *
 * Provides a frontend widget on single product pages and via the
 * [scwoo_pincode_checker] shortcode with nonce-protected AJAX lookup.
 *
 * @package SelloCloud_Shipping_For_WooCommerce
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class SCWOO_Pincode_Checker.
 */
class SCWOO_Pincode_Checker {

	/**
	 * Singleton instance.
	 *
	 * @var SCWOO_Pincode_Checker|null
	 */
	private static $instance = null;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return SCWOO_Pincode_Checker
	 * @since 1.0.0
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks and shortcode.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		add_action( 'woocommerce_after_add_to_cart_form', array( $this, 'render_product_widget' ), 25 );
		add_shortcode( 'scwoo_pincode_checker', array( $this, 'render_shortcode' ) );

		add_action( 'wp_ajax_scwoo_check_pincode', array( $this, 'ajax_check_pincode' ) );
		add_action( 'wp_ajax_nopriv_scwoo_check_pincode', array( $this, 'ajax_check_pincode' ) );
		add_action( 'wp_ajax_scwoo_prewarm_rate', array( $this, 'ajax_prewarm_rate' ) );
		add_action( 'wp_ajax_nopriv_scwoo_prewarm_rate', array( $this, 'ajax_prewarm_rate' ) );
	}

	/**
	 * Automatically display checker on single product pages when enabled in settings.
	 *
	 * @since 1.0.0
	 */
	public function render_product_widget() {
		$settings = get_option( 'scwoo_general_settings', array() );
		if ( empty( $settings['enable_pincode_checker'] ) ) {
			return;
		}
		global $product;
		$product_id = ( $product && is_a( $product, 'WC_Product' ) ) ? $product->get_id() : 0;
		echo wp_kses_post( $this->build_widget_html( $product_id ) );
	}

	/**
	 * Shortcode callback [scwoo_pincode_checker product_id="..."].
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 * @since 1.0.0
	 */
	public function render_shortcode( $atts ) {
		$atts = shortcode_atts(
			array(
				'product_id' => 0,
			),
			$atts,
			'scwoo_pincode_checker'
		);

		$product_id = absint( $atts['product_id'] );
		if ( ! $product_id && function_exists( 'is_product' ) && is_product() ) {
			global $product;
			if ( $product && is_a( $product, 'WC_Product' ) ) {
				$product_id = $product->get_id();
			}
		}

		return $this->build_widget_html( $product_id );
	}

	/**
	 * Generate HTML markup for the pincode checker form.
	 *
	 * @param int $product_id Optional WooCommerce product ID.
	 * @return string
	 * @since 1.0.0
	 */
	private function build_widget_html( $product_id = 0 ) {
		$input_id = wp_unique_id( 'scwoo-pincode-input-' );
		ob_start();
		?>
		<div class="scwoo-pincode-box" data-product-id="<?php echo esc_attr( absint( $product_id ) ); ?>">
			<label for="<?php echo esc_attr( $input_id ); ?>" class="scwoo-pincode-label">
				<?php echo esc_html__( 'Check Delivery Availability & Estimated Time', 'sellocloud' ); ?>
			</label>
			<div class="scwoo-pincode-input-row">
				<input
					type="text"
					id="<?php echo esc_attr( $input_id ); ?>"
					class="scwoo-pincode-field"
					maxlength="6"
					inputmode="numeric"
					pattern="[0-9]{6}"
					placeholder="<?php echo esc_attr__( 'Enter 6-digit PIN code', 'sellocloud' ); ?>"
				/>
				<button type="button" class="button scwoo-pincode-btn">
					<?php echo esc_html__( 'Check', 'sellocloud' ); ?>
				</button>
			</div>
			<div class="scwoo-pincode-result" aria-live="polite"></div>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Handle AJAX pincode serviceability lookup.
	 *
	 * @since 1.0.0
	 */
	public function ajax_check_pincode() {
		check_ajax_referer( 'scwoo_pincode_check_nonce', 'nonce' );

		$pincode    = isset( $_POST['pincode'] ) ? sanitize_text_field( wp_unslash( $_POST['pincode'] ) ) : '';
		$product_id = isset( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;

		if ( ! SCWOO_API_Client::is_opted_in() ) {
			wp_send_json_error(
				array(
					'message' => __( 'Delivery checker is not configured yet. Please complete SelloCloud setup.', 'sellocloud' ),
				)
			);
		}

		if ( ! preg_match( '/^[0-9]{6}$/', $pincode ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Please enter a valid 6-digit delivery pincode.', 'sellocloud' ),
				)
			);
		}

		$weight_grams = 500.0;
		$order_amount = 0.0;
		$is_free_item = false;

		if ( $product_id > 0 && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $product_id );
			if ( $product ) {
				$order_amount = floatval( $product->get_price() );
				$raw_weight   = floatval( $product->get_weight() );
				$unit         = strtolower( get_option( 'woocommerce_weight_unit', 'kg' ) );
				if ( $raw_weight > 0 ) {
					if ( 'kg' === $unit ) {
						$weight_grams = $raw_weight * 1000.0;
					} elseif ( 'lbs' === $unit ) {
						$weight_grams = $raw_weight * 453.592;
					} else {
						$weight_grams = $raw_weight;
					}
				}
				$shipping_class = $product->get_shipping_class();
				$is_free_item   = ( 'yes' === $product->get_meta( '_scwoo_free_shipping' ) )
					|| ( 'yes' === $product->get_meta( '_sellocloud_free_shipping' ) )
					|| ( ! empty( $shipping_class ) && false !== strpos( strtolower( $shipping_class ), 'free' ) );
			}
		}

		$cache_key = md5( $pincode . '|' . round( $weight_grams ) . '|' . round( $order_amount ) );
		$cached    = SCWOO_API_Client::get_pooled_cache( 'scwoo_pin_cache_pool', $cache_key );

		if ( false !== $cached ) {
			$resp = $cached;
		} else {
			if ( ! SCWOO_API_Client::allow_rate_lookup( 'pincode', 20, 60 ) ) {
				wp_send_json_error(
					array(
						'message' => __( 'Too many pincode requests. Please wait a moment and try again.', 'sellocloud' ),
					)
				);
			}

			$resp = SCWOO_API_Client::calculate_shipping_rate(
				array(
					'destination_pincode' => $pincode,
					'weight'              => $weight_grams,
					'payment_type'        => 'PREPAID',
					'order_amount'        => $order_amount,
					'rate_display_mode'   => 'priority',
				)
			);

			if ( is_wp_error( $resp ) ) {
				wp_send_json_error(
					array(
						'message' => $resp->get_error_message(),
					)
				);
			}
			SCWOO_API_Client::set_pooled_cache( 'scwoo_pin_cache_pool', $cache_key, $resp, 10 * MINUTE_IN_SECONDS, 30 );
		}

		if ( empty( $resp['status'] ) || 'SUCCESS' !== $resp['status'] || empty( $resp['response']['serviceable'] ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Sorry, delivery is currently unavailable for this pincode.', 'sellocloud' ),
				)
			);
		}

		$info    = $resp['response'];
		$days    = ! empty( $info['estimated_delivery_days'] ) ? absint( $info['estimated_delivery_days'] ) : 3;
		$courier = ! empty( $info['courier_name'] ) ? sanitize_text_field( $info['courier_name'] ) : __( 'Express Courier', 'sellocloud' );
		$charge  = $is_free_item ? 0.0 : ( ! empty( $info['shipping_charge'] ) ? floatval( $info['shipping_charge'] ) : 0.0 );
		$edd_ts  = time() + ( $days * DAY_IN_SECONDS );
		$edd_str = function_exists( 'wp_date' ) ? wp_date( 'D, M j', $edd_ts ) : gmdate( 'D, M j', $edd_ts );

		/* translators: 1: Formatted estimated delivery date, 2: Number of days */
		$edd_text = sprintf( __( 'Estimated delivery by %1$s (%2$d days)', 'sellocloud' ), $edd_str, $days );
		$formatted_price = html_entity_decode( wp_strip_all_tags( wc_price( $charge ) ), ENT_QUOTES, 'UTF-8' );
		$fee_text        = $is_free_item
			? __( 'Free Shipping eligible on this product.', 'sellocloud' )
			/* translators: 1: Formatted shipping amount, 2: Courier name */
			: sprintf( __( 'Est. shipping %1$s via %2$s (COD & Prepaid available).', 'sellocloud' ), $formatted_price, $courier );

		wp_send_json_success(
			array(
				'edd'     => $edd_text,
				'details' => $fee_text,
				'courier' => $courier,
				'days'    => $days,
			)
		);
	}

	/**
	 * Background AJAX rate cache pre-warmer triggered as shopper enters a 6-digit checkout pincode.
	 *
	 * @since 1.0.0
	 */
	public function ajax_prewarm_rate() {
		check_ajax_referer( 'scwoo_pincode_check_nonce', 'nonce' );

		$pincode = isset( $_POST['pincode'] ) ? sanitize_text_field( wp_unslash( $_POST['pincode'] ) ) : '';
		if ( ! preg_match( '/^[0-9]{6}$/', $pincode ) || ! SCWOO_API_Client::is_opted_in() || ! function_exists( 'WC' ) ) {
			wp_send_json_success( array( 'warmed' => false ) );
		}

		if ( function_exists( 'wc_load_cart' ) && null === WC()->cart ) {
			wc_load_cart();
		}

		$package = array(
			'contents'      => ( WC()->cart ) ? WC()->cart->get_cart() : array(),
			'contents_cost' => ( WC()->cart ) ? floatval( WC()->cart->get_subtotal() ) : 0.0,
			'destination'   => array(
				'country'  => 'IN',
				'state'    => ( WC()->customer ) ? WC()->customer->get_shipping_state() : '',
				'postcode' => $pincode,
			),
		);

		$warmed = false;
		if ( WC()->shipping() ) {
			WC()->shipping()->load_shipping_methods( $package );
			if ( class_exists( 'WC_Shipping_Zones' ) ) {
				$zone    = WC_Shipping_Zones::get_zone_matching_package( $package );
				$methods = $zone ? $zone->get_shipping_methods( true ) : array();
				foreach ( $methods as $method ) {
					if ( $method instanceof SCWOO_Shipping_Method ) {
						$res    = $method->fetch_or_get_cached_rate( $package );
						$warmed = ! empty( $res['rate_data'] );
						break;
					}
				}
			}
			if ( ! $warmed && class_exists( 'SCWOO_Shipping_Method' ) ) {
				$fallback_method = new SCWOO_Shipping_Method();
				$res             = $fallback_method->fetch_or_get_cached_rate( $package );
				$warmed          = ! empty( $res['rate_data'] );
			}
		}

		wp_send_json_success( array( 'warmed' => $warmed ) );
	}
}
