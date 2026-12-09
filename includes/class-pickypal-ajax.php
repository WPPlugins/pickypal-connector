<?php
/**
 * PickyPal AJAX Handlers
 *
 * @package Pickypal_Connector
 */

if (!defined('ABSPATH')) {
    exit;
}

class Pickypal_Ajax {
    /**
     * Constructor
     */
    public function __construct() {
        add_action('wp_ajax_pickypal_sync_products',    array($this, 'handle_sync_products'));
        add_action('wp_ajax_pickypal_connect_store',    array($this, 'handle_connect_store'));
        add_action('wp_ajax_pickypal_disconnect_store', array($this, 'handle_disconnect_store'));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Manual product sync (unchanged)
    // ─────────────────────────────────────────────────────────────────────────

    public function handle_sync_products() {
        if (!check_ajax_referer('pickypal_sync_products', 'nonce', false)) {
            wp_send_json_error(array(
                'message' => __('Invalid security token. Please refresh the page and try again.', 'pickypal-connector'),
            ));
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array(
                'message' => __('You do not have permission to sync products.', 'pickypal-connector'),
            ));
            return;
        }

        if (!pickypal_has_accepted_terms()) {
            wp_send_json_error(array(
                'message' => __('Connect PickyPal before syncing products.', 'pickypal-connector'),
            ));
            return;
        }

        try {
            pickypal_log('info', 'Manual product sync triggered from admin');

            $product_sync = new Pickypal_Product_Sync();
            $sync_result  = $product_sync->sync_all_products();

            wp_send_json_success(array(
                'message' => $sync_result['message'],
                'stats'   => array(
                    'total'  => $sync_result['total_products'],
                    'synced' => $sync_result['synced'],
                    'errors' => $sync_result['errors'],
                ),
            ));
        } catch (Exception $e) {
            pickypal_log('error', 'Manual sync failed - ' . $e->getMessage());
            wp_send_json_error(array(
                'message' => __('Product sync failed. Please check the error log for details.', 'pickypal-connector'),
            ));
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Connect store (called after merchant gives consent in modal)
    // ─────────────────────────────────────────────────────────────────────────

    public function handle_connect_store() {
        if (!check_ajax_referer('pickypal_connect_store', 'nonce', false)) {
            wp_send_json_error(array('message' => __('Invalid security token.', 'pickypal-connector')));
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array('message' => __('Permission denied.', 'pickypal-connector')));
            return;
        }

        $consent = isset($_POST['consent']) ? sanitize_text_field(wp_unslash($_POST['consent'])) : '';
        if ($consent !== '1') {
            wp_send_json_error(array('message' => __('Consent required.', 'pickypal-connector')));
            return;
        }

        if (pickypal_has_accepted_terms()) {
            wp_send_json_success(array(
                'message' => __('Store is already connected.', 'pickypal-connector'),
            ));
            return;
        }

        update_option('pickypal_consent_given', current_time('mysql'));
        update_option('pickypal_consent_ip', $this->get_client_ip());

        pickypal_log('info', 'Merchant gave consent — starting store connection');

        if (!class_exists('Pickypal_Admin')) {
            require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-admin.php';
        }

        $admin = new Pickypal_Admin();
        $result = $admin->connect_store();

        if (!$result['success']) {
            wp_send_json_error(array('message' => $result['message']));
            return;
        }

        wp_send_json_success(array(
            'message' => $result['message'],
            'synced'  => $result['synced'] ?? 0,
        ));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Disconnect store
    // ─────────────────────────────────────────────────────────────────────────

    public function handle_disconnect_store() {
        if (!check_ajax_referer('pickypal_disconnect_store', 'nonce', false)) {
            wp_send_json_error(array(
                'message' => __('Invalid security token. Please refresh the page and try again.', 'pickypal-connector'),
            ));
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(array(
                'message' => __('You do not have permission to disconnect this store.', 'pickypal-connector'),
            ));
            return;
        }

        if (!class_exists('Pickypal_Admin')) {
            require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-admin.php';
        }

        $admin = new Pickypal_Admin();
        $result = $admin->disconnect_store();

        if (!$result['success']) {
            wp_send_json_error(array('message' => $result['message']));
            return;
        }

        wp_send_json_success(array(
            'message' => $result['message'],
        ));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Run initial product sync after connection.
     * Mirrors the logic that was previously inside render_settings_page().
     */
    private function run_initial_sync() {
        $initial_sync_done = get_option('pickypal_initial_sync_done', 'no');

        if ($initial_sync_done === 'yes') {
            pickypal_log('info', 'Initial sync already done, skipping');
            return;
        }

        // Schedule a background cron as primary path
        wp_schedule_single_event(time() + 5, 'pickypal_initial_full_sync');
        pickypal_log('info', 'Scheduled initial full product sync');

        // Also try an immediate sync as fallback (in case cron is unreliable)
        if (!class_exists('Pickypal_Product_Sync')) {
            require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-product-sync.php';
        }

        try {
            $product_sync = new Pickypal_Product_Sync();
            $sync_result  = $product_sync->sync_all_products(50);
            pickypal_log(
                'info',
                'Immediate sync completed — ' . $sync_result['synced'] . ' products synced'
            );
            update_option('pickypal_initial_sync_done', 'yes');
        } catch (Exception $e) {
            pickypal_log('error', 'Immediate sync failed — ' . $e->getMessage());
            // Don't block connection; cron will retry
            update_option('pickypal_initial_sync_done', 'yes');
        }
    }

    /**
     * Get sanitised client IP for consent audit trail.
     */
    private function get_client_ip() {
        $candidates = array(
            'HTTP_CLIENT_IP',
            'HTTP_X_FORWARDED_FOR',
            'REMOTE_ADDR',
        );
        foreach ($candidates as $key) {
            if (!empty($_SERVER[$key])) {
                $ip = sanitize_text_field(wp_unslash($_SERVER[$key]));
                // X-Forwarded-For can be a comma-separated list; take the first
                $ip = strtok($ip, ',');
                if (filter_var(trim($ip), FILTER_VALIDATE_IP)) {
                    return trim($ip);
                }
            }
        }
        return 'unknown';
    }
}