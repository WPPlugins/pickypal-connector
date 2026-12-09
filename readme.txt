=== PickyPal for WooCommerce ===
Contributors: pickypal
Tags: woocommerce, chatbot, ai, product-recommendations, shopping-assistant
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 8.0
Stable tag: 1.1.12
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WooCommerce to PickyPal AI and add an intelligent product recommendation chatbot to your store.

== Description ==

PickyPal for WooCommerce links your WooCommerce store with the PickyPal AI Shopping Assistant service.

Once connected, the plugin:

* Registers your store with the PickyPal backend.
* Syncs your product catalog (names, descriptions, prices, images, categories) to PickyPal.
* Syncs new and updated orders (status, totals, line items, customer contact details) to PickyPal.
* Embeds a lightweight, responsive chatbot widget on the storefront.
* Uses the WooCommerce Store API to add recommended products directly to the cart.

All communication with the PickyPal service is performed over HTTPS. No custom database tables are created; the plugin relies on standard WordPress options, transients, and WooCommerce APIs.

= Features =

* AI-Powered Chatbot - Intelligent shopping assistant on your storefront
* Product Sync - Automatically syncs products to PickyPal
* Live Order Sync - Syncs new/updated orders, status changes, and refunds while connected
* Easy Setup - Simple connect flow under WooCommerce → PickyPal
* Automatic Product Sync - Syncs on product create, update, or delete
* WooCommerce HPOS compatible
* Privacy tools - supports WordPress personal data export and erasure

= Requirements =

