<?php
/**
 * PickyPal Product Sync - Enhanced with Automatic Sync
 *
 * @package Pickypal_Connector
 */

if (!defined('ABSPATH')) {
    exit;
}

class Pickypal_Product_Sync {
    
    /**
     * Queue for background processing
     */
    private $sync_queue = array();

    /**
     * Woo/WP option keys that map into ShopifyShop profile fields.
     *
     * @var string[]
     */
    private static $shop_profile_option_keys = array(
        'blogname',
        'admin_email',
        'timezone_string',
        'gmt_offset',
        'WPLANG',
        // Multilingual plugins — language list changes should push shop snapshot
        'icl_sitepress_settings', // WPML
        'polylang',               // Polylang
        'woocommerce_currency',
        'woocommerce_currency_pos',
        'woocommerce_default_country',
        'woocommerce_store_address',
        'woocommerce_store_address_2',
        'woocommerce_store_city',
        'woocommerce_store_postcode',
        'woocommerce_store_phone',
        'woocommerce_store_phone_number',
        'woocommerce_weight_unit',
    );

    /**
     * Constructor - Hook into WordPress/WooCommerce events
     */
    public function __construct() {
        // Automatic sync on product save/update
        add_action('woocommerce_new_product', array($this, 'sync_single_product'), 10, 1);
        add_action('woocommerce_update_product', array($this, 'sync_single_product'), 10, 1);
        add_action('woocommerce_delete_product', array($this, 'delete_single_product'), 10, 1);
        
        // WordPress hooks for delete (woocommerce_delete_product often does NOT fire from admin UI)
        add_action('before_delete_post', array($this, 'on_product_before_permanent_delete'), 10, 2);
        add_action('wp_trash_post', array($this, 'on_product_trashed'), 10, 1);
        
        // Also hook into post save for products (more reliable)
        add_action('save_post_product', array($this, 'maybe_sync_product_on_save'), 10, 3);
        
        // Sync on product status change
        add_action('transition_post_status', array($this, 'sync_on_status_change'), 10, 3);

        // Shop profile → ShopifyShop (same as products: change → sync, no debounce)
        add_action('woocommerce_settings_saved', array($this, 'sync_shop'), 20);
        add_action('update_option', array($this, 'maybe_sync_shop_on_option'), 20, 3);

        // Multilingual language add/update → shop snapshot (Shopify locales webhook parity)
        add_action('pll_add_language', array($this, 'sync_shop'), 20);
        add_action('pll_update_language', array($this, 'sync_shop'), 20);
        add_action('wpml_update_active_languages', array($this, 'sync_shop'), 20);
        add_action('icl_save_settings', array($this, 'sync_shop'), 20);
        
        // Background processing hooks for individual product syncs
        add_action('pickypal_process_sync_queue', array($this, 'process_sync_queue'));
        add_action('pickypal_retry_sync', array($this, 'handle_retry_sync'), 10, 2);
        
        // Initial full sync when PickyPal is enabled
        add_action('pickypal_initial_full_sync', array($this, 'run_initial_full_sync'));
        
        // Clear any leftover scheduled cron jobs from older versions
        wp_clear_scheduled_hook('pickypal_periodic_sync');
        wp_clear_scheduled_hook('pickypal_initial_sync');
        wp_clear_scheduled_hook('pickypal_continue_sync');
        wp_clear_scheduled_hook('pickypal_push_shop_snapshot');
    }
    
    
    /**
     * Handle retry sync
     */
    public function handle_retry_sync($products_data, $attempt) {
        $this->send_products_batch($products_data);
    }
    
    /**
     * Check if auto-sync is enabled
     */
    private function is_auto_sync_enabled() {
        return pickypal_has_accepted_terms();
    }

    /**
     * Sync shop profile after WooCommerce Settings save (like sync_single_product).
     */
    public function sync_shop() {
        if (!$this->is_auto_sync_enabled()) {
            return;
        }
        $this->send_shop_webhook();
    }

    /**
     * Sync shop when a tracked option changes (single or multiple — always sync).
     *
     * @param string $option    Option name.
     * @param mixed  $old_value Previous value.
     * @param mixed  $value     New value.
     */
    public function maybe_sync_shop_on_option($option, $old_value, $value) {
        if (!in_array($option, self::$shop_profile_option_keys, true)) {
            return;
        }
        if ($old_value === $value) {
            return;
        }
        if (!$this->is_auto_sync_enabled()) {
            return;
        }
        $this->send_shop_webhook();
    }

