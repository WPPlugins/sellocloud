<?php
/**
 * SelloCloud REST API Client.
 *
 * Handles communication between WooCommerce and SelloCloud ERP APIs
 * with explicit merchant opt-in and WooCommerce logger support.
 *
 * @package SelloCloud_Shipping_For_WooCommerce
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class SCWOO_API_Client.
 */
class SCWOO_API_Client {

	/**
	 * Retrieve normalized SelloCloud base service URL (e.g. https://cloud.sellocloud.com/ERP).
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_service_base_url() {
		$service_url = '';

		if ( defined( 'SCWOO_SERVICE_URL' ) && SCWOO_SERVICE_URL ) {
			$service_url = SCWOO_SERVICE_URL;
		} elseif ( defined( 'SCWOO_DEFAULT_SERVICE_URL' ) && SCWOO_DEFAULT_SERVICE_URL ) {
			$service_url = SCWOO_DEFAULT_SERVICE_URL;
		}

		if ( empty( $service_url ) && self::is_opted_in() ) {
			$service_url = self::discover_url_from_wc_webhooks();
		}

		return self::normalize_base_url( $service_url );
	}

	/**
	 * Strip trailing endpoint suffixes to obtain the clean SelloCloud base URL.
	 *
	 * @param string $url Raw URL input.
	 * @return string
	 * @since 1.0.0
	 */
	public static function normalize_base_url( $url ) {
		if ( empty( $url ) ) {
			return '';
		}
		$url = trim( $url );
		if ( false !== stripos( $url, 'app.sellocloud.com' ) ) {
			$url = str_ireplace( 'app.sellocloud.com', 'cloud.sellocloud.com', $url );
		}

		$markers = array(
			'/woocommerce/shipping-rate',
			'/woocommerce/warehouses',
			'/woocommerce/connection-status',
			'/woocommerce/auth',
			'/woocommerce/callback',
			'/webhooks/woocommerce',
		);

		foreach ( $markers as $marker ) {
			$pos = strpos( $url, $marker );
			if ( false !== $pos ) {
				$url = substr( $url, 0, $pos );
				break;
			}
		}

		$clean = untrailingslashit( esc_url_raw( $url ) );
		if ( preg_match( '#^https?://[^/]+$#i', $clean ) ) {
			$clean .= '/ERP';
		}

		return $clean;
	}

	/**
	 * Build an endpoint URL under SelloCloud /woocommerce/*.
	 *
	 * @param string $path Endpoint path starting with slash, e.g. /woocommerce/shipping-rate.
	 * @param string $base Optional override base URL.
	 * @return string
	 * @since 1.0.0
	 */
	public static function build_endpoint_url( $path, $base = '' ) {
		$resolved_base = ! empty( $base ) ? self::normalize_base_url( $base ) : self::get_service_base_url();
		if ( empty( $resolved_base ) ) {
			return '';
		}
		return $resolved_base . '/' . ltrim( $path, '/' );
	}