* WordPress 6.9 or higher
* WooCommerce 8.0 or higher (tested up to WooCommerce 10.9)
* PHP 8.0 or higher
* A PickyPal account (sign up at https://www.pickypal.co)

== Installation ==

1. Upload the plugin files to the `/wp-content/plugins/pickypal-connector` directory, or install via the WordPress Plugins screen.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Go to **WooCommerce → PickyPal**.
4. Click **Connect PickyPal**, review the data-sharing consent summary, and confirm.
5. The plugin registers your store and performs an initial product sync automatically.

== Frequently Asked Questions ==

= Does this plugin require WooCommerce? =

Yes. The plugin checks that WooCommerce is active before running. If WooCommerce is not active, an admin notice is displayed and the plugin does not initialise.

= Does this plugin create any custom database tables? =

No. Configuration is stored in standard WordPress options and transients are used for background processing queues.

= Where do I get my API key? =

The plugin generates an API key when you connect your store. Sign up at https://www.pickypal.co and complete the Connect flow under WooCommerce → PickyPal.

= Where can I see logs? =

The plugin writes diagnostic messages to WooCommerce logs under **WooCommerce → Status → Logs** with the source `pickypal-connector`. Warning and error messages are always logged; info-level messages are written only when the `pickypal_logging_enabled` option is set to `yes`.

= The chatbot is not showing =

Verify that your store is connected under **WooCommerce → PickyPal**. Ensure the initial product sync has completed and that no JavaScript errors appear in your browser console.

== External Services ==

This plugin connects to the **PickyPal** service to provide an AI-powered shopping assistant on your WooCommerce storefront. All communication with PickyPal is made over HTTPS. No data is ever transmitted until the merchant explicitly clicks **Connect PickyPal** and confirms the consent modal.

**Service:** PickyPal (https://www.pickypal.co)
**Purpose:** AI shopping assistant — product recommendations, chatbot, and catalog embedding.
**API host:** https://pickypal-backend-sg-116179598724.asia-southeast1.run.app

= Data sent on merchant Connect (opt-in only) =

When a merchant clicks Connect PickyPal and confirms the consent modal, the following store data is sent to PickyPal once:

* Store domain name and store display name
* Store currency and locale
* Administrator email address (used to create and identify the PickyPal account)
* Shop profile details used to configure the assistant (shop owner display name, store address, city, postcode/country, timezone, language list, weight unit, and money format)
* Store phone if configured under WooCommerce settings; if empty, the first administrator's WooCommerce billing phone may be sent as the shop phone
* The plugin-generated API key (used for authenticating all subsequent requests)

= Data sent when store settings change (while connected) =

While connected, changing WooCommerce/WordPress store settings that affect the shop profile triggers a shop snapshot webhook to PickyPal with the same shop profile fields listed above (no product or order payload in that request).

= Data sent on product create, update, or delete (while connected) =

Whenever a product is published, updated, or deleted in WooCommerce — and only while the store is connected — the following product data is transmitted to PickyPal to keep the AI catalog up to date:

* Product name, description, short description, slug
* Price (regular and sale), stock status and quantity
* Product images (URLs served from your WordPress media library)
* Product categories, tags, and attributes
* Product variants (for variable products)

This sync is performed automatically in the background. No sync occurs after the merchant disconnects or before they connect.

= Data sent on order create, update, status change, or refund (while connected) =

Whenever an order is created, updated, changes status, or is refunded in WooCommerce — and only while the store is connected — the following order data is transmitted to PickyPal so the assistant can answer order-related questions:

* Order ID, number, status, currency, totals, tax, and discounts
* Line items (name, SKU, quantity, price, product/variation IDs)
* Shipping methods and refund records (amount and reason when present)
* Customer billing and shipping details (name, company, address, email, phone)
* Customer note and optional shipment tracking fields when present on the order

No historical order backfill is performed; only live order events after Connect are sent. No sync occurs after the merchant disconnects or before they connect.

= Data sent per storefront visitor interaction (while widget is active) =

When a visitor uses the chatbot widget on the storefront, the following interaction data is sent to PickyPal in real time. This is necessary for the chatbot to function and provide responses:

* An anonymous session identifier (no personally identifiable information)
* The store domain
* The visitor's chat messages and the AI responses
* Chatbot interaction events (e.g. widget opened, product link clicked)

This data is used solely to power the AI assistant and generate product recommendations. It is not sold to third parties. The widget is only active while the store is in a connected state.

= Disconnect and data removal =

When a merchant disconnects the store, this plugin soft-disconnects with PickyPal: the chatbot and dashboard access are paused, and the locally stored API key is cleared so no further outbound calls can be made. Synced catalog, orders (including customer contact details from those orders), conversations, and settings are retained on PickyPal so the merchant can reconnect later.

Deleting (uninstalling) the plugin from WordPress permanently removes PickyPal data for that store — including retained catalog, order, and customer data (using the saved API key if still connected, or a purge token saved at soft-disconnect time).

= Legal =

* Terms of Service: https://www.pickypal.co/termsofuse
* Privacy Policy: https://www.pickypal.co/privacypolicy

== Privacy ==

This plugin integrates with WordPress's built-in personal data tools. Visitor erasure and export requests can be fulfilled via **Tools → Erase Personal Data** and **Tools → Export Personal Data** in the WordPress admin.

The plugin also stores the merchant's IP address locally (in a WordPress option) at the moment of Connect, as an audit record of consent. This data is deleted when the plugin is uninstalled.

== Source Code ==

This plugin ships uncompiled, human-readable assets. There is no webpack, npm, or other build step.

* JavaScript source: `assets/js/pickypal-widget.js`, `assets/js/pickypal-admin.js`
* CSS source: `assets/css/pickypal-widget.css`, `assets/css/pickypal-frontend.css`

These files are the source of truth included in the plugin package.

== Changelog ==

= 1.1.12 =
* Live WooCommerce order sync (create/update/status/refund) to PickyPal.
* Soft disconnect keeps remote catalog/orders/settings; uninstall can purge via saved token.
* Documented order/customer data sharing in External Services and Connect consent modal.
* Coalesced order webhooks into one non-blocking request per order to avoid checkout delay.
* Set production API host to the documented Cloud Run URL (pickypal-backend-sg-…run.app).
* Documented store-phone fallback to first admin billing_phone in External Services and Connect consent.

= 1.1.11 =
* Shop profile sync now mirrors product sync: on change → webhook, no debounce/skip logic.

= 1.1.10 =
* Fixed shop profile sync: multi-field saves and quick re-saves were blocked by a 120s debounce.
* Shop snapshot now pushes once per Save (full payload) via shutdown hook instead of delayed cron.

= 1.1.9 =
* Added Store Phone field under WooCommerce → Settings → General (core Woo has no phone setting).
* Shop snapshot now syncs store phone into PickyPal ShopifyShop.phone.

= 1.1.8 =
* Sync WooCommerce shop profile (currency, locale, address, money format, etc.) to PickyPal when store settings change.
* Debounced shop snapshot webhook (pickypal_shop_snapshot) to avoid duplicate updates.

= 1.1.7 =
* WordPress.org review fix: REST proxy endpoints require Connect opt-in and API key before any backend request (including shop domain).
* WordPress.org review fix: updated Author URI to https://www.pickypal.co (live site).
* Hardened manual sync, full product sync, and storefront widget load against pre-Connect outbound calls.

= 1.1.6 =
* WordPress.org review fix: clear API key to empty string on disconnect instead of regenerating it, eliminating any possibility of outbound calls after disconnect.
* WordPress.org review fix: updated Plugin URI to live URL (https://www.pickypal.co/woocommerce-pickypal).
* WordPress.org review fix: added dedicated == External Services == section to readme documenting all outbound API calls, data transmitted, backend host, and links to Terms of Service and Privacy Policy.
* Added explicit opt-in guard in delete_single_product() (defense-in-depth, matches pattern of sync_single_product()).
* Cached get_terms_status() backend call with a 24-hour transient to avoid firing on every admin page load.
* Documented consent IP storage in Privacy section of readme.

= 1.1.5 =
* WordPress.org review: no remote API calls before merchant Connect (local opt-in gate).
* Generate API key only on Connect, not on activation.
* Enqueue frontend/widget CSS via wp_enqueue_style (removed inline style tag).
* Moved widget styles to human-readable assets/css/pickypal-widget.css.
* Documented uncompiled JS/CSS source locations in readme.

= 1.1.4 =
* Plugin Check fixes: esc_html__ in wp_die, wp_parse_url via pickypal_get_shop_host(), removed load_plugin_textdomain(), shortened readme short description.

= 1.1.3 =
* Moved admin connect/disconnect JavaScript from PHP heredoc to assets/js/pickypal-admin.js (WordPress.org Plugin Check compliance).

= 1.1.2 =
* Fixed Plugin URI and Author URI in plugin header (must be different per WordPress.org requirements).

= 1.1.1 =
* Fixed storefront "Powered by PickyPal" link to respect the opt-in Display Settings checkbox (hidden by default per WordPress.org guidelines).
* Replaced development backend URL with production API hostname (api.pickypal.com).
* Added load_plugin_textdomain() for translation support.
* Cleaned uninstall.php: calls backend disconnect on uninstall and removes all plugin options/transients.
* Removed legacy commented-out code from class-pickypal-ajax.php.
* Standardised LICENSE file to GPLv2 or later.

= 1.1.0 =
* Updated minimum requirements: WordPress 6.9+, WooCommerce 8.0+, PHP 8.0+ (aligned with plugin headers; tested with WooCommerce 10.9 and WordPress 7.0).
* Standardised plugin license to GPL-2.0-or-later across all files.
* Fixed REST proxy: all backend paths now use the correct /api/woocommerce/... prefix and Authorization: Bearer auth header, resolving chatbot widget connectivity issues.
* Bundled widget image assets locally in assets/images/ (Picky_Icon.png, Bot.png, PickyPal_Logo.png) and removed Shopify CDN fallbacks.
* Implemented backend deprovision call in uninstall.php so merchant data is removed from PickyPal servers on plugin deletion.
* Removed legacy commented-out code from class-pickypal-ajax.php.

= 1.0.7 =
* Removed development-only request headers from production builds.
* Replaced third-party CDN image assets with locally bundled images.
* Added opt-in "Powered by PickyPal" display setting (defaults to hidden).
* Corrected Stable tag and version number alignment.
* Improved readme accuracy: updated installation steps and FAQ.

= 1.0.6 =
* Improved onboarding sync reliability.
* Added WooCommerce personal data export and erasure integration.

= 1.0.5 =
* Added disconnect flow with backend data deprovisioning.
* Added admin consent modal listing data sent to PickyPal.

= 1.0.4 =
* Added HPOS (High-Performance Order Storage) compatibility declaration.
* Improved background sync queue stability.

= 1.0.3 =
* Added product deletion webhook support.
* Improved error handling for backend timeouts.

= 1.0.2 =
* Added manual product sync button to admin settings.
* Improved batch sync performance for large catalogs.

= 1.0.1 =
* Fixed activation hook to correctly set default options.
* Minor admin UI improvements.

= 1.0.0 =
* Initial public release.
* Store registration with the PickyPal backend.
* Automatic and manual full product sync to PickyPal.
* Frontend chatbot widget embedding and WooCommerce Store API cart integration.
* HPOS compatibility declaration.
