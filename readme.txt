=== PsiFi WooCommerce Gateway ===
Contributors: psifiinc
Tags: woocommerce, payment gateway, payments, checkout
Requires at least: 6.0
Tested up to: 6.4
Requires PHP: 7.4
Stable tag: 3.4.12
License: Proprietary
License URI: https://psifi.app/license-terms

Accept payments through PsiFi secure payment processing.

== Description ==

PsiFi WooCommerce Gateway allows you to accept payments through PsiFi's secure payment platform.

= Features =

* **Secure Checkout**: All payments processed through PsiFi's secure platform
* **Real-time Updates**: Order status updated automatically via webhooks
* **WooCommerce Blocks Support**: Works with the new block-based checkout
* **White-label**: Customizable payment method title and description
* **License Management**: Activate on multiple domains per license

= Requirements =

* WooCommerce 7.0 or higher
* PHP 7.4 or higher
* PsiFi Merchant Account (sign up at portal.psifi.app)

== Installation ==

1. Download the plugin ZIP file from your PsiFi Portal
2. Go to WordPress Admin > Plugins > Add New > Upload Plugin
3. Upload the ZIP file and click "Install Now"
4. Activate the plugin
5. Go to WooCommerce > Settings > Payments > PsiFi
6. Enter your license key from the PsiFi Portal
7. Configure settings and enable the gateway

== Frequently Asked Questions ==

= Where do I get my license key? =

Log in to your PsiFi Portal at portal.psifi.app, go to Developer > Integrations > WooCommerce, and generate a license key.

= How many sites can I activate? =

Each license can be activated on multiple domains. Check your PsiFi Portal for your specific limit.

= Is there a test mode? =

The plugin uses your merchant's configuration from the PsiFi Portal.

== Privacy ==

This plugin transmits customer data to PsiFi's servers (api.psifi.app) to process payments. The following data is sent when a customer initiates checkout:

**Customer Information:**
* Email address
* Full name (first and last)
* Phone number (if provided)
* Order notes/comments (if provided)

**Address Information:**
* Billing address (street, city, state, postal code, country)
* Shipping address (street, city, state, postal code, country)

**Order Information:**
* Order items (product names, quantities, prices)
* Order total and currency
* Coupon/discount codes applied
* Shipping method selected

**Technical Information:**
* License key (for merchant authentication)
* Site URL and plugin version

This data is processed in accordance with PsiFi's Privacy Policy: https://psifi.app/privacy

No customer data is stored locally beyond what WooCommerce already stores. All payment processing occurs on PsiFi's secure servers.

== Changelog ==

= 3.4.12 =
* Stop wiping the 7-day grace-period backup on a single 4xx response from validate-license; merchants whose plugin briefly hit an invalid response (transient API blip, regex tightening, etc.) no longer get permanently locked into "No valid license" the next time the API is slow
* Track explicit license invalidations in a separate option so authoritative revocations still suppress the grace-period fallback without destroying the backup
* Re-validate the license whenever Save is clicked with a non-empty key (previously only re-validated when the form value changed) — clicking Save now reliably refreshes a stuck license cache
* Add a "Re-validate now" button to the gateway settings so merchants can force a fresh API call without clearing and re-entering their key
* Bump validate-license, heartbeat, and deactivate timeouts from 5s to 10s to tolerate slower outbound network paths on managed WordPress hosts

= 3.4.11 =
* Prevent failed, cancelled, expired, and pending PsiFi webhooks from downgrading WooCommerce orders that have already been paid, fulfilled, refunded, or changed to another payment gateway
* Keep successful PsiFi completion webhooks authoritative for recovering orders that were previously failed or cancelled
* Add regression coverage for guarded webhook status transitions

= 3.4.10 =
* Added Transak as a first-class WooCommerce payment method alongside Card Pay
* Kept Card Pay, Transak, and PsiFi Account as separate payment systems when reading portal defaults and checkout overrides
* Normalized explicit payment method overrides to gateway slugs before sending checkout payloads
* Added regression coverage for Card Pay and Transak parsing plus the Card Pay checkout fixture

