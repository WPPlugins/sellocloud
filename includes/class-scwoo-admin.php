<?php
/**
 * Admin Settings, Store Onboarding, Warehouse Sync & Product Free Shipping Meta.
 *
 * @package SelloCloud_Shipping_For_WooCommerce
 * @since   1.0.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class SCWOO_Admin.
 */
class SCWOO_Admin {

	/**
	 * Singleton instance.
	 *
	 * @var SCWOO_Admin|null
	 */
	private static $instance = null;

	/**
	 * Retrieve singleton instance.
	 *
	 * @return SCWOO_Admin
	 * @since 1.0.0
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register admin hooks.
	 *
	 * @since 1.0.0
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'handle_dismiss_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_setup_notice' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

		add_action( 'wp_ajax_scwoo_verify_and_sync', array( $this, 'ajax_verify_and_sync' ) );
		add_action( 'admin_post_scwoo_start_connect', array( $this, 'handle_start_connect' ) );
		add_action( 'admin_post_scwoo_portal_redirect', array( $this, 'handle_portal_redirect' ) );

		add_action( 'woocommerce_product_options_shipping', array( $this, 'add_product_free_shipping_checkbox' ) );
		add_action( 'woocommerce_process_product_meta', array( $this, 'save_product_free_shipping_checkbox' ) );
	}

	/**
	 * Register SelloCloud submenu under WooCommerce.
	 *
	 * @since 1.0.0
	 */
	public function register_admin_menu() {
		add_submenu_page(
			'woocommerce',
			__( 'SelloCloud Shipping', 'sellocloud' ),
			__( 'SelloCloud', 'sellocloud' ),
			'manage_woocommerce',
			'scwoo-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Persist dismissal of the setup prompt in user meta so it does not reappear.
	 *
	 * @since 1.0.0
	 */
	public function handle_dismiss_notice() {
		if ( ! isset( $_GET['scwoo_dismiss_notice'], $_GET['_scwoo_dismiss_nonce'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_GET['_scwoo_dismiss_nonce'] ) );
		if ( wp_verify_nonce( $nonce, 'scwoo_dismiss_setup_notice' ) ) {
			update_user_meta( get_current_user_id(), 'scwoo_dismissed_setup_notice', 1 );
			wp_safe_redirect( remove_query_arg( array( 'scwoo_dismiss_notice', '_scwoo_dismiss_nonce' ) ) );
			exit;
		}
	}

	/**
	 * Show a contextual, permanently dismissible setup prompt only on relevant plugin/shipping screens.
	 *
	 * @since 1.0.0
	 */
	public function maybe_show_setup_notice() {
		if ( ! current_user_can( 'manage_woocommerce' ) || SCWOO_API_Client::is_opted_in() ) {
			return;
		}
		if ( get_user_meta( get_current_user_id(), 'scwoo_dismissed_setup_notice', true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'woocommerce_page_wc-settings' ), true ) ) {
			return;
		}
		$dismiss_url = wp_nonce_url( add_query_arg( 'scwoo_dismiss_notice', '1' ), 'scwoo_dismiss_setup_notice', '_scwoo_dismiss_nonce' );
		echo '<div class="notice notice-info"><p>';
		echo wp_kses(
			sprintf(
				/* translators: 1: Settings page link, 2: Dismiss notice link */
				__( 'SelloCloud is installed. Visit <a href="%1$s">WooCommerce &gt; SelloCloud</a> when ready to connect your account. <a href="%2$s">Dismiss</a>', 'sellocloud' ),
				esc_url( admin_url( 'admin.php?page=scwoo-settings' ) ),
				esc_url( $dismiss_url )
			),
			array(
				'a' => array(
					'href' => array(),
				),
			)
		);
		echo '</p></div>';
	}

	/**
	 * Register plugin options via WordPress Settings API.
	 *
	 * @since 1.0.0
	 */
	public function register_settings() {
		register_setting(
			'scwoo_settings_group',
			'scwoo_general_settings',
			array(
				'sanitize_callback' => array( $this, 'sanitize_general_settings' ),
			)
		);
	}

	/**
	 * Sanitize settings array before saving to wp_options.
	 *
	 * @param array $input Raw posted settings.
	 * @return array
	 * @since 1.0.0
	 */
	public function sanitize_general_settings( $input ) {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$mode = isset( $input['rate_display_mode'] ) ? sanitize_key( wp_unslash( $input['rate_display_mode'] ) ) : 'priority';
		if ( ! in_array( $mode, array( 'priority', 'all_couriers' ), true ) ) {
			$mode = 'priority';
		}

		delete_transient( 'scwoo_discovered_service_url' );
		if ( empty( $input['api_consent'] ) ) {
			delete_transient( 'scwoo_warehouses_cache' );
			delete_transient( 'scwoo_rate_cache_pool' );
			delete_transient( 'scwoo_pin_cache_pool' );
		}

		return array(
			'client_key'                 => isset( $input['client_key'] ) ? sanitize_text_field( wp_unslash( $input['client_key'] ) ) : '',
			'merchant_email'             => isset( $input['merchant_email'] ) ? sanitize_email( wp_unslash( $input['merchant_email'] ) ) : '',
			'company_name'               => isset( $input['company_name'] ) ? sanitize_text_field( wp_unslash( $input['company_name'] ) ) : '',
			'concern_person'             => isset( $input['concern_person'] ) ? sanitize_text_field( wp_unslash( $input['concern_person'] ) ) : '',
			'merchant_phone'             => isset( $input['merchant_phone'] ) ? sanitize_text_field( wp_unslash( $input['merchant_phone'] ) ) : '',
			'merchant_city'              => isset( $input['merchant_city'] ) ? sanitize_text_field( wp_unslash( $input['merchant_city'] ) ) : '',
			'api_consent'                => ! empty( $input['api_consent'] ) ? 1 : 0,
			'rate_display_mode'          => $mode,
			'enable_pincode_checker'     => ! empty( $input['enable_pincode_checker'] ) ? 1 : 0,
			'auto_select_rate'           => ! empty( $input['auto_select_rate'] ) ? 1 : 0,
			'restrict_cod_unserviceable' => ! empty( $input['restrict_cod_unserviceable'] ) ? 1 : 0,
			'delete_data_on_uninstall'   => ! empty( $input['delete_data_on_uninstall'] ) ? 1 : 0,
		);
	}

	/**
	 * Enqueue styles and scripts on SelloCloud settings and WooCommerce Order screens.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @since 1.0.0
	 */
	public function enqueue_admin_assets( $hook_suffix ) {
		$allowed_hooks = array(
			'woocommerce_page_scwoo-settings',
			'woocommerce_page_wc-orders',
			'post.php',
			'edit.php',
		);
		if ( ! in_array( $hook_suffix, $allowed_hooks, true ) ) {
			return;
		}
		if ( in_array( $hook_suffix, array( 'post.php', 'edit.php' ), true ) ) {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || 'shop_order' !== $screen->post_type ) {
				return;
			}
		}

		$css_path = SCWOO_PLUGIN_DIR . 'assets/css/scwoo-admin.css';
		$js_path  = SCWOO_PLUGIN_DIR . 'assets/js/scwoo-admin.js';
		$css_ver  = file_exists( $css_path ) ? SCWOO_VERSION . '-' . filemtime( $css_path ) : SCWOO_VERSION;
		$js_ver   = file_exists( $js_path ) ? SCWOO_VERSION . '-' . filemtime( $js_path ) : SCWOO_VERSION;

		wp_enqueue_style(
			'scwoo-admin',
			SCWOO_PLUGIN_URL . 'assets/css/scwoo-admin.css',
			array(),
			$css_ver
		);

		wp_enqueue_script(
			'scwoo-admin',
			SCWOO_PLUGIN_URL . 'assets/js/scwoo-admin.js',
			array( 'jquery' ),
			$js_ver,
			true
		);

		wp_localize_script(
			'scwoo-admin',
			'scwooAdminData',
			array(
				'ajaxUrl'           => admin_url( 'admin-ajax.php' ),
				'nonce'             => wp_create_nonce( 'scwoo_admin_ajax_nonce' ),
				'i18nChecking'      => __( 'Verifying connection & syncing warehouses...', 'sellocloud' ),
				'i18nShipping'      => __( 'Creating shipment & assigning AWB...', 'sellocloud' ),
				'i18nCancelling'    => __( 'Cancelling shipment...', 'sellocloud' ),
				'i18nConfirmCancel' => __( 'Are you sure you want to cancel this SelloCloud shipment?', 'sellocloud' ),
				'i18nError'         => __( 'Unable to verify connection with SelloCloud right now.', 'sellocloud' ),
			)
		);
	}

	/**
	 * Server-side redirect handler for SelloCloud Connect without exposing backend paths in HTML/JS.
	 *
	 * @since 1.0.0
	 */
	public function handle_start_connect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'sellocloud' ) );
		}
		check_admin_referer( 'scwoo_start_connect' );

		$settings   = get_option( 'scwoo_general_settings', array() );
		$status     = get_option( 'scwoo_connection_status', array() );
		$client_key = ! empty( $settings['client_key'] ) ? $settings['client_key'] : ( ! empty( $status['client_key'] ) ? $status['client_key'] : '' );
		$target     = SCWOO_API_Client::get_connect_bridge_url(
			array(
				'client_key' => $client_key,
			)
		);
		$this->redirect_to_sellocloud_url( $target );
	}

	/**
	 * Server-side redirect handler for SelloCloud Portal / Sign Up without exposing internal routes in HTML.
	 *
	 * @since 1.0.0
	 */
	public function handle_portal_redirect() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to perform this action.', 'sellocloud' ) );
		}
		check_admin_referer( 'scwoo_portal_redirect' );

		$dest   = isset( $_GET['dest'] ) ? sanitize_key( wp_unslash( $_GET['dest'] ) ) : 'portal';
		$target = ( 'signup' === $dest )
			? SCWOO_API_Client::get_signup_url()
			: SCWOO_API_Client::build_endpoint_url( '/nav/home' );

		$this->redirect_to_sellocloud_url( $target );
	}

	/**
	 * Safely redirect admin user to SelloCloud's configured service host.
	 *
	 * @param string $target Destination URL under the configured SelloCloud host.
	 * @since 1.0.0
	 */
	private function redirect_to_sellocloud_url( $target ) {
		if ( empty( $target ) ) {
			wp_safe_redirect( admin_url( 'admin.php?page=scwoo-settings' ) );
			exit;
		}

		$service_host = wp_parse_url( SCWOO_API_Client::get_service_base_url(), PHP_URL_HOST );
		$target_host  = wp_parse_url( $target, PHP_URL_HOST );
		if ( empty( $service_host ) || $target_host !== $service_host ) {
			wp_safe_redirect( admin_url( 'admin.php?page=scwoo-settings' ) );
			exit;
		}

		$allow_host = function ( $hosts ) use ( $service_host ) {
			$hosts[] = $service_host;
			return array_unique( $hosts );
		};
		add_filter( 'allowed_redirect_hosts', $allow_host );
		wp_safe_redirect( esc_url_raw( $target ) );
		remove_filter( 'allowed_redirect_hosts', $allow_host );
		exit;
	}

	/**
	 * AJAX handler to test SelloCloud connection and refresh cached pickup warehouses.
	 *
	 * @since 1.0.0
	 */
	public function ajax_verify_and_sync() {
		check_ajax_referer( 'scwoo_admin_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'You do not have permission to perform this action.', 'sellocloud' ),
				)
			);
		}

		$client_key = isset( $_POST['client_key'] ) ? sanitize_text_field( wp_unslash( $_POST['client_key'] ) ) : '';

		if ( ! SCWOO_API_Client::is_opted_in() ) {
			wp_send_json_error(
				array(
					'connected' => false,
					'message'   => __( 'Please enable "API Data Consent" and save settings (or click Connect) before syncing with SelloCloud.', 'sellocloud' ),
				)
			);
		}

		if ( ! empty( $client_key ) ) {
			$settings               = get_option( 'scwoo_general_settings', array() );
			$settings['client_key'] = $client_key;
			update_option( 'scwoo_general_settings', $settings );
		}

		$status_resp = SCWOO_API_Client::check_connection_status( $client_key );
		$warehouses  = SCWOO_API_Client::get_warehouses( true );

		if ( is_wp_error( $status_resp ) ) {
			wp_send_json_error(
				array(
					'message' => $status_resp->get_error_message(),
				)
			);
		}

		$connected = ! empty( $status_resp['status'] ) && 'SUCCESS' === $status_resp['status'] && ! empty( $status_resp['response']['connected'] );
		$wh_count  = is_array( $warehouses ) ? count( $warehouses ) : 0;

		if ( $connected ) {
			/* translators: %d: Number of synced warehouses */
			$msg = sprintf( __( 'Connected to SelloCloud! Synced %d pickup warehouse(s).', 'sellocloud' ), $wh_count );
			wp_send_json_success(
				array(
					'connected'  => true,
					'warehouses' => $warehouses,
					'message'    => $msg,
				)
			);
		}

		wp_send_json_error(
			array(
				'connected' => false,
				'message'   => __( 'Store is not linked to SelloCloud yet. Click "Connect with SelloCloud" to authorize WooCommerce REST access.', 'sellocloud' ),
			)
		);
	}

	/**
	 * Render the WooCommerce > SelloCloud settings page.
	 *
	 * @since 1.0.0
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}

		$settings   = get_option( 'scwoo_general_settings', array() );
		$status     = get_option( 'scwoo_connection_status', array() );
		$warehouses = get_transient( 'scwoo_warehouses_cache' );

		$client_key  = ! empty( $settings['client_key'] ) ? $settings['client_key'] : ( ! empty( $status['client_key'] ) ? $status['client_key'] : '' );
		$connected   = ! empty( $status['connected'] );

		$auth_return_notice  = false;
		$auth_denied_notice  = false;
		$auth_pending_notice = false;
		$auth_error_message  = '';
		if ( isset( $_GET['scwoo_auth_cb'], $_GET['_scwoo_nonce'] ) ) {
			$cb_nonce = sanitize_text_field( wp_unslash( $_GET['_scwoo_nonce'] ) );
			if ( wp_verify_nonce( $cb_nonce, 'scwoo_oauth_return' ) && '1' === sanitize_text_field( wp_unslash( $_GET['scwoo_auth_cb'] ) ) ) {
				if ( isset( $_GET['success'] ) && '0' === sanitize_text_field( wp_unslash( $_GET['success'] ) ) ) {
					$auth_denied_notice = true;
				} else {
					$check_client_key = $client_key;
					if ( empty( $check_client_key ) && isset( $_GET['user_id'] ) ) {
						$ret_uid = sanitize_text_field( wp_unslash( $_GET['user_id'] ) );
						if ( ! empty( $ret_uid ) && ! in_array( strtolower( $ret_uid ), array( 'default', 'woocommerce' ), true ) ) {
							$check_client_key = $ret_uid;
						}
					}
					$check      = SCWOO_API_Client::check_connection_status( $check_client_key );
					$settings   = get_option( 'scwoo_general_settings', array() );
					$status     = get_option( 'scwoo_connection_status', array() );
					$client_key = ! empty( $settings['client_key'] ) ? $settings['client_key'] : ( ! empty( $status['client_key'] ) ? $status['client_key'] : $check_client_key );
					$connected  = ! empty( $status['connected'] );
					if ( ! is_wp_error( $check ) && $connected ) {
						SCWOO_API_Client::mark_opted_in();
						SCWOO_API_Client::get_warehouses( true );
						$warehouses         = get_transient( 'scwoo_warehouses_cache' );
						$auth_return_notice = true;
					} else {
						$warehouses          = false;
						$auth_pending_notice = true;
						if ( is_wp_error( $check ) ) {
							$auth_error_message = $check->get_error_message();
						}
					}
				}
			}
		}

		$scwoo_current_user = function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
		$default_person     = '';
		if ( $scwoo_current_user && isset( $scwoo_current_user->display_name ) ) {
			$full_name      = trim( ( isset( $scwoo_current_user->first_name ) ? $scwoo_current_user->first_name : '' ) . ' ' . ( isset( $scwoo_current_user->last_name ) ? $scwoo_current_user->last_name : '' ) );
			$default_person = ! empty( $full_name ) ? $full_name : $scwoo_current_user->display_name;
		}
		$merchant_email = ! empty( $settings['merchant_email'] ) ? $settings['merchant_email'] : get_option( 'admin_email', '' );
		$company_name   = ! empty( $settings['company_name'] ) ? $settings['company_name'] : ( function_exists( 'get_bloginfo' ) ? get_bloginfo( 'name' ) : '' );
		$concern_person = ! empty( $settings['concern_person'] ) ? $settings['concern_person'] : $default_person;
		$merchant_phone = ! empty( $settings['merchant_phone'] ) ? $settings['merchant_phone'] : '';
		$merchant_city  = ! empty( $settings['merchant_city'] ) ? $settings['merchant_city'] : get_option( 'woocommerce_store_city', '' );
		$bridge_url     = wp_nonce_url( admin_url( 'admin-post.php?action=scwoo_start_connect' ), 'scwoo_start_connect' );
		$portal_url     = wp_nonce_url( admin_url( 'admin-post.php?action=scwoo_portal_redirect&dest=portal' ), 'scwoo_portal_redirect' );
		$signup_url     = wp_nonce_url( admin_url( 'admin-post.php?action=scwoo_portal_redirect&dest=signup' ), 'scwoo_portal_redirect' );
		?>
		<div class="wrap scwoo-admin-wrap">
			<h1><?php echo esc_html__( 'SelloCloud', 'sellocloud' ); ?></h1>
			<p class="scwoo-subtitle">
				<?php echo esc_html__( 'Connect your WooCommerce store to SelloCloud for live courier rates, pincode serviceability, and order tracking.', 'sellocloud' ); ?>
			</p>

			<?php if ( $auth_return_notice ) : ?>
				<div class="notice notice-success is-dismissible">
					<p><?php echo esc_html__( 'Your WooCommerce store is authorized and linked with SelloCloud! Client Key, Store Token, and pickup warehouses are synced.', 'sellocloud' ); ?></p>
				</div>
			<?php elseif ( $auth_denied_notice ) : ?>
				<div class="notice notice-warning is-dismissible">
					<p><?php echo esc_html__( 'WooCommerce authorization was cancelled. Click "Connect with SelloCloud" anytime to retry.', 'sellocloud' ); ?></p>
				</div>
			<?php elseif ( $auth_pending_notice ) : ?>
				<div class="notice <?php echo ! empty( $auth_error_message ) ? 'notice-warning' : 'notice-info'; ?> is-dismissible">
					<p>
						<?php
						if ( ! empty( $auth_error_message ) ) {
							echo esc_html(
								sprintf(
									/* translators: %s: Error details from SelloCloud connection check */
									__( 'Authorization returned from WooCommerce, but verification could not complete: %s', 'sellocloud' ),
									$auth_error_message
								)
							);
						} else {
							echo esc_html__( 'Authorization returned from WooCommerce. Click "Verify & Sync Warehouses" to complete verification.', 'sellocloud' );
						}
						?>
					</p>
				</div>
			<?php endif; ?>

			<div class="scwoo-grid">
				<div class="scwoo-card">
					<h2><?php echo esc_html__( 'Account Connection', 'sellocloud' ); ?></h2>
					<div class="scwoo-status-row">
						<span class="scwoo-badge <?php echo $connected ? 'scwoo-badge-ok' : 'scwoo-badge-pending'; ?>">
							<?php echo $connected ? esc_html__( 'Connected & Active', 'sellocloud' ) : esc_html__( 'Not Connected', 'sellocloud' ); ?>
						</span>
						<?php if ( ! empty( $client_key ) ) : ?>
							<span class="description">
								<?php
								/* translators: %s: Client Key */
								echo esc_html( sprintf( __( 'Client Key: %s', 'sellocloud' ), $client_key ) );
								?>
							</span>
						<?php endif; ?>
						<?php if ( ! empty( $status['checked_at'] ) ) : ?>
							<span class="description">
								<?php
								/* translators: %s: Date/time of last status verification */
								echo esc_html( sprintf( __( 'Last checked: %s', 'sellocloud' ), $status['checked_at'] ) );
								?>
							</span>
						<?php endif; ?>
					</div>

					<div class="scwoo-connect-actions">
						<?php if ( $connected ) : ?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping&section=scwoo_shipping' ) ); ?>" class="button button-primary scwoo-btn-brand scwoo-tip-btn" data-tooltip="<?php echo esc_attr__( 'Configure live courier rates, flat rate, fallback fee, and pickup warehouse', 'sellocloud' ); ?>">
								<?php echo esc_html__( 'Rates', 'sellocloud' ); ?>
							</a>
							<button type="button" id="scwoo-verify-sync-btn" class="button button-secondary scwoo-tip-btn" data-tooltip="<?php echo esc_attr__( 'Verify SelloCloud connection and refresh pickup warehouses', 'sellocloud' ); ?>">
								<?php echo esc_html__( 'Sync', 'sellocloud' ); ?>
							</button>
							<a href="<?php echo esc_url( $portal_url ); ?>" class="button button-secondary scwoo-tip-btn" data-tooltip="<?php echo esc_attr__( 'Open your SelloCloud portal dashboard', 'sellocloud' ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html__( 'Portal', 'sellocloud' ); ?>
							</a>
							<a href="<?php echo esc_url( $bridge_url ); ?>" id="scwoo-connect-bridge-btn" class="button button-link scwoo-tip-btn" data-tooltip="<?php echo esc_attr__( 'Reconnect or switch SelloCloud account', 'sellocloud' ); ?>">
								<?php echo esc_html__( 'Re-Link', 'sellocloud' ); ?>
							</a>
						<?php else : ?>
							<a href="<?php echo esc_url( $bridge_url ); ?>" id="scwoo-connect-bridge-btn" class="button button-primary scwoo-btn-brand scwoo-tip-btn" data-tooltip="<?php echo esc_attr__( 'Sign in or register on SelloCloud and authorize your store', 'sellocloud' ); ?>">
								<?php echo esc_html__( 'Connect', 'sellocloud' ); ?>
							</a>
							<button type="button" id="scwoo-verify-sync-btn" class="button button-secondary scwoo-tip-btn" data-tooltip="<?php echo esc_attr__( 'Check connection status and sync pickup warehouses', 'sellocloud' ); ?>">
								<?php echo esc_html__( 'Verify', 'sellocloud' ); ?>
							</button>
							<a href="<?php echo esc_url( $signup_url ); ?>" id="scwoo-top-signup-btn" class="button button-link scwoo-signup-link scwoo-tip-btn" data-tooltip="<?php echo esc_attr__( 'Create a new free SelloCloud account', 'sellocloud' ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html__( 'Sign Up', 'sellocloud' ); ?>
							</a>
						<?php endif; ?>
					</div>
					<div id="scwoo-sync-feedback" class="scwoo-sync-feedback" aria-live="polite"></div>

					<?php if ( is_array( $warehouses ) && ! empty( $warehouses ) ) : ?>
						<div class="scwoo-warehouse-preview">
							<strong><?php echo esc_html__( 'Synced Pickup Warehouses:', 'sellocloud' ); ?></strong>
							<ul>
								<?php foreach ( $warehouses as $wh ) : ?>
									<li>
										<?php
										echo esc_html(
											sprintf(
												'%s — PIN %s%s',
												$wh['name'],
												$wh['pincode'],
												! empty( $wh['city'] ) ? ' (' . $wh['city'] . ')' : ''
											)
										);
										?>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					<?php endif; ?>
				</div>

				<div class="scwoo-card">
					<h2><?php echo esc_html__( 'App Configuration', 'sellocloud' ); ?></h2>
					<form method="post" action="options.php">
						<?php settings_fields( 'scwoo_settings_group' ); ?>
						<table class="form-table" role="presentation">
							<tr>
								<th scope="row">
									<label for="scwoo_client_key"><?php echo esc_html__( 'Client Key', 'sellocloud' ); ?></label>
									<span class="scwoo-help-tip" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Auto-filled when connecting your store with SelloCloud.', 'sellocloud' ); ?>">?</span>
								</th>
								<td>
									<input type="text" id="scwoo_client_key" name="scwoo_general_settings[client_key]" value="<?php echo esc_attr( $client_key ); ?>" class="regular-text" placeholder="<?php echo esc_attr__( 'Auto-filled on connect', 'sellocloud' ); ?>" />
								</td>
							</tr>
							<tr>
								<th scope="row">
									<label for="scwoo_rate_display_mode"><?php echo esc_html__( 'Checkout Courier Display', 'sellocloud' ); ?></label>
									<span class="scwoo-help-tip" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Show only the top-priority courier or let customers pick from all serviceable couriers.', 'sellocloud' ); ?>">?</span>
								</th>
								<td>
									<select id="scwoo_rate_display_mode" name="scwoo_general_settings[rate_display_mode]">
										<option value="priority" <?php selected( isset( $settings['rate_display_mode'] ) ? $settings['rate_display_mode'] : 'priority', 'priority' ); ?>>
											<?php echo esc_html__( 'Recommended Single Courier (Priority Engine)', 'sellocloud' ); ?>
										</option>
										<option value="all_couriers" <?php selected( isset( $settings['rate_display_mode'] ) ? $settings['rate_display_mode'] : 'priority', 'all_couriers' ); ?>>
											<?php echo esc_html__( 'Show All Serviceable Couriers', 'sellocloud' ); ?>
										</option>
									</select>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<?php echo esc_html__( 'Product Pincode & EDD', 'sellocloud' ); ?>
									<span class="scwoo-help-tip" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Show delivery pincode serviceability and estimated delivery date on product pages.', 'sellocloud' ); ?>">?</span>
								</th>
								<td>
									<label>
										<input type="checkbox" name="scwoo_general_settings[enable_pincode_checker]" value="1" <?php checked( ! empty( $settings['enable_pincode_checker'] ) ); ?> />
										<?php echo esc_html__( 'Enable', 'sellocloud' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<?php echo esc_html__( 'Auto-Select SelloCloud Rate', 'sellocloud' ); ?>
									<span class="scwoo-help-tip" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Select SelloCloud live shipping automatically when multiple shipping methods exist at checkout.', 'sellocloud' ); ?>">?</span>
								</th>
								<td>
									<label>
										<input type="checkbox" name="scwoo_general_settings[auto_select_rate]" value="1" <?php checked( ! isset( $settings['auto_select_rate'] ) || ! empty( $settings['auto_select_rate'] ) ); ?> />
										<?php echo esc_html__( 'Enable', 'sellocloud' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<?php echo esc_html__( 'Pincode COD Restriction', 'sellocloud' ); ?>
									<span class="scwoo-help-tip" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Hide Cash on Delivery (COD) at checkout when the destination pincode is prepaid-only.', 'sellocloud' ); ?>">?</span>
								</th>
								<td>
									<label>
										<input type="checkbox" name="scwoo_general_settings[restrict_cod_unserviceable]" value="1" <?php checked( ! empty( $settings['restrict_cod_unserviceable'] ) ); ?> />
										<?php echo esc_html__( 'Enable', 'sellocloud' ); ?>
									</label>
								</td>
							</tr>
							<tr>
								<th scope="row">
									<?php echo esc_html__( 'API Data Consent', 'sellocloud' ); ?>
									<span class="scwoo-help-tip" tabindex="0" data-tooltip="<?php echo esc_attr__( 'Allow WooCommerce to send cart pincode, weight, payment mode, and store URL to SelloCloud APIs.', 'sellocloud' ); ?>">?</span>
								</th>
								<td>
									<label>
										<input type="checkbox" name="scwoo_general_settings[api_consent]" value="1" <?php checked( ! empty( $settings['api_consent'] ) ); ?> />
										<?php echo esc_html__( 'Enable', 'sellocloud' ); ?>
									</label>
								</td>
							</tr>
						</table>

						<details class="scwoo-advanced">
							<summary><?php echo esc_html__( 'Store Onboarding Details & Advanced Settings', 'sellocloud' ); ?></summary>
							<table class="form-table" role="presentation">
								<tr>
									<th scope="row">
										<label for="scwoo_company_name"><?php echo esc_html__( 'Company / Store Name', 'sellocloud' ); ?></label>
									</th>
									<td>
										<input type="text" id="scwoo_company_name" name="scwoo_general_settings[company_name]" value="<?php echo esc_attr( $company_name ); ?>" class="regular-text" />
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label for="scwoo_concern_person"><?php echo esc_html__( 'Concern Person', 'sellocloud' ); ?></label>
									</th>
									<td>
										<input type="text" id="scwoo_concern_person" name="scwoo_general_settings[concern_person]" value="<?php echo esc_attr( $concern_person ); ?>" class="regular-text" />
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label for="scwoo_merchant_email"><?php echo esc_html__( 'Email Id', 'sellocloud' ); ?></label>
									</th>
									<td>
										<input type="email" id="scwoo_merchant_email" name="scwoo_general_settings[merchant_email]" value="<?php echo esc_attr( $merchant_email ); ?>" class="regular-text" />
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label for="scwoo_merchant_phone"><?php echo esc_html__( 'Mobile Number', 'sellocloud' ); ?></label>
									</th>
									<td>
										<input type="tel" id="scwoo_merchant_phone" name="scwoo_general_settings[merchant_phone]" value="<?php echo esc_attr( $merchant_phone ); ?>" class="regular-text" maxlength="10" placeholder="<?php echo esc_attr__( '10-digit mobile for SelloCloud login / OTP', 'sellocloud' ); ?>" />
									</td>
								</tr>
								<tr>
									<th scope="row">
										<label for="scwoo_merchant_city"><?php echo esc_html__( 'City', 'sellocloud' ); ?></label>
									</th>
									<td>
										<input type="text" id="scwoo_merchant_city" name="scwoo_general_settings[merchant_city]" value="<?php echo esc_attr( $merchant_city ); ?>" class="regular-text" />
									</td>
								</tr>
								<tr>
									<th scope="row"><?php echo esc_html__( 'Clean Uninstall', 'sellocloud' ); ?></th>
									<td>
										<label>
											<input type="checkbox" name="scwoo_general_settings[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?> />
											<?php echo esc_html__( 'Remove all plugin settings from the database if this plugin is deleted.', 'sellocloud' ); ?>
										</label>
									</td>
								</tr>
							</table>
							<div class="scwoo-shortcodes-note">
								<?php echo esc_html__( 'Shortcodes:', 'sellocloud' ); ?>
								<code>[scwoo_pincode_checker]</code> &middot;
								<code>[scwoo_track_order]</code>
							</div>
						</details>

						<?php submit_button( __( 'Save Changes', 'sellocloud' ) ); ?>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Display "Free Shipping via SelloCloud" checkbox on Product Edit > Shipping tab.
	 *
	 * @since 1.0.0
	 */
	public function add_product_free_shipping_checkbox() {
		global $post;
		$value = '';
		if ( $post && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $post->ID );
			if ( $product ) {
				$value = $product->get_meta( '_scwoo_free_shipping' );
				if ( empty( $value ) ) {
					$value = $product->get_meta( '_sellocloud_free_shipping' );
				}
			}
		}

		echo '<div class="options_group">';
		woocommerce_wp_checkbox(
			array(
				'id'          => '_scwoo_free_shipping',
				'value'       => 'yes' === $value ? 'yes' : 'no',
				'label'       => __( 'Free Shipping via SelloCloud', 'sellocloud' ),
				'description' => __( 'Offer Free Shipping to buyers for this product. In mixed carts, its weight is excluded from checkout shipping calculations.', 'sellocloud' ),
				'desc_tip'    => true,
			)
		);
		echo '</div>';
	}

	/**
	 * Save Product Edit Free Shipping meta safely with WooCommerce nonce verification.
	 *
	 * @param int $post_id Product post ID.
	 * @since 1.0.0
	 */
	public function save_product_free_shipping_checkbox( $post_id ) {
		if ( ! isset( $_POST['woocommerce_meta_nonce'] ) ) {
			return;
		}
		$nonce = sanitize_text_field( wp_unslash( $_POST['woocommerce_meta_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'woocommerce_save_data' ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$is_free = isset( $_POST['_scwoo_free_shipping'] ) ? 'yes' : 'no';
		$product = wc_get_product( $post_id );
		if ( $product ) {
			$product->update_meta_data( '_scwoo_free_shipping', $is_free );
			$product->save_meta_data();
		}
	}
}
