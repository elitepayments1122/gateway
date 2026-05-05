<?php
/**
 * PsiFi WooCommerce Payment Gateway
 *
 * Handles checkout session creation and payment processing.
 *
 * Copyright (c) 2026 PsiFi Inc. All rights reserved.
 * See LICENSE file for license details.
 *
 * @package PsiFi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PsiFi Payment Gateway class.
 *
 * Extends WC_Payment_Gateway to provide PsiFi payment integration.
 */
class PsiFi_Gateway extends WC_Payment_Gateway {

	/**
	 * Merchant pays fees setting.
	 *
	 * @var bool
	 */
	public $merchant_pays_fees;

	/**
	 * Enable shipping address collection.
	 *
	 * @var bool
	 */
	public $enable_shipping;

	/**
	 * Button color.
	 *
	 * @var string
	 */
	public $button_color;

	/**
	 * Instructions for thank you page.
	 *
	 * @var string
	 */
	public $instructions;

	/**
	 * Enable for specific shipping methods.
	 *
	 * @var array
	 */
	public $enable_for_methods;

	/**
	 * Enable for virtual products.
	 *
	 * @var bool
	 */
	public $enable_for_virtual;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = 'psifi';
		$this->has_fields         = false;
		$this->method_title       = __( 'PsiFi Payment Gateway', 'psifi' );
		$this->method_description = __( 'Accept crypto and card payments through PsiFi secure checkout.', 'psifi' );

		$icon = apply_filters( 'woocommerce_psifi_icon', '' );
		if ( is_string( $icon ) && '' !== $icon ) {
			$this->icon = $icon;
		}

		// Support.
		$this->supports = array(
			'products',
		);

		// Load settings.
		$this->init_form_fields();
		$this->init_settings();

		// Get settings.
		$this->title              = $this->get_option( 'title' );
		$this->description        = $this->get_option( 'description' );
		$this->instructions       = $this->get_option( 'instructions' );
		$this->merchant_pays_fees = 'yes' === $this->get_option( 'merchant_pays_fees', 'yes' );
		$this->enable_shipping    = 'yes' === $this->get_option( 'enable_shipping', 'yes' );
		$this->button_color       = $this->get_option( 'button_color', '#54A44D' );
		$this->enable_for_methods = $this->get_option( 'enable_for_methods', array() );
		$this->enable_for_virtual = 'yes' === $this->get_option( 'enable_for_virtual', 'yes' );

