<?php // phpcs:ignore WordPress.Files.FileName.InvalidClassFileName -- Main plugin entry file.
/**
 * Plugin Name: PsiFi WooCommerce Gateway
 * Description: Accept payments through PsiFi secure payment processing.
 * Version: 3.4.12
 * Author: PsiFi Inc.
 * Requires Plugins: woocommerce
 * Requires at least: 6.0
 * Requires PHP: 7.4
 *
 * Copyright (c) 2026 PsiFi Inc. All rights reserved.
 * See LICENSE file for license details.
 *
 * @package PsiFi
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Plugin constants.
define( 'PSIFI_GATEWAY_VERSION', '3.4.12' );
define( 'PSIFI_GATEWAY_FILE', __FILE__ );
define( 'PSIFI_GATEWAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'PSIFI_GATEWAY_URL', plugin_dir_url( __FILE__ ) );

// API URLs.
define( 'PSIFI_API_URL', 'https://api.psifi.app' );
define( 'PSIFI_CHECKOUT_URL', 'https://checkout.psifi.app' );

/**
 * Main plugin class.
 */
class PsiFi_Gateway_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var PsiFi_Gateway_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return PsiFi_Gateway_Plugin
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'plugins_loaded', array( $this, 'init' ) );
		add_action( 'admin_notices', array( $this, 'admin_notices' ) );
	}

	/**
	 * Initialize the plugin.
	 */
	public function init() {
		// Check WooCommerce is active.
		if ( ! class_exists( 'WC_Payment_Gateway' ) ) {
			return;
		}

		// Load dependencies.
		require_once PSIFI_GATEWAY_DIR . 'includes/class-psifi-license.php';
		require_once PSIFI_GATEWAY_DIR . 'includes/class-psifi-gateway.php';
		require_once PSIFI_GATEWAY_DIR . 'includes/class-psifi-webhook.php';
		require_once PSIFI_GATEWAY_DIR . 'includes/class-psifi-logger.php';
		require_once PSIFI_GATEWAY_DIR . 'includes/class-psifi-updater.php';

		// Initialize auto-updater.
		PsiFi_Updater::get_instance();

		// Register gateway.
		add_filter( 'woocommerce_payment_gateways', array( $this, 'add_gateway' ) );

		// Register webhook handler.
		add_action( 'woocommerce_api_psifi_webhook', array( 'PsiFi_Webhook_Handler', 'handle_webhook' ) );

		// Add settings link.
		add_filter( 'plugin_action_links_' . plugin_basename( PSIFI_GATEWAY_FILE ), array( $this, 'add_settings_link' ) );

		// Load blocks support.
		add_action( 'woocommerce_blocks_loaded', array( $this, 'load_blocks_integration' ) );

		// Register AJAX endpoints.
		add_action( 'wp_ajax_psifi_check_status', array( 'PsiFi_Gateway', 'ajax_check_order_status' ) );
		add_action( 'wp_ajax_nopriv_psifi_check_status', array( 'PsiFi_Gateway', 'ajax_check_order_status' ) );
		add_action( 'wp_ajax_psifi_check_updates', array( $this, 'ajax_check_updates' ) );
		add_action( 'wp_ajax_psifi_revalidate_license', array( $this, 'ajax_revalidate_license' ) );

		// Enqueue admin scripts for settings page.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_scripts' ) );
	}

	/**
	 * Enqueue admin scripts for PsiFi settings page.
	 *
	 * @param string $hook The current admin page hook.
	 */
	public function enqueue_admin_scripts( $hook ) {
		// Only on WooCommerce settings page.
		if ( 'woocommerce_page_wc-settings' !== $hook ) {
			return;
		}

		// Only on our gateway section.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $_GET['section'] ) || 'psifi' !== $_GET['section'] ) {
			return;
		}

		// Ensure jQuery is loaded.
		wp_enqueue_script( 'jquery' );

		$nonce            = wp_create_nonce( 'psifi_check_updates' );
		$btn_text         = esc_js( __( 'Check for Updates', 'psifi' ) );
		$checking_text    = esc_js( __( 'Checking...', 'psifi' ) );
		$error_text       = esc_js( __( 'Error checking for updates.', 'psifi' ) );
		$connection_error = esc_js( __( 'Connection error. Please try again.', 'psifi' ) );

		// Re-validate license button labels. The button is rendered into the
		// `.psifi-revalidate-license-container` placeholder in the license
		// status description by JS below; the success path reloads the page,
		// so no success label is needed here.
		$revalidate_btn_text   = esc_js( __( 'Re-validate now', 'psifi' ) );
		$revalidating_text     = esc_js( __( 'Re-validating...', 'psifi' ) );
		$revalidate_error_text = esc_js( __( 'Could not re-validate license.', 'psifi' ) );
		$revalidate_nonce      = esc_js( wp_create_nonce( 'psifi_revalidate_license' ) );

		wp_add_inline_script(
			'jquery',
			"
            jQuery(function($) {
                // Inject the button via JS since wp_kses_post strips buttons from descriptions.
                var \$container = $('.psifi-update-check-container');
                if (\$container.length) {
                    // Use DOM APIs to create elements safely (avoid XSS via .html()).
                    \$container.empty();
                    \$container.append(document.createTextNode(' '));
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'button button-secondary';
                    btn.id = 'psifi-check-updates';
                    btn.textContent = '{$btn_text}';
                    \$container.append(btn);
                    \$container.append(document.createTextNode(' '));
                    var statusSpan = document.createElement('span');
                    statusSpan.id = 'psifi-update-status';
                    \$container.append(statusSpan);
                }

                \$(document).on('click', '#psifi-check-updates', function() {
                    var \$btn = \$(this);
                    var \$status = \$('#psifi-update-status');
                    \$btn.prop('disabled', true).text('{$checking_text}');
                    \$status.empty();
                    \$.post(ajaxurl, {
                        action: 'psifi_check_updates',
                        nonce: '{$nonce}'
                    }, function(response) {
                        \$btn.prop('disabled', false).text('{$btn_text}');
                        \$status.empty();
                        if (response.success) {
                            \$status.css('color', response.data.has_update ? 'green' : 'inherit');
                            \$status.text(response.data.message);
                        } else {
                            \$status.css('color', 'red');
                            \$status.text(response.data.message || '{$error_text}');
                        }
                    }).fail(function() {
                        \$btn.prop('disabled', false).text('{$btn_text}');
                        \$status.css('color', 'red');
                        \$status.text('{$connection_error}');
                    });
                });

                // Inject re-validate button (placeholder rendered by
                // PsiFi_Gateway::get_license_status_html). Mirrors the
                // Check-for-Updates pattern: wp_kses_post strips button
                // tags from gateway descriptions, so we DOM-build it here.
                var \$revalidateContainer = $('.psifi-revalidate-license-container');
                if (\$revalidateContainer.length) {
                    \$revalidateContainer.each(function() {
                        var \$container = $(this);
                        \$container.empty();
                        var revalidateBtn = document.createElement('button');
                        revalidateBtn.type = 'button';
                        revalidateBtn.className = 'button button-secondary psifi-revalidate-license-button';
                        revalidateBtn.textContent = '{$revalidate_btn_text}';
                        \$container.append(revalidateBtn);
                        \$container.append(document.createTextNode(' '));
                        var revalidateStatus = document.createElement('span');
                        revalidateStatus.className = 'psifi-revalidate-license-status';
                        \$container.append(revalidateStatus);
                    });
                }

                // Re-validate license — calls force_revalidate() server-side
                // so a merchant can recover from a stuck/poisoned cache state
                // without clearing and re-entering their key.
                \$(document).on('click', '.psifi-revalidate-license-button', function() {
                    var \$btn = \$(this);
                    var \$status = \$btn.closest('.psifi-revalidate-license-container').find('.psifi-revalidate-license-status');
                    \$btn.prop('disabled', true).text('{$revalidating_text}');
                    \$status.empty();
                    \$.post(ajaxurl, {
                        action: 'psifi_revalidate_license',
                        nonce: '{$revalidate_nonce}'
                    }, function(response) {
                        if (response.success && response.data && !response.data.disabled) {
                            // Status text is rendered server-side from the cache,
                            // so reload to surface the fresh status indicator.
                            location.reload();
                            return;
                        }
                        var isDisabledSuccess = response.success && response.data && response.data.disabled;
                        \$btn.prop('disabled', false).text('{$revalidate_btn_text}');
                        \$status.css('color', isDisabledSuccess ? '#996800' : 'red')
                            .text((response.data && response.data.message) || '{$revalidate_error_text}');
                    }).fail(function() {
                        \$btn.prop('disabled', false).text('{$revalidate_btn_text}');
                        \$status.css('color', 'red').text('{$connection_error}');
                    });
                });
            });
        "
		);
	}

	/**
	 * AJAX handler for manual update check.
	 */
	public function ajax_check_updates() {
		check_ajax_referer( 'psifi_check_updates', 'nonce' );

		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'psifi' ) ) );
		}

		// Force check for updates.
		PsiFi_Updater::force_check();

		// Get fresh update info.
		$license      = PsiFi_License::get_instance();
		$license_data = $license->get_cached_license();

		// If we couldn't reach the API at all, show error.
		if ( ! $license_data || ! isset( $license_data['config'] ) ) {
			wp_send_json_success(
				array(
					'message'    => __( 'Unable to check for updates. Please try again later.', 'psifi' ),
					'has_update' => false,
				)
			);
			return; // wp_send_json_success calls wp_die(), but return satisfies static analyzers.
		}

		$update_info = $license_data['config']['updateInfo'] ?? null;

		// updateInfo is null when running latest version (API returns null = no update needed).
		if ( $update_info && ! empty( $update_info['version'] )
			&& version_compare( PSIFI_GATEWAY_VERSION, $update_info['version'], '<' ) ) {
			wp_send_json_success(
				array(
					'message'     => sprintf(
					/* translators: %s: new version number. */
						__( 'Update available: version %s. Go to Plugins page to update.', 'psifi' ),
						esc_html( $update_info['version'] )
					),
					'has_update'  => true,
					'new_version' => $update_info['version'],
				)
			);
		} else {
			wp_send_json_success(
				array(
					'message'    => __( 'You are running the latest version.', 'psifi' ),
					'has_update' => false,
				)
			);
		}
	}

	/**
	 * AJAX handler for revalidating license (used from disabled admin notice).
	 */
	public function ajax_revalidate_license() {
		check_ajax_referer( 'psifi_revalidate_license', 'nonce' );

		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'psifi' ) ) );
		}

		$license = PsiFi_License::get_instance();
		$result  = $license->force_revalidate();

		if ( $result && ! empty( $result['success'] ) ) {
			$still_disabled = ! empty( $result['config']['pluginDisabled'] );
				wp_send_json_success(
					array(
						'disabled' => $still_disabled,
						'message'  => $still_disabled
							? __( 'License revalidated, but plugin is still disabled. Please update to the latest version.', 'psifi' )
							: __( 'License revalidated successfully. Plugin is now active.', 'psifi' ),
					)
				);
		} elseif ( is_array( $result ) && isset( $result['success'] ) && false === $result['success'] ) {
			wp_send_json_error(
				array(
					'message' => $result['error']['message'] ?? __( 'License validation failed.', 'psifi' ),
				)
			);
		} else {
			wp_send_json_error( array( 'message' => __( 'Unable to reach PsiFi servers. Please try again later.', 'psifi' ) ) );
		}
	}

	/**
	 * Add gateway to WooCommerce.
	 *
	 * @param array $gateways Existing payment gateways.
	 * @return array Modified gateways list.
	 */
	public function add_gateway( $gateways ) {
		$gateways[] = 'PsiFi_Gateway';
		return $gateways;
	}

	/**
	 * Add settings link to plugins page.
	 *
	 * @param array $links Existing plugin action links.
	 * @return array Modified links.
	 */
	public function add_settings_link( $links ) {
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			admin_url( 'admin.php?page=wc-settings&tab=checkout&section=psifi' ),
			__( 'Settings', 'psifi' )
		);
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Admin notices for configuration issues.
	 */
	public function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Check if license is valid.
		$license = PsiFi_License::get_instance();

		// Check if plugin has been remotely disabled (takes priority over unlicensed notice).
		if ( $license->is_licensed() && $license->is_disabled() ) {
			$reason       = $license->get_disabled_reason();
			$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=psifi' );
			$plugins_url  = admin_url( 'plugins.php' );
			$nonce        = wp_create_nonce( 'psifi_revalidate_license' );

			printf(
				'<div class="notice notice-error"><p><strong>%s</strong> %s</p><p><a href="%s">%s</a> | <button type="button" id="psifi-revalidate-license" class="button-link" data-nonce="%s">%s</button> <span id="psifi-revalidate-status"></span> | <a href="%s">%s</a></p></div>',
				esc_html__( 'PsiFi Gateway has been disabled.', 'psifi' ),
				$reason ? esc_html( $reason ) : esc_html__( 'Please update to the latest version.', 'psifi' ),
				esc_url( $plugins_url ),
				esc_html__( 'Check for updates', 'psifi' ),
				esc_attr( $nonce ),
				esc_html__( 'Revalidate license', 'psifi' ),
				esc_url( $settings_url ),
				esc_html__( 'Settings', 'psifi' )
			);

			$revalidating_text = esc_js( __( 'Revalidating...', 'psifi' ) );
			$btn_text          = esc_js( __( 'Revalidate license', 'psifi' ) );
			$error_text        = esc_js( __( 'Connection error. Please try again.', 'psifi' ) );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.EnqueuedResources.NonEnqueuedScript -- All variables are pre-escaped with esc_js().
			echo "<script>
			jQuery(function($) {
				$('#psifi-revalidate-license').on('click', function() {
					var btn = $(this);
					var status = $('#psifi-revalidate-status');
					btn.prop('disabled', true).text('{$revalidating_text}');
					status.empty();
					$.post(ajaxurl, {
						action: 'psifi_revalidate_license',
						nonce: btn.data('nonce')
					}, function(response) {
						if (response.success && response.data && !response.data.disabled) {
							location.reload();
						} else {
							var isDisabledSuccess = response.success && response.data && response.data.disabled;
							btn.prop('disabled', false).text('{$btn_text}');
							status.css('color', isDisabledSuccess ? '#996800' : 'red').text(response.data ? response.data.message : '{$error_text}');
						}
					}).fail(function() {
						btn.prop('disabled', false).text('{$btn_text}');
						status.css('color', 'red').text('{$error_text}');
					});
				});
			});
			</script>";
			return;
		}

		if ( ! $license->is_licensed() ) {
			$settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=psifi' );
			$status       = $license->get_status();
			$message      = empty( $license->get_license_key() )
				? __( 'Please enter your license key to activate the plugin.', 'psifi' )
				: ( $status['message'] ?? __( 'Please enter your license key to activate the plugin.', 'psifi' ) );
			printf(
				'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
				/* translators: %s: license validation status message. */
				esc_html( sprintf( __( 'PsiFi Gateway: %s', 'psifi' ), $message ) ),
				esc_url( $settings_url ),
				esc_html__( 'Configure now', 'psifi' )
			);
		}
	}

	/**
	 * Load WooCommerce Blocks integration.
	 */
	public function load_blocks_integration() {
		if ( class_exists( 'Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			$blocks_file = PSIFI_GATEWAY_DIR . 'includes/class-psifi-blocks-support.php';
			if ( file_exists( $blocks_file ) ) {
				require_once $blocks_file;
				if ( class_exists( 'PsiFi_Blocks_Support' ) ) {
					\Automattic\WooCommerce\Blocks\Package::container()->get(
						\Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry::class
					)->register( new PsiFi_Blocks_Support() );
				}
			}
		}
	}
}

