<?php
/**
 * SelloCloud Order Metadata, Admin Metabox, and Customer Shipment Tracking.
 *
 * Fully compatible with WooCommerce High-Performance Order Storage (HPOS).
 * Supports both SelloCloud native order meta keys and standard WooCommerce
 * _tracking_number / _tracking_provider / _tracking_url keys written by ERP sync.
 *
 * @package SelloCloud_Shipping_For_WooCommerce
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class SCWOO_Order_Tracking.
 */
class SCWOO_Order_Tracking {

	/**
	 * Singleton instance.
	 *
	 * @var SCWOO_Order_Tracking|null
	 */
	private static $instance = null;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return SCWOO_Order_Tracking
	 * @since 1.0.0
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register HPOS-compatible order & tracking hooks.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( $this, 'save_shipping_item_meta' ), 10, 4 );
		add_action( 'woocommerce_checkout_order_created', array( $this, 'save_order_rate_meta' ), 10, 1 );

		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'display_customer_tracking_card' ), 20 );
		add_action( 'woocommerce_email_after_order_table', array( $this, 'display_customer_tracking_card' ), 20 );

		add_action( 'add_meta_boxes', array( $this, 'register_order_metabox' ) );
		add_shortcode( 'scwoo_track_order', array( $this, 'render_track_order_shortcode' ) );

		// Admin AJAX & label streaming endpoints.
		add_action( 'wp_ajax_scwoo_admin_ship_order', array( $this, 'ajax_ship_order' ) );
		add_action( 'wp_ajax_scwoo_admin_cancel_shipment', array( $this, 'ajax_cancel_shipment' ) );
		add_action( 'admin_post_scwoo_download_label', array( $this, 'handle_download_label' ) );

		// Bulk "Ship via SelloCloud" action for both HPOS and Classic Orders list.
		add_filter( 'bulk_actions-edit-shop_order', array( $this, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-edit-shop_order', array( $this, 'handle_bulk_ship_action' ), 10, 3 );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'register_bulk_action' ) );
		add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', array( $this, 'handle_bulk_ship_action' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'render_bulk_ship_notice' ) );
	}

	/**
	 * Persist rate & estimated pickup warehouse onto the shipping line item.
	 *
	 * @param WC_Order_Item_Shipping $item        Order shipping item.
	 * @param string                 $package_key Package index.
	 * @param array                  $package     Shipping package data.
	 * @param WC_Order               $order       Order object.
	 * @since 1.0.0
	 */
	public function save_shipping_item_meta( $item, $package_key, $package, $order ) {
		if ( 'scwoo_shipping' !== $item->get_method_id() || ! WC()->session ) {
			return;
		}
		$info = WC()->session->get( 'scwoo_last_rate_info' );
		if ( empty( $info ) || ! is_array( $info ) ) {
			return;
		}

		$meta_map = array(
			'_sellocloud_estimated_warehouse_pincode' => 'pickup_pincode',
			'_sellocloud_estimated_warehouse_key'     => 'warehouse_key',
			'_sellocloud_estimated_warehouse_name'    => 'warehouse_name',
			'_sellocloud_estimated_courier'           => 'courier_name',
		);

		foreach ( $meta_map as $meta_key => $info_key ) {
			if ( ! empty( $info[ $info_key ] ) ) {
				$item->add_meta_data( $meta_key, sanitize_text_field( $info[ $info_key ] ), true );
			}
		}

		if ( ! empty( $info['is_free_shipping'] ) ) {
			$item->add_meta_data( '_sellocloud_free_shipping', 'yes', true );
		}
	}

	/**
	 * Persist rate & estimated pickup warehouse onto order via WC CRUD (HPOS safe).
	 *
	 * @param WC_Order $order Newly created WooCommerce order.
	 * @since 1.0.0
	 */
	public function save_order_rate_meta( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) || ! WC()->session ) {
			return;
		}
		$info = WC()->session->get( 'scwoo_last_rate_info' );
		if ( empty( $info ) || ! is_array( $info ) ) {
			return;
		}

		if ( ! empty( $info['pickup_pincode'] ) ) {
			$order->update_meta_data( '_sellocloud_estimated_warehouse_pincode', sanitize_text_field( $info['pickup_pincode'] ) );
		}
		if ( ! empty( $info['warehouse_key'] ) ) {
			$order->update_meta_data( '_sellocloud_estimated_warehouse_key', sanitize_text_field( $info['warehouse_key'] ) );
		}
		if ( ! empty( $info['warehouse_name'] ) ) {
			$order->update_meta_data( '_sellocloud_estimated_warehouse_name', sanitize_text_field( $info['warehouse_name'] ) );
		}
		if ( ! empty( $info['courier_name'] ) ) {
			$order->update_meta_data( '_sellocloud_estimated_courier', sanitize_text_field( $info['courier_name'] ) );
		}
		if ( ! empty( $info['is_free_shipping'] ) ) {
			$order->update_meta_data( '_sellocloud_free_shipping', 'yes' );
		}

		$order->save();
	}

	/**
	 * Extract unified tracking details from an order (supports both SelloCloud REST keys and custom meta keys).
	 *
	 * @param WC_Order $order WooCommerce order.
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_order_tracking_info( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return array();
		}

		$awb = $order->get_meta( '_tracking_number' );
		if ( empty( $awb ) ) {
			$awb = $order->get_meta( '_sellocloud_awb' );
		}

		$courier = $order->get_meta( '_tracking_provider' );
		if ( empty( $courier ) ) {
			$courier = $order->get_meta( '_sellocloud_courier' );
		}
		if ( empty( $courier ) ) {
			$courier = $order->get_meta( '_sellocloud_estimated_courier' );
		}

		$track_url = $order->get_meta( '_tracking_url' );
		if ( empty( $track_url ) ) {
			$track_url = $order->get_meta( '_sellocloud_track_url' );
		}
		if ( empty( $track_url ) && ! empty( $awb ) ) {
			$track_url = add_query_arg( 'awb', rawurlencode( $awb ), 'https://www.sellocloud.com/view/tracking' );
		}

		return array(
			'awb'            => sanitize_text_field( $awb ),
			'courier'        => sanitize_text_field( $courier ),
			'track_url'      => esc_url_raw( $track_url ),
			'warehouse_name' => sanitize_text_field( $order->get_meta( '_sellocloud_estimated_warehouse_name' ) ),
			'warehouse_pin'  => sanitize_text_field( $order->get_meta( '_sellocloud_estimated_warehouse_pincode' ) ),
			'free_shipping'  => ( 'yes' === $order->get_meta( '_sellocloud_free_shipping' ) ),
		);
	}

	/**
	 * Render shipment tracking box on Customer Order Details & Email templates.
	 *
	 * @param WC_Order $order Order object.
	 * @since 1.0.0
	 */
	public function display_customer_tracking_card( $order ) {
		if ( ! is_a( $order, 'WC_Order' ) ) {
			return;
		}
		$tracking = self::get_order_tracking_info( $order );
		if ( empty( $tracking['awb'] ) ) {
			return;
		}
		$timeline_html = ! doing_action( 'woocommerce_email_after_order_table' )
			? $this->build_live_timeline_html( $tracking['awb'], (string) $order->get_id() )
			: '';
		?>
		<div class="scwoo-tracking-card">
			<h3><?php echo esc_html__( 'Shipment & Tracking Details', 'sellocloud' ); ?></h3>
			<p>
				<strong><?php echo esc_html__( 'Courier:', 'sellocloud' ); ?></strong>
				<?php echo esc_html( ! empty( $tracking['courier'] ) ? $tracking['courier'] : __( 'SelloCloud Express', 'sellocloud' ) ); ?>
				<br />
				<strong><?php echo esc_html__( 'AWB / Tracking Number:', 'sellocloud' ); ?></strong>
				<?php echo esc_html( $tracking['awb'] ); ?>
			</p>
			<?php if ( ! empty( $timeline_html ) ) : ?>
				<?php echo wp_kses_post( $timeline_html ); ?>
			<?php endif; ?>
			<?php if ( ! empty( $tracking['track_url'] ) ) : ?>
				<p>
					<a href="<?php echo esc_url( $tracking['track_url'] ); ?>" target="_blank" rel="noopener noreferrer" class="button scwoo-track-btn">
						<?php echo esc_html__( 'Track Shipment', 'sellocloud' ); ?>
					</a>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Fetch and format on-site live scan events for an AWB or order.
	 *
	 * @param string $awb      AWB number.
	 * @param string $order_id Order ID.
	 * @return string
	 * @since 1.0.0
	 */
	private function build_live_timeline_html( $awb, $order_id = '' ) {
		if ( ! SCWOO_API_Client::is_opted_in() || ( empty( $awb ) && empty( $order_id ) ) ) {
			return '';
		}
		$cache_key = 'scwoo_ev_' . md5( $awb . '|' . $order_id );
		$resp      = get_transient( $cache_key );
		if ( false === $resp ) {
			$resp = SCWOO_API_Client::fetch_tracking_events( $awb, $order_id );
			if ( ! is_wp_error( $resp ) && ! empty( $resp['status'] ) && 'SUCCESS' === $resp['status'] ) {
				set_transient( $cache_key, $resp, 5 * MINUTE_IN_SECONDS );
			}
		}

		if ( is_wp_error( $resp ) || empty( $resp['status'] ) || 'SUCCESS' !== $resp['status'] || empty( $resp['response'] ) ) {
			return '';
		}

		$data   = $resp['response'];
		$status = ! empty( $data['current_status'] ) ? sanitize_text_field( $data['current_status'] ) : '';
		$events = ! empty( $data['events'] ) && is_array( $data['events'] ) ? $data['events'] : array();

		ob_start();
		?>
		<div class="scwoo-timeline-wrap">
			<?php if ( ! empty( $status ) ) : ?>
				<p class="scwoo-current-status">
					<strong><?php echo esc_html__( 'Live Status:', 'sellocloud' ); ?></strong>
					<span class="scwoo-status-pill"><?php echo esc_html( $status ); ?></span>
				</p>
			<?php endif; ?>
			<?php if ( ! empty( $events ) ) : ?>
				<ul class="scwoo-timeline-list">
					<?php foreach ( array_slice( $events, 0, 8 ) as $ev ) : ?>
						<li>
							<span class="scwoo-ev-status"><?php echo esc_html( ! empty( $ev['status'] ) ? $ev['status'] : '' ); ?></span>
							<?php if ( ! empty( $ev['location'] ) ) : ?>
								<span class="scwoo-ev-loc"> — <?php echo esc_html( $ev['location'] ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $ev['date'] ) ) : ?>
								<small class="scwoo-ev-date"> (<?php echo esc_html( $ev['date'] ); ?>)</small>
							<?php endif; ?>
							<?php if ( ! empty( $ev['remarks'] ) ) : ?>
								<div class="scwoo-ev-remark"><?php echo esc_html( $ev['remarks'] ); ?></div>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Register SelloCloud Fulfillment metabox on HPOS and Classic Order screens.
	 *
	 * @since 1.0.0
	 */
	public function register_order_metabox() {
		$screen = 'shop_order';
		if ( class_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class )
			&& method_exists( \Automattic\WooCommerce\Utilities\OrderUtil::class, 'custom_orders_table_usage_is_enabled' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$screen = wc_get_page_screen_id( 'shop-order' );
		} elseif ( function_exists( 'wc_get_container' ) && class_exists( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class ) ) {
			$controller = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
			if ( $controller && method_exists( $controller, 'custom_orders_table_usage_is_enabled' ) && $controller->custom_orders_table_usage_is_enabled() ) {
				$screen = wc_get_page_screen_id( 'shop-order' );
			}
		}

		add_meta_box(
			'scwoo-order-fulfillment',
			__( 'SelloCloud Shipping & Tracking', 'sellocloud' ),
			array( $this, 'render_order_metabox' ),
			$screen,
			'side',
			'default'
		);
	}

	/**
	 * Render admin order metabox contents.
	 *
	 * @param WP_Post|WC_Order $post_or_order Order or Post object passed by WordPress/HPOS.
	 * @since 1.0.0
	 */
	public function render_order_metabox( $post_or_order ) {
		$order = is_a( $post_or_order, 'WC_Order' ) ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			echo '<p>' . esc_html__( 'Unable to load order details.', 'sellocloud' ) . '</p>';
			return;
		}

		$tracking   = self::get_order_tracking_info( $order );
		$order_id   = $order->get_id();
		$warehouses = SCWOO_API_Client::get_warehouses( false );
		$label_url  = wp_nonce_url(
			add_query_arg(
				array(
					'action'      => 'scwoo_download_label',
					'wc_order_id' => $order_id,
					'awb'         => $tracking['awb'],
				),
				admin_url( 'admin-post.php' )
			),
			'scwoo_download_label_' . $order_id
		);
		?>
		<div class="scwoo-metabox-body" data-order-id="<?php echo esc_attr( $order_id ); ?>">
			<p>
				<strong><?php echo esc_html__( 'Pickup Warehouse:', 'sellocloud' ); ?></strong><br />
				<?php
				if ( ! empty( $tracking['warehouse_name'] ) || ! empty( $tracking['warehouse_pin'] ) ) {
					echo esc_html( trim( $tracking['warehouse_name'] . ' (' . $tracking['warehouse_pin'] . ')' ) );
				} else {
					echo esc_html__( 'Auto-Assigned on Sync', 'sellocloud' );
				}
				?>
			</p>
			<p>
				<strong><?php echo esc_html__( 'Courier:', 'sellocloud' ); ?></strong><br />
				<?php echo esc_html( ! empty( $tracking['courier'] ) ? $tracking['courier'] : __( 'Pending Courier Assignment', 'sellocloud' ) ); ?>
			</p>
			<p>
				<strong><?php echo esc_html__( 'AWB Number:', 'sellocloud' ); ?></strong><br />
				<?php echo esc_html( ! empty( $tracking['awb'] ) ? $tracking['awb'] : __( 'Not Dispatched Yet', 'sellocloud' ) ); ?>
			</p>
			<?php if ( $tracking['free_shipping'] ) : ?>
				<p>
					<strong><?php echo esc_html__( 'Checkout Shipping:', 'sellocloud' ); ?></strong>
					<?php echo esc_html__( 'Customer Free Shipping Applied', 'sellocloud' ); ?>
				</p>
			<?php endif; ?>

			<?php if ( empty( $tracking['awb'] ) ) : ?>
				<div class="scwoo-metabox-actions">
					<?php if ( ! empty( $warehouses ) ) : ?>
						<label for="scwoo-ship-wh-<?php echo esc_attr( $order_id ); ?>" class="screen-reader-text">
							<?php echo esc_html__( 'Pickup Warehouse', 'sellocloud' ); ?>
						</label>
						<select id="scwoo-ship-wh-<?php echo esc_attr( $order_id ); ?>" class="widefat scwoo-ship-warehouse-select">
							<option value=""><?php echo esc_html__( '-- Default Warehouse --', 'sellocloud' ); ?></option>
							<?php foreach ( $warehouses as $wh ) : ?>
								<option value="<?php echo esc_attr( $wh['pincode'] ); ?>" <?php selected( $tracking['warehouse_pin'], $wh['pincode'] ); ?>>
									<?php echo esc_html( $wh['name'] . ' (' . $wh['pincode'] . ')' ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					<?php endif; ?>
					<button type="button" class="button button-primary scwoo-ship-order-btn" data-order-id="<?php echo esc_attr( $order_id ); ?>">
						<?php echo esc_html__( 'Ship via SelloCloud', 'sellocloud' ); ?>
					</button>
				</div>
			<?php else : ?>
				<div class="scwoo-metabox-actions">
					<a href="<?php echo esc_url( $label_url ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer">
						<?php echo esc_html__( 'Download Label (PDF)', 'sellocloud' ); ?>
					</a>
					<?php if ( ! empty( $tracking['track_url'] ) ) : ?>
						<a href="<?php echo esc_url( $tracking['track_url'] ); ?>" target="_blank" rel="noopener noreferrer" class="button button-secondary">
							<?php echo esc_html__( 'Track Shipment', 'sellocloud' ); ?>
						</a>
					<?php endif; ?>
					<button type="button" class="button scwoo-cancel-shipment-btn" data-order-id="<?php echo esc_attr( $order_id ); ?>" data-awb="<?php echo esc_attr( $tracking['awb'] ); ?>">
						<?php echo esc_html__( 'Cancel Shipment', 'sellocloud' ); ?>
					</button>
				</div>
			<?php endif; ?>
			<div class="scwoo-metabox-feedback" aria-live="polite"></div>
		</div>
		<?php
	}

	/**
	 * AJAX handler to book/ship a WooCommerce order in SelloCloud from Admin.
	 *
	 * @since 1.0.0
	 */
	public function ajax_ship_order() {
		check_ajax_referer( 'scwoo_admin_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'sellocloud' ) ) );
		}

		$order_id       = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$pickup_pincode = isset( $_POST['pickup_pincode'] ) ? sanitize_text_field( wp_unslash( $_POST['pickup_pincode'] ) ) : '';
		$order          = $order_id > 0 ? wc_get_order( $order_id ) : false;

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'sellocloud' ) ) );
		}

		$resp = SCWOO_API_Client::ship_order( $order_id, $pickup_pincode );
		if ( is_wp_error( $resp ) ) {
			wp_send_json_error( array( 'message' => $resp->get_error_message() ) );
		}
		if ( empty( $resp['status'] ) || 'SUCCESS' !== $resp['status'] || empty( $resp['response'] ) ) {
			$err_msg = ! empty( $resp['message'] ) ? sanitize_text_field( $resp['message'] ) : __( 'Failed to book shipment.', 'sellocloud' );
			wp_send_json_error( array( 'message' => $err_msg ) );
		}

		$info = $resp['response'];
		$awb  = ! empty( $info['awb'] ) ? sanitize_text_field( $info['awb'] ) : '';
		if ( ! empty( $awb ) ) {
			$order->update_meta_data( '_tracking_number', $awb );
			$order->update_meta_data( '_sellocloud_awb', $awb );
		}
		if ( ! empty( $info['courier_name'] ) ) {
			$c_name = sanitize_text_field( $info['courier_name'] );
			$order->update_meta_data( '_tracking_provider', $c_name );
			$order->update_meta_data( '_sellocloud_courier', $c_name );
		}
		if ( ! empty( $info['tracking_url'] ) ) {
			$t_url = esc_url_raw( $info['tracking_url'] );
			$order->update_meta_data( '_tracking_url', $t_url );
			$order->update_meta_data( '_sellocloud_track_url', $t_url );
		}
		if ( ! empty( $info['warehouse_name'] ) ) {
			$order->update_meta_data( '_sellocloud_estimated_warehouse_name', sanitize_text_field( $info['warehouse_name'] ) );
		}
		if ( ! empty( $info['warehouse_pincode'] ) ) {
			$order->update_meta_data( '_sellocloud_estimated_warehouse_pincode', sanitize_text_field( $info['warehouse_pincode'] ) );
		}
		$order->save();

		wp_send_json_success(
			array(
				/* translators: %s: Assigned AWB number */
				'message' => sprintf( __( 'Shipment created! Assigned AWB: %s', 'sellocloud' ), $awb ),
				'data'    => $info,
			)
		);
	}

	/**
	 * AJAX handler to cancel a shipment in SelloCloud from Admin.
	 *
	 * @since 1.0.0
	 */
	public function ajax_cancel_shipment() {
		check_ajax_referer( 'scwoo_admin_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'sellocloud' ) ) );
		}

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$awb      = isset( $_POST['awb'] ) ? sanitize_text_field( wp_unslash( $_POST['awb'] ) ) : '';
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : false;

		if ( ! $order ) {
			wp_send_json_error( array( 'message' => __( 'Order not found.', 'sellocloud' ) ) );
		}

		$resp = SCWOO_API_Client::cancel_order_shipment( $order_id, $awb );
		if ( is_wp_error( $resp ) ) {
			wp_send_json_error( array( 'message' => $resp->get_error_message() ) );
		}
		if ( empty( $resp['status'] ) || 'SUCCESS' !== $resp['status'] ) {
			$err_msg = ! empty( $resp['message'] ) ? sanitize_text_field( $resp['message'] ) : __( 'Cancellation failed.', 'sellocloud' );
			wp_send_json_error( array( 'message' => $err_msg ) );
		}

		$order->delete_meta_data( '_tracking_number' );
		$order->delete_meta_data( '_sellocloud_awb' );
		$order->delete_meta_data( '_tracking_url' );
		$order->delete_meta_data( '_sellocloud_track_url' );
		$order->add_order_note( __( 'SelloCloud shipment cancelled from WooCommerce Admin.', 'sellocloud' ) );
		$order->save();

		wp_send_json_success(
			array(
				'message' => ! empty( $resp['message'] ) ? sanitize_text_field( $resp['message'] ) : __( 'Shipment cancelled successfully.', 'sellocloud' ),
			)
		);
	}

	/**
	 * Securely stream SelloCloud shipping label PDF inside WP Admin without exposing token to browser.
	 *
	 * @since 1.0.0
	 */
	public function handle_download_label() {
		$order_id = isset( $_GET['wc_order_id'] ) ? absint( $_GET['wc_order_id'] ) : 0;
		$awb      = isset( $_GET['awb'] ) ? sanitize_text_field( wp_unslash( $_GET['awb'] ) ) : '';

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Unauthorized request.', 'sellocloud' ), 403 );
		}
		check_admin_referer( 'scwoo_download_label_' . $order_id );

		$pdf_bytes = SCWOO_API_Client::fetch_order_label_pdf( $order_id, $awb );
		if ( is_wp_error( $pdf_bytes ) ) {
			wp_die( esc_html( $pdf_bytes->get_error_message() ) );
		}

		$safe_name = sanitize_file_name( 'sellocloud-label-' . ( ! empty( $awb ) ? $awb : $order_id ) . '.pdf' );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . $safe_name . '"' );
		header( 'Content-Length: ' . strlen( $pdf_bytes ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF byte stream.
		echo $pdf_bytes;
		exit;
	}

	/**
	 * Register "Ship via SelloCloud" bulk action on WooCommerce Orders screen.
	 *
	 * @param array $actions Existing bulk actions.
	 * @return array
	 * @since 1.0.0
	 */
	public function register_bulk_action( $actions ) {
		$actions['scwoo_bulk_ship'] = __( 'Ship via SelloCloud (Assign AWB)', 'sellocloud' );
		return $actions;
	}

	/**
	 * Handle bulk shipping of selected WooCommerce orders.
	 *
	 * @param string $redirect_to Redirect URL.
	 * @param string $action      Bulk action name.
	 * @param array  $order_ids   Selected order IDs.
	 * @return string
	 * @since 1.0.0
	 */
	public function handle_bulk_ship_action( $redirect_to, $action, $order_ids ) {
		if ( 'scwoo_bulk_ship' !== $action || ! current_user_can( 'manage_woocommerce' ) || empty( $order_ids ) ) {
			return $redirect_to;
		}

		$shipped = 0;
		$failed  = 0;
		foreach ( (array) $order_ids as $oid ) {
			$order = wc_get_order( absint( $oid ) );
			if ( ! $order ) {
				$failed++;
				continue;
			}
			$resp = SCWOO_API_Client::ship_order( $order->get_id() );
			if ( ! is_wp_error( $resp ) && ! empty( $resp['status'] ) && 'SUCCESS' === $resp['status'] && ! empty( $resp['response'] ) ) {
				$info = $resp['response'];
				if ( ! empty( $info['awb'] ) ) {
					$awb = sanitize_text_field( $info['awb'] );
					$order->update_meta_data( '_tracking_number', $awb );
					$order->update_meta_data( '_sellocloud_awb', $awb );
				}
				if ( ! empty( $info['courier_name'] ) ) {
					$c_name = sanitize_text_field( $info['courier_name'] );
					$order->update_meta_data( '_tracking_provider', $c_name );
					$order->update_meta_data( '_sellocloud_courier', $c_name );
				}
				if ( ! empty( $info['tracking_url'] ) ) {
					$t_url = esc_url_raw( $info['tracking_url'] );
					$order->update_meta_data( '_tracking_url', $t_url );
					$order->update_meta_data( '_sellocloud_track_url', $t_url );
				}
				$order->save();
				$shipped++;
			} else {
				$failed++;
			}
		}

		return add_query_arg(
			array(
				'scwoo_bulk_shipped' => $shipped,
				'scwoo_bulk_failed'  => $failed,
				'_scwoo_bulk_nonce'  => wp_create_nonce( 'scwoo_bulk_ship_notice' ),
			),
			$redirect_to
		);
	}

	/**
	 * Display admin summary notice after bulk SelloCloud ship action.
	 *
	 * @since 1.0.0
	 */
	public function render_bulk_ship_notice() {
		if ( ! isset( $_GET['scwoo_bulk_shipped'], $_GET['_scwoo_bulk_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_GET['_scwoo_bulk_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'scwoo_bulk_ship_notice' ) ) {
			return;
		}
		$shipped = absint( $_GET['scwoo_bulk_shipped'] );
		$failed  = isset( $_GET['scwoo_bulk_failed'] ) ? absint( $_GET['scwoo_bulk_failed'] ) : 0;

		echo '<div class="notice notice-info is-dismissible"><p>';
		echo esc_html(
			sprintf(
				/* translators: 1: Count shipped, 2: Count failed */
				__( 'SelloCloud Bulk Ship finished: %1$d order(s) shipped, %2$d skipped/failed.', 'sellocloud' ),
				$shipped,
				$failed
			)
		);
		echo '</p></div>';
	}

	/**
	 * Render [scwoo_track_order] shortcode for customer self-service tracking.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function render_track_order_shortcode() {
		$order_id_in = '';
		$email_in    = '';
		$result_html = '';

		if ( isset( $_POST['scwoo_track_submit'], $_POST['scwoo_track_nonce'] ) ) {
			$nonce = sanitize_text_field( wp_unslash( $_POST['scwoo_track_nonce'] ) );
			if ( wp_verify_nonce( $nonce, 'scwoo_track_order_action' ) ) {
				$order_id_in = isset( $_POST['scwoo_order_id'] ) ? sanitize_text_field( wp_unslash( $_POST['scwoo_order_id'] ) ) : '';
				$email_in    = isset( $_POST['scwoo_order_email'] ) ? sanitize_email( wp_unslash( $_POST['scwoo_order_email'] ) ) : '';

				$order = is_numeric( $order_id_in ) ? wc_get_order( absint( $order_id_in ) ) : false;
				if ( $order && ! empty( $email_in ) && 0 === strcasecmp( $order->get_billing_email(), $email_in ) ) {
					$tracking = self::get_order_tracking_info( $order );
					ob_start();
					if ( ! empty( $tracking['awb'] ) ) {
						$this->display_customer_tracking_card( $order );
					} else {
						echo '<div class="woocommerce-info">' . esc_html__( 'Your order is confirmed and being prepared for dispatch. Tracking details will appear once shipped.', 'sellocloud' ) . '</div>';
					}
					$result_html = ob_get_clean();
				} else {
					$result_html = '<div class="woocommerce-error">' . esc_html__( 'We could not find a matching order for that Order ID and Billing Email.', 'sellocloud' ) . '</div>';
				}
			}
		}

		ob_start();
		?>
		<div class="scwoo-track-form-wrap">
			<form method="post" class="scwoo-track-form">
				<?php wp_nonce_field( 'scwoo_track_order_action', 'scwoo_track_nonce' ); ?>
				<p class="form-row form-row-first">
					<label for="scwoo_order_id"><?php echo esc_html__( 'Order ID', 'sellocloud' ); ?></label>
					<input type="text" name="scwoo_order_id" id="scwoo_order_id" value="<?php echo esc_attr( $order_id_in ); ?>" placeholder="<?php echo esc_attr__( 'e.g. 1042', 'sellocloud' ); ?>" required />
				</p>
				<p class="form-row form-row-last">
					<label for="scwoo_order_email"><?php echo esc_html__( 'Billing Email', 'sellocloud' ); ?></label>
					<input type="email" name="scwoo_order_email" id="scwoo_order_email" value="<?php echo esc_attr( $email_in ); ?>" placeholder="<?php echo esc_attr__( 'Email used during checkout', 'sellocloud' ); ?>" required />
				</p>
				<p class="form-row">
					<button type="submit" name="scwoo_track_submit" class="button alt"><?php echo esc_html__( 'Track Order', 'sellocloud' ); ?></button>
				</p>
			</form>
			<?php echo wp_kses_post( $result_html ); ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