    /**
     * POST current shop profile to backend — update existing ShopifyShop only.
     * Same style as product webhooks: no debounce / no skip.
     */
    private function send_shop_webhook() {
        $api_key = get_option('pickypal_api_key', '');
        if (empty($api_key)) {
            return;
        }

        $shop_domain = get_option('pickypal_shop_domain', '');
        if (empty($shop_domain) && function_exists('pickypal_get_shop_host')) {
            $shop_domain = pickypal_get_shop_host();
        }

        $shop = function_exists('pickypal_get_shop_profile_payload')
            ? pickypal_get_shop_profile_payload()
            : array();

        $backend_url = pickypal_get_backend_url();
        $backend_url = preg_replace('#/api/woocommerce/products.*$#', '', $backend_url);
        $endpoint    = rtrim($backend_url, '/') . '/api/woocommerce/products/webhook';

        $payload = wp_json_encode(array(
            'event'  => 'pickypal_shop_snapshot',
            'domain' => $shop_domain,
            'shop'   => $shop,
            'apiKey' => $api_key,
        ));

        wp_remote_post(
            $endpoint,
            array(
                'headers'  => pickypal_get_backend_headers(true),
                'body'     => $payload,
                'timeout'  => 15,
                'blocking' => false,
            )
        );

        pickypal_log('info', 'Shop profile webhook sent for domain ' . $shop_domain);
    }

    /**
     * Backward-compatible alias for older cron hook name.
     */
    public function push_shop_snapshot($force = false) {
        unset($force);
        $this->sync_shop();
    }
    
    /**
     * Run initial full sync when PickyPal is enabled.
     */
    public function run_initial_full_sync() {
        // Disconnect resets local connection state and regenerates the API key,
        // so we must explicitly gate any outbound sync/delete calls.
        if (!$this->is_auto_sync_enabled()) {
            pickypal_log('info', 'Initial full sync cron skipped - terms not accepted');
            return;
        }

        if (get_option('pickypal_initial_sync_done', 'no') === 'yes') {
            pickypal_log('info', 'Initial full sync cron skipped - already completed');
            return;
        }

        if (get_transient('pickypal_full_sync_in_progress')) {
            pickypal_log('info', 'Initial full sync cron skipped - sync already in progress');
            return;
        }

        pickypal_log('info', 'Starting initial full sync...');
        
        try {
            $result = $this->sync_all_products(50);
            update_option('pickypal_initial_sync_done', 'yes');
            
            if ($result['success']) {
                pickypal_log(
                    'info',
                    'Initial full sync completed - ' . $result['synced'] . ' products synced'
                );
            } else {
                pickypal_log(
                    'warning',
                    'Initial full sync completed with errors - ' . $result['errors'] . ' errors'
                );
            }
        } catch (Exception $e) {
            pickypal_log('error', 'Initial full sync failed - ' . $e->getMessage());
        }
    }
    
    /**
     * Maybe sync product on save (checks if it's a product and if auto-sync is enabled)
     */
    public function maybe_sync_product_on_save($post_id, $post, $update) {
        // Only sync products
        if ($post->post_type !== 'product') {
            return;
        }
        
        // Skip autosaves and revisions
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        
        if (wp_is_post_revision($post_id)) {
            return;
        }
        
        // Skip if auto-sync is disabled
        if (!$this->is_auto_sync_enabled()) {
            return;
        }
        
        // Queue for background processing to avoid blocking admin
        $this->queue_product_sync($post_id);
    }
    
    /**
     * Sync on product status change
     */
    public function sync_on_status_change($new_status, $old_status, $post) {
        if ($post->post_type !== 'product') {
            return;
        }
        // Trash is handled by on_product_trashed (wp_trash_post) to avoid duplicate webhooks
        if ($new_status === 'trash') {
            return;
        }
        if (!$this->is_auto_sync_enabled()) {
            return;
        }
        // Sync when product is published or unpublished
        if (($old_status !== 'publish' && $new_status === 'publish') || 
            ($old_status === 'publish' && $new_status !== 'publish')) {
            $this->queue_product_sync($post->ID);
        }
    }
    