	/**
	 * Auto-discover SelloCloud base URL from registered WooCommerce webhooks via WC Data Store (no raw SQL).
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function discover_url_from_wc_webhooks() {
		$cached = get_transient( 'scwoo_discovered_service_url' );
		if ( ! empty( $cached ) ) {
			return $cached;
		}

		$discovered = '';
		if ( class_exists( 'WC_Data_Store' ) ) {
			try {
				$data_store  = WC_Data_Store::load( 'webhook' );
				$webhook_ids = method_exists( $data_store, 'search_webhooks' )
					? $data_store->search_webhooks( array( 'limit' => 25, 'status' => 'active' ) )
					: array();

				if ( ! empty( $webhook_ids ) && function_exists( 'wc_get_webhook' ) ) {
					foreach ( $webhook_ids as $wid ) {
						$webhook = wc_get_webhook( $wid );
						if ( $webhook && method_exists( $webhook, 'get_delivery_url' ) ) {
							$delivery_url = $webhook->get_delivery_url();
							if ( false !== strpos( $delivery_url, '/webhooks/woocommerce' ) || false !== strpos( $delivery_url, '/woocommerce/webhook' ) ) {
								$discovered = self::normalize_base_url( $delivery_url );
								break;
							}
						}
					}
				}
			} catch ( Exception $e ) {
				self::log( 'webhook_discovery_failed', 'debug' );
			}
		}

		if ( ! empty( $discovered ) ) {
			set_transient( 'scwoo_discovered_service_url', $discovered, HOUR_IN_SECONDS );
		}

		return $discovered;
	}

	/**
	 * Check whether the store admin has explicitly opted into SelloCloud API calls.
	 *
	 * Never relies on legacy webhooks or past connection state when api_consent is unchecked.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function is_opted_in() {
		$settings = get_option( 'scwoo_general_settings', array() );
		return ! empty( $settings['api_consent'] );
	}

	/**
	 * Retrieve a cached entry from a bounded transient pool (prevents unbounded wp_options growth).
	 *
	 * @param string $pool_name Transient pool key.
	 * @param string $item_key  Deterministic item hash key.
	 * @return mixed|false
	 * @since 1.0.0
	 */
	public static function get_pooled_cache( $pool_name, $item_key ) {
		$pool = get_transient( $pool_name );
		if ( ! is_array( $pool ) || ! isset( $pool[ $item_key ] ) || ! is_array( $pool[ $item_key ] ) ) {
			return false;
		}
		$entry = $pool[ $item_key ];
		if ( empty( $entry['exp'] ) || time() > intval( $entry['exp'] ) ) {
			return false;
		}
		return isset( $entry['val'] ) ? $entry['val'] : false;
	}

	/**
	 * Store a cached entry inside a bounded transient pool with LRU/TTL eviction.
	 *
	 * @param string $pool_name   Transient pool key.
	 * @param string $item_key    Deterministic item hash key.
	 * @param mixed  $value       Serializable payload to cache.
	 * @param int    $ttl_seconds Entry TTL in seconds.
	 * @param int    $max_entries Maximum entries retained in the pool.
	 * @since 1.0.0
	 */
	public static function set_pooled_cache( $pool_name, $item_key, $value, $ttl_seconds = 600, $max_entries = 30 ) {
		$pool = get_transient( $pool_name );
		if ( ! is_array( $pool ) ) {
			$pool = array();
		}

		$now = time();
		foreach ( $pool as $k => $entry ) {
			if ( ! is_array( $entry ) || empty( $entry['exp'] ) || $now > intval( $entry['exp'] ) ) {
				unset( $pool[ $k ] );
			}
		}

		unset( $pool[ $item_key ] );
		while ( count( $pool ) >= absint( $max_entries ) ) {
			array_shift( $pool );
		}

		$pool[ $item_key ] = array(
			'val' => $value,
			'exp' => $now + absint( $ttl_seconds ),
		);
		set_transient( $pool_name, $pool, absint( $ttl_seconds ) );
	}

	/**
	 * Enforce a lightweight per-visitor rate limit for uncached public lookups.
	 *
	 * Uses a single bounded transient bucket so flooding cannot exhaust wp_options.
	 *
	 * @param string $scope          Rate-limit bucket scope ('pincode' or 'checkout').
	 * @param int    $max_requests   Maximum uncached remote requests allowed per window.
	 * @param int    $window_seconds Sliding window duration in seconds.
	 * @return bool True if lookup is permitted, false when throttled.
	 * @since 1.0.0
	 */
	public static function allow_rate_lookup( $scope = 'public', $max_requests = 20, $window_seconds = 60 ) {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'cli';
		$id = md5( sanitize_key( $scope ) . '|' . $ip );

		$buckets = get_transient( 'scwoo_rl_pool' );
		if ( ! is_array( $buckets ) ) {
			$buckets = array();
		}

		$now = time();
		foreach ( $buckets as $k => $bucket ) {
			if ( ! is_array( $bucket ) || empty( $bucket['reset'] ) || $now > intval( $bucket['reset'] ) ) {
				unset( $buckets[ $k ] );
			}
		}

		while ( count( $buckets ) >= 50 && ! isset( $buckets[ $id ] ) ) {
			array_shift( $buckets );
		}

		if ( ! isset( $buckets[ $id ] ) ) {
			$buckets[ $id ] = array(
				'count' => 1,
				'reset' => $now + absint( $window_seconds ),
			);
			set_transient( 'scwoo_rl_pool', $buckets, absint( $window_seconds ) );
			return true;
		}

		if ( intval( $buckets[ $id ]['count'] ) >= absint( $max_requests ) ) {
			return false;
		}

		$buckets[ $id ]['count'] = intval( $buckets[ $id ]['count'] ) + 1;
		set_transient( 'scwoo_rl_pool', $buckets, absint( $window_seconds ) );
		return true;
	}