= 3.4.9 =
* Use line item subtotal (not catalog price) for items[].price so BOGO/free-with-purchase promotions are reflected accurately and the payload reconciles with $order->get_total()
* Track cart-level positive fees (e.g. gift wrap) in metadata so totals reconcile without synthetic catalog items
* Fold cart-level negative fees into the discount total without locking PsiFi-side coupon entry unless WooCommerce applied a coupon discount
* Log a warning when the payload fails to reconcile, surfacing unsupported cart shapes before the API rejects them

= 3.4.8 =
* Standardized the canonical card payment method ID to `cardpay`
* Preserved compatibility with legacy cached `psifi-account` and `bridge_bank` values
* Added regression coverage for legacy payment method normalization and candidate fallback behavior

= 3.4.7 =
* Prevented repeated `validate-license` calls when the transient cache is missing but a fresh successful backup is still available
* Forced a live revalidation when heartbeat reports `configChanged` so remote config updates are not masked by backup restore
* Aligned activation cache TTL handling with remotely disabled plugin responses

= 3.4.6 =
* Removed the default PsiFi logo icon from classic WooCommerce checkout
* Preserved the legacy `woocommerce_psifi_icon` hook so existing custom icon overrides still work

= 3.4.5 =
* Hardened explicit WooCommerce license denials so revoked or suspended licenses no longer fall back to grace-period cache data
* Aligned Blocks checkout availability with classic gateway shipping-method and virtual-order restrictions
* Removed unsupported WooCommerce refund capability advertising and updated webhook docs to match current behavior
* Restored PHP 7.4 and 8.0 unit-test compatibility for private-method coverage

= 3.4.4 =
* Maintenance release to keep plugin delivery quality high by fixing CI-only test invocation compatibility on older PHP runners

= 3.4.3 =
* Added automatic checkout retry after API-key validation failures by forcing a license refresh
* Improved checkout auth error detection to avoid false refresh retries on 5xx server errors
* Added read-only masked WooCommerce webhook secret display in gateway settings for safer debugging
* Added throttled heartbeat-based update metadata refresh so merchants receive new update info without manual update checks

= 3.4.2 =
* Disabled abandoned PsiFi order auto-cancel cleanup by default so orders can wait for webhook updates
* Added advanced gateway setting to optionally re-enable 24-hour abandoned order auto-cleanup (off by default)
* Improved cleanup schedule syncing so changes apply safely without duplicate cron jobs

= 3.4.1 =
* `payment_method` is now sent only when explicitly overridden per checkout session
* Default checkout behavior now defers payment method selection to backend live merchant configuration
* Added explicit override hook (`psifi_checkout_payment_method_override`) and order meta support (`_psifi_payment_method_override`)

= 3.3.2 =
* Shipping address is now auto-detected from WC order — always sent when order has shipping data
* enable_shipping_address auto-enables when order has a shipping address or shipping cost > 0

= 3.3.1 =
* Billing and shipping addresses now always include name, street2, phone, and email fields
* Shipping name falls back to billing name when not provided
* Faster recovery from disabled state (1-hour cache vs 24-hour)
* Revalidate license button now works correctly via AJAX instead of showing raw JSON

= 3.3.0 =
* Added remote plugin disable support — PsiFi can now disable outdated or compromised plugin versions
* Plugin hides from checkout when remotely disabled; admin notice explains the reason and links to updates
* Works with both classic and Blocks checkout

= 3.2.10 =
* Removed all payment network logos and branding from checkout display and plugin assets

= 3.2.9 =
* Added proprietary LICENSE file and copyright headers to all source files

= 3.2.8 =
* Full WordPress Coding Standards (WPCS) compliance across all PHP files
* Security hardening: escaped exception messages, improved input sanitization
* Added pre-commit hooks with PHP lint, PHPCS, and PHPCompatibility checks