		// Actions.
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'display_admin_order_meta' ), 10, 1 );
	}

	/**
	 * Initialize form fields.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'                        => array(
				'title'   => __( 'Enable/Disable', 'psifi' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable PsiFi Payment Gateway', 'psifi' ),
				'default' => 'no',
			),
			'license_key'                    => array(
				'title'             => __( 'License Key', 'psifi' ),
				'type'              => 'text',
				'description'       => $this->get_license_status_html(),
				'default'           => '',
				'custom_attributes' => array(
					'autocomplete' => 'off',
				),
			),
			'title'                          => array(
				'title'       => __( 'Title', 'psifi' ),
				'type'        => 'text',
				'description' => __( 'Title shown to customer during checkout.', 'psifi' ),
				'default'     => __( 'Secure Checkout', 'psifi' ),
				'desc_tip'    => true,
			),
			'description'                    => array(
				'title'       => __( 'Description', 'psifi' ),
				'type'        => 'textarea',
				'description' => __( 'Description shown to customer during checkout.', 'psifi' ),
				'default'     => __( 'Pay securely with your preferred payment method.', 'psifi' ),
			),
			'merchant_pays_fees'             => array(
				'title'       => __( 'Merchant Pays Fees', 'psifi' ),
				'type'        => 'checkbox',
				'label'       => __( 'Absorb payment processing fees (customer sees exact cart total)', 'psifi' ),
				'default'     => 'yes',
				'description' => __( 'When enabled, you absorb the fees and customers see the exact cart total.', 'psifi' ),
			),
			'enable_shipping'                => array(
				'title'   => __( 'Collect Shipping Address', 'psifi' ),
				'type'    => 'checkbox',
				'label'   => __( 'Collect shipping address at checkout', 'psifi' ),
				'default' => 'yes',
			),
			'button_color'                   => array(
				'title'       => __( 'Button Color', 'psifi' ),
				'type'        => 'color',
				'description' => __( 'Color for the checkout button.', 'psifi' ),
				'default'     => '#54A44D',
				'desc_tip'    => true,
			),
			'instructions'                   => array(
				'title'       => __( 'Instructions', 'psifi' ),
				'type'        => 'textarea',
				'description' => __( 'Instructions shown on thank you page and in emails.', 'psifi' ),
				'default'     => __( 'Thank you for your payment. Your order is being processed.', 'psifi' ),
				'desc_tip'    => true,
			),
			'enable_for_methods'             => array(
				'title'             => __( 'Enable for Shipping Methods', 'psifi' ),
				'type'              => 'multiselect',
				'class'             => 'wc-enhanced-select',
				'css'               => 'width: 400px;',
				'default'           => '',
				'description'       => __( 'Leave blank to enable for all methods.', 'psifi' ),
				'options'           => $this->get_shipping_method_options(),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'data-placeholder' => __( 'Select shipping methods', 'psifi' ),
				),
			),
			'enable_for_virtual'             => array(
				'title'   => __( 'Virtual Orders', 'psifi' ),
				'label'   => __( 'Accept PsiFi for virtual/downloadable orders', 'psifi' ),
				'type'    => 'checkbox',
				'default' => 'yes',
			),
			'enable_abandoned_order_cleanup' => array(
				'title'       => __( 'Abandoned Order Auto-Cleanup (Advanced)', 'psifi' ),
				'type'        => 'checkbox',
				'label'       => __( 'Automatically cancel unpaid PsiFi orders after 24 hours', 'psifi' ),
				'default'     => 'no',
				'description' => __( 'Technical override: keep this disabled so PsiFi can send final status updates via webhook (recommended). Enable only if you intentionally want WooCommerce to auto-cancel abandoned PsiFi orders after 24 hours.', 'psifi' ),
				'desc_tip'    => true,
			),
			'auto_updates'                   => array(
				'title'       => __( 'Automatic Updates', 'psifi' ),
				'type'        => 'checkbox',
				'label'       => __( 'Enable automatic plugin updates (recommended)', 'psifi' ),
				'default'     => 'yes',
				'description' => $this->get_auto_updates_description(),
			),
		);
	}

	/**
	 * Get license status HTML for settings description.
	 *
	 * @return string License status HTML.
	 */
	private function get_license_status_html() {
		$license = PsiFi_License::get_instance();
		$status  = $license->get_status();
		$has_key = ! empty( $license->get_license_key() );

		// Placeholder span for the "Re-validate now" button. The actual button
		// is injected by JS in `PsiFi_Gateway_Plugin::enqueue_admin_scripts()`,
		// because WooCommerce runs `wp_kses_post()` on field descriptions and
		// strips `<button>` tags and data attributes. The nonce is supplied by
		// the inline admin script instead of storing it on this placeholder.
		$revalidate_placeholder = '';
		if ( $has_key ) {
			$revalidate_placeholder = '<br><span class="psifi-revalidate-license-container"></span>';
		}

		if ( 'active' === $status['status'] ) {
			$webhook_secret_note = $this->get_webhook_secret_note( $license->get_webhook_secret() );

			return sprintf(
				'<span style="color:green;">&#10003; %s</span><br><small>%s: %s | %s: %s</small><br><small>%s</small>%s',
				esc_html( $status['message'] ),
				esc_html__( 'Merchant', 'psifi' ),
				esc_html( $status['merchantName'] ),
				esc_html__( 'Activations', 'psifi' ),
				esc_html( $status['activations'] ),
				esc_html( $webhook_secret_note ),
				$revalidate_placeholder
			);
		}

		return sprintf(
			'<span style="color:red;">&#10007; %s</span><br><small>%s</small>%s',
			esc_html( $status['message'] ),
			esc_html__( 'Enter your license key from the PsiFi Portal and save.', 'psifi' ),
			$revalidate_placeholder
		);
	}

	/**
	 * Build a safe, read-only status line for the WooCommerce webhook secret.
	 *
	 * @param string|null $secret The configured webhook secret.
	 * @return string Human-readable note for settings UI.
	 */
	private function get_webhook_secret_note( $secret ) {
		if ( ! is_string( $secret ) || '' === $secret ) {
			return __( 'WooCommerce webhook secret is managed by PsiFi and is read-only.', 'psifi' );
		}

		// Show only the trailing 4 chars to help support/debug without exposing the secret.
		$normalized_secret = 0 === strpos( $secret, 'whsec_' ) ? substr( $secret, 6 ) : $secret;

		// Defensive guard: avoid exposing full value if stored secret is unexpectedly short.
		if ( strlen( $normalized_secret ) < 8 ) {
			return __( 'WooCommerce webhook secret is managed by PsiFi and is read-only.', 'psifi' );
		}

		$suffix = substr( $normalized_secret, -4 );

		return sprintf(
			/* translators: %s: last 4 characters of the webhook secret. */
			__( 'WooCommerce webhook secret: ****%s (managed by PsiFi, read-only, separate from Developer webhooks).', 'psifi' ),
			$suffix
		);
	}

	/**
	 * Get auto updates description HTML with version info.
	 *
	 * Note: The "Check for Updates" button is injected via JavaScript
	 * because wp_kses_post strips button elements from descriptions.
	 *
	 * @return string Auto updates description HTML.
	 */
	private function get_auto_updates_description() {
		return sprintf(
			'%s<br><strong>%s</strong> %s <span class="psifi-update-check-container"></span>',
			esc_html__( 'Keep the plugin up to date automatically with security fixes and new features.', 'psifi' ),
			esc_html__( 'Current version:', 'psifi' ),
			esc_html( PSIFI_GATEWAY_VERSION )
		);
	}

	/**
	 * Process admin options (handle license activation).
	 *
	 * @return void
	 */
	public function process_admin_options() {
		// Get the submitted license key before parent processing.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$new_license_key = isset( $_POST['woocommerce_psifi_license_key'] ) ? sanitize_text_field( wp_unslash( $_POST['woocommerce_psifi_license_key'] ) ) : '';
		$old_license_key = $this->get_option( 'license_key', '' );

		// Call parent to save settings.
		parent::process_admin_options();

		$license = PsiFi_License::get_instance();

		if ( ! empty( $new_license_key ) ) {
			if ( ! $license->should_activate_license_key( $new_license_key ) ) {
				return;
			}

			$result = $license->activate_license( $new_license_key );
			if ( $result['success'] ) {
				WC_Admin_Settings::add_message( $result['message'] );
			} else {
				WC_Admin_Settings::add_error( $result['message'] );
			}
			return;
		}

		if ( ! empty( $old_license_key ) ) {
			$result = $license->deactivate_license();
			WC_Admin_Settings::add_message( $result['message'] );
		}
	}

	/**
	 * Check if gateway is available.
	 *
	 * @return bool Whether the gateway is available.
	 */
	public function is_available() {
		// Check license.
		$license = PsiFi_License::get_instance();
		if ( ! $license->is_licensed() ) {
			return false;
		}

		// Check if plugin has been remotely disabled.
		if ( $license->is_disabled() ) {
			return false;
		}

		// Check parent availability.
		if ( ! parent::is_available() ) {
			return false;
		}

		// Check shipping method restrictions.
		if ( $this->should_check_shipping_methods() ) {
			$chosen_shipping = $this->get_chosen_shipping_method();
			if ( ! $this->is_shipping_method_allowed( $chosen_shipping ) ) {
				return false;
			}
		}

		// Check virtual products.
		if ( ! $this->enable_for_virtual && ! $this->cart_needs_shipping() ) {
			return false;
		}

		return true;
	}

	/**
	 * Check if cart needs shipping.
	 *
	 * @return bool Whether the cart needs shipping.
	 */
	private function cart_needs_shipping() {
		if ( WC()->cart && WC()->cart->needs_shipping() ) {
			return true;
		}
		return false;
	}

	/**
	 * Check if we should verify shipping methods.
	 *
	 * @return bool Whether shipping methods should be checked.
	 */
	private function should_check_shipping_methods() {
		return ! empty( $this->enable_for_methods ) && $this->cart_needs_shipping();
	}

	/**
	 * Get chosen shipping method.
	 *
	 * @return string The chosen shipping method ID.
	 */
	private function get_chosen_shipping_method() {
		if ( WC()->session && WC()->session->get( 'chosen_shipping_methods' ) ) {
			$methods = WC()->session->get( 'chosen_shipping_methods' );
			return ! empty( $methods ) ? $methods[0] : '';
		}
		return '';
	}

	/**
	 * Check if shipping method is allowed.
	 *
	 * @param string $method The shipping method to check.
	 * @return bool Whether the shipping method is allowed.
	 */
	private function is_shipping_method_allowed( $method ) {
		if ( empty( $this->enable_for_methods ) ) {
			return true;
		}

		foreach ( $this->enable_for_methods as $allowed ) {
			if ( $method === $allowed ) {
				return true;
			}

			if ( false === strpos( $allowed, ':' ) && strpos( $method, $allowed . ':' ) === 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get shipping method options for settings.
	 *
	 * @return array Shipping method options.
	 */
	private function get_shipping_method_options() {
		$options = array();

		// Only load shipping zones on admin pages to avoid unnecessary DB
		// queries on the frontend and potential fatal errors from corrupted
		// shipping method data during early gateway initialisation.
		if ( ! is_admin() || ! class_exists( 'WC_Shipping_Zones' ) ) {
			return $options;
		}

		try {
			$zones   = WC_Shipping_Zones::get_zones();
			$zones[] = array(
				'id'               => 0,
				'zone_name'        => __( 'Rest of the World', 'psifi' ),
				'shipping_methods' => ( new WC_Shipping_Zone( 0 ) )->get_shipping_methods(),
			);

			foreach ( $zones as $zone ) {
				if ( empty( $zone['shipping_methods'] ) ) {
					continue;
				}
				foreach ( $zone['shipping_methods'] as $method ) {
					if ( ! is_object( $method ) ) {
						continue;
					}
					$rate_id             = $method->get_rate_id();
					$title               = $method->get_title() ? $method->get_title() : $method->get_method_title();
					$options[ $rate_id ] = sprintf( '%s - %s', $zone['zone_name'], $title );
				}
			}
		} catch ( \Throwable $e ) {
			// Shipping zone data may be corrupted or unavailable — return
			// empty options rather than crashing the entire site.
			return array();
		}

		return $options;
	}

	/**
	 * Process payment.
	 *
	 * @param int $order_id The order ID to process.
	 * @return array Result array with 'result' and optionally 'redirect'.
	 *
	 * @throws Exception When checkout session creation fails.
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );

		try {
			// Create checkout session via API v2.
			$session = $this->create_checkout_session( $order );

			if ( ! $session || ! isset( $session['id'] ) ) {
				throw new Exception( esc_html( __( 'Failed to create checkout session', 'psifi' ) ) );
			}

			// Store session info in order meta.
			$order->update_meta_data( '_psifi_session_id', $session['id'] );
			$order->update_meta_data( '_psifi_session_expires', $session['expires_at'] );
			$order->save();

			// Set order status to pending (DO NOT reduce stock yet).
			$order->update_status( 'pending', __( 'Awaiting PsiFi payment', 'psifi' ) );

			// Clear cart.
			WC()->cart->empty_cart();

			// Get checkout URL.
			$checkout_url = $session['url'];

			PsiFi_Logger::log( sprintf( 'Order %d: Created session %s, redirecting to checkout', $order_id, $session['id'] ) );

			return array(
				'result'   => 'success',
				'redirect' => $checkout_url,
			);

		} catch ( Exception $e ) {
			PsiFi_Logger::log( sprintf( 'Order %d: Payment error - %s', $order_id, $e->getMessage() ) );
			wc_add_notice( __( 'Payment error: ', 'psifi' ) . $e->getMessage(), 'error' );
			return array( 'result' => 'failure' );
		}
	}

	/**
	 * Create checkout session via API v2.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return array The checkout session data from the API.
	 *
	 * @throws Exception When the license is invalid or API request fails.
	 */
	private function create_checkout_session( $order ) {
		$license = PsiFi_License::get_instance();
		$api_key = $license->get_api_key();
		$config  = $license->get_config();

		if ( ! $api_key ) {
			throw new Exception( esc_html( __( 'Plugin not properly licensed', 'psifi' ) ) );
		}

		// Build items array with full product data for catalog import.
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$product = $item->get_product();

			// Skip if product was deleted or is unavailable.
			if ( ! $product ) {
				continue;
			}

			// Use the line item's actual subtotal (after BOGO/free-with-purchase
			// promo plugins, before coupon distribution), not the catalog price.
			// Catalog price is the regular product price and ignores cart-state
			// adjustments — using it here causes items + shipping − discount to
			// disagree with $order->get_total() whenever a line is promo'd to a
			// different price than the catalog. PsiFi rejects such mismatches.
			$quantity = floatval( $item->get_quantity() );
			if ( $quantity <= 0 ) {
				continue;
			}
			$line_subtotal = floatval( $item->get_subtotal() );
			$unit_price    = $line_subtotal / $quantity;

			$item_data = array(
				'name'      => $item->get_name(),
				'price'     => $unit_price,
				'quantity'  => $quantity,
				'productId' => (string) $item->get_product_id(),
			);

			// Add variation ID if applicable.
			if ( $item->get_variation_id() ) {
				$item_data['variationId'] = (string) $item->get_variation_id();
			}

			// Add SKU if available (for product catalog matching).
			$sku = $product->get_sku();
			if ( $sku ) {
				$item_data['sku'] = $sku;
			}

			// Add product image URL if available.
			$image_id = $product->get_image_id();
			if ( $image_id ) {
				$image_url = wp_get_attachment_image_url( $image_id, 'medium' );
				if ( $image_url ) {
					$item_data['image'] = $image_url;
				}
			}

			// Add short description if available (limit to 2000 chars to match Shopify).
			$description = $product->get_short_description();
			if ( $description ) {
				$item_data['description'] = substr( wp_strip_all_tags( $description ), 0, 2000 );
			}

			$items[] = $item_data;
		}

		// Validate product lines before accounting for fees. Fees are not products
		// and should not make an order with deleted/unavailable products payable.
		if ( empty( $items ) ) {
			throw new Exception( esc_html( __( 'No valid products found in order. Products may have been deleted.', 'psifi' ) ) );
		}

		// Track cart-level fees in metadata so they reconcile the WooCommerce
		// order total without becoming synthetic catalog products in PsiFi.
		$positive_fee_total = 0.0;
		$negative_fee_total = 0.0;
		foreach ( $order->get_fees() as $fee ) {
			$fee_total = floatval( $fee->get_total() );
			if ( $fee_total > 0 ) {
				$positive_fee_total += $fee_total;
			} elseif ( $fee_total < 0 ) {
				// Negative fee — represents a discount that isn't a coupon.
				$negative_fee_total += abs( $fee_total );
			}
		}

		// Build shipping address when available.
		// Auto-detect from the WC order: if the order has a shipping address, always
		// include it regardless of the admin "Collect Shipping Address" setting.
		// The setting controls whether PsiFi shows an empty form when WC has no address.
		$shipping_address = null;
		if ( $order->get_shipping_address_1() ) {
			$shipping_address = array(
				'first_name' => $order->get_shipping_first_name() ? $order->get_shipping_first_name() : $order->get_billing_first_name(),
				'last_name'  => $order->get_shipping_last_name() ? $order->get_shipping_last_name() : $order->get_billing_last_name(),
				'street'     => $order->get_shipping_address_1(),
				'street2'    => $order->get_shipping_address_2(),
				'city'       => $order->get_shipping_city(),
				'state'      => $order->get_shipping_state(),
				'zip'        => $order->get_shipping_postcode(),
				'country'    => $order->get_shipping_country(),
			);
			// get_shipping_phone() was added in WooCommerce 5.6.
			if ( method_exists( $order, 'get_shipping_phone' ) && $order->get_shipping_phone() ) {
				$shipping_address['phone'] = $order->get_shipping_phone();
			}
		}

		// Build billing address — always send when any billing data exists so the
		// checkout has the full picture for address verification / receipts.
		$billing_address = null;
		if ( $order->get_billing_address_1() || $order->get_billing_first_name() ) {
			$billing_address = array(
				'first_name' => $order->get_billing_first_name(),
				'last_name'  => $order->get_billing_last_name(),
				'street'     => $order->get_billing_address_1(),
				'street2'    => $order->get_billing_address_2(),
				'city'       => $order->get_billing_city(),
				'state'      => $order->get_billing_state(),
				'zip'        => $order->get_billing_postcode(),
				'country'    => $order->get_billing_country(),
				'phone'      => $order->get_billing_phone(),
				'email'      => $order->get_billing_email(),
			);
		}

		// Build API v2 payload.
		// Note: Use camelCase 'totalAmount' so checkout sets fixedAmount correctly.
		$discount_total = floatval( $order->get_total_discount() ) + $negative_fee_total;
		$payload        = array(
			'mode'                    => 'payment',
			'items'                   => $items,
			'totalAmount'             => floatval( $order->get_total() ),
			'currency'                => $order->get_currency(),
			'external_id'             => $order->get_order_key(),
			'customer_email'          => $order->get_billing_email(),
			'customer_name'           => $order->get_formatted_billing_full_name(),
			'redirect_url'            => $this->get_return_url( $order ),
			'webhook_url'             => WC()->api_request_url( 'psifi_webhook' ),
			'merchant_pays_fees'      => $this->merchant_pays_fees,
			'enable_shipping_address' => $this->enable_shipping || ! empty( $shipping_address ) || floatval( $order->get_shipping_total() ) > 0,
			'metadata'                => array(
				'platform'        => 'woocommerce',
				'order_id'        => $order->get_id(),
				'order_key'       => $order->get_order_key(),
				'plugin_version'  => PSIFI_GATEWAY_VERSION,
				'coupons'         => implode( ',', $order->get_coupon_codes() ),
				'shipping_method' => $order->get_shipping_method(),
				'shipping_cost'   => floatval( $order->get_shipping_total() ),
				'tax'             => floatval( $order->get_total_tax() ),
				'fees'            => $positive_fee_total,
				'discount'        => $discount_total,
				'totalAmount'     => floatval( $order->get_total() ),
			),
		);

		// Reconciliation: sum(items) + shipping + tax − discount must equal totalAmount,
		// otherwise the PsiFi API will reject the request. If this fires, there's
		// a cart-shape we don't yet handle (e.g., compound tax, exotic fee plugin)
		// and we want to know about it before the merchant does.
		$items_total = 0.0;
		foreach ( $items as $i ) {
			$items_total += floatval( $i['price'] ) * floatval( $i['quantity'] );
		}
		$expected_total = $items_total
			+ $payload['metadata']['shipping_cost']
			+ $payload['metadata']['tax']
			+ $payload['metadata']['fees']
			- $payload['metadata']['discount'];
		$drift          = abs( $expected_total - $payload['totalAmount'] );
		if ( $drift > 0.01 ) {
			PsiFi_Logger::log(
				sprintf(
					'Order %d: cart reconciliation drift of $%.4f (items=$%.4f, shipping=$%.4f, tax=$%.4f, fees=$%.4f, discount=$%.4f, total=$%.4f). PsiFi API will reject this payload.',
					$order->get_id(),
					$drift,
					$items_total,
					$payload['metadata']['shipping_cost'],
					$payload['metadata']['tax'],
					$payload['metadata']['fees'],
					$payload['metadata']['discount'],
					$payload['totalAmount']
				)
			);
		}

		// Lock the discount field when WooCommerce has already applied coupons,
		// matching the Shopify behaviour so the checkout page shows read-only mode.
		$wc_coupon_discount      = floatval( $order->get_total_discount() );
		$has_wc_managed_discount = '' !== $payload['metadata']['coupons'] || $wc_coupon_discount > 0.0;
		if ( $has_wc_managed_discount ) {
			$payload['metadata']['discount_source'] = 'woocommerce';
			$payload['metadata']['discount_locked'] = true;
		}

		// Always include customer fields — checkout uses these for pre-fill and
		// payment provider requirements.  Empty strings are fine; missing keys are not.
		$payload['customer_phone'] = $order->get_billing_phone();
		$payload['customer_note']  = $order->get_customer_note();

		if ( $shipping_address ) {
			$payload['shipping_address'] = $shipping_address;
		}
		if ( $billing_address ) {
			$payload['billing_address'] = $billing_address;
		}

		// Note: We intentionally do NOT send WC coupon codes to PsiFi.
		// The totalAmount already reflects the discounted price after WC coupons.
		// Sending the coupon code could cause double-discounting if PsiFi has a matching promo.

		// Send payment_method only when an explicit per-session override is provided.
		// Default checkout behavior should use live merchant config on the backend.
		$payment_method_override = $this->get_payment_method_override( $order );
		if ( $payment_method_override ) {
			$payload['payment_method'] = $payment_method_override;
		}

		// Make API request with retry.
		$response = $this->request_checkout_session( $order, $payload, $api_key );

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( $response->get_error_message() ) );
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$data        = json_decode( $body, true );

		// If auth failed (or API reported API-key verification issues), force-refresh
		// license config and retry once with the latest API key.
		if ( $this->should_refresh_license_after_checkout_error( $status_code, $data ) ) {
			PsiFi_Logger::log(
				sprintf(
					'Order %d: API key auth failed (status %d), forcing license revalidation and retrying checkout session',
					$order->get_id(),
					$status_code
				)
			);

			$refreshed         = $license->force_revalidate();
			$refreshed_api_key = $license->get_api_key();
			if ( $refreshed && $refreshed_api_key ) {
				$response = $this->request_checkout_session( $order, $payload, $refreshed_api_key, '-license-refresh' );

				if ( is_wp_error( $response ) ) {
					throw new Exception( esc_html( $response->get_error_message() ) );
				}

				$status_code = wp_remote_retrieve_response_code( $response );
				$body        = wp_remote_retrieve_body( $response );
				$data        = json_decode( $body, true );
			} else {
				PsiFi_Logger::log(
					sprintf(
						'Order %d: License revalidation failed after API key auth error',
						$order->get_id()
					)
				);
			}
		}

		if ( $status_code >= 400 || ! $data ) {
			$error = isset( $data['error']['message'] ) ? $data['error']['message'] : 'API request failed';
			throw new Exception( esc_html( $error ) );
		}

		return $data;
	}

	/**
	 * Send checkout session request with idempotent headers and retry policy.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @param array    $payload The checkout payload.
	 * @param string   $api_key The API key for authentication.
	 * @param string   $idempotency_suffix Optional suffix for retry attempts.
	 * @return array|WP_Error The response or WP_Error on failure.
	 */
	private function request_checkout_session( $order, $payload, $api_key, $idempotency_suffix = '' ) {
		return $this->api_request_with_retry(
			PSIFI_API_URL . '/api/v2/checkout-sessions',
			array(
				'method'  => 'POST',
				'headers' => array(
					'Content-Type'    => 'application/json',
					'X-API-Key'       => $api_key,
					'Idempotency-Key' => 'wc-' . $order->get_id() . '-' . $order->get_order_key() . $idempotency_suffix,
				),
				'body'    => wp_json_encode( $payload ),
				'timeout' => 15,
			)
		);
	}

	/**
	 * Determine whether checkout failure indicates stale/invalid API credentials.
	 *
	 * @param int        $status_code HTTP status code.
	 * @param array|null $data Parsed JSON response body.
	 * @return bool True when a forced license refresh should be attempted.
	 */
	private function should_refresh_license_after_checkout_error( $status_code, $data ) {
		if ( 401 === $status_code || 403 === $status_code ) {
			return true;
		}

		// Only inspect message/code markers on 4xx responses.
		// 5xx responses are transient server failures and should not trigger
		// credential refresh based on body wording alone.
		if ( $status_code < 400 || $status_code >= 500 ) {
			return false;
		}

		if ( ! is_array( $data ) || empty( $data['error'] ) || ! is_array( $data['error'] ) ) {
			return false;
		}

		$error_code    = isset( $data['error']['code'] ) ? strtolower( (string) $data['error']['code'] ) : '';
		$error_message = isset( $data['error']['message'] ) ? strtolower( (string) $data['error']['message'] ) : '';

		if ( false !== strpos( $error_code, 'api' ) && false !== strpos( $error_code, 'key' ) ) {
			return true;
		}

		$auth_markers = array(
			'api key',
			'invalid api key',
			'api key verification failed',
			'validating api key',
			'unauthorized',
			'forbidden',
		);

		foreach ( $auth_markers as $marker ) {
			if ( false !== strpos( $error_message, $marker ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get explicit per-session payment method override.
	 *
	 * Defaults to no override (backend chooses from live merchant config).
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return string|null Payment method override slug, or null when not set.
	 */
	private function get_payment_method_override( $order ) {
		$override = $order->get_meta( '_psifi_payment_method_override', true );

		/**
		 * Filter optional per-session payment method override.
		 *
		 * @param mixed    $override Current override value.
		 * @param WC_Order $order    The WooCommerce order.
		 * @param self     $gateway  Current gateway instance.
		 */
		$override = apply_filters( 'psifi_checkout_payment_method_override', $override, $order, $this );

		if ( ! is_string( $override ) ) {
			return null;
		}

		$override = sanitize_key( $override );
		if ( '' === $override ) {
			return null;
		}

		PsiFi_Logger::log( sprintf( 'Order %d: Applying explicit payment_method override (%s)', $order->get_id(), $override ) );

		return $override;
	}

	/**
	 * API request with retry on transient errors only.
	 *
	 * Note: We avoid sleep() to not block PHP request threads during checkout.
	 * Retries are immediate but limited to truly transient errors (5xx, 429, network).
	 *
	 * @param string $url         The API endpoint URL.
	 * @param array  $args        The request arguments for wp_remote_post.
	 * @param int    $max_retries Maximum number of retries.
	 * @return array|WP_Error The response or WP_Error on failure.
	 */
	private function api_request_with_retry( $url, $args, $max_retries = 2 ) {
		$attempt       = 0;
		$last_response = null;

		while ( $attempt <= $max_retries ) {
			$response      = wp_remote_post( $url, $args );
			$last_response = $response;
			$should_retry  = false;

			if ( is_wp_error( $response ) ) {
				// Network or transport level error - treat as transient.
				$should_retry = true;
			} else {
				$code = wp_remote_retrieve_response_code( $response );

				// Success: 2xx/3xx - return immediately.
				if ( $code >= 200 && $code < 400 ) {
					return $response;
				}

				// 429 (rate limited) and 5xx (server errors) are transient - may retry.
				if ( ( $code >= 500 && $code < 600 ) || 429 === $code ) {
					$should_retry = true;
				} else {
					// Other 4xx (client errors) - do not retry, return immediately.
					return $response;
				}
			}

			if ( ! $should_retry || $attempt >= $max_retries ) {
				break;
			}

			++$attempt;
			PsiFi_Logger::log( "API transient error, retry attempt {$attempt} of {$max_retries}" );
		}

		return $last_response;
	}

	/**
	 * Thank you page content.
	 *
	 * @param int $order_id The order ID.
	 * @return void
	 */
	public function thankyou_page( $order_id ) {
		if ( $this->instructions ) {
			echo wp_kses_post( wpautop( wptexturize( $this->instructions ) ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order || $order->is_paid() ) {
			return;
		}

		// Show payment status checker.
		$session_id = $order->get_meta( '_psifi_session_id' );
		if ( $session_id ) {
			$order_key = $order->get_order_key();
			?>
			<div id="psifi-payment-status" data-order-id="<?php echo esc_attr( $order_id ); ?>" data-order-key="<?php echo esc_attr( $order_key ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'psifi_check_status' ) ); ?>">
				<p><?php esc_html_e( 'Verifying payment status...', 'psifi' ); ?></p>
			</div>
			<script>
			(function() {
				var checkCount = 0;
				var maxChecks = 60;
				var statusDiv = document.getElementById('psifi-payment-status');
				if (!statusDiv) return;

				function checkStatus() {
					if (checkCount >= maxChecks) {
						statusDiv.innerHTML = '<p><?php echo esc_js( __( 'Payment verification timed out. Please refresh.', 'psifi' ) ); ?></p>';
						return;
					}
					checkCount++;

					fetch('<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>', {
						method: 'POST',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
						body: 'action=psifi_check_status&order_id=<?php echo esc_js( $order_id ); ?>&key=' + statusDiv.dataset.orderKey + '&nonce=' + statusDiv.dataset.nonce
					})
					.then(r => r.json())
					.then(function(data) {
						if (data.success && data.data.status === 'paid') {
							location.reload();
						} else if (data.success && data.data.status === 'failed') {
							statusDiv.innerHTML = '<p style="color:red;"><?php echo esc_js( __( 'Payment failed. Please contact support.', 'psifi' ) ); ?></p>';
						} else {
							setTimeout(checkStatus, 5000);
						}
					})
					.catch(function() {
						setTimeout(checkStatus, 5000);
					});
				}
				checkStatus();
			})();
			</script>
			<?php
		}
	}

	/**
	 * Display order meta in admin.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return void
	 */
	public function display_admin_order_meta( $order ) {
		if ( $order->get_payment_method() !== $this->id ) {
			return;
		}

		$transaction_id = $order->get_transaction_id();
		$session_id     = $order->get_meta( '_psifi_session_id' );

		if ( $transaction_id || $session_id ) {
			echo '<div class="order_data_column">';
			echo '<h3>' . esc_html__( 'PsiFi Payment', 'psifi' ) . '</h3>';

			if ( $transaction_id ) {
				echo '<p><strong>' . esc_html__( 'Transaction ID:', 'psifi' ) . '</strong> ' . esc_html( $transaction_id ) . '</p>';
			}

			if ( $session_id ) {
				echo '<p><strong>' . esc_html__( 'Session ID:', 'psifi' ) . '</strong> ' . esc_html( $session_id ) . '</p>';
			}

			echo '</div>';
		}
	}

	/**
	 * AJAX handler for checking order status.
	 *
	 * @return void
	 */
	public static function ajax_check_order_status() {
		check_ajax_referer( 'psifi_check_status', 'nonce' );

        // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

		if ( ! $order_id ) {
			wp_send_json_error( array( 'message' => 'Invalid order ID' ) );
		}

		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wp_send_json_error( array( 'message' => 'Order not found' ) );
		}

		// Verify user owns order (security check).
		// Admins can check any order.
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			$customer_id     = $order->get_customer_id();
			$current_user_id = get_current_user_id();

			// For logged-in customers, verify they own the order.
			if ( $customer_id && $customer_id !== $current_user_id ) {
				wp_send_json_error( array( 'message' => 'Unauthorized' ) );
			}

			// For guest orders (no customer_id), require the order key.
			if ( ! $customer_id ) {
                // phpcs:ignore WordPress.Security.NonceVerification.Missing
				$key = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( $_POST['key'] ) ) : '';
				if ( $order->get_order_key() !== $key ) {
					wp_send_json_error( array( 'message' => 'Unauthorized' ) );
				}
			}
		}

		if ( $order->is_paid() || $order->has_status( array( 'completed', 'processing' ) ) ) {
			wp_send_json_success( array( 'status' => 'paid' ) );
		} elseif ( $order->has_status( 'failed' ) ) {
			wp_send_json_success( array( 'status' => 'failed' ) );
		} else {
			wp_send_json_success( array( 'status' => 'pending' ) );
		}
	}
}