	/**
	 * Mark API consent active once merchant configures or saves settings.
	 *
	 * @since 1.0.0
	 */
	public static function mark_opted_in() {
		$settings                = get_option( 'scwoo_general_settings', array() );
		$settings['api_consent'] = 1;
		update_option( 'scwoo_general_settings', $settings );
	}

	/**
	 * Retrieve or generate a server-side per-store verification secret (never exposed to browser JS/HTML).
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_or_create_connect_secret() {
		$secret = get_option( 'scwoo_connect_secret', '' );
		if ( empty( $secret ) || strlen( $secret ) < 16 ) {
			$secret = function_exists( 'wp_generate_password' )
				? wp_generate_password( 32, false, false )
				: bin2hex( random_bytes( 16 ) );
			update_option( 'scwoo_connect_secret', $secret, false );
		}
		return $secret;
	}

	/**
	 * Build 1-click WooCommerce REST authorization URL for connecting store to SelloCloud.
	 *
	 * @param string $client_key Optional SelloCloud merchant client key.
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_oauth_connect_url( $client_key = '' ) {
		$base = self::get_service_base_url();
		if ( empty( $base ) ) {
			return '';
		}

		$store_url  = untrailingslashit( home_url() );
		$return_url = add_query_arg(
			array(
				'page'          => 'scwoo-settings',
				'scwoo_auth_cb' => '1',
				'_scwoo_nonce'  => wp_create_nonce( 'scwoo_oauth_return' ),
			),
			admin_url( 'admin.php' )
		);

		$callback_args = array(
			'store_url' => $store_url,
			'wp_secret' => self::get_or_create_connect_secret(),
		);
		if ( ! empty( $client_key ) ) {
			$callback_args['erp_client_key'] = sanitize_text_field( $client_key );
		}
		$callback_url = add_query_arg( $callback_args, $base . '/woocommerce/callback' );

		$auth_args = array(
			'app_name'     => 'SelloCloud',
			'scope'        => 'read_write',
			'user_id'      => ! empty( $client_key ) ? sanitize_text_field( $client_key ) : 'woocommerce',
			'return_url'   => $return_url,
			'callback_url' => $callback_url,
		);

		return add_query_arg( $auth_args, $store_url . '/wc-auth/v1/authorize' );
	}

	/**
	 * Build the seamless SelloCloud Connect & Onboarding Bridge URL.
	 *
	 * @param array  $profile  Optional store/merchant profile fields to prefill.
	 * @param string $base_url Optional override service URL.
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_connect_bridge_url( array $profile = array(), $base_url = '' ) {
		$endpoint = self::build_endpoint_url( '/woocommerce/connect', $base_url );
		if ( empty( $endpoint ) ) {
			return '';
		}

		$store_url  = untrailingslashit( home_url() );
		$return_url = add_query_arg(
			array(
				'page'          => 'scwoo-settings',
				'scwoo_auth_cb' => '1',
				'_scwoo_nonce'  => wp_create_nonce( 'scwoo_oauth_return' ),
			),
			admin_url( 'admin.php' )
		);

		$args = array(
			'store_url'  => $store_url,
			'return_url' => $return_url,
			'wp_secret'  => self::get_or_create_connect_secret(),
		);

		$allowed_keys = array( 'client_key', 'company_name', 'concern_person', 'email', 'mobile', 'city' );
		foreach ( $allowed_keys as $k ) {
			if ( ! empty( $profile[ $k ] ) ) {
				$args[ $k ] = sanitize_text_field( $profile[ $k ] );
			}
		}

		return add_query_arg( $args, $endpoint );
	}

	/**
	 * Build the SelloCloud merchant onboarding / signup URL.
	 *
	 * @param string $base_url Optional override service URL.
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_signup_url( $base_url = '' ) {
		return self::build_endpoint_url( '/nav/facility/onBoarding', $base_url );
	}

	/**
	 * Call SelloCloud live shipping rate & pincode serviceability API.
	 *
	 * @param array  $params   Request payload parameters.
	 * @param string $base_url Optional override base URL.
	 * @return array|WP_Error
	 * @since 1.0.0
	 */
	public static function calculate_shipping_rate( array $params, $base_url = '' ) {
		if ( ! self::is_opted_in() ) {
			return new WP_Error( 'scwoo_not_opted_in', __( 'SelloCloud API calls require explicit merchant consent.', 'sellocloud' ) );
		}
		$endpoint = self::build_endpoint_url( '/woocommerce/shipping-rate', $base_url );
		if ( empty( $endpoint ) ) {
			return new WP_Error( 'scwoo_missing_url', __( 'SelloCloud Service URL is not configured.', 'sellocloud' ) );
		}

		$settings   = get_option( 'scwoo_general_settings', array() );
		$client_key = ! empty( $settings['client_key'] ) ? sanitize_text_field( $settings['client_key'] ) : '';

		$payload = array(
			'store_url'           => untrailingslashit( home_url() ),
			'destination_pincode' => isset( $params['destination_pincode'] ) ? sanitize_text_field( $params['destination_pincode'] ) : '',
			'weight'              => isset( $params['weight'] ) ? floatval( $params['weight'] ) : 500,
			'payment_type'        => isset( $params['payment_type'] ) ? sanitize_text_field( $params['payment_type'] ) : 'PREPAID',
			'order_amount'        => isset( $params['order_amount'] ) ? floatval( $params['order_amount'] ) : 0,
		);

		if ( ! empty( $client_key ) ) {
			$payload['client_key'] = $client_key;
		}
		if ( ! empty( $params['pickup_pincode'] ) ) {
			$payload['pickup_pincode'] = sanitize_text_field( $params['pickup_pincode'] );
		}
		if ( ! empty( $params['rate_display_mode'] ) ) {
			$payload['rate_display_mode'] = sanitize_text_field( $params['rate_display_mode'] );
		}

		return self::post_json( $endpoint, $payload, 8 );
	}

