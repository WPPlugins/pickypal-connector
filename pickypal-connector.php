<?php
/**
 * Plugin Name: PickyPal for WooCommerce
 * Plugin URI: https://www.pickypal.co/woocommerce-pickypal
 * Description: Connect your WooCommerce store to PickyPal's AI shopping assistant chatbot.
 * Version: 1.1.12
 * Author: PickyPal
 * Author URI: https://www.pickypal.co
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: pickypal-connector
 * Domain Path: /languages
 * Requires at least: 6.9
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * WC requires at least: 8.0
 * WC tested up to: 10.9
 */

// Exit if accessed directly
if (!defined('ABSPATH')) {
    exit;
}

// Define plugin constants
define('PICKYPAL_VERSION', '1.1.12');
define('PICKYPAL_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('PICKYPAL_PLUGIN_URL', plugin_dir_url(__FILE__));
define('PICKYPAL_PLUGIN_FILE', __FILE__);

/**
 * PickyPal API base URL - connects to PickyPal's hosted backend.
 *
 * This should point to a stable production API hostname. The merchant can
 * override this via the "pickypal_api_url" option in settings.
 */
define('PICKYPAL_API_BASE_URL', 'https://pickypal-backend-sg-116179598724.asia-southeast1.run.app');


/**
 * Internal logging helper.
 *
 * Uses WooCommerce WC_Logger and is fully opt-in via the
 * "pickypal_logging_enabled" option. When disabled, no messages are logged.
 *
 * @param string $level   Log level (info|notice|warning|error|critical|alert|emergency).
 * @param string $message Log message.
 * @param array  $context Optional context array.
 */
function pickypal_log($level, $message, $context = array())
{
    $always_log = in_array($level, array('warning', 'error', 'critical', 'alert', 'emergency'), true);
    if (!$always_log && 'yes' !== get_option('pickypal_logging_enabled', 'no')) {
        return;
    }

    if (!function_exists('wc_get_logger')) {
        return;
    }

    $logger = wc_get_logger();
    $context = array_merge(
        array(
            'source' => 'pickypal-connector',
        ),
        (array) $context
    );

    $logger->log($level, $message, $context);
}

/**
 * HTTP headers for PickyPal backend requests.
 *
 * @param bool $authenticated Include Bearer API key.
 * @return array<string, string>
 */
function pickypal_get_backend_headers($authenticated = false) {
    $headers = array(
        'Content-Type' => 'application/json',
    );

    if ($authenticated) {
        $api_key = get_option('pickypal_api_key', '');
        if (!empty($api_key)) {
            $headers['Authorization'] = 'Bearer ' . $api_key;
        }
    }

    return $headers;
}

/**
 * Turn raw HTTP error bodies into merchant-friendly messages.
 *
 * @param int    $status_code HTTP status.
 * @param string $body        Response body.
 * @return string
 */
function pickypal_humanize_backend_error($status_code, $body) {
    $body = is_string($body) ? $body : '';

    if ($status_code === 404 && stripos($body, '<!DOCTYPE') !== false) {
        return __('Backend endpoint not found (HTTP 404). Ensure the PickyPal API server is running and pickypal_backend_url points to it.', 'pickypal-connector');
    }

    $decoded = json_decode($body, true);
    $message = is_array($decoded)
        ? ($decoded['message'] ?? $decoded['error'] ?? $body)
        : $body;

    if (strlen($message) > 200) {
        $message = substr($message, 0, 200) . '...';
    }

    return $message;
}

/**
 * Get the API/Backend URL (merchant override or default PickyPal backend)
 */
function pickypal_get_api_url() {
    $url = get_option('pickypal_api_url', '');
    return !empty($url) ? rtrim($url, '/') : rtrim(PICKYPAL_API_BASE_URL, '/');
}

/**
 * Get the Backend URL for product sync (merchant override or default)
 */
function pickypal_get_backend_url() {
    $url = get_option('pickypal_backend_url', '');
    return !empty($url) ? rtrim($url, '/') : rtrim(PICKYPAL_API_BASE_URL, '/');
}

/**
 * Build the PickyPal API base URL (backend URL without any /api/woocommerce/... suffix).
 */
function pickypal_get_api_base_url() {
    $backend_url = pickypal_get_backend_url();
    return rtrim(preg_replace('#/api/woocommerce/.*$#', '', $backend_url), '/');
}

/**
 * Soft-disconnect on the PickyPal backend (pause chat/dashboard; keep remote data).
 * Saves purgeToken locally so uninstall can still wipe remote data after disconnect.
 *
 * @return array{success:bool,message:string}
 */
function pickypal_disconnect_from_backend() {
    $api_key = get_option('pickypal_api_key', '');
    if (empty($api_key)) {
        return array('success' => true, 'message' => __('Nothing to disconnect (no API key configured).', 'pickypal-connector'));
    }

    $endpoint = pickypal_get_api_base_url() . '/api/woocommerce/account/disconnect';

    $response = wp_remote_post($endpoint, array(
        'headers' => pickypal_get_backend_headers(true),
        'body'    => '{}',
        'timeout' => 30,
    ));

    if (is_wp_error($response)) {
        pickypal_log('error', 'Disconnect request failed - ' . $response->get_error_message());
        return array('success' => false, 'message' => $response->get_error_message());
    }

    $status_code = (int) wp_remote_retrieve_response_code($response);
    $body = json_decode(wp_remote_retrieve_body($response), true);

    if ($status_code >= 200 && $status_code < 300) {
        if (is_array($body) && !empty($body['purgeToken'])) {
            update_option('pickypal_purge_token', sanitize_text_field($body['purgeToken']));
        }
        if (is_array($body) && !empty($body['domain'])) {
            update_option('pickypal_purge_domain', sanitize_text_field($body['domain']));
        } else {
            $host = function_exists('pickypal_get_shop_host') ? pickypal_get_shop_host() : get_option('pickypal_shop_domain', '');
            if (!empty($host)) {
                update_option('pickypal_purge_domain', $host);
            }
        }
        pickypal_log('info', 'Store soft-disconnected on PickyPal backend (data retained; purge token saved)');
        return array('success' => true, 'message' => __('Store disconnected successfully.', 'pickypal-connector'));
    }

    $message = is_array($body) ? ($body['message'] ?? $body['error'] ?? 'Unknown error') : 'Unknown error';
    pickypal_log('error', 'Disconnect request returned HTTP ' . $status_code . ' - ' . $message);

    return array('success' => false, 'message' => $message);
}

/**
 * Hard-purge PickyPal backend data for this store (plugin uninstall only).
 * Uses Bearer API key if still connected; otherwise domain + purgeToken from soft disconnect.
 *
 * @return array{success:bool,message:string}
 */
function pickypal_uninstall_from_backend() {
    $endpoint = pickypal_get_api_base_url() . '/api/woocommerce/account/uninstall';
    $api_key  = get_option('pickypal_api_key', '');
    $headers  = array('Content-Type' => 'application/json');
    $body     = array();

    if (!empty($api_key) && get_option('pickypal_terms_accepted', 'no') === 'yes') {
        $headers['Authorization'] = 'Bearer ' . $api_key;
        $body = '{}';
    } else {
        $purge_token  = get_option('pickypal_purge_token', '');
        $purge_domain = get_option('pickypal_purge_domain', '');
        if (empty($purge_domain)) {
            $purge_domain = get_option('pickypal_shop_domain', '');
        }
        if (empty($purge_token) || empty($purge_domain)) {
            return array('success' => true, 'message' => __('Nothing to uninstall remotely.', 'pickypal-connector'));
        }
        $body = wp_json_encode(array(
            'domain'     => $purge_domain,
            'purgeToken' => $purge_token,
        ));
    }

    $response = wp_remote_post($endpoint, array(
        'headers' => $headers,
        'body'    => $body,
        'timeout' => 30,
    ));

    if (is_wp_error($response)) {
        pickypal_log('error', 'Uninstall purge request failed - ' . $response->get_error_message());
        return array('success' => false, 'message' => $response->get_error_message());
    }

    $status_code = (int) wp_remote_retrieve_response_code($response);
    if ($status_code >= 200 && $status_code < 300) {
        delete_option('pickypal_purge_token');
        delete_option('pickypal_purge_domain');
        pickypal_log('info', 'Store data purged on PickyPal backend (uninstall)');
        return array('success' => true, 'message' => __('Remote PickyPal data removed.', 'pickypal-connector'));
    }

    $resp_body = json_decode(wp_remote_retrieve_body($response), true);
    $message = is_array($resp_body) ? ($resp_body['message'] ?? $resp_body['error'] ?? 'Unknown error') : 'Unknown error';
    pickypal_log('error', 'Uninstall purge returned HTTP ' . $status_code . ' - ' . $message);

    return array('success' => false, 'message' => $message);
}

/**
 * Reset local connection state after soft disconnect.
 * Keeps purgeToken/purgeDomain so uninstall can still wipe remote data.
 */
function pickypal_reset_local_connection_state() {
    update_option('pickypal_terms_accepted', 'no');
    update_option('pickypal_enabled', 'no');
    update_option('pickypal_initial_sync_done', 'no');
    update_option('pickypal_last_sync_time', '');
    update_option('pickypal_last_sync_count', 0);
    update_option('pickypal_api_key', '');
    delete_transient('pickypal_sync_queue');
    delete_transient('pickypal_full_sync_in_progress');
}

/**
 * Clear uninstall purge proof after a successful reconnect.
 */
function pickypal_clear_purge_token() {
    delete_option('pickypal_purge_token');
    delete_option('pickypal_purge_domain');
}

/**
 * Whether this store has accepted PickyPal terms (WooCommerce onboarding gate).
 */
function pickypal_has_accepted_terms() {
    return get_option('pickypal_terms_accepted', 'no') === 'yes';
}

/**
 * Normalize WP / plugin locale codes to Shopify-like locale strings (en, en-US, ar).
 *
 * @param string $locale Raw locale (en_US, en-us, en).
 * @return string
 */
function pickypal_normalize_locale($locale) {
    $locale = is_string($locale) ? trim(str_replace('_', '-', $locale)) : '';
    if ($locale === '') {
        return '';
    }
    $parts = explode('-', $locale);
    if (count($parts) === 1) {
        return strtolower($parts[0]);
    }
    return strtolower($parts[0]) . '-' . strtoupper($parts[1]);
}

/**
 * Active shop languages for PickyPal (Shopify shopLocales-shaped).
 * Prefers WPML / Polylang when present; otherwise the single WP site language.
 *
 * @return array<int, array{locale:string,name:string,primary:bool,published:bool}>
 */
function pickypal_get_shop_languages() {
    $languages = array();
    $seen      = array();

    // WPML
    if (function_exists('icl_get_languages')) {
        $wpml_langs = icl_get_languages('skip_missing=0');
        if (is_array($wpml_langs)) {
            foreach ($wpml_langs as $code => $lang) {
                if (!is_array($lang)) {
                    continue;
                }
                $locale = pickypal_normalize_locale(
                    !empty($lang['default_locale'])
                        ? $lang['default_locale']
                        : (isset($lang['code']) ? $lang['code'] : $code)
                );
                if ($locale === '' || isset($seen[ $locale ])) {
                    continue;
                }
                $seen[ $locale ] = true;
                $languages[]     = array(
                    'locale'    => $locale,
                    'name'      => !empty($lang['native_name'])
                        ? $lang['native_name']
                        : (!empty($lang['translated_name']) ? $lang['translated_name'] : $locale),
                    'primary'   => !empty($lang['active']),
                    'published' => true,
                );
            }
        }
    }

    // Polylang
    if (empty($languages) && function_exists('pll_languages_list')) {
        $slugs   = pll_languages_list(array('fields' => 'slug'));
        $default = function_exists('pll_default_language') ? pll_default_language('slug') : '';
        if (is_array($slugs)) {
            foreach ($slugs as $slug) {
                $locale = pickypal_normalize_locale($slug);
                $name   = $locale;
                if (function_exists('PLL') && PLL() && isset(PLL()->model)) {
                    $lang_obj = PLL()->model->get_language($slug);
                    if ($lang_obj && !empty($lang_obj->locale)) {
                        $locale = pickypal_normalize_locale($lang_obj->locale) ?: $locale;
                    }
                    if ($lang_obj && !empty($lang_obj->name)) {
                        $name = $lang_obj->name;
                    }
                }
                if ($locale === '' || isset($seen[ $locale ])) {
                    continue;
                }
                $seen[ $locale ] = true;
                $languages[]     = array(
                    'locale'    => $locale,
                    'name'      => $name,
                    'primary'   => ($slug === $default),
                    'published' => true,
                );
            }
        }
    }

    // Core WordPress: single site language
    if (empty($languages)) {
        $locale_raw = function_exists('get_locale') ? get_locale() : 'en_US';
        $locale     = pickypal_normalize_locale($locale_raw);
        if ($locale === '') {
            $locale = 'en';
        }
        $languages[] = array(
            'locale'    => $locale,
            'name'      => $locale,
            'primary'   => true,
            'published' => true,
        );
    }

    // Ensure exactly one primary
    $has_primary = false;
    foreach ($languages as $lang) {
        if (!empty($lang['primary'])) {
            $has_primary = true;
            break;
        }
    }
    if (!$has_primary && isset($languages[0])) {
        $languages[0]['primary'] = true;
    }

    return $languages;
}

/**
 * Collect live WooCommerce / WordPress shop profile fields.
 * Sent on Connect (register), sync-complete, and on Woo/WP settings changes
 * (pickypal_shop_snapshot webhook) so the backend updates the existing ShopifyShop row.
 *
 * @return array
 */
function pickypal_get_shop_profile_payload() {
    $languages = pickypal_get_shop_languages();
    $locale    = 'en';
    foreach ($languages as $lang) {
        if (!empty($lang['primary']) && !empty($lang['locale'])) {
            $locale = $lang['locale'];
            break;
        }
    }

    $currency = function_exists('get_woocommerce_currency')
        ? get_woocommerce_currency()
        : get_option('woocommerce_currency', '');

    $timezone = function_exists('wp_timezone_string') ? wp_timezone_string() : get_option('timezone_string', '');
    if (empty($timezone)) {
        $timezone = 'UTC';
    }

    $country_raw   = get_option('woocommerce_default_country', '');
    $country_code  = $country_raw;
    $province_code = '';
    if (is_string($country_raw) && strpos($country_raw, ':') !== false) {
        $parts         = explode(':', $country_raw, 2);
        $country_code  = $parts[0];
        $province_code = isset($parts[1]) ? $parts[1] : '';
    }

    $currency_pos = get_option('woocommerce_currency_pos', 'left');
    // Use Shopify-compatible {{amount}} placeholder so chatbot formatting works the same way
    $money_format = $currency ? ($currency . '{{amount}}') : '';
    if ($currency) {
        switch ($currency_pos) {
            case 'right':
                $money_format = '{{amount}}' . $currency;
                break;
            case 'left_space':
                $money_format = $currency . ' {{amount}}';
                break;
            case 'right_space':
                $money_format = '{{amount}} ' . $currency;
                break;
            case 'left':
            default:
                $money_format = $currency . '{{amount}}';
                break;
        }
    }

    $admin_email = get_option('admin_email', '');
    $shop_owner  = '';
    if (function_exists('wp_get_current_user')) {
        $user = wp_get_current_user();
        if ($user && !empty($user->display_name)) {
            $shop_owner = $user->display_name;
        }
    }
    if (empty($shop_owner)) {
        $shop_owner = get_bloginfo('name');
    }

    // Core WooCommerce has no store phone; we add woocommerce_store_phone via settings filter.
    // Fallbacks cover older installs / admin billing phone if store phone is empty (disclosed in consent + readme).
    $phone = get_option('woocommerce_store_phone', '');
    if ($phone === '' || $phone === null) {
        $phone = get_option('woocommerce_store_phone_number', '');
    }
    if (($phone === '' || $phone === null) && function_exists('get_users')) {
        $admins = get_users(array(
            'role'   => 'administrator',
            'number' => 1,
            'fields' => array('ID'),
        ));
        if (!empty($admins[0]->ID)) {
            $billing = get_user_meta($admins[0]->ID, 'billing_phone', true);
            if (!empty($billing)) {
                $phone = $billing;
            }
        }
    }

    return array(
        'storeName'                       => get_bloginfo('name'),
        'adminEmail'                      => $admin_email,
        'customerEmail'                   => $admin_email,
        'shopOwner'                       => $shop_owner,
        'currency'                        => $currency,
        'currencyCode'                    => $currency,
        'timezone'                        => $timezone,
        'ianaTimezone'                    => $timezone,
        'locale'                          => $locale,
        'primaryLocale'                   => $locale,
        'languages'                       => $languages,
        'phone'                           => is_string($phone) ? $phone : '',
        'address1'                        => get_option('woocommerce_store_address', ''),
        'address2'                        => get_option('woocommerce_store_address_2', ''),
        'city'                            => get_option('woocommerce_store_city', ''),
        'zipCode'                         => get_option('woocommerce_store_postcode', ''),
        'postcode'                        => get_option('woocommerce_store_postcode', ''),
        'countryCode'                     => $country_code,
        'provinceCode'                    => $province_code,
        'country'                         => $country_code,
        'defaultCountry'                  => $country_raw,
        'weightUnit'                      => get_option('woocommerce_weight_unit', ''),
        'moneyFormat'                     => $money_format,
        'moneyWithCurrencyFormat'         => $money_format,
        'moneyInEmailsFormat'             => $money_format,
        'moneyWithCurrencyInEmailsFormat' => $money_format,
    );
}

/**
 * PickyPal dashboard base URL (merchant-facing web app, not the API backend).
 * Can be overridden via the "pickypal_dashboard_url" option for staging/testing.
 */
define('PICKYPAL_DASHBOARD_BASE_URL', 'https://app.pickypal.co');

/**
 * Get the PickyPal dashboard base URL (merchant override or default).
 */
function pickypal_get_dashboard_url() {
    $url = get_option('pickypal_dashboard_url', '');
    return !empty($url) ? rtrim($url, '/') : rtrim(PICKYPAL_DASHBOARD_BASE_URL, '/');
}

/**
 * Get the current site's host from home_url().
 *
 * @return string
 */
function pickypal_get_shop_host() {
    $parsed = wp_parse_url(home_url());
    return isset($parsed['host']) ? (string) $parsed['host'] : '';
}

/**
 * Deep link to the PickyPal dashboard for this store ("Manage account").
 *
 * This is a read-only navigation link — it never mutates store data. The
 * dashboard identifies the store by domain and prompts the merchant to sign
 * in with their PickyPal account if needed.
 *
 * @return string
 */
function pickypal_get_manage_account_url() {
    $domain = get_option('pickypal_shop_domain', '');
    if (empty($domain)) {
        $domain = pickypal_get_shop_host();
    }

    return pickypal_get_dashboard_url() . '/dashboard?shop=' . rawurlencode($domain) . '&platform=woocommerce';
}

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage (HPOS)
 *
 * Compatible with HPOS: order sync uses the WooCommerce CRUD API (wc_get_order),
 * not direct order-table SQL.
 */
add_action(
    'before_woocommerce_init',
    function () {
        if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                PICKYPAL_PLUGIN_FILE,
                true
            );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'cart_checkout_blocks',
                PICKYPAL_PLUGIN_FILE,
                true
            );
        }
    }
);

