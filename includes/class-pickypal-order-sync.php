<?php
/**
 * PickyPal live order sync (create/update only — no historical backfill).
 *
 * Multiple WooCommerce order hooks can fire for one save. Changes are coalesced
 * to a single non-blocking webhook per order at shutdown so checkout stays fast.
 *
 * @package Pickypal_Connector
 */

if (!defined('ABSPATH')) {
    exit;
}

class Pickypal_Order_Sync {

    /**
     * Pending order pushes for the current request: order_id => event.
     *
     * @var array<int, string>
     */
    private static $scheduled = array();

    /**
     * Higher wins when coalescing duplicate hooks for the same order.
     *
     * @var array<string, int>
     */
    private static $event_priority = array(
        'order.updated'         => 1,
        'order.created'         => 2,
        'order.status_changed'  => 3,
        'order.refunded'        => 4,
    );

    public function __construct() {
        add_action('woocommerce_new_order', array($this, 'sync_order_created'), 20, 1);
        add_action('woocommerce_update_order', array($this, 'sync_order_updated'), 20, 1);
        add_action('woocommerce_order_status_changed', array($this, 'sync_order_on_status'), 20, 1);
        add_action('woocommerce_order_refunded', array($this, 'sync_order_on_refund'), 20, 1);
        add_action('shutdown', array($this, 'flush_scheduled_pushes'), 20);
    }

    private function is_sync_enabled() {
        return function_exists('pickypal_has_accepted_terms') && pickypal_has_accepted_terms();
    }

    /**
     * @param int $order_id
     */
    public function sync_order_created($order_id) {
        $this->schedule_push($order_id, 'order.created');
    }

    /**
     * @param int $order_id
     */
    public function sync_order_updated($order_id) {
        $this->schedule_push($order_id, 'order.updated');
    }

    /**
     * @param int $order_id
     */
    public function sync_order_on_status($order_id) {
        $this->schedule_push($order_id, 'order.status_changed');
    }

    /**
     * @param int $order_id
     */
    public function sync_order_on_refund($order_id) {
        $this->schedule_push($order_id, 'order.refunded');
    }

    /**
     * Coalesce hooks for the same order into one outbound webhook at shutdown.
     *
     * @param int    $order_id
     * @param string $event
     */
    private function schedule_push($order_id, $event) {
        if (!$this->is_sync_enabled()) {
            return;
        }

        $order_id = absint($order_id);
        if (!$order_id) {
            return;
        }

        $api_key = get_option('pickypal_api_key', '');
        if (empty($api_key)) {
            return;
        }

        $incoming_priority = isset(self::$event_priority[ $event ])
            ? self::$event_priority[ $event ]
            : 0;

        if (isset(self::$scheduled[ $order_id ])) {
            $existing          = self::$scheduled[ $order_id ];
            $existing_priority = isset(self::$event_priority[ $existing ])
                ? self::$event_priority[ $existing ]
                : 0;
            if ($incoming_priority < $existing_priority) {
                return;
            }
        }

        self::$scheduled[ $order_id ] = $event;
    }

    /**
     * Flush coalesced order webhooks (non-blocking).
     */
    public function flush_scheduled_pushes() {
        if (empty(self::$scheduled)) {
            return;
        }

        $pending = self::$scheduled;
        self::$scheduled = array();

        foreach ($pending as $order_id => $event) {
            $this->push_order((int) $order_id, $event);
        }
    }

    /**
     * @param int    $order_id
     * @param string $event
     */
    private function push_order($order_id, $event = 'order.updated') {
        if (!$this->is_sync_enabled()) {
            return;
        }

        $order_id = absint($order_id);
        if (!$order_id) {
            return;
        }

        $api_key = get_option('pickypal_api_key', '');
        if (empty($api_key)) {
            return;
        }

        $payload_order = $this->build_order_payload($order_id);
        if (empty($payload_order)) {
            return;
        }

        $shop_domain = get_option('pickypal_shop_domain', '');
        if (empty($shop_domain) && function_exists('pickypal_get_shop_host')) {
            $shop_domain = pickypal_get_shop_host();
        }

        $backend_url = function_exists('pickypal_get_api_base_url')
            ? pickypal_get_api_base_url()
            : rtrim(pickypal_get_backend_url(), '/');
        $endpoint = $backend_url . '/api/woocommerce/orders/webhook';

        $body = wp_json_encode(array(
            'event'  => $event,
            'domain' => $shop_domain,
            'order'  => $payload_order,
        ));

        // Non-blocking so checkout / admin order saves are not delayed by the API.
        wp_remote_post(
            $endpoint,
            array(
                'headers'  => pickypal_get_backend_headers(true),
                'body'     => $body,
                'timeout'  => 5,
                'blocking' => false,
            )
        );

        if (function_exists('pickypal_log')) {
            pickypal_log('info', 'Order webhook sent - event=' . $event . ' order_id=' . $order_id);
        }
    }

