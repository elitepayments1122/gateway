<?php
/**
 * PsiFi Logger
 *
 * Handles logging for the PsiFi gateway.
 * Uses WooCommerce logger when available, falls back to custom log file.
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
 * PsiFi Logger class.
 *
 * Provides static logging methods with WooCommerce logger and file fallback.
 */
class PsiFi_Logger {

	/**
	 * Log source identifier
	 */
	const SOURCE = 'psifi-gateway';

	/**
	 * Log a message.
	 *
	 * @param string $message Message to log.
	 * @param string $level   Log level (debug, info, notice, warning, error, critical, alert, emergency).
	 * @return void
	 */
	public static function log( $message, $level = 'info' ) {
		// Use WooCommerce logger if available.
		if ( function_exists( 'wc_get_logger' ) ) {
			$logger  = wc_get_logger();
			$context = array( 'source' => self::SOURCE );

			switch ( $level ) {
				case 'debug':
					$logger->debug( $message, $context );
					break;
				case 'notice':
					$logger->notice( $message, $context );
					break;
				case 'warning':
					$logger->warning( $message, $context );
					break;
				case 'error':
					$logger->error( $message, $context );
					break;
				case 'critical':
					$logger->critical( $message, $context );
					break;
				default:
					$logger->info( $message, $context );
			}
			return;
		}

		// Fallback to custom log file in wp-content directory (not web-accessible).
		$log_dir = WP_CONTENT_DIR . '/psifi-logs';
		if ( ! file_exists( $log_dir ) ) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir
			mkdir( $log_dir, 0755, true );

			// Add .htaccess to prevent web access.
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $log_dir . '/.htaccess', 'deny from all' );
		}

		$log_file  = $log_dir . '/psifi-gateway-' . gmdate( 'Y-m-d' ) . '.log';
		$timestamp = gmdate( 'Y-m-d H:i:s' );
		$log_entry = sprintf( "[%s] [%s] %s\n", $timestamp, strtoupper( $level ), $message );

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $log_file, $log_entry, FILE_APPEND | LOCK_EX );
	}

	/**
	 * Log debug message.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public static function debug( $message ) {
		self::log( $message, 'debug' );
	}

	/**
	 * Log info message.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public static function info( $message ) {
		self::log( $message, 'info' );
	}

	/**
	 * Log warning message.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public static function warning( $message ) {
		self::log( $message, 'warning' );
	}

	/**
	 * Log error message.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public static function error( $message ) {
		self::log( $message, 'error' );
	}

	/**
	 * Log critical message.
	 *
	 * @param string $message Message to log.
	 * @return void
	 */
	public static function critical( $message ) {
		self::log( $message, 'critical' );
	}

	/**
	 * Clear logs older than specified days
	 *
	 * @param int $days Number of days to keep logs.
	 */
	public static function clear_old_logs( $days = 30 ) {
		$log_dir = WP_CONTENT_DIR . '/psifi-logs';
		if ( ! file_exists( $log_dir ) ) {
			return;
		}

		$files  = glob( $log_dir . '/psifi-gateway-*.log' );
		$cutoff = time() - ( $days * DAY_IN_SECONDS );

		foreach ( $files as $file ) {
			if ( filemtime( $file ) < $cutoff ) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
				unlink( $file );
			}
		}
	}
}
