<?php
/**
 * SelloCloud WooCommerce Shipping Method.
 *
 * Calculates live courier shipping rates, handles priority or multi-courier
 * checkout choices, product-level free shipping with mixed-cart weight exclusion,
 * and store-wide free shipping thresholds.
 *
 * @package SelloCloud_Shipping_For_WooCommerce
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class SCWOO_Shipping_Method.
 */
class SCWOO_Shipping_Method extends WC_Shipping_Method {

	/**
	 * Selected rate display mode ('priority' or 'all_couriers').
	 *
	 * @var string
	 */
	public $rate_display_mode = 'priority';

	/**
	 * Optional custom API base URL override.
	 *
	 * @var string
	 */
	public $service_url = '';

	/**
	 * Optional warehouse pincode filter.
	 *
	 * @var string
	 */
	public $pickup_warehouse = '';

	/**
	 * Fallback shipping cost if API is temporarily unreachable.
	 *
	 * @var float
	 */
	public $fallback_fee = 60.0;

	/**
	 * Whether live courier rates are enabled ('yes' or 'no').
	 *
	 * @var string
	 */
	public $realtime_rates = 'yes';

	/**
	 * Method title when Realtime Rates is disabled and Flat Rate applies.
	 *
	 * @var string
	 */
	public $flat_rate_title = 'Flat Rate';

	/**
	 * Flat shipping charge when Realtime Rates is disabled.
	 *
	 * @var float
	 */
	public $flat_rate_fee = 40.0;

	/**
	 * Default per-unit minimum weight in grams when product weight is unset.
	 *
	 * @var float
	 */
	public $min_weight = 500.0;

	/**
	 * Store-wide order subtotal threshold for free shipping.
	 *
	 * @var float
	 */
	public $free_shipping_threshold = 0.0;