// Initialize plugin.
PsiFi_Gateway_Plugin::get_instance();

// Register activation/deactivation hooks.
register_activation_hook( __FILE__, 'psifi_gateway_activate' );
register_deactivation_hook( __FILE__, 'psifi_gateway_deactivate' );

// phpcs:disable Universal.Files.SeparateFunctionsFromOO.Mixed -- Standalone functions registered via WordPress hooks.

/**
 * Plugin activation - schedule cron jobs.
 */
function psifi_gateway_activate() {
	// Always clear old schedules first to avoid duplicate/legacy jobs.
	wp_clear_scheduled_hook( 'psifi_cleanup_pending_orders' );

	// Optional abandoned-order cleanup (disabled by default to avoid premature cancellations).
	if ( psifi_is_abandoned_order_cleanup_enabled() ) {
		wp_schedule_event( time(), 'daily', 'psifi_cleanup_pending_orders' );
	}
}

/**
 * Plugin deactivation - clean up cron jobs.
 */
function psifi_gateway_deactivate() {
	// Remove ALL scheduled events for our cron hook.
	// wp_clear_scheduled_hook removes all occurrences, unlike wp_unschedule_event.
	wp_clear_scheduled_hook( 'psifi_cleanup_pending_orders' );
}

/**
 * Whether abandoned PsiFi order cleanup is enabled.
 *
 * Disabled by default so orders can wait indefinitely for a webhook update.
 * Merchants can enable this from gateway settings, and developers can still
 * override via filter.
 *
 * @return bool
 */