    /**
     * Fires when a post is about to be permanently deleted (not trash).
     * WooCommerce products: this runs when user empties trash or deletes permanently.
     */
    public function on_product_before_permanent_delete($post_id, $post) {
        if (!$post || $post->post_type !== 'product') {
            return;
        }
        $this->send_product_deletion($post_id);
    }
    
    /**
     * Fires when a post is trashed (Move to Trash).
     * WooCommerce products: user clicked "Move to Trash" - product no longer sellable, remove from our DB.
     */
    public function on_product_trashed($post_id) {
        if (get_post_type($post_id) !== 'product') {
            return;
        }
        $this->send_product_deletion($post_id);
    }
    
    /**
     * Sync single product (called by WooCommerce hooks)
     */
    public function sync_single_product($product_id) {
        if (!$this->is_auto_sync_enabled()) {
            return;
        }
        
        $this->queue_product_sync($product_id);
    }
    
    /**
     * Delete single product (called by woocommerce_delete_product hook).
     */
    public function delete_single_product($product_id) {
        if (!$this->is_auto_sync_enabled()) {
            return;
        }
        $this->send_product_deletion($product_id);
    }
    
    /**
     * Queue product for background sync
     */
    private function queue_product_sync($product_id) {
        // Load existing queue from transient (in case we're in a new request)
        $queue = get_transient('pickypal_sync_queue');
        if (!is_array($queue)) {
            $queue = array();
        }
        if (!in_array($product_id, $queue, true)) {
            $queue[] = $product_id;
        }
        set_transient('pickypal_sync_queue', $queue, 300); // 5 min so cron can pick up

        // Schedule background processing if not already scheduled
        if (!wp_next_scheduled('pickypal_process_sync_queue')) {
            wp_schedule_single_event(time() + 5, 'pickypal_process_sync_queue');
        }

        // Also process immediately when we have enough (same request)
        $this->sync_queue = $queue;
        if (count($this->sync_queue) >= 5) {
            $this->process_sync_queue();
        }
    }
    
    /**
     * Process sync queue
     */
    public function process_sync_queue() {
        // If the merchant disconnected, discard any queued work that was scheduled earlier.
        if (!$this->is_auto_sync_enabled()) {
            delete_transient('pickypal_sync_queue');
            $this->sync_queue = array();
            return;
        }

        if (empty($this->sync_queue)) {
            // Load from transient if queue is empty
            $this->sync_queue = get_transient('pickypal_sync_queue');
            if (!is_array($this->sync_queue)) {
                $this->sync_queue = array();
            }
        }
        
        if (empty($this->sync_queue)) {
            return;
        }
        
        // Process up to 10 products at a time
        $batch = array_slice($this->sync_queue, 0, 10);
        $this->sync_queue = array_slice($this->sync_queue, 10);
        
        // Save remaining queue
        if (!empty($this->sync_queue)) {
            set_transient('pickypal_sync_queue', $this->sync_queue, 300); // 5 min expiry
        } else {
            delete_transient('pickypal_sync_queue');
        }
        
        // Sync batch
        $products_data = array();
        foreach ($batch as $product_id) {
            try {
                $product = wc_get_product($product_id);
                if ($product && $product->get_status() === 'publish') {
                    /**
                     * Filter a single product payload before it is added to the sync batch.
                     *
                     * @param array      $product_data Formatted product data.
                     * @param WC_Product $product      Product object.
                     */
                    $formatted = $this->format_product_data($product);
                    $products_data[] = apply_filters(
                        'pickypal_product_payload',
                        $formatted,
                        $product
                    );
                }
            } catch (Exception $e) {
                pickypal_log(
                    'error',
                    'Error formatting product ' . $product_id . ': ' . $e->getMessage()
                );
            }
        }
        
        if (!empty($products_data)) {
            /**
             * Action fired before a batch of products is sent to PickyPal.
             *
             * @param array $products_data Array of formatted product payloads.
             */
            do_action('pickypal_before_products_batch_sync', $products_data);

            $this->send_products_batch($products_data);

            /**
             * Action fired after a batch of products has been sent to PickyPal.
             *
             * @param array $products_data Array of formatted product payloads.
             */
            do_action('pickypal_after_products_batch_sync', $products_data);
        }
        
        // Schedule next batch if queue not empty
        if (!empty($this->sync_queue)) {
            wp_schedule_single_event(time() + 2, 'pickypal_process_sync_queue');
        }
    }
    