    /**
     * Build a stable JSON payload from WC_Order for the PickyPal backend.
     *
     * @param int $order_id
     * @return array|null
     */
    private function build_order_payload($order_id) {
        if (!function_exists('wc_get_order')) {
            return null;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return null;
        }

        $line_items = array();
        foreach ($order->get_items() as $item_id => $item) {
            $line_items[] = array(
                'id'           => $item_id,
                'name'         => $item->get_name(),
                'sku'          => $item->get_product() ? $item->get_product()->get_sku() : '',
                'quantity'     => $item->get_quantity(),
                'price'        => $order->get_item_total($item, false, true),
                'total'        => $item->get_total(),
                'product_id'   => $item->get_product_id(),
                'variation_id' => $item->get_variation_id(),
            );
        }

        $shipping_lines = array();
        foreach ($order->get_shipping_methods() as $ship) {
            $shipping_lines[] = array(
                'id'           => $ship->get_id(),
                'method_title' => $ship->get_method_title(),
                'total'        => $ship->get_total(),
            );
        }

        $refunds = array();
        foreach ($order->get_refunds() as $refund) {
            $refunds[] = array(
                'id'     => $refund->get_id(),
                'amount' => $refund->get_amount(),
                'reason' => $refund->get_reason(),
            );
        }

        $billing = array(
            'first_name' => $order->get_billing_first_name(),
            'last_name'  => $order->get_billing_last_name(),
            'company'    => $order->get_billing_company(),
            'address_1'  => $order->get_billing_address_1(),
            'address_2'  => $order->get_billing_address_2(),
            'city'       => $order->get_billing_city(),
            'state'      => $order->get_billing_state(),
            'postcode'   => $order->get_billing_postcode(),
            'country'    => $order->get_billing_country(),
            'email'      => $order->get_billing_email(),
            'phone'      => $order->get_billing_phone(),
        );

        $shipping = array(
            'first_name' => $order->get_shipping_first_name(),
            'last_name'  => $order->get_shipping_last_name(),
            'company'    => $order->get_shipping_company(),
            'address_1'  => $order->get_shipping_address_1(),
            'address_2'  => $order->get_shipping_address_2(),
            'city'       => $order->get_shipping_city(),
            'state'      => $order->get_shipping_state(),
            'postcode'   => $order->get_shipping_postcode(),
            'country'    => $order->get_shipping_country(),
        );

        $created  = $order->get_date_created();
        $modified = $order->get_date_modified();

        return array(
            'id'               => $order->get_id(),
            'number'           => $order->get_order_number(),
            'status'           => $order->get_status(),
            'currency'         => $order->get_currency(),
            'total'            => $order->get_total(),
            'subtotal'         => $order->get_subtotal(),
            'total_tax'        => $order->get_total_tax(),
            'discount_total'   => $order->get_discount_total(),
            'email'            => $order->get_billing_email(),
            'phone'            => $order->get_billing_phone(),
            'customer_id'      => $order->get_customer_id(),
            'customer_note'    => $order->get_customer_note(),
            'billing'          => $billing,
            'shipping'         => $shipping,
            'line_items'       => $line_items,
            'shipping_lines'   => $shipping_lines,
            'refunds'          => $refunds,
            'date_created'     => $created ? $created->date('c') : null,
            'date_modified'    => $modified ? $modified->date('c') : null,
            'tracking_number'  => $order->get_meta('_tracking_number', true) ?: null,
            'tracking_url'     => $order->get_meta('_tracking_url', true) ?: null,
            'tracking_company' => $order->get_meta('_tracking_provider', true) ?: null,
        );
    }
}