	/**
	 * Retrieve stored SelloCloud plugin authentication token.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_plugin_token() {
		$status = get_option( 'scwoo_connection_status', array() );
		if ( ! empty( $status['plugin_token'] ) ) {
			return sanitize_text_field( $status['plugin_token'] );
		}
		$settings = get_option( 'scwoo_general_settings', array() );
		return ! empty( $settings['plugin_token'] ) ? sanitize_text_field( $settings['plugin_token'] ) : '';
	}

	/**
	 * Fetch live scan timeline events for an order or AWB from SelloCloud.
	 *
	 * @param string $awb      AWB / tracking number.
	 * @param string $order_id WooCommerce order ID or number.
	 * @return array|WP_Error
	 * @since 1.0.0
	 */
	public static function fetch_tracking_events( $awb = '', $order_id = '' ) {
		if ( ! self::is_opted_in() ) {
			return new WP_Error( 'scwoo_not_opted_in', __( 'SelloCloud integration is not connected.', 'sellocloud' ) );
		}
		$endpoint = self::build_endpoint_url( '/woocommerce/order/tracking-events' );
		if ( empty( $endpoint ) ) {
			return new WP_Error( 'scwoo_missing_url', __( 'SelloCloud Service URL is not configured.', 'sellocloud' ) );
		}
		return self::post_json(
			$endpoint,
			array(
				'store_url' => untrailingslashit( home_url() ),
				'awb'       => sanitize_text_field( $awb ),
				'order_id'  => sanitize_text_field( $order_id ),
			),
			15
		);
	}