function psifi_is_abandoned_order_cleanup_enabled() {
	$settings   = get_option( 'woocommerce_psifi_settings', array() );
	$is_enabled = isset( $settings['enable_abandoned_order_cleanup'] ) && 'yes' === $settings['enable_abandoned_order_cleanup'];

	$filtered = apply_filters( 'psifi_enable_abandoned_order_cleanup', $is_enabled, $settings );

	// Respect explicit booleans first.
	if ( is_bool( $filtered ) ) {
		return $filtered;
	}

	// Normalize common string/int forms to avoid truthy string surprises (e.g. "no").
	if ( is_string( $filtered ) ) {
		$value = strtolower( trim( $filtered ) );

		if ( in_array( $value, array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}

		if ( in_array( $value, array( '0', 'false', 'no', 'off', '' ), true ) ) {
			return false;
		}
	}

	if ( is_int( $filtered ) ) {
		if ( 1 === $filtered ) {
			return true;
		}

		if ( 0 === $filtered ) {
			return false;
		}
	}

	if ( is_float( $filtered ) ) {
		if ( 1.0 === $filtered ) {
			return true;
		}

		if ( 0.0 === $filtered ) {
			return false;
		}
	}

	if ( null === $filtered ) {
		return false;
	}

	return (bool) $filtered;
}

/**
 * Keep abandoned-order cleanup schedule in sync with effective configuration.
 *
 * Effective configuration includes both saved gateway settings and the
 * `psifi_enable_abandoned_order_cleanup` filter.
 *
 * @return void
 */
function psifi_sync_abandoned_order_cleanup_schedule() {
	$next_scheduled = wp_next_scheduled( 'psifi_cleanup_pending_orders' );

	if ( psifi_is_abandoned_order_cleanup_enabled() ) {
		if ( ! $next_scheduled ) {
			wp_schedule_event( time(), 'daily', 'psifi_cleanup_pending_orders' );
		}
		return;
	}

	if ( $next_scheduled ) {
		wp_clear_scheduled_hook( 'psifi_cleanup_pending_orders' );
	}
}

/**
 * Sync schedule only when enabled/disabled state changes.
 *
 * This avoids calling wp_next_scheduled/wp_clear_scheduled_hook on every
 * request while still applying updates after plugin upgrades and setting changes.
 *
 * @return void
 */
function psifi_maybe_sync_abandoned_order_cleanup_schedule() {
	$target_state = psifi_is_abandoned_order_cleanup_enabled() ? 'enabled' : 'disabled';
	$stored_state = get_option( 'psifi_abandoned_order_cleanup_schedule_state', '' );

	if ( $target_state === $stored_state ) {
		return;
	}

	psifi_sync_abandoned_order_cleanup_schedule();
	update_option( 'psifi_abandoned_order_cleanup_schedule_state', $target_state, false );
}
add_action( 'init', 'psifi_maybe_sync_abandoned_order_cleanup_schedule' );

/**
 * Handle abandoned order cleanup cron job.
 */
add_action( 'psifi_cleanup_pending_orders', 'psifi_cleanup_pending_orders_handler' );

/**
 * Clean up PsiFi orders that have been pending for more than 24 hours.
 *
 * This runs only when enabled via gateway settings or
 * `psifi_enable_abandoned_order_cleanup`.
 */
function psifi_cleanup_pending_orders_handler() {
	if ( ! psifi_is_abandoned_order_cleanup_enabled() ) {
		return;
	}

	// Only run if WooCommerce is active.
	if ( ! class_exists( 'WC_Order' ) ) {
		return;
	}

	// Find PsiFi orders that have been pending for more than 24 hours.
	$args = array(
		'status'       => 'pending',
		'limit'        => 50,
		'date_created' => '<' . ( time() - DAY_IN_SECONDS ),
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Required for order lookup by session ID.
		'meta_key'     => '_psifi_session_id',
		'meta_compare' => 'EXISTS',
	);

	$orders = wc_get_orders( $args );

	foreach ( $orders as $order ) {
		// Check if session has expired (sessions expire after 30 minutes typically).
		$session_expires = $order->get_meta( '_psifi_session_expires' );

		// Convert ISO-8601 string to Unix timestamp for comparison.
		$expires_timestamp = $session_expires ? strtotime( $session_expires ) : 0;

		// If no expiry set or expired more than 24 hours ago, cancel the order.
		if ( empty( $session_expires ) || $expires_timestamp < ( time() - DAY_IN_SECONDS ) ) {
			$order->update_status(
				'cancelled',
				__( 'Order automatically cancelled: PsiFi checkout session expired without payment.', 'psifi' )
			);

			// Restore stock if it was reduced.
			wc_maybe_increase_stock_levels( $order->get_id() );

			// Log the cleanup.
			if ( class_exists( 'PsiFi_Logger' ) ) {
				PsiFi_Logger::info(
					sprintf(
						'Order %d auto-cancelled: abandoned PsiFi checkout',
						$order->get_id()
					)
				);
			}
		}
	}
}
