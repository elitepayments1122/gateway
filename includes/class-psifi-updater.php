<?php
/**
 * PsiFi Plugin Auto-Updater
 *
 * Hooks into WordPress plugin update system to check for updates
 * via the PsiFi license validation API.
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
 * PsiFi Updater class.
 *
 * Hooks into WordPress plugin update system to provide automatic updates.
 */
class PsiFi_Updater {

	/**
	 * Singleton instance.
	 *
	 * @var PsiFi_Updater|null
	 */
	private static $instance = null;

	/**
	 * Plugin slug.
	 *
	 * @var string
	 */
	private $plugin_slug;

	/**
	 * Plugin basename (e.g., psifi-gateway/psifi-gateway.php).
	 *
	 * @var string
	 */
	private $plugin_basename;

	/**
	 * Transient key for update info cache.
	 */
	const UPDATE_CACHE_KEY = 'psifi_update_info';

	/**
	 * Cache TTL in seconds (12 hours).
	 */
	const UPDATE_CACHE_TTL = 43200;

	/**
	 * Transient key for throttling heartbeat checks during update scans.
	 */
	const UPDATE_HEARTBEAT_KEY = 'psifi_update_heartbeat_checked';

	/**
	 * Heartbeat throttle TTL in seconds (15 minutes).
	 */
	const UPDATE_HEARTBEAT_TTL = 900;

	/**
	 * Get singleton instance.
	 *
	 * @return PsiFi_Updater The singleton instance.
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
		$this->plugin_slug     = 'psifi-gateway';
		$this->plugin_basename = plugin_basename( PSIFI_GATEWAY_FILE );

		// Hook into WordPress update system.
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'check_for_updates' ) );
		add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( $this, 'fix_plugin_folder_name' ), 10, 4 );

		// Enable automatic updates when setting is enabled.
		add_filter( 'auto_update_plugin', array( $this, 'enable_auto_update' ), 10, 2 );

		// Clear update cache when license is validated.
		add_action( 'psifi_license_validated', array( $this, 'clear_update_cache' ) );
	}

	/**
	 * Check for plugin updates.
	 *
	 * @param object $transient WordPress update transient.
	 * @return object Modified transient.
	 */
	public function check_for_updates( $transient ) {
		if ( empty( $transient->checked ) ) {
			return $transient;
		}

		$update_info = $this->get_update_info();

		if ( ! $update_info || empty( $update_info['version'] ) ) {
			return $transient;
		}

		// Compare versions.
		if ( version_compare( PSIFI_GATEWAY_VERSION, $update_info['version'], '<' ) ) {
			// Require a valid download URL before adding the update.
			// Without a download URL, WordPress shows an update that can't be installed.
			$download_url = $update_info['download_url'] ?? '';
			if ( empty( $download_url ) ) {
				if ( class_exists( 'PsiFi_Logger' ) ) {
					PsiFi_Logger::log( 'Update available but no download URL provided - skipping update notification' );
				}
				return $transient;
			}

			$transient->response[ $this->plugin_basename ] = (object) array(
				'slug'         => $this->plugin_slug,
				'plugin'       => $this->plugin_basename,
				'new_version'  => $update_info['version'],
				'url'          => $update_info['details_url'] ?? 'https://psifi.app',
				'package'      => $download_url,
				'icons'        => array(
					'1x' => $update_info['icon'] ?? '',
					'2x' => $update_info['icon'] ?? '',
				),
				'banners'      => array(
					'low'  => $update_info['banner'] ?? '',
					'high' => $update_info['banner'] ?? '',
				),
				'tested'       => $update_info['tested'] ?? '',
				'requires'     => $update_info['requires'] ?? '6.0',
				'requires_php' => $update_info['requires_php'] ?? '7.4',
			);
		} else {
			// No update available - add to no_update array.
			$transient->no_update[ $this->plugin_basename ] = (object) array(
				'slug'        => $this->plugin_slug,
				'plugin'      => $this->plugin_basename,
				'new_version' => PSIFI_GATEWAY_VERSION,
				'url'         => 'https://psifi.app',
			);
		}

		return $transient;
	}