	/**
	 * Book / fulfill a WooCommerce order in SelloCloud and assign courier AWB.
	 *
	 * @param int|string $wc_order_id    WooCommerce order ID.
	 * @param string     $pickup_pincode Optional warehouse pincode or key.
	 * @return array|WP_Error
	 * @since 1.0.0
	 */
	public static function ship_order( $wc_order_id, $pickup_pincode = '' ) {
		if ( ! self::is_opted_in() ) {
			return new WP_Error( 'scwoo_not_opted_in', __( 'Please enable API Data Consent in WooCommerce > SelloCloud before shipping orders.', 'sellocloud' ) );
		}
		$endpoint = self::build_endpoint_url( '/woocommerce/order/ship' );
		if ( empty( $endpoint ) ) {
			return new WP_Error( 'scwoo_missing_url', __( 'SelloCloud Service URL is not configured.', 'sellocloud' ) );
		}
		$payload = array(
			'store_url'   => untrailingslashit( home_url() ),
			'wc_order_id' => (string) absint( $wc_order_id ),
		);
		if ( ! empty( $pickup_pincode ) ) {
			$payload['pickup_pincode'] = sanitize_text_field( $pickup_pincode );
		}
		return self::post_json( $endpoint, $payload, 30 );
	}

	/**
	 * Cancel a previously booked shipment in SelloCloud.
	 *
	 * @param int|string $wc_order_id WooCommerce order ID.
	 * @param string     $awb         AWB number.
	 * @param string     $reason      Cancellation reason.
	 * @return array|WP_Error
	 * @since 1.0.0
	 */
	public static function cancel_order_shipment( $wc_order_id = '', $awb = '', $reason = '' ) {
		if ( ! self::is_opted_in() ) {
			return new WP_Error( 'scwoo_not_opted_in', __( 'Please enable API Data Consent in WooCommerce > SelloCloud before cancelling shipments.', 'sellocloud' ) );
		}
		$endpoint = self::build_endpoint_url( '/woocommerce/order/cancel' );
		if ( empty( $endpoint ) ) {
			return new WP_Error( 'scwoo_missing_url', __( 'SelloCloud Service URL is not configured.', 'sellocloud' ) );
		}
		return self::post_json(
			$endpoint,
			array(
				'store_url'   => untrailingslashit( home_url() ),
				'wc_order_id' => ! empty( $wc_order_id ) ? (string) absint( $wc_order_id ) : '',
				'awb'         => sanitize_text_field( $awb ),
				'reason'      => ! empty( $reason ) ? sanitize_text_field( $reason ) : __( 'Cancelled from WooCommerce Admin', 'sellocloud' ),
			),
			20
		);
	}

	/**
	 * Fetch binary PDF shipping label stream from SelloCloud for an order or AWB.
	 *
	 * @param int|string $wc_order_id WooCommerce order ID.
	 * @param string     $awb         AWB number.
	 * @return string|WP_Error Raw PDF bytes on success.
	 * @since 1.0.0
	 */
	public static function fetch_order_label_pdf( $wc_order_id = '', $awb = '' ) {
		if ( ! self::is_opted_in() ) {
			return new WP_Error( 'scwoo_not_opted_in', __( 'Please enable API Data Consent in WooCommerce > SelloCloud before downloading labels.', 'sellocloud' ) );
		}
		$endpoint = self::build_endpoint_url( '/woocommerce/order/label' );
		if ( empty( $endpoint ) ) {
			return new WP_Error( 'scwoo_missing_url', __( 'SelloCloud Service URL is not configured.', 'sellocloud' ) );
		}

		$token   = self::get_plugin_token();
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/pdf,application/json',
		);
		if ( ! empty( $token ) ) {
			$headers['X-SelloCloud-Token'] = $token;
		}

		$raw = wp_remote_post(
			$endpoint,
			array(
				'timeout' => 25,
				'headers' => $headers,
				'body'    => wp_json_encode(
					array(
						'store_url'   => untrailingslashit( home_url() ),
						'wc_order_id' => ! empty( $wc_order_id ) ? (string) absint( $wc_order_id ) : '',
						'awb'         => sanitize_text_field( $awb ),
					)
				),
			)
		);