    /**
     * Send product deletion to backend
     */
    private function send_product_deletion($product_id) {
        // After disconnect, terms are no longer accepted; do not send deletion webhooks.
        if (!$this->is_auto_sync_enabled()) {
            return;
        }

        $api_key = get_option('pickypal_api_key', '');
        $shop_domain = get_option('pickypal_shop_domain', '');
        
        if (empty($api_key)) {
            return;
        }
        
        $backend_url = pickypal_get_backend_url();
        $backend_url = preg_replace('#/api/woocommerce/products.*$#', '', $backend_url);
        
        if (empty($shop_domain)) {
            $shop_domain = pickypal_get_shop_host();
        }
        
        $endpoint = $backend_url . '/api/woocommerce/products/webhook';
        
        $payload = json_encode(array(
    'event'   => 'product.deleted',
    'domain'  => $shop_domain,
    'product' => array(
        'entity_id' => (int) $product_id,
        'id'        => (int) $product_id,
    ),
    // apiKey intentionally NOT included — sent as Bearer in Authorization header
));

wp_remote_post($endpoint, array(
    'headers' => pickypal_get_backend_headers(true),   // always authenticated
    'body'    => $payload,
    'timeout' => 10,
    'blocking' => false,
));
    }
    
    /**
     * Send products batch to backend
     */
    private function send_products_batch($products_data) {
        // After disconnect, terms are no longer accepted; do not send sync batches.
        if (!$this->is_auto_sync_enabled()) {
            return;
        }

        $api_key = get_option('pickypal_api_key', '');
        $shop_domain = get_option('pickypal_shop_domain', '');
        
        if (empty($api_key)) {
            return;
        }
        
        $backend_url = pickypal_get_backend_url();
        $backend_url = preg_replace('#/api/woocommerce/products.*$#', '', $backend_url);
        
        if (empty($shop_domain)) {
            $shop_domain = pickypal_get_shop_host();
        }
        
        $endpoint = $backend_url . '/api/woocommerce/products/sync';
        
        $payload = json_encode(array(
            'domain' => $shop_domain,
            'products' => $products_data
        ));
        
        $response = wp_remote_post(
            $endpoint,
            array(
                'headers' => pickypal_get_backend_headers(true),
                'body'    => $payload,
                'timeout' => 30,
            )
        );
        
        if (is_wp_error($response)) {
            pickypal_log('error', 'Batch sync failed - ' . $response->get_error_message());
            // Retry logic
            $this->retry_failed_sync($products_data);
        } else {
            $status_code = wp_remote_retrieve_response_code($response);
            if ($status_code >= 200 && $status_code < 300) {
                pickypal_log(
                    'info',
                    'Batch synced successfully (' . count($products_data) . ' products)'
                );
            } else {
                pickypal_log(
                    'warning',
                    'Batch sync failed with status ' . $status_code
                );
                $this->retry_failed_sync($products_data);
            }
        }
    }
    
    /**
     * Retry failed sync (with exponential backoff)
     */
    private function retry_failed_sync($products_data, $attempt = 1) {
        // If the merchant disconnected while retries were scheduled, stop retrying.
        if (!$this->is_auto_sync_enabled()) {
            return;
        }

        if ($attempt > 3) {
            pickypal_log('error', 'Max retry attempts reached for product sync');
            return;
        }
        
        // Schedule retry with exponential backoff
        $delay = pow(2, $attempt) * 60; // 2min, 4min, 8min
        wp_schedule_single_event(time() + $delay, 'pickypal_retry_sync', array($products_data, $attempt + 1));
    }
    