	/**
	 * Provide plugin info for the "View Details" popup.
	 *
	 * @param false|object|array $result The result object or array.
	 * @param string             $action The type of information being requested.
	 * @param object             $args   Plugin API arguments.
	 * @return false|object Plugin info or false.
	 */
	public function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( $this->plugin_slug !== $args->slug ) {
			return $result;
		}

		$update_info = $this->get_update_info();

		if ( ! $update_info ) {
			return $result;
		}

		return (object) array(
			'name'           => 'PsiFi WooCommerce Gateway',
			'slug'           => $this->plugin_slug,
			'version'        => $update_info['version'] ?? PSIFI_GATEWAY_VERSION,
			'author'         => '<a href="https://psifi.app">PsiFi Inc.</a>',
			'author_profile' => 'https://psifi.app',
			'homepage'       => 'https://psifi.app',
			'requires'       => $update_info['requires'] ?? '6.0',
			'tested'         => $update_info['tested'] ?? '',
			'requires_php'   => $update_info['requires_php'] ?? '7.4',
			'downloaded'     => 0,
			'last_updated'   => $update_info['last_updated'] ?? '',
			'sections'       => array(
				'description'  => $update_info['description'] ?? 'Accept payments through PsiFi secure payment processing.',
				'changelog'    => $update_info['changelog'] ?? '',
				'installation' => $update_info['installation'] ?? 'Upload the plugin and activate. Enter your license key in WooCommerce > Settings > Payments > PsiFi.',
			),
			'download_link'  => $update_info['download_url'] ?? '',
			'banners'        => array(
				'low'  => $update_info['banner'] ?? '',
				'high' => $update_info['banner'] ?? '',
			),
			'icons'          => array(
				'1x' => $update_info['icon'] ?? '',
				'2x' => $update_info['icon'] ?? '',
			),
		);
	}

	/**
	 * Fix plugin folder name after update.
	 *
	 * WordPress extracts the ZIP to a folder named after the ZIP file.
	 * We need to rename it to match our expected plugin folder name.
	 *
	 * @param string      $source        Source directory.
	 * @param string      $remote_source Remote source.
	 * @param WP_Upgrader $upgrader      Upgrader instance.
	 * @param array       $args          Extra arguments.
	 * @return string|WP_Error Modified source or error.
	 */
	public function fix_plugin_folder_name( $source, $remote_source, $upgrader, $args ) {
		global $wp_filesystem;

		// Only process our plugin.
		if ( ! isset( $args['plugin'] ) || $this->plugin_basename !== $args['plugin'] ) {
			return $source;
		}

		// Expected folder name.
		$expected_folder  = 'psifi-gateway';
		$corrected_source = trailingslashit( $remote_source ) . $expected_folder . '/';

		// If source is already correct, return it.
		if ( basename( untrailingslashit( $source ) ) === $expected_folder ) {
			return $source;
		}

		// Ensure wp_filesystem is initialized.
		if ( ! $wp_filesystem || ! is_object( $wp_filesystem ) ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			WP_Filesystem();
		}

		// Verify filesystem is available.
		if ( ! $wp_filesystem || ! is_object( $wp_filesystem ) || ! method_exists( $wp_filesystem, 'move' ) ) {
			// Can't rename without filesystem - return original source.
			// WordPress will use the extracted folder name as-is.
			return $source;
		}

		// Rename the folder.
		if ( $wp_filesystem->move( $source, $corrected_source, true ) ) {
			return $corrected_source;
		}

		return new WP_Error(
			'rename_failed',
			__( 'Unable to rename the plugin folder.', 'psifi' )
		);
	}

	/**
	 * Validate that a download URL is safe (HTTPS and from trusted domain).
	 *
	 * @param string $url The URL to validate.
	 * @return bool True if URL is safe, false otherwise.
	 */
	private function is_safe_download_url( $url ) {
		if ( empty( $url ) ) {
			return false;
		}

		$parsed = wp_parse_url( $url );
		if ( ! $parsed ) {
			return false;
		}

		// Must be HTTPS.
		if ( ! isset( $parsed['scheme'] ) || 'https' !== strtolower( $parsed['scheme'] ) ) {
			return false;
		}

		// Must be from trusted domain.
		$trusted_domains = array(
			'api.psifi.app',
			'plugins.psifi.app',
		);

		if ( ! isset( $parsed['host'] ) ) {
			return false;
		}

		$host = strtolower( $parsed['host'] );
		foreach ( $trusted_domains as $domain ) {
			// PHP 7.4 compatible check (str_ends_with requires PHP 8.0+).
			$suffix = '.' . $domain;
			if ( $host === $domain || substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get update info from cache or license API.
	 *
	 * @return array|null Update info or null.
	 */
	private function get_update_info() {
		// Allow backend to signal config changes (including update metadata)
		// without waiting for full license cache expiry.
		$this->maybe_refresh_license_for_updates();

		// Try cache first.
		$cached = get_transient( self::UPDATE_CACHE_KEY );
		if ( false !== $cached ) {
			return $cached;
		}

		// Get from license data.
		$license      = PsiFi_License::get_instance();
		$license_data = $license->get_cached_license();

		if ( ! $license_data || ! isset( $license_data['config']['updateInfo'] ) ) {
			return null;
		}

		$update_info = $license_data['config']['updateInfo'];

		// Validate download URL is from trusted source.
		if ( isset( $update_info['download_url'] ) && ! $this->is_safe_download_url( $update_info['download_url'] ) ) {
			// Log the issue and reject the update info.
			if ( class_exists( 'PsiFi_Logger' ) ) {
				PsiFi_Logger::error( 'Rejected update with untrusted download URL: ' . $update_info['download_url'] );
			}
			return null;
		}

		// Cache the update info.
		set_transient( self::UPDATE_CACHE_KEY, $update_info, self::UPDATE_CACHE_TTL );

		return $update_info;
	}

	/**
	 * Clear update cache.
	 *
	 * @return void
	 */
	public function clear_update_cache() {
		delete_transient( self::UPDATE_CACHE_KEY );
		delete_transient( self::UPDATE_HEARTBEAT_KEY );
		delete_site_transient( 'update_plugins' );
	}

	/**
	 * Run a throttled license heartbeat so update metadata can self-refresh.
	 *
	 * @return void
	 */
	private function maybe_refresh_license_for_updates() {
		$checked_recently = get_transient( self::UPDATE_HEARTBEAT_KEY );
		if ( false !== $checked_recently ) {
			return;
		}

		set_transient( self::UPDATE_HEARTBEAT_KEY, time(), self::UPDATE_HEARTBEAT_TTL );

		$license = PsiFi_License::get_instance();
		if ( ! $license || ! method_exists( $license, 'heartbeat' ) ) {
			return;
		}

		$response       = $license->heartbeat();
		$config_changed = false;

		// Heartbeat can signal that license config changed (including updateInfo).
		// Clear update cache so this request can load fresh update metadata.
		if ( is_array( $response ) ) {
			$config_changed = ! empty( $response['configChanged'] );
		} elseif ( is_object( $response ) ) {
			$config_changed = ! empty( $response->{'configChanged'} );
		}

		if ( $config_changed ) {
			delete_transient( self::UPDATE_CACHE_KEY );
		}
	}

	/**
	 * Force check for updates (called from settings page).
	 *
	 * @return void
	 */
	public static function force_check() {
		$instance = self::get_instance();
		$instance->clear_update_cache();

		// Force license revalidation to get fresh update info.
		$license = PsiFi_License::get_instance();
		$license->force_revalidate();
	}

	/**
	 * Enable automatic updates for this plugin when setting is enabled.
	 *
	 * @param bool|null $update Whether to auto-update the plugin.
	 * @param object    $item   The plugin update object.
	 * @return bool|null Whether to auto-update.
	 */
	public function enable_auto_update( $update, $item ) {
		// Only handle our plugin.
		if ( ! isset( $item->plugin ) || $this->plugin_basename !== $item->plugin ) {
			return $update;
		}

		return $this->is_auto_update_enabled();
	}

	/**
	 * Check if automatic updates are enabled in settings.
	 *
	 * @return bool True if auto-updates are enabled.
	 */
	public static function is_auto_update_enabled() {
		// WooCommerce stores gateway settings in woocommerce_{id}_settings.
		$settings = get_option( 'woocommerce_psifi_settings', array() );

		if ( isset( $settings['auto_updates'] ) ) {
			return 'yes' === $settings['auto_updates'];
		}

		// Default to enabled if setting doesn't exist yet.
		return true;
	}
}
