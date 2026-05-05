<?php
/**
 * PsiFi WooCommerce Blocks Support
 *
 * Adds support for WooCommerce Blocks checkout.
 *
 * Copyright (c) 2026 PsiFi Inc. All rights reserved.
 * See LICENSE file for license details.
 *
 * @package PsiFi
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * PsiFi Blocks Support class.
 *
 * Integrates PsiFi payment gateway with WooCommerce Blocks checkout.
 */
class PsiFi_Blocks_Support extends AbstractPaymentMethodType {

	/**
	 * Payment method name.
	 *
	 * @var string
	 */
	protected $name = 'psifi';

	/**
	 * Initialize the payment method
	 */
	public function initialize() {
		$this->settings = get_option( 'woocommerce_psifi_settings', array() );
	}

	/**
	 * Check if the payment method is active
	 */
	public function is_active() {
		// First check if gateway is enabled in WooCommerce settings.
		if ( empty( $this->settings['enabled'] ) || 'yes' !== $this->settings['enabled'] ) {
			return false;
		}

		// Then verify the plugin is properly licensed (same check as classic checkout).
		$license = PsiFi_License::get_instance();
		if ( ! $license || ! $license->is_licensed() ) {
			return false;
		}

		// Check if plugin has been remotely disabled.
		if ( $license->is_disabled() ) {
			return false;
		}

		return true;
	}

	/**
	 * Get payment method script handles
	 */
	public function get_payment_method_script_handles() {
		$asset_path   = PSIFI_GATEWAY_DIR . 'assets/js/frontend/blocks.asset.php';
		$version      = PSIFI_GATEWAY_VERSION;
		$dependencies = array();

		if ( file_exists( $asset_path ) ) {
			$asset        = require $asset_path;
			$version      = isset( $asset['version'] ) ? $asset['version'] : $version;
			$dependencies = isset( $asset['dependencies'] ) ? $asset['dependencies'] : $dependencies;
		}

		wp_register_script(
			'psifi-blocks-integration',
			PSIFI_GATEWAY_URL . 'assets/js/frontend/blocks.js',
			$dependencies,
			$version,
			true
		);

		return array( 'psifi-blocks-integration' );
	}

	/**
	 * Get payment method data for the frontend
	 */
	public function get_payment_method_data() {
		$license       = PsiFi_License::get_instance();
		$merchant_info = $license->get_merchant_info();

		return array(
			'title'            => $this->get_setting( 'title', __( 'Secure Checkout', 'psifi' ) ),
			'description'      => $this->get_setting( 'description', __( 'Pay securely with your preferred payment method.', 'psifi' ) ),
			'supports'         => $this->get_supported_features(),
			'merchantName'     => $merchant_info['merchantName'] ?? '',
			'buttonColor'      => $this->get_setting( 'button_color', '#54A44D' ),
			'enableForMethods' => $this->get_shipping_method_restrictions(),
			'enableForVirtual' => $this->is_virtual_orders_enabled(),
		);
	}

	/**
	 * Get supported features
	 */
	public function get_supported_features() {
		return array(
			'products',
		);
	}

	/**
	 * Get shipping method restrictions in a consistent array format for Blocks.
	 *
	 * @return array
	 */
	private function get_shipping_method_restrictions() {
		$methods = $this->get_setting( 'enable_for_methods', array() );
		if ( is_array( $methods ) ) {
			return array_values( array_filter( array_map( 'strval', $methods ) ) );
		}

		if ( is_string( $methods ) && '' !== $methods ) {
			return array_values( array_filter( array_map( 'trim', explode( ',', $methods ) ) ) );
		}

		return array();
	}

	/**
	 * Check whether virtual orders are enabled for Blocks checkout.
	 *
	 * @return bool
	 */
	private function is_virtual_orders_enabled() {
		return 'yes' === $this->get_setting( 'enable_for_virtual', 'yes' );
	}
}
