<?php
/**
 * Uninstall SelloCloud Shipping & Courier Automation for WooCommerce.
 *
 * @package SelloCloud_Shipping_For_WooCommerce
 * @since   1.0.0
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Delete global plugin options only if merchant enabled data cleanup on uninstall,
// or remove temporary caches unconditionally.
$scwoo_settings = get_option( 'scwoo_general_settings', array() );
$scwoo_cleanup  = ! empty( $scwoo_settings['delete_data_on_uninstall'] );

delete_transient( 'scwoo_warehouses_cache' );
delete_transient( 'scwoo_rate_cache_pool' );
delete_transient( 'scwoo_pin_cache_pool' );
delete_transient( 'scwoo_rl_pool' );
delete_transient( 'scwoo_discovered_service_url' );

if ( $scwoo_cleanup ) {
	delete_option( 'scwoo_general_settings' );
	delete_option( 'woocommerce_scwoo_shipping_settings' );
	delete_option( 'scwoo_connection_status' );
	delete_option( 'scwoo_connect_secret' );

	// Remove zone instance settings if WooCommerce Shipping Zones exist.
	if ( class_exists( 'WC_Shipping_Zones' ) ) {
		$scwoo_zones = WC_Shipping_Zones::get_zones();
		foreach ( $scwoo_zones as $scwoo_zone ) {
			if ( ! empty( $scwoo_zone['shipping_methods'] ) ) {
				foreach ( $scwoo_zone['shipping_methods'] as $scwoo_method ) {
					if ( isset( $scwoo_method->id, $scwoo_method->instance_id ) && 'scwoo_shipping' === $scwoo_method->id ) {
						delete_option( 'woocommerce_scwoo_shipping_' . absint( $scwoo_method->instance_id ) . '_settings' );
					}
				}
			}
		}
	}
}
