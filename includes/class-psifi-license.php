<?php
/**
 * PsiFi License Management
 *
 * Handles license key validation, caching, and grace period for offline operation.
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
 * PsiFi License management class.
 *
 * Handles license activation, validation, caching, and grace period logic.
 */
class PsiFi_License {

	/**
	 * Singleton instance.
	 *
	 * @var PsiFi_License|null
	 */
	private static $instance = null;

	/**
	 * Cache transient key.
	 */
	const CACHE_KEY = 'psifi_license_cache';

	/**
	 * Backup option key.
	 */
	const BACKUP_KEY = 'psifi_license_backup';

	/**
	 * Last valid timestamp option key.
	 */
	const LAST_VALID_KEY = 'psifi_license_last_valid';

	/**
	 * Timestamp of the most recent explicit license invalidation.
	 *
	 * Set whenever the API returns a 4xx (e.g. revoked, suspended, malformed).
	 * Used to suppress grace-period backup fallback while the invalidation is
	 * authoritative, without permanently destroying the backup that protects
	 * merchants from transient API failures.
	 */
	const INVALIDATED_AT_KEY = 'psifi_license_invalidated_at';

	/**
	 * Grace period in seconds (7 days).
	 */
	const GRACE_PERIOD = 604800;

	/**
	 * Cache TTL in seconds (24 hours).
	 */
	const CACHE_TTL = 86400;

	/**
	 * Reduced cache TTL in seconds (1 hour) when plugin is remotely disabled.
	 * Allows faster recovery when PsiFi re-enables the merchant.
	 */
	const DISABLED_CACHE_TTL = 3600;

	/**
	 * Retry throttle key.
	 */
	const RETRY_THROTTLE_KEY = 'psifi_license_retry_after';

	/**
	 * Retry throttle duration in seconds (5 minutes).
	 */
	const RETRY_THROTTLE_DURATION = 300;

	/**
	 * Cache TTL for explicit license failures (5 minutes).
	 *
	 * Avoids hammering the API while ensuring revoked/suspended licenses
	 * are rechecked promptly and do not fall back to grace-period data.
	 */
	const INVALID_CACHE_TTL = 300;

	/**
	 * Get singleton instance.
	 *
	 * @return PsiFi_License The singleton instance.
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
		// Nothing to initialize.
	}

	/**
	 * Get the stored license key.
	 *
	 * @return string The stored license key.
	 */
	public function get_license_key() {
		return get_option( 'psifi_license_key', '' );
	}

	/**
	 * Set the license key.
	 *
	 * @param string $key The license key to store.
	 * @return void
	 */
	public function set_license_key( $key ) {
		update_option( 'psifi_license_key', sanitize_text_field( $key ) );
	}

	/**
	 * Check if license is valid (has been activated).
	 *
	 * @return bool Whether the license is valid.
	 */
	public function is_licensed() {
		$license_data = $this->get_cached_license();
		return $license_data && isset( $license_data['success'] ) && $license_data['success'];
	}

	/**
	 * Determine whether a submitted settings-page key needs remote activation.
	 *
	 * New keys must be validated. The already-stored key is only revalidated
	 * when local cache/backup state is not active, so routine settings saves
	 * cannot convert a transient API 4xx into an invalidation marker.
	 *
	 * @param string $license_key Submitted license key.
	 * @return bool Whether activation should be attempted.
	 */
	public function should_activate_license_key( $license_key ) {
		$license_key = sanitize_text_field( $license_key );
		if ( '' === $license_key ) {
			return false;
		}

		if ( $license_key !== $this->get_license_key() ) {
			return true;
		}

		return ! $this->has_active_local_license();
	}