    /**
     * Sync all products to PickyPal backend (manual sync)
     *
     * @param int $batch_size Number of products per batch
     * @return array Result of sync operation
     */
    public function sync_all_products($batch_size = 100) {
        if (!pickypal_has_accepted_terms()) {
            pickypal_log('info', 'Full product sync skipped - terms not accepted');
            return array(
                'success' => false,
                'message' => __('Connect PickyPal before syncing products.', 'pickypal-connector'),
                'total_products' => 0,
                'synced' => 0,
                'errors' => 0,
            );
        }

        $api_key = get_option('pickypal_api_key', '');
        if (empty($api_key)) {
            pickypal_log('error', 'API key is empty!');
            return array(
                'success' => false,
                'message' => __('PickyPal API key not configured. Please connect under WooCommerce → PickyPal.', 'pickypal-connector'),
                'total_products' => 0,
                'synced' => 0,
                'errors' => 0,
            );
        }

        if (get_transient('pickypal_full_sync_in_progress')) {
            pickypal_log('info', 'Full product sync skipped - another full sync is already running');
            return array(
                'success' => false,
                'message' => __('A full product sync is already in progress.', 'pickypal-connector'),
                'total_products' => 0,
                'synced' => 0,
                'errors' => 0,
            );
        }

        set_transient('pickypal_full_sync_in_progress', '1', 15 * MINUTE_IN_SECONDS);

        try {
            $backend_url = pickypal_get_backend_url();

            $shop_domain = get_option('pickypal_shop_domain', '');
            if (empty($shop_domain)) {
                $shop_domain = pickypal_get_shop_host();
            }

            pickypal_log(
                'info',
                'Starting full product sync - Domain: ' . $shop_domain . ', Backend URL: ' . $backend_url
            );

            // Get all published products
            $args = array(
                'status' => 'publish',
                'limit' => $batch_size,
                'paginate' => true,
            );

            $page = 1;
            $total_synced = 0;
            $total_errors = 0;

            do {
                $args['page'] = $page;
                $products = wc_get_products($args);

                pickypal_log(
                    'info',
                    'Page ' . $page . ' - Found ' . count($products->products) . ' products, max pages: ' . $products->max_num_pages
                );

                if (empty($products->products)) {
                    pickypal_log('info', 'No products found on page ' . $page);
                    break;
                }

                $batch_data = array();
                foreach ($products->products as $product) {
                    try {
                        $formatted    = $this->format_product_data($product);
                        $batch_data[] = apply_filters(
                            'pickypal_product_payload',
                            $formatted,
                            $product
                        );
                    } catch (Exception $e) {
                        pickypal_log(
                            'error',
                            'Error formatting product ' . $product->get_id() . ': ' . $e->getMessage()
                        );
                        $total_errors++;
                    }
                }

                // Send batch to PickyPal backend
                if (!empty($batch_data)) {
                    pickypal_log(
                        'info',
                        'Sending batch ' . $page . ' with ' . count($batch_data) . ' products to backend'
                    );
                    $result = $this->send_products_to_backend($backend_url, $api_key, $shop_domain, $batch_data);
                    
                    if ($result['success']) {
                        $total_synced += count($batch_data);
                        pickypal_log(
                            'info',
                            'Batch ' . $page . ' synced successfully (' . $total_synced . ' total products synced)'
                        );
                    } else {
                        pickypal_log(
                            'warning',
                            'Batch ' . $page . ' sync failed: ' . $result['error']
                        );
                        $total_errors += count($batch_data);
                    }
                } else {
                    pickypal_log('info', 'No products to send in batch ' . $page);
                }

                $page++;
            } while ($page <= $products->max_num_pages);

            $total_products = $total_synced + $total_errors;

            $result = array(
                'success' => $total_errors === 0,
                'message' => sprintf(
                    /* translators: %d: number of products synced */
                    __('Synced %d products successfully', 'pickypal-connector'),
                    $total_synced
                ),
                'total_products' => $total_products,
                'synced' => $total_synced,
                'errors' => $total_errors
            );

            pickypal_log('info', 'Product sync completed - ' . wp_json_encode($result));

            if ($total_synced > 0) {
                $this->notify_sync_complete($backend_url, $api_key, $shop_domain, $total_synced, $total_products);
            }
            
            // Update last sync time
            update_option('pickypal_last_sync_time', current_time('mysql'));
            update_option('pickypal_last_sync_count', $total_synced);

            return $result;

        } catch (Exception $e) {
            pickypal_log('error', 'Product sync failed with exception - ' . $e->getMessage());
            pickypal_log('error', 'Stack trace - ' . $e->getTraceAsString());
            throw $e;
        } finally {
            delete_transient('pickypal_full_sync_in_progress');
        }
    }

