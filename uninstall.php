<?php
/**
 * Fired when the plugin is uninstalled (deleted from WP admin).
 * Hard-purges remote PickyPal data, then removes local options.
 *
 * @package Pickypal_Connector
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

/**
 * Notify the PickyPal backend to permanently delete this store's data.
 * - Still connected: Bearer API key
 * - Soft-disconnected earlier: domain + purgeToken saved at disconnect time
 */
function pickypal_uninstall_disconnect() {
    $backend_url = get_option('pickypal_backend_url', '');
    if (empty($backend_url)) {
        $backend_url = 'https://pickypal-backend-sg-116179598724.asia-southeast1.run.app';
    }

    $backend_url = rtrim($backend_url, '/');
    $backend_url = preg_replace('#/api/woocommerce/.*$#', '', $backend_url);
    $endpoint = $backend_url . '/api/woocommerce/account/uninstall';

    $api_key = get_option('pickypal_api_key', '');
    $headers = array('Content-Type' => 'application/json');
    $body    = '{}';

    if (!empty($api_key) && get_option('pickypal_terms_accepted', 'no') === 'yes') {
        // Connected install — Bearer purge
        $headers['Authorization'] = 'Bearer ' . $api_key;
    } else {
        // Soft-disconnected then uninstall — purge token proof
        $purge_token  = get_option('pickypal_purge_token', '');
        $purge_domain = get_option('pickypal_purge_domain', '');
        if (empty($purge_domain)) {
            $purge_domain = get_option('pickypal_shop_domain', '');
        }
        if (empty($purge_token) || empty($purge_domain)) {
            return;
        }
        $body = wp_json_encode(array(
            'domain'     => $purge_domain,
            'purgeToken' => $purge_token,
        ));
    }

    wp_remote_post(
        $endpoint,
        array(
            'headers'  => $headers,
            'body'     => $body,
            'timeout'  => 15,
            'blocking' => true,
        )
    );
}

pickypal_uninstall_disconnect();

delete_option('pickypal_enabled');
delete_option('pickypal_api_url');
delete_option('pickypal_api_key');
delete_option('pickypal_shop_domain');
delete_option('pickypal_backend_url');
delete_option('pickypal_auto_sync_enabled');
delete_option('pickypal_logging_enabled');
delete_option('pickypal_initial_sync_done');
delete_option('pickypal_last_sync_time');
delete_option('pickypal_last_sync_count');
delete_option('pickypal_terms_accepted');
delete_option('pickypal_show_powered_by');
delete_option('pickypal_dashboard_url');
delete_option('pickypal_connected');
delete_option('pickypal_connected_email');
delete_option('pickypal_consent_given');
delete_option('pickypal_consent_ip');
delete_option('pickypal_disconnect_requested_at');
delete_option('pickypal_purge_token');
delete_option('pickypal_purge_domain');

delete_transient('pickypal_sync_queue');
delete_transient('pickypal_activation_notice');
delete_transient('pickypal_full_sync_in_progress');
delete_transient('pickypal_terms_status');

wp_clear_scheduled_hook('pickypal_process_sync_queue');
wp_clear_scheduled_hook('pickypal_retry_sync');
wp_clear_scheduled_hook('pickypal_periodic_sync');
wp_clear_scheduled_hook('pickypal_continue_sync');
wp_clear_scheduled_hook('pickypal_initial_sync');
wp_clear_scheduled_hook('pickypal_initial_full_sync');
wp_clear_scheduled_hook('pickypal_check_grace_period');