	/**
	 * Get cached license data with grace period fallback.
	 *
	 * @return array|null Cached license data or null.
	 */
	public function get_cached_license() {
		// Try transient cache first (fastest).
		$cached = get_transient( self::CACHE_KEY );
		if ( false !== $cached ) {
			return $cached;
		}

		// Cache expired - check if we have a license key.
		$license_key = $this->get_license_key();
		if ( empty( $license_key ) ) {
			return null;
		}

		// Rehydrate the transient from the last successful persisted backup while it
		// is still within the normal freshness window. This prevents transient cache
		// eviction from forcing repeated validate-license calls on every request.
		$fresh_backup = $this->get_fresh_backup_license();
		if ( null !== $fresh_backup ) {
			$this->restore_license_cache_transient(
				$fresh_backup['response'],
				$fresh_backup['last_valid']
			);
			return $fresh_backup['response'];
		}

		// Check retry throttle to avoid repeated API calls during outages.
		$retry_after = get_transient( self::RETRY_THROTTLE_KEY );
		if ( false !== $retry_after ) {
			return $this->grace_period_fallback();
		}

		// Try to refresh from API.
		$result   = $this->request_license_validation( $license_key );
		$response = $result['data'];
		if ( 'success' === $result['state'] ) {
			$this->persist_successful_license_response( $response );
			return $response;
		}

		if ( 'explicit_failure' === $result['state'] ) {
			$this->cache_invalid_license_response( $response );
			return $response;
		}

		// API failed - set retry throttle to avoid hammering the API.
		set_transient( self::RETRY_THROTTLE_KEY, time(), self::RETRY_THROTTLE_DURATION );

		return $this->grace_period_fallback();
	}

	/**
	 * Get a persisted backup when it is still within the normal cache TTL window.
	 *
	 * @return array|null Fresh successful backup payload and timestamp or null.
	 */
	private function get_fresh_backup_license() {
		$backup     = get_option( self::BACKUP_KEY );
		$last_valid = intval( get_option( self::LAST_VALID_KEY, 0 ) );

		if ( ! is_array( $backup ) || empty( $backup['success'] ) || $last_valid <= 0 ) {
			return null;
		}

		// If the API has explicitly invalidated this license at or after our last
		// successful validation, force a fresh API call instead of auto-restoring
		// stale success data. Timestamps are stored at one-second precision, so a
		// tie may still represent "success, then invalidation" within one second.
		// The next API call will produce an authoritative answer (success →
		// resume, 4xx → re-cache invalid, 5xx → grace-period fallback).
		$invalidated_at = intval( get_option( self::INVALIDATED_AT_KEY, 0 ) );
		if ( $invalidated_at >= $last_valid ) {
			return null;
		}

		$age = max( 0, time() - $last_valid );
		if ( $age >= $this->get_license_cache_ttl( $backup ) ) {
			return null;
		}

		return array(
			'response'   => $backup,
			'last_valid' => $last_valid,
		);
	}

	/**
	 * Check local cache and fresh backup data without remote validation.
	 *
	 * @return bool Whether local license data is currently active.
	 */
	private function has_active_local_license() {
		$cached = get_transient( self::CACHE_KEY );
		if ( $this->is_active_license_payload( $cached ) ) {
			return true;
		}

		$fresh_backup = $this->get_fresh_backup_license();
		if ( null !== $fresh_backup && $this->is_active_license_payload( $fresh_backup['response'] ) ) {
			return true;
		}

		return $this->is_active_license_payload( $this->grace_period_fallback( false ) );
	}

	/**
	 * Check whether a license payload represents an active license.
	 *
	 * @param mixed $license_data License payload.
	 * @return bool Whether the payload is successful and active.
	 */
	private function is_active_license_payload( $license_data ) {
		if ( ! is_array( $license_data ) || empty( $license_data['success'] ) ) {
			return false;
		}

		if ( isset( $license_data['license']['status'] ) && 'active' !== $license_data['license']['status'] ) {
			return false;
		}

		return true;
	}

	/**
	 * Fall back to the grace-period backup when the API is unavailable.
	 *
	 * Returns the last successful payload while it is still within the 7-day
	 * grace window, unless an explicit license failure has been recorded
	 * since the last successful validation (in which case no fallback is
	 * served — the explicit failure is authoritative).
	 *
	 * @param bool $log_usage Whether to log that the backup was used.
	 * @return array|null Backup payload or null when no usable backup exists.
	 */
	private function grace_period_fallback( $log_usage = true ) {
		$last_valid     = intval( get_option( self::LAST_VALID_KEY, 0 ) );
		$invalidated_at = intval( get_option( self::INVALIDATED_AT_KEY, 0 ) );

		if ( $last_valid <= 0 ) {
			return null;
		}

		// An explicit failure is at least as recent as our last success: the API
		// has told us the license is bad, so do not silently serve stale success
		// data even if the API later becomes unreachable.
		if ( $invalidated_at >= $last_valid ) {
			return null;
		}

		if ( time() - $last_valid >= self::GRACE_PERIOD ) {
			return null;
		}

		$backup = get_option( self::BACKUP_KEY );
		if ( ! is_array( $backup ) ) {
			return null;
		}

		if ( $log_usage ) {
			PsiFi_Logger::log( 'Using backup license data (API unavailable, within grace period)' );
		}

		return $backup;
	}

