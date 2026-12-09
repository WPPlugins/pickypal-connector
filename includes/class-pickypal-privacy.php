<?php
/**
 * PickyPal WordPress Privacy Tools Integration
 *
 * Registers this plugin with WordPress's built-in "Export Personal Data" and
 * "Erase Personal Data" tools (Tools -> Export/Erase Personal Data), so site
 * admins can fulfill data subject requests for data PickyPal stores off-site
 * (chat history, product recommendations, cached order/customer info).
 *
 * @package Pickypal_Connector
 * @see https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-exporter-to-your-plugin/
 * @see https://developer.wordpress.org/plugins/privacy/adding-the-personal-data-eraser-to-your-plugin/
 */

if (!defined('ABSPATH')) {
    exit;
}

class Pickypal_Privacy {
    /**
     * Constructor
     */
    public function __construct() {
        add_filter('wp_privacy_personal_data_exporters', array($this, 'register_exporter'));
        add_filter('wp_privacy_personal_data_erasers', array($this, 'register_eraser'));
    }

    /**
     * Register the PickyPal personal data exporter.
     */
    public function register_exporter($exporters) {
        $exporters['pickypal-connector'] = array(
            'exporter_friendly_name' => __('PickyPal for WooCommerce', 'pickypal-connector'),
            'callback'               => array($this, 'export_data'),
        );
        return $exporters;
    }

    /**
     * Register the PickyPal personal data eraser.
     */
    public function register_eraser($erasers) {
        $erasers['pickypal-connector'] = array(
            'eraser_friendly_name' => __('PickyPal for WooCommerce', 'pickypal-connector'),
            'callback'             => array($this, 'erase_data'),
        );
        return $erasers;
    }

    /**
     * Call an authenticated PickyPal privacy endpoint for this store.
     *
     * @param string $path Endpoint path, e.g. "/api/woocommerce/account/privacy/export"
     * @param string $email Customer email being requested/erased
     * @return array|null Decoded JSON response, or null on failure/not connected
     */
    private function call_backend($path, $email) {
        if (!pickypal_has_accepted_terms()) {
            return null;
        }

        $api_key = get_option('pickypal_api_key', '');
        if (empty($api_key)) {
            return null;
        }

        $endpoint = pickypal_get_api_base_url() . $path;
        $response = wp_remote_post($endpoint, array(
            'headers' => pickypal_get_backend_headers(true),
            'body'    => wp_json_encode(array('email' => $email)),
            'timeout' => 30,
        ));

        if (is_wp_error($response)) {
            pickypal_log('warning', 'Privacy tool request failed - ' . $response->get_error_message());
            return null;
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        if ($status_code < 200 || $status_code >= 300) {
            pickypal_log('warning', 'Privacy tool request returned HTTP ' . $status_code . ' for ' . $path);
            return null;
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Personal data exporter callback.
     *
     * @param string $email_address
     * @param int    $page
     * @return array{data:array,done:bool}
     */
    public function export_data($email_address, $page = 1) {
        $export_items = array();
        $result = $this->call_backend('/api/woocommerce/account/privacy/export', $email_address);

        if (is_array($result) && !empty($result['success']) && !empty($result['data'])) {
            $data = $result['data'];

            if (!empty($data['customerProfile'])) {
                $profile = $data['customerProfile'];
                $export_items[] = array(
                    'group_id'    => 'pickypal-customer-profile',
                    'group_label' => __('PickyPal Customer Profile', 'pickypal-connector'),
                    'item_id'     => 'pickypal-customer-profile',
                    'data'        => array(
                        array('name' => __('Email', 'pickypal-connector'), 'value' => $profile['email'] ?? ''),
                        array('name' => __('Name', 'pickypal-connector'), 'value' => trim(($profile['firstName'] ?? '') . ' ' . ($profile['lastName'] ?? ''))),
                        array('name' => __('Phone', 'pickypal-connector'), 'value' => $profile['phone'] ?? ''),
                        array('name' => __('Orders count', 'pickypal-connector'), 'value' => (string) ($profile['ordersCount'] ?? 0)),
                    ),
                );
            }

            foreach ((array) ($data['conversations'] ?? array()) as $i => $conversation) {
                $export_items[] = array(
                    'group_id'    => 'pickypal-chat-history',
                    'group_label' => __('PickyPal Chat History', 'pickypal-connector'),
                    'item_id'     => 'pickypal-chat-history-' . $i,
                    'data'        => array(
                        array('name' => __('Date', 'pickypal-connector'), 'value' => $conversation['createdAt'] ?? ''),
                        array('name' => __('Your message', 'pickypal-connector'), 'value' => $conversation['userMessage'] ?? ''),
                        array('name' => __('Assistant response', 'pickypal-connector'), 'value' => $conversation['assistantResponse'] ?? ''),
                    ),
                );
            }

            foreach ((array) ($data['orders'] ?? array()) as $i => $order) {
                $export_items[] = array(
                    'group_id'    => 'pickypal-order-analytics',
                    'group_label' => __('PickyPal Order Analytics', 'pickypal-connector'),
                    'item_id'     => 'pickypal-order-' . $i,
                    'data'        => array(
                        array('name' => __('Order number', 'pickypal-connector'), 'value' => $order['orderNumber'] ?? ''),
                        array('name' => __('Total', 'pickypal-connector'), 'value' => trim(($order['totalPrice'] ?? '') . ' ' . ($order['currency'] ?? ''))),
                        array('name' => __('Date', 'pickypal-connector'), 'value' => $order['createdAt'] ?? ''),
                    ),
                );
            }
        }

        return array(
            'data' => $export_items,
            'done' => true,
        );
    }

    /**
     * Personal data eraser callback.
     *
     * @param string $email_address
     * @param int    $page
     * @return array{items_removed:bool,items_retained:bool,messages:array,done:bool}
     */
    public function erase_data($email_address, $page = 1) {
        $items_removed = false;
        $messages = array();

        $result = $this->call_backend('/api/woocommerce/account/privacy/erase', $email_address);

        if (is_array($result) && !empty($result['success'])) {
            $counts = (array) ($result['deletionResults'] ?? array());
            $total = array_sum(array_map('intval', $counts));
            $items_removed = $total > 0;
        } elseif (pickypal_has_accepted_terms()) {
            $messages[] = __('PickyPal could not confirm erasure of data for this email at this time. Please try again later.', 'pickypal-connector');
        }

        return array(
            'items_removed'  => $items_removed,
            'items_retained' => false,
            'messages'       => $messages,
            'done'           => true,
        );
    }
}