/**
 * Check if WooCommerce is active
 */
function pickypal_check_woocommerce() {
    if (!class_exists('WooCommerce')) {
        add_action('admin_notices', 'pickypal_woocommerce_missing_notice');
        return false;
    }
    return true;
}

/**
 * Display notice if WooCommerce is not active
 */
function pickypal_woocommerce_missing_notice() {
    ?>
    <div class="error">
        <p>
            <strong><?php esc_html_e('PickyPal Connector', 'pickypal-connector'); ?></strong> 
            <?php esc_html_e('requires WooCommerce to be installed and active.', 'pickypal-connector'); ?>
        </p>
    </div>
    <?php
}

/**
 * Initialize the plugin
 */
function pickypal_init() {
    // Check WooCommerce dependency
    if (!pickypal_check_woocommerce()) {
        return;
    }

    // Load plugin files
    require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-admin.php';
    require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-frontend.php';
    require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-product-sync.php';
    require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-order-sync.php';
    require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-ajax.php';
    require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-privacy.php';
    require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-rest.php';

    // Initialize classes
    if (is_admin()) {
        new Pickypal_Admin();
    }
    new Pickypal_Frontend();
    new Pickypal_Ajax();
    new Pickypal_Privacy();
    new Pickypal_Rest();
    
    // Initialize product sync (this hooks into WordPress/WooCommerce events)
    new Pickypal_Product_Sync();
    new Pickypal_Order_Sync();

}