	/**
	 * Constructor.
	 *
	 * @param int $instance_id Shipping zone instance ID.
	 * @since 1.0.0
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = 'scwoo_shipping';
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'SelloCloud Live Shipping', 'sellocloud' );
		$this->method_description = __( 'Calculates live courier shipping rates, EDD, and pincode serviceability from SelloCloud with support for mixed-cart free shipping and multi-courier selection.', 'sellocloud' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal', 'settings' );

		$this->init();
	}

	/**
	 * Load settings and register options save hook.
	 *
	 * @since 1.0.0
	 */
	public function init() {
		$this->init_form_fields();
		$this->init_settings();

		$general = get_option( 'scwoo_general_settings', array() );

		$this->enabled                 = $this->get_option( 'enabled', 'yes' );
		$this->title                   = $this->get_option( 'title', __( 'Express Delivery', 'sellocloud' ) );
		$this->pickup_warehouse        = $this->get_option( 'pickup_warehouse', '' );
		$this->service_url             = $this->get_option( 'service_url', '' );
		$this->rate_display_mode       = $this->get_option( 'rate_display_mode', ! empty( $general['rate_display_mode'] ) ? $general['rate_display_mode'] : 'priority' );
		$this->fallback_fee            = floatval( $this->get_option( 'fallback_fee', '60' ) );
		$this->min_weight              = floatval( $this->get_option( 'min_weight', '500' ) );
		$this->free_shipping_threshold = floatval( $this->get_option( 'free_shipping_threshold', '0' ) );
		$this->realtime_rates          = $this->get_option( 'realtime_rates', 'yes' );
		$this->flat_rate_title         = $this->get_option( 'flat_rate_title', __( 'Flat Rate', 'sellocloud' ) );
		$this->flat_rate_fee           = floatval( $this->get_option( 'flat_rate_fee', '40' ) );

		add_action( 'woocommerce_update_options_shipping_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Save shipping method settings in WooCommerce without silently altering global API consent.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function process_admin_options() {
		return parent::process_admin_options();
	}

	/**
	 * Define zone & global shipping method fields.
	 *
	 * @since 1.0.0
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'                 => array(
				'title'   => __( 'Enable SelloCloud Shipping', 'sellocloud' ),
				'type'    => 'checkbox',
				'label'   => __( 'Calculate live courier rates at Cart and Checkout', 'sellocloud' ),
				'default' => 'yes',
			),
			'realtime_rates'          => array(
				'title'   => __( 'Realtime Rates', 'sellocloud' ),
				'type'    => 'checkbox',
				'label'   => __( 'Fetch real-time courier rates from SelloCloud (when unchecked, Flat Rate applies)', 'sellocloud' ),
				'default' => 'yes',
			),
			'flat_rate_title'         => array(
				'title'       => __( 'Flat Rate Title', 'sellocloud' ),
				'type'        => 'text',
				'description' => __( 'Shipping method title displayed at checkout when Realtime Rates is unchecked.', 'sellocloud' ),
				'default'     => __( 'Flat Rate', 'sellocloud' ),
				'desc_tip'    => true,
			),
			'flat_rate_fee'           => array(
				'title'       => __( 'Flat Shipping Rate (₹)', 'sellocloud' ),
				'type'        => 'price',
				'description' => __( 'Flat shipping charge applied when Realtime Rates is unchecked (₹0.00 still applies for free-shipping orders).', 'sellocloud' ),
				'default'     => '40',
				'desc_tip'    => true,
			),
			'title'                   => array(
				'title'       => __( 'Method Title', 'sellocloud' ),
				'type'        => 'text',
				'description' => __( 'Fallback method label when courier name is unavailable.', 'sellocloud' ),
				'default'     => __( 'Express Delivery', 'sellocloud' ),
				'desc_tip'    => true,
			),
			'rate_display_mode'       => array(
				'title'       => __( 'Checkout Rate Display', 'sellocloud' ),
				'type'        => 'select',
				'description' => __( 'Choose whether shoppers see only the recommended top-priority courier or can pick from all serviceable couriers.', 'sellocloud' ),
				'default'     => 'priority',
				'options'     => array(
					'priority'     => __( 'Recommended Courier Only (SelloCloud Priority Engine)', 'sellocloud' ),
					'all_couriers' => __( 'Show All Serviceable Couriers at Checkout', 'sellocloud' ),
				),
				'desc_tip'    => true,
			),
			'pickup_warehouse'        => array(
				'title'       => __( 'Source / Pickup Warehouse', 'sellocloud' ),
				'type'        => 'select',
				'description' => __( 'Dispatch warehouse for rate estimation. Configure & sync warehouses under WooCommerce > SelloCloud.', 'sellocloud' ),
				'default'     => '',
				'options'     => $this->get_warehouse_dropdown_options(),
				'desc_tip'    => true,
			),
			'free_shipping_threshold' => array(
				'title'       => __( 'Free Shipping Minimum Order Amount', 'sellocloud' ),
				'type'        => 'number',
				'description' => __( 'Optional subtotal threshold for store-wide Free Shipping (set 0 to disable).', 'sellocloud' ),
				'default'     => '0',
				'desc_tip'    => true,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
			'min_weight'              => array(
				'title'       => __( 'Default Minimum Item Weight (Grams)', 'sellocloud' ),
				'type'        => 'number',
				'description' => __( 'Applied per quantity when a product has no weight configured.', 'sellocloud' ),
				'default'     => '500',
				'desc_tip'    => true,
				'custom_attributes' => array(
					'min'  => '1',
					'step' => '1',
				),
			),
			'fallback_fee'            => array(
				'title'       => __( 'Fallback Shipping Fee', 'sellocloud' ),
				'type'        => 'number',
				'description' => __( 'Flat backup fee applied only if SelloCloud API is unreachable. Set 0 to hide rate on failure.', 'sellocloud' ),
				'default'     => '60',
				'desc_tip'    => true,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
		);

		$this->instance_form_fields = $this->form_fields;
	}

	/**
	 * Build pickup warehouse options using cached or opted-in SelloCloud data.
	 *
	 * @return array
	 * @since 1.0.0
	 */
	private function get_warehouse_dropdown_options() {
		$options = array(
			'' => __( '-- Auto-Detect Nearest Warehouse --', 'sellocloud' ),
		);

		if ( ! is_admin() ) {
			return $options;
		}

		$warehouses = SCWOO_API_Client::get_warehouses( false, $this->service_url );
		if ( ! empty( $warehouses ) ) {
			foreach ( $warehouses as $wh ) {
				$city_suffix                = ! empty( $wh['city'] ) ? ' - ' . $wh['city'] : '';
				$options[ $wh['pincode'] ] = sprintf( '%s (%s%s)', $wh['name'], $wh['pincode'], $city_suffix );
			}
		}

		return $options;
	}

	/**
	 * Resolve and cache shipping rate payload for a WooCommerce package.
	 *
	 * @param array $package WooCommerce cart package array.
	 * @return array
	 * @since 1.0.0
	 */
	public function fetch_or_get_cached_rate( $package = array() ) {
		if ( 'yes' !== $this->enabled || 'yes' !== $this->realtime_rates || ! SCWOO_API_Client::is_opted_in() ) {
			return array();
		}

		$destination_pincode = isset( $package['destination']['postcode'] ) ? sanitize_text_field( trim( $package['destination']['postcode'] ) ) : '';
		if ( empty( $destination_pincode ) || strlen( $destination_pincode ) > 12 || ! preg_match( '/^[a-zA-Z0-9\s\-]{3,12}$/', $destination_pincode ) ) {
			return array();
		}

		$weight_analysis         = $this->analyze_package_weights( $package );
		$all_items_free          = $weight_analysis['all_items_free'];
		$total_weight_grams      = $weight_analysis['total_weight_grams'];
		$chargeable_weight_grams = $weight_analysis['chargeable_weight_grams'];
		$order_amount            = ( WC()->cart ) ? floatval( WC()->cart->get_subtotal() ) : ( isset( $package['contents_cost'] ) ? floatval( $package['contents_cost'] ) : 0.0 );
		$is_threshold_free       = ( $this->free_shipping_threshold > 0 && $order_amount >= $this->free_shipping_threshold );
		$qualifies_free          = ( $all_items_free || $is_threshold_free );

		$effective_weight = $chargeable_weight_grams;
		if ( $qualifies_free || $effective_weight <= 0 ) {
			$effective_weight = ( $total_weight_grams > 0 ) ? $total_weight_grams : ( $this->min_weight > 0 ? $this->min_weight : 500 );
		}

		$chosen_gateway = WC()->session ? WC()->session->get( 'chosen_payment_method' ) : '';
		$payment_type   = ( 'cod' === $chosen_gateway ) ? 'COD' : 'PREPAID';

		static $request_rate_cache = array();
		$cache_key                 = md5(
			$destination_pincode . '|' .
			round( $effective_weight ) . '|' .
			$payment_type . '|' .
			$this->pickup_warehouse . '|' .
			$this->rate_display_mode . '|' .
			( $qualifies_free ? 'free' : 'paid' ) . '|' .
			$this->service_url
		);
		$rate_data = isset( $request_rate_cache[ $cache_key ] )
			? $request_rate_cache[ $cache_key ]
			: SCWOO_API_Client::get_pooled_cache( 'scwoo_rate_cache_pool', $cache_key );

		if ( false === $rate_data ) {
			if ( ! SCWOO_API_Client::allow_rate_lookup( 'checkout', 20, 60 ) ) {
				return array(
					'rate_data'      => array(),
					'qualifies_free' => $qualifies_free,
				);
			}

			$api_response = SCWOO_API_Client::calculate_shipping_rate(
				array(
					'destination_pincode' => $destination_pincode,
					'weight'              => $effective_weight,
					'payment_type'        => $payment_type,
					'order_amount'        => $order_amount,
					'pickup_pincode'      => $this->pickup_warehouse,
					'rate_display_mode'   => $this->rate_display_mode,
				),
				$this->service_url
			);

			if ( ! is_wp_error( $api_response ) && ! empty( $api_response['status'] ) && 'SUCCESS' === $api_response['status'] ) {
				$rate_data                        = $api_response;
				$request_rate_cache[ $cache_key ] = $rate_data;
				SCWOO_API_Client::set_pooled_cache( 'scwoo_rate_cache_pool', $cache_key, $rate_data, 10 * MINUTE_IN_SECONDS, 30 );
			} else {
				$rate_data = array();
			}
		} else {
			$request_rate_cache[ $cache_key ] = $rate_data;
		}

		return array(
			'rate_data'      => $rate_data,
			'qualifies_free' => $qualifies_free,
		);
	}

	/**
	 * Compute live courier rates for a WooCommerce shipping package.
	 *
	 * @param array $package WooCommerce cart package array.
	 * @since 1.0.0
	 */
	public function calculate_shipping( $package = array() ) {
		if ( 'yes' !== $this->enabled ) {
			return;
		}

		// Analyze cart items for product-level free shipping and chargeable weight.
		$weight_analysis   = $this->analyze_package_weights( $package );
		$all_items_free    = $weight_analysis['all_items_free'];
		$order_amount      = ( WC()->cart ) ? floatval( WC()->cart->get_subtotal() ) : ( isset( $package['contents_cost'] ) ? floatval( $package['contents_cost'] ) : 0.0 );
		$is_threshold_free = ( $this->free_shipping_threshold > 0 && $order_amount >= $this->free_shipping_threshold );
		$qualifies_free    = ( $all_items_free || $is_threshold_free );

		// When Realtime Rates is disabled, apply Flat Rate (or Free Shipping if eligible) without calling external API.
		if ( 'yes' !== $this->realtime_rates ) {
			$flat_title = ! empty( $this->flat_rate_title ) ? $this->flat_rate_title : __( 'Flat Rate', 'sellocloud' );
			$flat_cost  = $qualifies_free ? 0.0 : max( 0.0, floatval( $this->flat_rate_fee ) );
			$flat_label = $qualifies_free
				? sprintf( '%s — %s', $flat_title, __( 'Free', 'sellocloud' ) )
				: $flat_title;

			$this->add_rate(
				array(
					'id'       => $this->get_rate_id(),
					'label'    => $flat_label,
					'cost'     => $flat_cost,
					'taxes'    => '',
					'calc_tax' => 'per_order',
				)
			);
			return;
		}

		if ( ! SCWOO_API_Client::is_opted_in() ) {
			return;
		}

		$destination_pincode = isset( $package['destination']['postcode'] ) ? sanitize_text_field( trim( $package['destination']['postcode'] ) ) : '';
		if ( empty( $destination_pincode ) ) {
			return;
		}

		$resolved  = $this->fetch_or_get_cached_rate( $package );
		$rate_data = ! empty( $resolved['rate_data'] ) ? $resolved['rate_data'] : array();

		if ( ! empty( $rate_data['status'] ) && 'SUCCESS' === $rate_data['status'] && ! empty( $rate_data['response'] ) ) {
			$info = $rate_data['response'];
			if ( empty( $info['serviceable'] ) ) {
				return;
			}

			$info['is_free_shipping'] = $qualifies_free;
			if ( WC()->session ) {
				WC()->session->set( 'scwoo_last_rate_info', $info );
			}

			$days = ! empty( $info['estimated_delivery_days'] ) ? absint( $info['estimated_delivery_days'] ) : 3;

			// Support showing all serviceable couriers when enabled (Shiprocket-parity multi-carrier selection).
			if ( 'all_couriers' === $this->rate_display_mode && ! $qualifies_free && ! empty( $info['available_couriers'] ) && is_array( $info['available_couriers'] ) ) {
				foreach ( $info['available_couriers'] as $idx => $courier_opt ) {
					$c_key   = ! empty( $courier_opt['courier_key'] ) ? sanitize_key( $courier_opt['courier_key'] ) : 'c' . $idx;
					$c_name  = ! empty( $courier_opt['courier_name'] ) ? sanitize_text_field( $courier_opt['courier_name'] ) : $this->title;
					$c_price = isset( $courier_opt['shipping_charge'] ) ? floatval( $courier_opt['shipping_charge'] ) : 0.0;

					/* translators: 1: Courier name, 2: Estimated delivery days */
					$label = sprintf( __( '%1$s (Est. %2$d Days)', 'sellocloud' ), $c_name, $days );

					$this->add_rate(
						array(
							'id'        => $this->get_rate_id( $c_key ),
							'label'     => $label,
							'cost'      => $c_price,
							'taxes'     => '',
							'calc_tax'  => 'per_order',
							'meta_data' => array(
								'_scwoo_courier_key'  => $c_key,
								'_scwoo_courier_name' => $c_name,
							),
						)
					);
				}
				return;
			}

			$courier_name = ! empty( $info['courier_name'] ) ? sanitize_text_field( $info['courier_name'] ) : $this->title;
			$charge       = ! empty( $info['shipping_charge'] ) ? floatval( $info['shipping_charge'] ) : 0.0;

			if ( $qualifies_free ) {
				$charge = 0.0;
				/* translators: 1: Courier name, 2: Estimated delivery days */
				$label = sprintf( __( 'Delivery (%1$s - Est. %2$d Days) — Free', 'sellocloud' ), $courier_name, $days );
			} else {
				/* translators: 1: Courier name, 2: Estimated delivery days */
				$label = sprintf( __( 'Delivery (%1$s - Est. %2$d Days)', 'sellocloud' ), $courier_name, $days );
			}

			$this->add_rate(
				array(
					'id'       => $this->get_rate_id(),
					'label'    => $label,
					'cost'     => $charge,
					'taxes'    => '',
					'calc_tax' => 'per_order',
				)
			);
			return;
		}

		// API fallback fee if configured.
		if ( $this->fallback_fee > 0 || $qualifies_free ) {
			$fallback_cost = $qualifies_free ? 0.0 : $this->fallback_fee;
			$fallback_text = $qualifies_free
				? sprintf( '%s — %s', $this->title, __( 'Free', 'sellocloud' ) )
				: sprintf( '%s (%s)', $this->title, __( 'Standard', 'sellocloud' ) );

			$this->add_rate(
				array(
					'id'       => $this->get_rate_id(),
					'label'    => $fallback_text,
					'cost'     => $fallback_cost,
					'taxes'    => '',
					'calc_tax' => 'per_order',
				)
			);
		}
	}

	/**
	 * Convert a product/cart weight to grams using WooCommerce store unit settings.
	 *
	 * @param float  $weight Raw numeric weight.
	 * @param string $unit   WooCommerce unit ('kg', 'lbs', 'oz', 'g').
	 * @return float
	 * @since 1.0.0
	 */
	private function convert_to_grams( $weight, $unit ) {
		switch ( $unit ) {
			case 'kg':
				return $weight * 1000.0;
			case 'lbs':
				return $weight * 453.592;
			case 'oz':
				return $weight * 28.3495;
			default:
				return $weight;
		}
	}

	/**
	 * Inspect cart package contents for weight and product-level free shipping exemptions.
	 *
	 * @param array $package WooCommerce shipping package.
	 * @return array
	 * @since 1.0.0
	 */
	private function analyze_package_weights( array $package ) {
		$unit                    = strtolower( get_option( 'woocommerce_weight_unit', 'kg' ) );
		$total_weight_grams      = 0.0;
		$chargeable_weight_grams = 0.0;
		$has_free_items          = false;
		$has_paid_items          = false;
		$default_item_weight     = ( $this->min_weight > 0 ) ? $this->min_weight : 500.0;

		if ( ! empty( $package['contents'] ) ) {
			foreach ( $package['contents'] as $item ) {
				$product = isset( $item['data'] ) ? $item['data'] : null;
				if ( ! $product || ! is_a( $product, 'WC_Product' ) ) {
					continue;
				}
				$qty = isset( $item['quantity'] ) ? max( 1, absint( $item['quantity'] ) ) : 1;

				$shipping_class = $product->get_shipping_class();
				$is_free_class  = ! empty( $shipping_class ) && ( false !== strpos( strtolower( $shipping_class ), 'free' ) );
				$is_free_meta   = ( 'yes' === $product->get_meta( '_scwoo_free_shipping' ) )
					|| ( 'yes' === $product->get_meta( '_sellocloud_free_shipping' ) );

				if ( ! $is_free_meta && $product->is_type( 'variation' ) ) {
					$parent_product = wc_get_product( $product->get_parent_id() );
					if ( $parent_product ) {
						$is_free_meta = ( 'yes' === $parent_product->get_meta( '_scwoo_free_shipping' ) )
							|| ( 'yes' === $parent_product->get_meta( '_sellocloud_free_shipping' ) );
					}
				}

				$raw_weight        = floatval( $product->get_weight() );
				$item_weight_grams = ( $raw_weight > 0 )
					? ( $this->convert_to_grams( $raw_weight, $unit ) * $qty )
					: ( $default_item_weight * $qty );

				$total_weight_grams += $item_weight_grams;

				if ( $is_free_class || $is_free_meta ) {
					$has_free_items = true;
				} else {
					$has_paid_items           = true;
					$chargeable_weight_grams += $item_weight_grams;
				}
			}
		} elseif ( WC()->cart ) {
			$total_weight_grams      = $this->convert_to_grams( floatval( WC()->cart->get_cart_contents_weight() ), $unit );
			$chargeable_weight_grams = $total_weight_grams;
			$has_paid_items          = true;
		}

		return array(
			'all_items_free'          => ( $has_free_items && ! $has_paid_items ),
			'total_weight_grams'      => $total_weight_grams,
			'chargeable_weight_grams' => $chargeable_weight_grams,
		);
	}
}

/**
 * Optionally default checkout shipping method selection to SelloCloud when enabled.
 *
 * @param string $default Default chosen rate ID.
 * @param array  $rates   Available shipping rates.
 * @return string
 * @since 1.0.0
 */
function scwoo_default_chosen_shipping_method( $default, $rates ) {
	$settings = get_option( 'scwoo_general_settings', array() );
	if ( isset( $settings['auto_select_rate'] ) && empty( $settings['auto_select_rate'] ) ) {
		return $default;
	}
	if ( ! empty( $rates ) ) {
		foreach ( $rates as $rate_id => $rate ) {
			if ( 0 === strpos( $rate_id, 'scwoo_shipping' ) ) {
				return $rate_id;
			}
		}
	}
	return $default;
}
add_filter( 'woocommerce_shipping_chosen_method', 'scwoo_default_chosen_shipping_method', 10, 2 );

/**
 * Optionally restrict COD payment gateway at checkout if destination pincode does not support COD.
 *
 * @param array $gateways Available payment gateways.
 * @return array
 * @since 1.0.0
 */
function scwoo_filter_cod_payment_gateway( $gateways ) {
	if ( is_admin() || ! function_exists( 'is_checkout' ) || ! is_checkout() || ! WC()->session ) {
		return $gateways;
	}
	$settings = get_option( 'scwoo_general_settings', array() );
	if ( empty( $settings['restrict_cod_unserviceable'] ) ) {
		return $gateways;
	}
	$info = WC()->session->get( 'scwoo_last_rate_info' );
	if ( is_array( $info ) && isset( $info['cod_serviceable'] ) && false === $info['cod_serviceable'] ) {
		unset( $gateways['cod'] );
	}
	return $gateways;
}
add_filter( 'woocommerce_available_payment_gateways', 'scwoo_filter_cod_payment_gateway', 20 );