	/**
	 * Persist a successful license payload to transient cache and durable backup.
	 *
	 * Clears the explicit-invalidation marker so subsequent grace-period
	 * fallbacks can use this backup again.
	 *
	 * @param array $response Validated license payload from the API.
	 * @return void
	 */
	private function persist_successful_license_response( $response ) {
		$ttl = $this->get_license_cache_ttl( $response );
		set_transient( self::CACHE_KEY, $response, $ttl );
		update_option( self::LAST_VALID_KEY, time() );
		update_option( self::BACKUP_KEY, $response );
		delete_option( self::INVALIDATED_AT_KEY );
		delete_transient( self::RETRY_THROTTLE_KEY );
	}

	/**
	 * Restore the transient cache from a still-fresh backup payload.
	 *
	 * @param array $response Cached license payload.
	 * @param int   $last_valid Unix timestamp of the last successful validation.
	 * @return void
	 */
	private function restore_license_cache_transient( $response, $last_valid ) {
		$age           = max( 0, time() - $last_valid );
		$remaining_ttl = max( 1, $this->get_license_cache_ttl( $response ) - $age );

		set_transient( self::CACHE_KEY, $response, $remaining_ttl );
	}

	/**
	 * Determine the normal cache TTL for a successful license payload.
	 *
	 * @param array $response Validated license payload.
	 * @return int Cache TTL in seconds.
	 */
	private function get_license_cache_ttl( $response ) {
		$config = is_array( $response ) && isset( $response['config'] ) && is_array( $response['config'] )
			? $response['config']
			: array();

		return ! empty( $config['pluginDisabled'] ) ? self::DISABLED_CACHE_TTL : self::CACHE_TTL;
	}

	/**
	 * Get the API key for authenticated requests.
	 *
	 * @return string|null The API key or null.
	 */
	public function get_api_key() {
		$license_data = $this->get_cached_license();
		if ( $license_data && isset( $license_data['config']['apiKey'] ) ) {
			return $license_data['config']['apiKey'];
		}
		return null;
	}

	/**
	 * Get the webhook secret for signature verification.
	 *
	 * @return string|null The webhook secret or null.
	 */
	public function get_webhook_secret() {
		$license_data = $this->get_cached_license();
		if ( $license_data && isset( $license_data['config']['webhookSecret'] ) ) {
			return $license_data['config']['webhookSecret'];
		}
		return null;
	}

	/**
	 * Get merchant info.
	 *
	 * @return array|null Merchant info array or null.
	 */
	public function get_merchant_info() {
		$license_data = $this->get_cached_license();
		if ( $license_data && isset( $license_data['license'] ) ) {
			return $license_data['license'];
		}
		return null;
	}

	/**
	 * Get checkout configuration.
	 *
	 * @return array The checkout config array.
	 */
	public function get_config() {
		$license_data = $this->get_cached_license();
		if ( $license_data && isset( $license_data['config'] ) ) {
			return $license_data['config'];
		}
		return array();
	}

	/**
	 * Get preferred payment method for checkout sessions.
	 *
	 * Returns the configured default payment method ('banxa', 'cardpay', 'transak', etc.)
	 * or null if none is explicitly configured.
	 *
	 * @return string|null Payment method ID or null if not configured.
	 */
	public function get_preferred_payment_method() {
		$license_data = $this->get_cached_license();
		if ( $license_data && ! empty( $license_data['config']['preferredPaymentMethod'] ) ) {
			return $this->normalize_payment_method_id( $license_data['config']['preferredPaymentMethod'] );
		}
		return null;
	}

