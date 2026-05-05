<?php // phpcs:disable WordPress.Files.FileName.InvalidClassFileName -- Class name intentionally differs from filename for autoloading consistency.
/**
 * PsiFi Webhook Handler
 *
 * Handles incoming webhooks from PsiFi with Svix signature verification
 * and replay attack prevention.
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
 * PsiFi Webhook Handler class.
 *
 * Processes incoming payment webhooks with Svix signature verification.
 */
class PsiFi_Webhook_Handler {

	/**
	 * Timestamp tolerance in seconds (5 minutes).
	 */
	const TIMESTAMP_TOLERANCE = 300;

	/**
	 * Processed webhook transient prefix.
	 */
	const PROCESSED_PREFIX = 'psifi_webhook_';

	/**
	 * Handle incoming webhook.
	 *
	 * @return void
	 */
	public static function handle_webhook() {
		// Get raw POST data.
		$raw_payload = file_get_contents( 'php://input' );

		// Get headers.
		$svix_id        = self::get_header( 'svix-id' );
		$svix_timestamp = self::get_header( 'svix-timestamp' );
		$svix_signature = self::get_header( 'svix-signature' );

		// Get webhook secret.
		$license        = PsiFi_License::get_instance();
		$webhook_secret = $license->get_webhook_secret();

		// SECURITY: Require Svix signature verification when webhook secret is configured.
		if ( $webhook_secret ) {
			// If secret is configured, Svix headers are REQUIRED.
			if ( ! $svix_id || ! $svix_timestamp || ! $svix_signature ) {
				PsiFi_Logger::error( 'Webhook rejected: Missing Svix headers (svix-id, svix-timestamp, svix-signature required)' );
				http_response_code( 401 );
				echo 'Missing Svix headers';
				exit;
			}

			// 1. Check timestamp is within tolerance (replay attack prevention).
			$timestamp = intval( $svix_timestamp );
			if ( abs( time() - $timestamp ) > self::TIMESTAMP_TOLERANCE ) {
				PsiFi_Logger::error( 'Webhook rejected: Timestamp expired' );
				http_response_code( 401 );
				echo 'Timestamp expired';
				exit;
			}

			// 2. Check if webhook was already processed (replay attack prevention).
			$webhook_hash = hash( 'sha256', $svix_id );
			if ( get_transient( self::PROCESSED_PREFIX . $webhook_hash ) ) {
				PsiFi_Logger::info( 'Webhook already processed: ' . $svix_id );
				echo 'OK: Already processed';
				exit;
			}

			// 3. Check if webhook is currently being processed (short-lived lock).
			$processing_key = self::PROCESSED_PREFIX . 'processing_' . $webhook_hash;
			if ( get_transient( $processing_key ) ) {
				PsiFi_Logger::info( 'Webhook currently being processed: ' . $svix_id );
				echo 'OK: Processing in progress';
				exit;
			}

			// 4. Verify Svix signature.
			if ( ! self::verify_svix_signature( $raw_payload, $svix_signature, $svix_timestamp, $svix_id, $webhook_secret ) ) {
				PsiFi_Logger::error( 'Webhook rejected: Invalid signature for svix-id: ' . $svix_id );
				http_response_code( 401 );
				echo 'Invalid signature';
				exit;
			}

			// 5. Set short-lived processing lock (allows retry if processing fails).
			set_transient( $processing_key, true, 60 ); // 60 second lock.
		} else {
			// No webhook secret configured - this is a configuration error in production.
			PsiFi_Logger::error( 'Webhook rejected: No webhook secret configured. Please activate your license.' );
			http_response_code( 500 );
			echo 'Plugin not configured';
			exit;
		}

		// Parse payload.
		$data = json_decode( $raw_payload, true );
		if ( ! $data ) {
			// Try form data.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
			$data = ! empty( $_POST ) ? $_POST : array();
		}

		// Process the webhook (pass svix_id for marking as processed after success).
		self::process_webhook( $data, $svix_id );
	}