		if ( is_wp_error( $raw ) ) {
			return $raw;
		}

		$code         = wp_remote_retrieve_response_code( $raw );
		$content_type = wp_remote_retrieve_header( $raw, 'content-type' );
		$body         = wp_remote_retrieve_body( $raw );

		if ( 200 === $code && false !== strpos( strtolower( (string) $content_type ), 'application/pdf' ) && ! empty( $body ) ) {
			return $body;
		}

		$err = json_decode( $body, true );
		$msg = ( is_array( $err ) && ! empty( $err['message'] ) )
			? sanitize_text_field( $err['message'] )
			: __( 'Unable to generate shipping label PDF.', 'sellocloud' );
		return new WP_Error( 'scwoo_label_failed', $msg );
	}

	/**
	 * Fetch warehouse list from connected SelloCloud account.
	 *
	 * @param bool   $force_refresh Bypass transient cache when true.
	 * @param string $base_url      Optional override base URL.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_warehouses( $force_refresh = false, $base_url = '' ) {
		if ( ! self::is_opted_in() ) {
			return array();
		}
		if ( ! $force_refresh ) {
			$cached = get_transient( 'scwoo_warehouses_cache' );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$endpoint = self::build_endpoint_url( '/woocommerce/warehouses', $base_url );
		if ( empty( $endpoint ) ) {
			return array();
		}

		$response = self::post_json(
			$endpoint,
			array( 'store_url' => untrailingslashit( home_url() ) ),
			10
		);

		if ( is_wp_error( $response ) ) {
			return array();
		}

		if ( ! empty( $response['status'] ) && 'SUCCESS' === $response['status'] && ! empty( $response['response'] ) && is_array( $response['response'] ) ) {
			$warehouses = array();
			foreach ( $response['response'] as $wh ) {
				$pin = ! empty( $wh['pincode'] ) ? sanitize_text_field( $wh['pincode'] ) : '';
				if ( empty( $pin ) ) {
					continue;
				}
				$warehouses[] = array(
					'name'    => ! empty( $wh['name'] ) ? sanitize_text_field( $wh['name'] ) : __( 'Warehouse', 'sellocloud' ),
					'pincode' => $pin,
					'city'    => ! empty( $wh['city'] ) ? sanitize_text_field( $wh['city'] ) : '',
					'state'   => ! empty( $wh['state'] ) ? sanitize_text_field( $wh['state'] ) : '',
				);
			}
			set_transient( 'scwoo_warehouses_cache', $warehouses, 30 * MINUTE_IN_SECONDS );
			return $warehouses;
		}

		return array();
	}

	/**
	 * Verify WooCommerce store connection status in SelloCloud.
	 *
	 * @param string $client_key Optional SelloCloud client key.
	 * @param string $base_url   Optional override base URL.
	 * @return array|WP_Error
	 * @since 1.0.0
	 */
	public static function check_connection_status( $client_key = '', $base_url = '' ) {
		$endpoint = self::build_endpoint_url( '/woocommerce/connection-status', $base_url );
		if ( empty( $endpoint ) ) {
			return new WP_Error( 'scwoo_missing_url', __( 'SelloCloud Service URL is not configured.', 'sellocloud' ) );
		}

		$query_args = array(
			'store_url' => untrailingslashit( home_url() ),
		);
		if ( ! empty( $client_key ) ) {
			$query_args['user_id'] = sanitize_text_field( $client_key );
		}

		$request_url = add_query_arg( $query_args, $endpoint );
		$headers     = array( 'Accept' => 'application/json' );
		$token       = self::get_plugin_token();
		if ( ! empty( $token ) ) {
			$headers['X-SelloCloud-Token'] = $token;
		}
		$secret = get_option( 'scwoo_connect_secret', '' );
		if ( ! empty( $secret ) ) {
			$headers['X-SelloCloud-Secret'] = $secret;
		}

		$raw = wp_remote_get(
			$request_url,
			array(
				'timeout' => 12,
				'headers' => $headers,
			)
		);

		if ( is_wp_error( $raw ) ) {
			self::log( 'connection_status_http_error', 'error' );
			return new WP_Error( 'scwoo_connect_failed', __( 'Could not reach SelloCloud to verify connection.', 'sellocloud' ) );
		}

		$http_code = wp_remote_retrieve_response_code( $raw );
		if ( $http_code < 200 || $http_code >= 300 ) {
			self::log( 'connection_status_non_2xx', 'error' );
			return new WP_Error( 'scwoo_http_error', __( 'Unable to verify connection with SelloCloud right now.', 'sellocloud' ) );
		}

		$body = wp_remote_retrieve_body( $raw );
		$data = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'scwoo_invalid_json', __( 'Unable to verify connection with SelloCloud.', 'sellocloud' ) );
		}

		$is_connected = ! empty( $data['status'] ) && 'SUCCESS' === $data['status'] && ! empty( $data['response']['connected'] );
		$plugin_token = ! empty( $data['response']['pluginToken'] ) ? sanitize_text_field( $data['response']['pluginToken'] ) : self::get_plugin_token();
		$verified_ck  = ! empty( $data['response']['clientKey'] ) ? sanitize_text_field( $data['response']['clientKey'] ) : sanitize_text_field( $client_key );
		$status_data  = array(
			'connected'    => $is_connected,
			'client_key'   => $verified_ck,
			'plugin_token' => $plugin_token,
			'store_url'    => ! empty( $data['response']['storeUrl'] ) ? esc_url_raw( $data['response']['storeUrl'] ) : untrailingslashit( home_url() ),
			'checked_at'   => current_time( 'mysql' ),
		);
		update_option( 'scwoo_connection_status', $status_data );

		if ( $is_connected && ! empty( $verified_ck ) ) {
			$general = get_option( 'scwoo_general_settings', array() );
			if ( is_array( $general ) && empty( $general['client_key'] ) ) {
				$general['client_key'] = $verified_ck;
				update_option( 'scwoo_general_settings', $general );
			}
		}

		return $data;
	}

	/**
	 * Execute HTTP POST with JSON payload.
	 *
	 * @param string $url     Target endpoint URL.
	 * @param array  $payload Request body array.
	 * @param int    $timeout Timeout in seconds.
	 * @return array|WP_Error
	 * @since 1.0.0
	 */
	private static function post_json( $url, array $payload, $timeout = 12 ) {
		$headers = array(
			'Content-Type' => 'application/json',
			'Accept'       => 'application/json',
		);
		$token   = self::get_plugin_token();
		if ( ! empty( $token ) ) {
			$headers['X-SelloCloud-Token'] = $token;
		}

		$raw = wp_remote_post(
			$url,
			array(
				'timeout' => absint( $timeout ),
				'headers' => $headers,
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $raw ) ) {
			self::log( 'api_post_transport_failed', 'error' );
			return new WP_Error( 'scwoo_api_error', __( 'Unable to reach SelloCloud service.', 'sellocloud' ) );
		}

		$code = wp_remote_retrieve_response_code( $raw );
		$body = wp_remote_retrieve_body( $raw );
		$data = json_decode( $body, true );

		if ( $code >= 400 || ! is_array( $data ) ) {
			self::log( 'api_post_non_2xx', 'warning' );
			return new WP_Error( 'scwoo_api_error', __( 'Unexpected response from SelloCloud.', 'sellocloud' ) );
		}

		return $data;
	}

	/**
	 * Write opaque diagnostic codes only when SCWOO_ENABLE_DIAGNOSTICS is explicitly defined on the server.
	 *
	 * @param string $message Sanitized diagnostic code.
	 * @param string $level   WC logger level (debug, info, warning, error).
	 * @since 1.0.0
	 */
	public static function log( $message, $level = 'info' ) {
		if ( ! defined( 'SCWOO_ENABLE_DIAGNOSTICS' ) || ! SCWOO_ENABLE_DIAGNOSTICS ) {
			return;
		}
		if ( function_exists( 'wc_get_logger' ) ) {
			$logger = wc_get_logger();
			$logger->log( $level, sanitize_key( $message ), array( 'source' => 'sellocloud-shipping-for-woocommerce' ) );
		}
	}
}