	/**
	 * Get payment method to use for checkout sessions.
	 *
	 * Returns the preferred payment method if configured and enabled, otherwise
	 * falls back to the first enabled payment method from the config.
	 *
	 * @return string|null Payment method ID (e.g., 'banxa', 'cardpay', 'transak') or null if none available.
	 */
	public function get_payment_method() {
		// Load license data and payment methods configuration.
		$license_data    = $this->get_cached_license();
		$payment_methods = null;
		if ( $license_data && isset( $license_data['config']['paymentMethods'] ) ) {
			$payment_methods = $license_data['config']['paymentMethods'];
		}

		// First try the preferred method, but only if it is enabled in the configuration.
		$preferred = $this->get_preferred_payment_method();
		if ( $preferred && is_array( $payment_methods ) ) {
			if ( $this->is_payment_method_enabled( $payment_methods, $preferred ) ) {
				return $preferred;
			}
		}

		// Fallback: pick the first enabled payment method.
		if ( ! is_array( $payment_methods ) ) {
			return null;
		}

		// Priority order for payment methods. cardpay is the public id for the
		// Crossmint NFT checkout; transak is its own first-class peer.
		$priority = array( 'banxa', 'cardpay', 'transak', 'onramper', 'simplex', 'helio', 'bank' );

		foreach ( $priority as $method ) {
			if ( $this->is_payment_method_enabled( $payment_methods, $method ) ) {
				return $method;
			}
		}

		// If none in priority list, return first enabled.
		foreach ( $payment_methods as $method => $config ) {
			if ( $this->is_payment_method_enabled( $payment_methods, $method ) ) {
				return $this->normalize_payment_method_id( $method );
			}
		}

		return null;
	}