= 3.2.7 =
* Fixed fatal TypeError crash on PHP 8.3 + WooCommerce 10.5.0 caused by corrupted shipping zone data from deactivated plugins
* Shipping zone queries now only run on admin settings pages, not every page load
* Added defensive guards for null/non-object shipping method entries

= 3.2.6 =
* Removed PsiFi logo from checkout payment method icons (only card/wallet icons shown)
* Fixed plugin auto-update failing with "Unable to rename the plugin folder" error

= 3.2.5 =
* Removed PsiFi logo from checkout payment method icons (only card/wallet icons shown)

= 3.2.4 =
* Fixed auto-updates not working due to download URL domain not being trusted

= 3.2.3 =
* Fixed "Unable to check for updates" showing when plugin is already up to date

= 3.2.2 =
* Fixed checkout payload field name: totalAmount (camelCase) for correct fixedAmount handling
* Removed discount_code from payload to prevent double-discounting (WC coupon already applied to total)
* Updated comment documentation for totalAmount field

= 3.2.1 =
* Moved PsiFi logo to end of payment icons list in checkout
* Minor UI improvements

= 3.2.0 =
* Added automatic update system - updates now appear in WordPress admin
* Added automatic updates setting (enabled by default) - keeps plugin up to date automatically
* Fixed payment method selection: now falls back to first enabled method when no preferred method is set
* Enhanced checkout data with billing address, customer note, and additional shipping details
* Added `get_payment_method()` helper with fallback logic
* Added `get_enabled_payment_methods()` helper
* Added `force_revalidate()` for clearing license cache

= 3.1.0 =
* Added preferred payment method support
* Improved API v2 checkout session creation
* Better error messages

= 3.0.1 =
* White-label checkout: Default title changed to "Secure Checkout"
* Removed payment method specific references from defaults

= 3.0.0 =
* Complete rewrite with license-based authentication
* Added Svix webhook signature verification
* Improved security with replay attack prevention
* Added WooCommerce Blocks checkout support
* Better error handling and retry logic
* Stock reduction moved to webhook handler
* Cache license with 7-day grace period

= 2.1.0 =
* Added support for shipping address collection
* Improved coupon code handling
* Bug fixes

= 2.0.0 =
* Added API v2 support
* Improved checkout session creation
* Better order data handling

== Upgrade Notice ==

= 3.4.11 =
Prevents late PsiFi failure/expiry webhooks from cancelling orders already paid by another gateway while still allowing completed PsiFi webhooks to recover previously failed attempts.

= 3.4.10 =
Adds Transak as a first-class payment method while keeping Card Pay and PsiFi Account separate.

= 3.4.8 =
Aligns WooCommerce payment method naming with the live API contract, preserves legacy cached aliases, and adds regression coverage for those compatibility paths.

= 3.4.7 =
Improves license-cache recovery so transient misses do not spam `validate-license`, while still honoring remote config changes promptly.

= 3.4.6 =
Removes the default classic checkout PsiFi icon while preserving legacy icon override compatibility.

= 3.4.5 =
Hardens license handling, aligns Blocks checkout restrictions, and keeps release/test behavior honest with current WooCommerce capabilities.

= 3.4.4 =
Maintenance release to keep release verification healthy. No checkout behavior changes.

= 3.4.3 =
Fixes API-key checkout fallback reliability and improves automatic update metadata refresh behavior.

= 3.4.2 =
Disables auto-cancel cleanup by default so PsiFi webhook updates control final order status.

= 3.4.1 =
`payment_method` is now override-only. Default checkout uses your live backend merchant payment method configuration.

= 3.3.2 =
Shipping address now auto-detected from WC orders. No more missed shipping data.

= 3.3.1 =
Fixes address payload and cache TTL for remote disable. Keep auto-updates enabled.

= 3.3.0 =
Adds remote disable capability. Keep auto-updates enabled for uninterrupted service.

= 3.2.0 =
This update adds automatic updates. Future updates will appear directly in your WordPress admin.

= 3.0.0 =
Major update: Now requires license key activation. Please obtain a license key from your PsiFi Portal before upgrading.
