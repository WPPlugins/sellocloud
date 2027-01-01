<?php
/**
 * Plugin Name:       SelloCloud
 * Description:       Connect WooCommerce to SelloCloud for live multi-courier rates, pincode serviceability & EDD checks, one-click AWB labels, and automated order tracking.
 * Version:           1.0.0
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * WC requires at least: 5.0
 * WC tested up to:    9.4
 * Author:            SelloCloud
 * Author URI:        https://www.sellocloud.com
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       sellocloud
 *
 * @package SelloCloud_Shipping_For_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

define( 'SCWOO_VERSION', '1.0.0' );
define( 'SCWOO_PLUGIN_FILE', __FILE__ );
define( 'SCWOO_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SCWOO_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'SCWOO_BASENAME', plugin_basename( __FILE__ ) );
define( 'SCWOO_DEFAULT_SERVICE_URL', 'https://cloud.sellocloud.com/ERP' );

/**
 * Declare WooCommerce HPOS, Checkout Blocks, and Product Block Editor compatibility.
 *
 * @since 1.0.0
 */
function scwoo_declare_wc_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'product_block_editor', __FILE__, true );
	}
}
add_action( 'before_woocommerce_init', 'scwoo_declare_wc_compatibility' );

/**
 * Display admin notice when WooCommerce is inactive.
 *
 * @since 1.0.0
 */
function scwoo_woocommerce_missing_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}
	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'SelloCloud requires WooCommerce to be installed and active.', 'sellocloud' );
	echo '</p></div>';
}

/**
 * Add Settings, Documentation, and Sign Up links on Plugins screen.
 *
 * @param array $links Existing plugin action links.
 * @return array
 * @since 1.0.0
 */
function scwoo_plugin_action_links( $links ) {
	$settings_url = admin_url( 'admin.php?page=scwoo-settings' );
	$docs_url     = 'https://www.sellocloud.com';
	$signup_url   = wp_nonce_url( admin_url( 'admin-post.php?action=scwoo_portal_redirect&dest=signup' ), 'scwoo_portal_redirect' );

	$custom_links = array(
		'<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Settings', 'sellocloud' ) . '</a>',
		'<a href="' . esc_url( $docs_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Documentation', 'sellocloud' ) . '</a>',
		'<a href="' . esc_url( $signup_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Sign Up', 'sellocloud' ) . '</a>',
	);
	return array_merge( $custom_links, $links );
}
add_filter( 'plugin_action_links_' . SCWOO_BASENAME, 'scwoo_plugin_action_links' );

/**
 * Load all plugin class dependencies safely (idempotent).
 *
 * @since 1.0.0
 */
function scwoo_load_dependencies() {
	require_once SCWOO_PLUGIN_DIR . 'includes/class-scwoo-api-client.php';
	require_once SCWOO_PLUGIN_DIR . 'includes/class-scwoo-admin.php';
	require_once SCWOO_PLUGIN_DIR . 'includes/class-scwoo-pincode-checker.php';
	require_once SCWOO_PLUGIN_DIR . 'includes/class-scwoo-order-tracking.php';
}

/**
 * Initialize default plugin options on activation without altering WooCommerce Shipping Zones.
 *
 * @since 1.0.0
 */
function scwoo_on_activate() {
	if ( false === get_option( 'scwoo_general_settings' ) ) {
		add_option(
			'scwoo_general_settings',
			array(
				'api_consent' => 0,
			)
		);
	}
}
register_activation_hook( __FILE__, 'scwoo_on_activate' );

/**
 * Bootstrap plugin classes once plugins are loaded.
 *
 * @since 1.0.0
 */
function scwoo_init_plugin() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', 'scwoo_woocommerce_missing_notice' );
		return;
	}

	scwoo_load_dependencies();

	SCWOO_Admin::instance();
	SCWOO_Pincode_Checker::instance();
	SCWOO_Order_Tracking::instance();
}
add_action( 'plugins_loaded', 'scwoo_init_plugin', 20 );

/**
 * Initialize and register WooCommerce shipping method class.
 *
 * @since 1.0.0
 */
function scwoo_shipping_init() {
	if ( ! class_exists( 'WC_Shipping_Method' ) ) {
		return;
	}
	scwoo_load_dependencies();
	require_once SCWOO_PLUGIN_DIR . 'includes/class-scwoo-shipping-method.php';
}
add_action( 'woocommerce_shipping_init', 'scwoo_shipping_init' );

/**
 * Register SelloCloud Live Shipping method with WooCommerce.
 *
 * @param array $methods Existing shipping methods.
 * @return array
 * @since 1.0.0
 */
function scwoo_register_shipping_method( $methods ) {
	$methods['scwoo_shipping'] = 'SCWOO_Shipping_Method';
	return $methods;
}
add_filter( 'woocommerce_shipping_methods', 'scwoo_register_shipping_method' );

/**
 * Load checkout and pincode checker frontend assets cleanly (no inline scripts).
 *
 * @since 1.0.0
 */
function scwoo_enqueue_frontend_assets() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}

	$settings       = get_option( 'scwoo_general_settings', array() );
	$show_pincode   = ! empty( $settings['enable_pincode_checker'] );
	$current_post   = is_singular() ? get_post() : null;
	$post_content   = ( $current_post && isset( $current_post->post_content ) ) ? $current_post->post_content : '';
	$has_shortcode  = ! empty( $post_content ) && has_shortcode( $post_content, 'scwoo_pincode_checker' );
	$is_product     = function_exists( 'is_product' ) && is_product();
	$is_checkout    = function_exists( 'is_checkout' ) && is_checkout();
	$is_cart        = function_exists( 'is_cart' ) && is_cart();
	$is_track_page  = ! empty( $post_content ) && has_shortcode( $post_content, 'scwoo_track_order' );

	if ( $is_checkout || $is_cart || ( $show_pincode && $is_product ) || $has_shortcode || $is_track_page ) {
		$css_path = SCWOO_PLUGIN_DIR . 'assets/css/scwoo-frontend.css';
		$js_path  = SCWOO_PLUGIN_DIR . 'assets/js/scwoo-frontend.js';
		$css_ver  = file_exists( $css_path ) ? SCWOO_VERSION . '-' . filemtime( $css_path ) : SCWOO_VERSION;
		$js_ver   = file_exists( $js_path ) ? SCWOO_VERSION . '-' . filemtime( $js_path ) : SCWOO_VERSION;

		wp_enqueue_style(
			'scwoo-frontend',
			SCWOO_PLUGIN_URL . 'assets/css/scwoo-frontend.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			'scwoo-frontend',
			SCWOO_PLUGIN_URL . 'assets/js/scwoo-frontend.js',
			array( 'jquery' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'scwoo-frontend',
			'scwooFrontendData',
			array(
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'pincodeNonce'    => wp_create_nonce( 'scwoo_pincode_check_nonce' ),
				'isCheckout'      => $is_checkout ? 1 : 0,
				'i18nChecking'    => __( 'Checking delivery availability...', 'sellocloud' ),
				'i18nInvalidPin'  => __( 'Please enter a valid 6-digit pincode.', 'sellocloud' ),
				'i18nError'       => __( 'Unable to verify serviceability right now. Please try again.', 'sellocloud' ),
			)
		);
	}
}
add_action( 'wp_enqueue_scripts', 'scwoo_enqueue_frontend_assets' );