// Hook into plugins_loaded to ensure WooCommerce is loaded first
add_action('plugins_loaded', 'pickypal_init');

/**
 * Activation hook
 */
function pickypal_activate() {
    // Auto-detect shop domain (local only — no remote calls or API key yet).
    $shop_domain = pickypal_get_shop_host();
    $backend_url = PICKYPAL_API_BASE_URL;

    // Set default options. API key is generated lazily on merchant Connect
    // so no remote backend contact can occur before explicit opt-in.
    add_option('pickypal_enabled', 'no');
    add_option('pickypal_api_url', $backend_url);
    add_option('pickypal_api_key', '');
    add_option('pickypal_shop_domain', $shop_domain);
    add_option('pickypal_backend_url', $backend_url);
    add_option('pickypal_auto_sync_enabled', 'yes');
    add_option('pickypal_show_powered_by', 'no');

    // Reset initial sync flag on every activation (allows re-sync on reinstall)
    update_option('pickypal_initial_sync_done', 'no');

    flush_rewrite_rules();

    set_transient('pickypal_activation_notice', true, 30);

    pickypal_log(
        'info',
        'Plugin activated - Domain: ' . $shop_domain . ', awaiting merchant connect, initial sync flag reset'
    );
}
register_activation_hook(__FILE__, 'pickypal_activate');

/**
 * Deactivation hook
 */
function pickypal_deactivate() {
    // Clear scheduled events
    wp_clear_scheduled_hook('pickypal_process_sync_queue');
    wp_clear_scheduled_hook('pickypal_retry_sync');
    wp_clear_scheduled_hook('pickypal_periodic_sync');
    wp_clear_scheduled_hook('pickypal_continue_sync');
    wp_clear_scheduled_hook('pickypal_initial_sync');
    
    // Clear sync queue
    delete_transient('pickypal_sync_queue');
    
    // Flush rewrite rules
    flush_rewrite_rules();
}
register_deactivation_hook(__FILE__, 'pickypal_deactivate');