	/**
	 * Get HTTP header (handles both direct and prefixed formats).
	 *
	 * @param string $name The header name to retrieve.
	 * @return string|null The header value or null if not found.
	 */
	private static function get_header( $name ) {
		// Try HTTP_ prefixed version.
		$key = 'HTTP_' . strtoupper( str_replace( '-', '_', $name ) );
		if ( isset( $_SERVER[ $key ] ) ) {
			return sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );
		}

		// Try direct header.
		if ( function_exists( 'apache_request_headers' ) ) {
			$headers = apache_request_headers();
			foreach ( $headers as $header_name => $value ) {
				if ( strtolower( $header_name ) === strtolower( $name ) ) {
					return sanitize_text_field( $value );
				}
			}
		}

		return null;
	}

	/**
	 * Verify Svix signature.
	 *
	 * Signed content format: ${svix-id}.${timestamp}.${payload}
	 *
	 * @param string $payload   The raw webhook payload.
	 * @param string $signature The Svix signature header value.
	 * @param string $timestamp The Svix timestamp header value.
	 * @param string $svix_id   The Svix ID header value.
	 * @param string $secret    The webhook secret.
	 * @return bool Whether the signature is valid.
	 */
	private static function verify_svix_signature( $payload, $signature, $timestamp, $svix_id, $secret ) {
		// Build signed content (CRITICAL: include svix-id).
		$signed_content = $svix_id . '.' . $timestamp . '.' . $payload;

		// Decode secret (remove 'whsec_' prefix if present) - use strict mode.
		if ( strpos( $secret, 'whsec_' ) === 0 ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Required for Svix webhook signature verification.
			$secret_bytes = base64_decode( substr( $secret, 6 ), true );
		} else {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Required for Svix webhook signature verification.
			$secret_bytes = base64_decode( $secret, true );
		}

		if ( false === $secret_bytes || empty( $secret_bytes ) ) {
			PsiFi_Logger::error( 'Failed to decode webhook secret (invalid base64)' );
			return false;
		}

		// Calculate expected signature.
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required for Svix webhook signature verification.
		$expected = base64_encode( hash_hmac( 'sha256', $signed_content, $secret_bytes, true ) );

		// Svix sends multiple signatures (v1,signature1 v1,signature2 ...).
		// Check all of them.
		$signatures = explode( ' ', $signature );
		foreach ( $signatures as $sig ) {
			if ( strpos( $sig, 'v1,' ) === 0 ) {
				$provided = substr( $sig, 3 );
				if ( hash_equals( $expected, $provided ) ) {
					return true;
				}
			}
		}

		// Log mismatch without exposing expected signature (security).
		PsiFi_Logger::debug( 'Signature verification failed for svix-id: ' . $svix_id );
		return false;
	}

	/**
	 * Process webhook data.
	 *
	 * @param array       $data    Webhook payload data.
	 * @param string|null $svix_id Svix webhook ID for marking as processed.
	 * @return void
	 */
	private static function process_webhook( $data, $svix_id = null ) {
		// Extract fields (handle both direct and nested formats).
		$session_id     = isset( $data['sessionId'] ) ? sanitize_text_field( $data['sessionId'] ) : '';
		$status         = isset( $data['status'] ) ? sanitize_text_field( $data['status'] ) : '';
		$transaction_id = isset( $data['transactionId'] ) ? sanitize_text_field( $data['transactionId'] ) : '';
		$amount         = isset( $data['amount'] ) ? floatval( $data['amount'] ) : 0;
		$payment_method = isset( $data['paymentMethod'] ) ? sanitize_text_field( $data['paymentMethod'] ) : '';

		// Get order info from metadata.
		$metadata  = isset( $data['metadata'] ) ? $data['metadata'] : array();
		$order_id  = isset( $metadata['order_id'] ) ? absint( $metadata['order_id'] ) : 0;
		$order_key = isset( $metadata['order_key'] ) ? sanitize_text_field( $metadata['order_key'] ) : '';

		PsiFi_Logger::info(
			sprintf(
				'Webhook received - Status: %s, Session: %s, Order: %d',
				$status,
				$session_id,
				$order_id
			)
		);

		// Find order by session ID or order ID.
		$order = null;

		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			// Verify order key matches for security.
			if ( $order && $order_key && $order->get_order_key() !== $order_key ) {
				PsiFi_Logger::error( sprintf( 'Order key mismatch for order %d', $order_id ) );
				$order = null;
			}
		}

		if ( ! $order && $session_id ) {
			$orders = wc_get_orders(
				array(
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Required for order lookup by session ID.
					'meta_key'   => '_psifi_session_id',
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Required for order lookup by session ID.
					'meta_value' => $session_id,
					'limit'      => 1,
				)
			);
			$order  = ! empty( $orders ) ? $orders[0] : null;
		}

		if ( ! $order ) {
			PsiFi_Logger::error( sprintf( 'Order not found for session %s', $session_id ) );
			http_response_code( 404 );
			echo 'Order not found';
			exit;
		}

		$order_id = $order->get_id();

		// Check if already processed.
		if ( self::is_already_processed( $order, $status ) ) {
			PsiFi_Logger::info( sprintf( 'Order %d already in final state', $order_id ) );
			self::mark_webhook_processed( $svix_id ); // Still mark to prevent retries.
			echo 'OK: Already processed';
			exit;
		}

		// Extract order data (contains addresses from checkout session).
		$order_data = isset( $data['order'] ) ? $data['order'] : array();

		// Process based on status.
		switch ( $status ) {
			case 'success':
			case 'complete':
			case 'completed':
				self::handle_payment_success( $order, $transaction_id, $amount, $payment_method, $order_data );
				break;

			case 'failed':
			case 'failure':
				self::handle_payment_failed( $order, $status, $session_id );
				break;

			case 'cancelled':
			case 'canceled':
			case 'expired':
				self::handle_payment_cancelled( $order, $status, $session_id );
				break;

			case 'pending':
			case 'processing':
				self::handle_payment_pending( $order, $status, $session_id );
				break;

			default:
				PsiFi_Logger::warning( sprintf( 'Order %d: Unknown status %s', $order_id, $status ) );
		}

		// Mark webhook as processed AFTER successful handling (allows retries if processing fails).
		self::mark_webhook_processed( $svix_id );

		echo 'OK';
		exit;
	}

	/**
	 * Mark webhook as processed and clear processing lock.
	 *
	 * @param string|null $svix_id Svix webhook ID.
	 * @return void
	 */
	private static function mark_webhook_processed( $svix_id ) {
		if ( ! $svix_id ) {
			return;
		}

		$webhook_hash = hash( 'sha256', $svix_id );

		// Mark as permanently processed (1 hour TTL is enough to dedupe retries).
		set_transient( self::PROCESSED_PREFIX . $webhook_hash, true, HOUR_IN_SECONDS );

		// Clear the short-lived processing lock.
		delete_transient( self::PROCESSED_PREFIX . 'processing_' . $webhook_hash );
	}

	/**
	 * Check if order is already in a final state for this status.
	 *
	 * @param WC_Order $order  The WooCommerce order.
	 * @param string   $status The webhook status.
	 * @return bool Whether the order is already in a final state.
	 */
	private static function is_already_processed( $order, $status ) {
		$current_status = $order->get_status();

		// Success statuses.
		if ( self::is_success_status( $status ) ) {
			return $order->is_paid() || in_array( $current_status, array( 'completed', 'processing' ), true );
		}

		// Failure statuses.
		if ( self::is_terminal_failure_status( $status ) ) {
			return in_array( $current_status, array( 'failed', 'cancelled' ), true );
		}

		return false;
	}

	/**
	 * Determine whether a webhook status represents a completed payment.
	 *
	 * @param string $status The webhook status.
	 * @return bool Whether the status is a success state.
	 */
	private static function is_success_status( $status ) {
		return in_array( $status, array( 'success', 'complete', 'completed' ), true );
	}

	/**
	 * Determine whether a webhook status represents a terminal failed attempt.
	 *
	 * @param string $status The webhook status.
	 * @return bool Whether the status is a terminal failure state.
	 */
	private static function is_terminal_failure_status( $status ) {
		return in_array( $status, array( 'failed', 'failure', 'cancelled', 'canceled', 'expired' ), true );
	}

	/**
	 * Get the WooCommerce payment method recorded on an order.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return string The order payment method ID, or an empty string if unavailable.
	 */
	private static function get_order_payment_method( $order ) {
		if ( ! method_exists( $order, 'get_payment_method' ) ) {
			return '';
		}

		return (string) $order->get_payment_method();
	}

	/**
	 * Check whether an order has already moved beyond awaiting payment.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return bool Whether the order is already paid, fulfilled, or refunded.
	 */
	private static function is_order_paid_or_fulfilled( $order ) {
		return $order->is_paid() || in_array( $order->get_status(), array( 'processing', 'completed', 'refunded' ), true );
	}

	/**
	 * Get a reason a non-success PsiFi webhook should not mutate order status.
	 *
	 * Non-success webhooks are only authoritative while WooCommerce is still
	 * awaiting the PsiFi payment attempt. They must not downgrade orders that
	 * have since been paid, fulfilled, refunded, or reassigned to another gateway.
	 *
	 * @param WC_Order $order The WooCommerce order.
	 * @return string Empty string when the webhook may mutate the order.
	 */
	private static function get_non_success_status_guard_reason( $order ) {
		if ( self::is_order_paid_or_fulfilled( $order ) ) {
			return __( 'the order is already paid, fulfilled, or refunded', 'psifi' );
		}

		$payment_method = self::get_order_payment_method( $order );
		if ( '' !== $payment_method && 'psifi' !== $payment_method ) {
			return sprintf(
			/* translators: %s: WooCommerce payment method ID. */
				__( 'the order payment method is %s', 'psifi' ),
				$payment_method
			);
		}

		if ( ! $order->has_status( array( 'pending', 'on-hold' ) ) ) {
			return sprintf(
			/* translators: %s: WooCommerce order status. */
				__( 'the order status is %s', 'psifi' ),
				$order->get_status()
			);
		}

		return '';
	}

	/**
	 * Record that a PsiFi webhook was ignored because it is no longer authoritative.
	 *
	 * @param WC_Order $order      The WooCommerce order.
	 * @param string   $status     The webhook status.
	 * @param string   $session_id The checkout session ID.
	 * @param string   $reason     Human-readable guard reason.
	 * @return void
	 */
	private static function add_ignored_status_note( $order, $status, $session_id, $reason ) {
		$order->add_order_note(
			sprintf(
			/* translators: 1: PsiFi webhook status, 2: reason the status was ignored, 3: checkout session ID. */
				__( 'PsiFi payment %1$s webhook ignored because %2$s. Session: %3$s', 'psifi' ),
				$status,
				$reason,
				$session_id
			)
		);
	}

	/**
	 * Handle successful payment.
	 *
	 * @param WC_Order $order          The WooCommerce order.
	 * @param string   $transaction_id The transaction ID.
	 * @param float    $amount         The payment amount.
	 * @param string   $payment_method The payment method used.
	 * @param array    $order_data     Order data from webhook (contains addresses).
	 * @return void
	 */
	private static function handle_payment_success( $order, $transaction_id, $amount, $payment_method, $order_data = array() ) {
		$order_id = $order->get_id();

		// Store payment method used.
		if ( $payment_method ) {
			$order->update_meta_data( '_psifi_payment_method', $payment_method );
		}

		// Apply billing/shipping addresses from checkout session (before payment_complete
		// so addresses are on the order when WC triggers its post-payment hooks).
		self::maybe_update_billing_address( $order, $order_data );
		self::maybe_update_shipping_address( $order, $order_data );

		// Complete payment.
		$order->payment_complete( $transaction_id );

		// Safely reduce stock levels (idempotent - won't double-reduce).
		wc_maybe_reduce_stock_levels( $order_id );

		// Add order note.
		$order->add_order_note(
			sprintf(
			/* translators: 1: amount, 2: transaction ID, 3: payment method. */
				__( 'PsiFi payment of %1$s completed. Transaction ID: %2$s. Method: %3$s.', 'psifi' ),
				wc_price( $amount, array( 'currency' => $order->get_currency() ) ),
				$transaction_id,
				$payment_method ? $payment_method : 'N/A'
			)
		);

		$order->save();

		PsiFi_Logger::info(
			sprintf(
				'Order %d: Payment completed. Amount: %s, Transaction: %s',
				$order_id,
				$amount,
				$transaction_id
			)
		);
	}

	/**
	 * Update WC order billing address from webhook order data.
	 *
	 * Only sets fields that have non-empty values (won't overwrite existing data with blanks).
	 *
	 * @param WC_Order $order      The WooCommerce order.
	 * @param array    $order_data Order data from webhook payload.
	 * @return void
	 */
	private static function maybe_update_billing_address( $order, $order_data ) {
		if ( empty( $order_data['billingAddress'] ) || ! is_array( $order_data['billingAddress'] ) ) {
			return;
		}

		$billing = $order_data['billingAddress'];

		$field_map = array(
			'firstName'    => 'set_billing_first_name',
			'lastName'     => 'set_billing_last_name',
			'addressLine1' => 'set_billing_address_1',
			'addressLine2' => 'set_billing_address_2',
			'city'         => 'set_billing_city',
			'state'        => 'set_billing_state',
			'postalCode'   => 'set_billing_postcode',
			'country'      => 'set_billing_country',
			'phone'        => 'set_billing_phone',
			'email'        => 'set_billing_email',
		);

		$updated = false;
		foreach ( $field_map as $source_key => $setter ) {
			if ( ! empty( $billing[ $source_key ] ) ) {
				$order->$setter( sanitize_text_field( $billing[ $source_key ] ) );
				$updated = true;
			}
		}

		if ( $updated ) {
			PsiFi_Logger::info( sprintf( 'Order %d: Updated billing address from checkout session', $order->get_id() ) );
		}
	}

	/**
	 * Update WC order shipping address from webhook order data.
	 *
	 * Shipping uses fullName (split into first/last) instead of separate firstName/lastName.
	 * Only sets fields that have non-empty values (won't overwrite existing data with blanks).
	 *
	 * @param WC_Order $order      The WooCommerce order.
	 * @param array    $order_data Order data from webhook payload.
	 * @return void
	 */
	private static function maybe_update_shipping_address( $order, $order_data ) {
		if ( empty( $order_data['shippingAddress'] ) || ! is_array( $order_data['shippingAddress'] ) ) {
			return;
		}

		$shipping = $order_data['shippingAddress'];

		// Split fullName into first/last name.
		if ( ! empty( $shipping['fullName'] ) ) {
			$name_parts = explode( ' ', sanitize_text_field( $shipping['fullName'] ), 2 );
			$order->set_shipping_first_name( $name_parts[0] );
			if ( isset( $name_parts[1] ) ) {
				$order->set_shipping_last_name( $name_parts[1] );
			}
		}

		$field_map = array(
			'addressLine1' => 'set_shipping_address_1',
			'addressLine2' => 'set_shipping_address_2',
			'city'         => 'set_shipping_city',
			'state'        => 'set_shipping_state',
			'postalCode'   => 'set_shipping_postcode',
			'country'      => 'set_shipping_country',
		);

		$updated = ! empty( $shipping['fullName'] );
		foreach ( $field_map as $source_key => $setter ) {
			if ( ! empty( $shipping[ $source_key ] ) ) {
				$order->$setter( sanitize_text_field( $shipping[ $source_key ] ) );
				$updated = true;
			}
		}

		if ( $updated ) {
			PsiFi_Logger::info( sprintf( 'Order %d: Updated shipping address from checkout session', $order->get_id() ) );
		}
	}

	/**
	 * Handle failed payment.
	 *
	 * @param WC_Order $order      The WooCommerce order.
	 * @param string   $status     The failed payment status.
	 * @param string   $session_id The checkout session ID.
	 * @return void
	 */
	private static function handle_payment_failed( $order, $status, $session_id ) {
		$order_id = $order->get_id();
		$reason   = self::get_non_success_status_guard_reason( $order );

		if ( $reason ) {
			self::add_ignored_status_note( $order, $status, $session_id, $reason );
			PsiFi_Logger::warning( sprintf( 'Order %d: Payment %s webhook ignored because %s', $order_id, $status, $reason ) );
			return;
		}

		$order->update_status(
			'failed',
			sprintf(
			/* translators: %s: session ID. */
				__( 'PsiFi payment failed. Session: %s', 'psifi' ),
				$session_id
			)
		);

		// Restore stock if it was reduced (idempotent - safe to call even if not reduced).
		wc_maybe_increase_stock_levels( $order_id );

		PsiFi_Logger::info( sprintf( 'Order %d: Payment failed', $order_id ) );
	}

	/**
	 * Handle cancelled/expired payment.
	 *
	 * @param WC_Order $order      The WooCommerce order.
	 * @param string   $status     The cancellation status.
	 * @param string   $session_id The checkout session ID.
	 * @return void
	 */
	private static function handle_payment_cancelled( $order, $status, $session_id ) {
		$order_id = $order->get_id();
		$reason   = self::get_non_success_status_guard_reason( $order );

		if ( $reason ) {
			self::add_ignored_status_note( $order, $status, $session_id, $reason );
			PsiFi_Logger::warning( sprintf( 'Order %d: Payment %s webhook ignored because %s', $order_id, $status, $reason ) );
			return;
		}

		$order->update_status(
			'cancelled',
			sprintf(
			/* translators: 1: status, 2: session ID. */
				__( 'PsiFi payment %1$s. Session: %2$s', 'psifi' ),
				$status,
				$session_id
			)
		);

		// Restore stock if it was reduced (idempotent - safe to call even if not reduced).
		wc_maybe_increase_stock_levels( $order_id );

		PsiFi_Logger::info( sprintf( 'Order %d: Payment %s', $order_id, $status ) );
	}

	/**
	 * Handle pending payment.
	 *
	 * @param WC_Order $order      The WooCommerce order.
	 * @param string   $status     The pending payment status.
	 * @param string   $session_id The checkout session ID.
	 * @return void
	 */
	private static function handle_payment_pending( $order, $status, $session_id ) {
		$order_id = $order->get_id();
		$reason   = self::get_non_success_status_guard_reason( $order );

		if ( $reason ) {
			self::add_ignored_status_note( $order, $status, $session_id, $reason );
			PsiFi_Logger::warning( sprintf( 'Order %d: Payment %s webhook ignored because %s', $order_id, $status, $reason ) );
			return;
		}

		if ( ! $order->has_status( 'pending' ) ) {
			$order->update_status(
				'on-hold',
				sprintf(
				/* translators: %s: session ID. */
					__( 'PsiFi payment pending confirmation. Session: %s', 'psifi' ),
					$session_id
				)
			);
		}

		PsiFi_Logger::info( sprintf( 'Order %d: Payment %s', $order_id, $status ) );
	}
}