    /**
     * Send products to PickyPal backend
     *
     * @param string $backend_url Backend URL
     * @param string $api_key API key
     * @param string $domain Shop domain
     * @param array $products_data Products data
     * @return array Result
     */
    private function send_products_to_backend($backend_url, $api_key, $domain, $products_data) {
        try {
            // Remove any trailing path from backend URL
            $backend_url = rtrim($backend_url, '/');
            // Remove /api/woocommerce/products if it exists
            $backend_url = preg_replace('#/api/woocommerce/products.*$#', '', $backend_url);
            
            $endpoint = $backend_url . '/api/woocommerce/products/sync';

            $payload = json_encode(array(
                'domain' => $domain,
                'products' => $products_data
            ));

            $response = wp_remote_post(
                $endpoint,
                array(
                    'headers' => pickypal_get_backend_headers(true),
                    'body'    => $payload,
                    'timeout' => 60,
                )
            );

            if (is_wp_error($response)) {
                return array(
                    'success' => false,
                    'error' => $response->get_error_message()
                );
            }

            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);

            pickypal_log(
                'info',
                "Response status {$status_code}: {$body}"
            );

            if ($status_code >= 200 && $status_code < 300) {
                $response_data = json_decode($body, true);
                return array(
                    'success' => true,
                    'data' => $response_data
                );
            } else {
                return array(
                    'success' => false,
                    'error' => "HTTP {$status_code}: {$body}"
                );
            }

        } catch (Exception $e) {
            pickypal_log('error', 'API request failed - ' . $e->getMessage());
            return array(
                'success' => false,
                'error' => $e->getMessage()
            );
        }
    }

    /**
     * Notify backend that the full product sync finished (triggers prompt generation once).
     */
    private function notify_sync_complete($backend_url, $api_key, $domain, $total_synced, $total_products) {
        if (!pickypal_has_accepted_terms()) {
            pickypal_log('info', 'Skipping sync-complete notify - terms not accepted');
            return;
        }

        try {
            $backend_url = rtrim($backend_url, '/');
            $backend_url = preg_replace('#/api/woocommerce/products.*$#', '', $backend_url);
            $endpoint = $backend_url . '/api/woocommerce/products/sync-complete';

            $payload = wp_json_encode(array(
                'domain' => $domain,
                'totalSynced' => (int) $total_synced,
                'totalProducts' => (int) $total_products,
                'shop' => function_exists('pickypal_get_shop_profile_payload')
                    ? pickypal_get_shop_profile_payload()
                    : array(),
            ));

            $response = wp_remote_post(
                $endpoint,
                array(
                    'headers' => pickypal_get_backend_headers(true),
                    'body'    => $payload,
                    'timeout' => 30,
                )
            );

            if (is_wp_error($response)) {
                pickypal_log('warning', 'Sync-complete notify failed - ' . $response->get_error_message());
                return;
            }

            $status_code = wp_remote_retrieve_response_code($response);
            $body = wp_remote_retrieve_body($response);
            pickypal_log('info', 'Sync-complete notify - Status: ' . $status_code . ', Body: ' . $body);
        } catch (Exception $e) {
            pickypal_log('warning', 'Sync-complete notify error - ' . $e->getMessage());
        }
    }

    /**
     * Format product data for API
     *
     * @param WC_Product $product WooCommerce product
     * @return array Formatted product data
     */
    private function format_product_data($product) {
        $product_id = $product->get_id();
        
        // Get product images
        $image_ids = $product->get_gallery_image_ids();
        $media_gallery = array();
        
        // Add featured image
        $featured_image_id = $product->get_image_id();
        if ($featured_image_id) {
            $image_url = wp_get_attachment_image_url($featured_image_id, 'full');
            $media_gallery[] = array(
                'id' => $featured_image_id,
                'file' => basename(get_attached_file($featured_image_id)),
                'url' => $image_url,
                'label' => get_post_meta($featured_image_id, '_wp_attachment_image_alt', true) ?: $product->get_name(),
                'position' => 0,
                'media_type' => 'image'
            );
        }
        
        // Add gallery images
        foreach ($image_ids as $index => $image_id) {
            $image_url = wp_get_attachment_image_url($image_id, 'full');
            $media_gallery[] = array(
                'id' => $image_id,
                'file' => basename(get_attached_file($image_id)),
                'url' => $image_url,
                'label' => get_post_meta($image_id, '_wp_attachment_image_alt', true) ?: $product->get_name(),
                'position' => $index + 1,
                'media_type' => 'image'
            );
        }

        // Get product categories
        $category_ids = $product->get_category_ids();
        $categories = array();
        foreach ($category_ids as $cat_id) {
            $term = get_term($cat_id, 'product_cat');
            if ($term && !is_wp_error($term)) {
                $categories[] = array(
                    'id' => $cat_id,
                    'name' => $term->name,
                    'slug' => $term->slug
                );
            }
        }

        // Get product tags
        $tag_ids = $product->get_tag_ids();
        $tags = array();
        foreach ($tag_ids as $tag_id) {
            $term = get_term($tag_id, 'product_tag');
            if ($term && !is_wp_error($term)) {
                $tags[] = $term->name;
            }
        }

        // Get product attributes
        $attributes = array();
        $product_attributes = $product->get_attributes();
        foreach ($product_attributes as $attribute_name => $attribute) {
            if ($attribute->is_taxonomy()) {
                $terms = wc_get_product_terms($product_id, $attribute_name, array('fields' => 'all'));
                $attribute_values = array();
                foreach ($terms as $term) {
                    $attribute_values[] = $term->name;
                }
                $attributes[] = array(
                    'attribute_code' => $attribute_name,
                    'value' => implode(', ', $attribute_values)
                );
            } else {
                $attribute_values = $attribute->get_options();
                $attributes[] = array(
                    'attribute_code' => $attribute_name,
                    'value' => implode(', ', $attribute_values)
                );
            }
        }

        // Get variants (for variable products)
        $variants = array();
        if ($product->is_type('variable')) {
            $variation_ids = $product->get_children();
            foreach ($variation_ids as $variation_id) {
                $variation = wc_get_product($variation_id);
                if ($variation) {
                    $variants[] = array(
                        'id' => $variation_id,
                        'sku' => $variation->get_sku(),
                        'name' => $variation->get_name(),
                        'price' => (float) $variation->get_price(),
                        'regular_price' => (float) $variation->get_regular_price(),
                        'sale_price' => $variation->get_sale_price() ? (float) $variation->get_sale_price() : null,
                        'stock_quantity' => $variation->get_stock_quantity(),
                        'stock_status' => $variation->get_stock_status(),
                        'manage_stock' => $variation->get_manage_stock(),
                        'weight' => $variation->get_weight() ? (float) $variation->get_weight() : null,
                        'attributes' => $variation->get_variation_attributes()
                    );
                }
            }
        }

        // Build product data
        $data = array(
            'entity_id' => $product_id,
            'sku' => $product->get_sku(),
            'name' => $product->get_name(),
            'description' => $product->get_description(),
            'short_description' => $product->get_short_description(),
            'price' => (float) $product->get_price(),
            'regular_price' => (float) $product->get_regular_price(),
            'sale_price' => $product->get_sale_price() ? (float) $product->get_sale_price() : null,
            'url_key' => $product->get_slug(),
            'type_id' => $product->get_type(),
            'status' => $product->get_status() === 'publish' ? 1 : 0,
            'visibility' => $product->get_catalog_visibility() === 'visible' ? 4 : 1,
            'created_at' => $product->get_date_created()->date('Y-m-d H:i:s'),
            'updated_at' => $product->get_date_modified()->date('Y-m-d H:i:s'),
            'stock_quantity' => $product->get_stock_quantity(),
            'stock_status' => $product->get_stock_status(),
            'manage_stock' => $product->get_manage_stock(),
            'weight' => $product->get_weight() ? (float) $product->get_weight() : null,
            'categories' => $categories,
            'tags' => $tags,
            'custom_attributes' => $attributes,
            'media_gallery_entries' => $media_gallery,
            'variants' => $variants
        );

        // Add extension attributes
        $data['extension_attributes'] = array(
            'stock_item' => array(
                'qty' => (float) ($product->get_stock_quantity() ?: 0),
                'is_in_stock' => $product->is_in_stock(),
                'stock_status' => $product->is_in_stock() ? 'in_stock' : 'out_of_stock',
            )
        );

        return $data;
    }
}