	/**
	 * Check if the plugin has been remotely disabled.
	 *
	 * The API may set pluginDisabled in the config response when a specific
	 * license is disabled or when the running version is below the minimum
	 * required version.
	 *
	 * @return bool True if the plugin is remotely disabled.
	 */
	public function is_disabled() {
		$license_data = $this->get_cached_license();
		if ( $license_data && ! empty( $license_data['config']['pluginDisabled'] ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Get the reason the plugin was remotely disabled.
	 *
	 * @return string|null Human-readable reason or null if not disabled.
	 */
	public function get_disabled_reason() {
		$license_data = $this->get_cached_license();
		if ( $license_data && ! empty( $license_data['config']['pluginDisabledReason'] ) ) {
			return $license_data['config']['pluginDisabledReason'];
		}
		return null;
	}

	/**
	 * Check if a payment method is enabled.
	 *
	 * Handles both API structures:
	 * - Boolean: ['banxa' => true]
	 * - Nested array: ['banxa' => ['enabled' => true]]
	 *
	 * @param array  $payment_methods The payment methods configuration.
	 * @param string $method The method ID to check.
	 * @return bool True if enabled.
	 */
	private function is_payment_method_enabled( $payment_methods, $method ) {
		foreach ( $this->get_payment_method_candidates( $method ) as $candidate ) {
			if ( '' === $candidate || ! isset( $payment_methods[ $candidate ] ) ) {
				continue;
			}

			$config = $payment_methods[ $candidate ];

			// Support nested array structure: ['enabled' => true].
			if ( is_array( $config ) ) {
				if ( ! empty( $config['enabled'] ) ) {
					return true;
				}

				continue;
			}

			// Support direct boolean: true/false.
			if ( true === $config ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Normalize legacy payment method IDs to canonical plugin IDs.
	 *
	 * @param mixed $method Payment method ID from cached config or API response.
	 * @return string Normalized payment method ID.
	 */
	private function normalize_payment_method_id( $method ) {
		if ( ! is_string( $method ) ) {
			if ( is_scalar( $method ) || ( is_object( $method ) && method_exists( $method, '__toString' ) ) ) {
				$method = (string) $method;
			} else {
				return '';
			}
		}

		$normalized = sanitize_key( $method );

		// bridge_bank is the merchant-config key for the canonical 'bank' public id.
		// cardpay, transak, psifi-account each pass through unchanged: cardpay and
		// psifi-account are independent payment methods and must not be aliased
		// to each other.
		if ( 'bridge_bank' === $normalized ) {
			return 'bank';
		}

		return $normalized;
	}

	/**
	 * Get canonical and legacy config keys that can satisfy a method lookup.
	 *
	 * @param string $method Payment method ID to resolve.
	 * @return array Candidate config keys in preferred lookup order.
	 */
	private function get_payment_method_candidates( $method ) {
		$normalized = $this->normalize_payment_method_id( $method );

		if ( 'bank' === $normalized ) {
			return array( 'bank', 'bridge_bank' );
		}

		return array( $normalized );
	}

	/**
	 * Get all enabled payment methods.
	 *
	 * @return array List of enabled payment method IDs.
	 */
	public function get_enabled_payment_methods() {
		$license_data = $this->get_cached_license();
		if ( ! $license_data || ! isset( $license_data['config']['paymentMethods'] ) ) {
			return array();
		}

		$payment_methods = $license_data['config']['paymentMethods'];
		if ( ! is_array( $payment_methods ) ) {
			return array();
		}

		$enabled = array();
		foreach ( $payment_methods as $method => $config ) {
			if ( $this->is_payment_method_enabled( $payment_methods, $method ) ) {
				$enabled[ $this->normalize_payment_method_id( $method ) ] = true;
			}
		}
		return array_keys( $enabled );
	}

	/**
	 * Validate license with remote API.
	 *
	 * @param string|null $license_key The license key to validate.
	 * @return array|null License data on success, or null on failure.
	 */
	public function validate_license_remote( $license_key = null ) {
		$result = $this->request_license_validation( $license_key );
		return 'success' === $result['state'] ? $result['data'] : null;
	}

	/**
	 * Request remote license validation and classify the result.
	 *
	 * @param string|null $license_key The license key to validate.
	 * @return array{state:string,data:array|null} Validation result.
	 */
	private function request_license_validation( $license_key = null ) {
		if ( null === $license_key ) {
			$license_key = $this->get_license_key();
		}

		if ( empty( $license_key ) ) {
			return array(
				'state' => 'explicit_failure',
				'data'  => array(
					'success' => false,
					'error'   => array( 'message' => __( 'No license key provided', 'psifi' ) ),
				),
			);
		}

		$site_url = get_site_url();
		$domain   = wp_parse_url( $site_url, PHP_URL_HOST );

		$payload = array(
			'licenseKey'         => $license_key,
			'siteUrl'            => $site_url,
			'domain'             => $domain,
			'wordpressVersion'   => get_bloginfo( 'version' ),
			'woocommerceVersion' => defined( 'WC_VERSION' ) ? WC_VERSION : 'unknown',
			'pluginVersion'      => PSIFI_GATEWAY_VERSION,
		);

		$response = wp_remote_post(
			PSIFI_API_URL . '/api/v2/woocommerce/validate-license',
			array(
				'method'  => 'POST',
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $payload ),
				// 10s tolerates slow outbound on managed WP hosts (Cloudways,
				// WP Engine, Kinsta) where 5s frequently produced spurious
				// WP_Errors and pushed merchants into the retry-throttle path
				// even when the API was healthy.
				'timeout' => 10,
			)
		);

		if ( is_wp_error( $response ) ) {
			PsiFi_Logger::log( 'License validation failed: ' . $response->get_error_message() );
			return array(
				'state' => 'temporary_failure',
				'data'  => null,
			);
		}

		$status_code = wp_remote_retrieve_response_code( $response );
		$body        = wp_remote_retrieve_body( $response );
		$data        = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			PsiFi_Logger::log( 'License validation failed. Status: ' . $status_code );
			return array(
				'state' => $this->is_explicit_license_http_failure( $status_code ) ? 'explicit_failure' : 'temporary_failure',
				'data'  => $this->build_generic_license_error_response( $status_code ),
			);
		}

		if ( 200 === $status_code ) {
			if ( ! empty( $data['success'] ) ) {
				return array(
					'state' => 'success',
					'data'  => $data,
				);
			}

			return array(
				'state' => 'explicit_failure',
				'data'  => $data,
			);
		}

		if ( $this->is_explicit_license_http_failure( $status_code ) ) {
			return array(
				'state' => 'explicit_failure',
				'data'  => $data,
			);
		}

		PsiFi_Logger::log( 'License validation failed. Status: ' . $status_code );
		return array(
			'state' => 'temporary_failure',
			'data'  => null,
		);
	}

	/**
	 * Determine whether an HTTP status represents an explicit license denial.
	 *
	 * @param int $status_code HTTP response status.
	 * @return bool True when the response is a non-rate-limited 4xx.
	 */
	private function is_explicit_license_http_failure( $status_code ) {
		return $status_code >= 400 && $status_code < 500 && 429 !== $status_code;
	}

	/**
	 * Build a generic explicit failure payload when the API response is malformed.
	 *
	 * @param int $status_code HTTP response status.
	 * @return array Generic failure payload.
	 */
	private function build_generic_license_error_response( $status_code ) {
		$message = __( 'License validation failed.', 'psifi' );
		if ( 401 === $status_code || 403 === $status_code ) {
			$message = __( 'License validation was rejected. Please verify your license key and domain.', 'psifi' );
		}

		return array(
			'success' => false,
			'error'   => array( 'message' => $message ),
		);
	}

	/**
	 * Cache an explicit invalid license response.
	 *
	 * Records the invalidation timestamp so grace-period fallback paths know
	 * the API has authoritatively rejected the license. The backup payload
	 * and last-valid timestamp are intentionally preserved: a single 4xx
	 * (caused by a regex tightening, transient API quirk, or partial
	 * outage) must not destroy the grace-period safety net that protects
	 * merchants from later 5xx/network failures. While the invalidation is
	 * at least as recent as the last success, `get_fresh_backup_license()`
	 * and `grace_period_fallback()` will refuse to serve the backup.
	 *
	 * @param array|null $response Explicit failure response payload.
	 * @return void
	 */
	private function cache_invalid_license_response( $response ) {
		if ( ! is_array( $response ) ) {
			$response = $this->build_generic_license_error_response( 400 );
		}

		set_transient( self::CACHE_KEY, $response, self::INVALID_CACHE_TTL );
		delete_transient( self::RETRY_THROTTLE_KEY );
		update_option( self::INVALIDATED_AT_KEY, time(), 'no' );
	}

	/**
	 * Activate license (called from settings page).
	 *
	 * @param string $license_key The license key to activate.
	 * @return array Result with 'success' and 'message' keys.
	 */
	public function activate_license( $license_key ) {
		// Clear existing cache first.
		delete_transient( self::CACHE_KEY );

		// Validate with API BEFORE persisting the new key.
		$result   = $this->request_license_validation( $license_key );
		$response = $result['data'];

		if ( 'success' === $result['state'] ) {
			// Only persist the license key AFTER successful validation.
			$this->set_license_key( $license_key );
			$this->persist_successful_license_response( $response );

			PsiFi_Logger::log( 'License activated successfully' );
			return array(
				'success' => true,
				'message' => sprintf(
					/* translators: %s: merchant name. */
					__( 'License activated successfully! Connected to merchant: %s', 'psifi' ),
					$response['license']['merchantName']
				),
				'data'    => $response,
			);
		}

		// Failed to activate - do NOT persist the invalid key.
		// Only mark the stored key invalid when the API rejected that same
		// key; a failed different-key attempt must not poison the current
		// license or its preserved grace-period backup.
		$stored_license_key = $this->get_license_key();
		if (
			'explicit_failure' === $result['state']
			&& '' !== $stored_license_key
			&& sanitize_text_field( $license_key ) === $stored_license_key
		) {
			$this->cache_invalid_license_response( $response );
		}

		$error_message = __( 'Failed to activate license', 'psifi' );
		if ( $response && isset( $response['error']['message'] ) ) {
			$error_message = $response['error']['message'];
		}

		PsiFi_Logger::log( 'License activation failed: ' . $error_message );
		return array(
			'success' => false,
			'message' => $error_message,
		);
	}

	/**
	 * Deactivate license (called from settings page).
	 *
	 * @return array Result with 'success' and 'message' keys.
	 */
	public function deactivate_license() {
		$license_key = $this->get_license_key();
		$domain      = wp_parse_url( get_site_url(), PHP_URL_HOST );

		// Notify API of deactivation.
		if ( $license_key ) {
			wp_remote_post(
				PSIFI_API_URL . '/api/v2/woocommerce/deactivate',
				array(
					'method'  => 'POST',
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => wp_json_encode(
						array(
							'licenseKey' => $license_key,
							'domain'     => $domain,
						)
					),
					'timeout' => 10,
				)
			);
		}

		// Clear local data.
		delete_option( 'psifi_license_key' );
		delete_transient( self::CACHE_KEY );
		delete_transient( self::RETRY_THROTTLE_KEY );
		delete_option( self::BACKUP_KEY );
		delete_option( self::LAST_VALID_KEY );
		delete_option( self::INVALIDATED_AT_KEY );

		PsiFi_Logger::log( 'License deactivated' );

		return array(
			'success' => true,
			'message' => __( 'License deactivated successfully', 'psifi' ),
		);
	}

	/**
	 * Check heartbeat (lightweight status check).
	 *
	 * @return array|null Heartbeat response data or null.
	 */
	public function heartbeat() {
		$license_key = $this->get_license_key();
		$domain      = wp_parse_url( get_site_url(), PHP_URL_HOST );

		if ( empty( $license_key ) ) {
			return null;
		}

		$response = wp_remote_post(
			PSIFI_API_URL . '/api/v2/woocommerce/heartbeat',
			array(
				'method'  => 'POST',
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'licenseKey'    => $license_key,
						'domain'        => $domain,
						'pluginVersion' => PSIFI_GATEWAY_VERSION,
					)
				),
				'timeout' => 10,
			)
		);

		if ( is_wp_error( $response ) ) {
			return null;
		}

		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		// If config changed, refresh the full license.
		if ( $data && isset( $data['configChanged'] ) && $data['configChanged'] ) {
			$this->force_revalidate();
		}

		return $data;
	}

	/**
	 * Force revalidate the license (clears cache and fetches fresh data).
	 *
	 * @return array|null License data or null on failure.
	 */
	public function force_revalidate() {
		// Clear all caches.
		delete_transient( self::CACHE_KEY );
		delete_transient( self::RETRY_THROTTLE_KEY );

		// Fetch fresh data.
		$license_key = $this->get_license_key();
		if ( empty( $license_key ) ) {
			return null;
		}

		$result   = $this->request_license_validation( $license_key );
		$response = $result['data'];
		if ( 'success' === $result['state'] ) {
			$this->persist_successful_license_response( $response );

			// Trigger action for other components (like updater).
			do_action( 'psifi_license_validated', $response );

			return $response;
		}

		if ( 'explicit_failure' === $result['state'] ) {
			$this->cache_invalid_license_response( $response );
			return $response;
		}

		return null;
	}

	/**
	 * Get license status for display.
	 *
	 * @return array Status array with 'status', 'message', and optional extra keys.
	 */
	public function get_status() {
		$license_data = $this->get_cached_license();

		if ( ! $license_data ) {
			return array(
				'status'  => 'inactive',
				'message' => __( 'No valid license', 'psifi' ),
			);
		}

		if ( isset( $license_data['success'] ) && false === $license_data['success'] ) {
			return array(
				'status'  => 'inactive',
				'message' => $license_data['error']['message'] ?? __( 'No valid license', 'psifi' ),
			);
		}

		if ( isset( $license_data['license']['status'] ) && 'active' !== $license_data['license']['status'] ) {
			return array(
				'status'  => $license_data['license']['status'],
				/* translators: %s: license status. */
				'message' => sprintf( __( 'License is %s', 'psifi' ), $license_data['license']['status'] ),
			);
		}

		return array(
			'status'       => 'active',
			'message'      => __( 'License active', 'psifi' ),
			'merchantName' => $license_data['license']['merchantName'] ?? '',
			'psiTag'       => $license_data['license']['psiTag'] ?? '',
			'activations'  => sprintf(
				'%d / %d',
				$license_data['license']['activationsUsed'] ?? 0,
				$license_data['license']['activationsUsed'] + ( $license_data['license']['activationsRemaining'] ?? 0 )
			),
		);
	}
}
