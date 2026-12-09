<?php
/**
 * PickyPal Admin Settings
 *
 * @package Pickypal_Connector
 */

if (!defined('ABSPATH')) {
    exit;
}

class Pickypal_Admin {
    /**
     * Constructor
     */
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('admin_notices', array($this, 'show_activation_notice'));
        // WooCommerce has no core store-phone setting — add one under Store Address so it can sync.
        add_filter('woocommerce_general_settings', array($this, 'add_store_phone_setting'));
    }

    /**
     * Insert Store Phone into WooCommerce → Settings → General → Store Address.
     * Core Woo does not provide this field; without it phone never reaches ShopifyShop.
     *
     * @param array $settings
     * @return array
     */
    public function add_store_phone_setting($settings) {
        if (!is_array($settings)) {
            return $settings;
        }

        $out = array();
        foreach ($settings as $setting) {
            $out[] = $setting;
            if (is_array($setting) && isset($setting['id']) && $setting['id'] === 'woocommerce_store_postcode') {
                $out[] = array(
                    'title'    => __('Phone Number', 'pickypal-connector'),
                    'desc'     => __('Store phone number synced to PickyPal.', 'pickypal-connector'),
                    'id'       => 'woocommerce_store_phone',
                    'default'  => '',
                    'type'     => 'text',
                    'desc_tip' => true,
                    'css'      => 'min-width:300px;',
                    'autoload' => false,
                );
            }
        }

        return $out;
    }

    /**
     * Show activation notice
     */
    public function show_activation_notice() {
        if (get_transient('pickypal_activation_notice')) {
            delete_transient('pickypal_activation_notice');
            ?>
            <div class="notice notice-info is-dismissible">
                <p>
                    <strong><?php esc_html_e('PickyPal Connector activated!', 'pickypal-connector'); ?></strong>
                    <?php esc_html_e('Go to', 'pickypal-connector'); ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=pickypal-settings')); ?>">
                        <?php esc_html_e('WooCommerce → PickyPal', 'pickypal-connector'); ?>
                    </a>
                    <?php esc_html_e('to accept the Terms and Conditions and connect your store.', 'pickypal-connector'); ?>
                </p>
            </div>
            <?php
        }
    }

    /**
     * Add admin menu
     */
    public function add_admin_menu() {
        add_submenu_page(
            'woocommerce',
            __('PickyPal Settings', 'pickypal-connector'),
            __('PickyPal', 'pickypal-connector'),
            'manage_woocommerce',
            'pickypal-settings',
            array($this, 'render_settings_page')
        );
    }

    /**
     * Enqueue admin scripts
     */
    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'woocommerce_page_pickypal-settings') {
            return;
        }

        wp_enqueue_style(
            'pickypal-admin',
            PICKYPAL_PLUGIN_URL . 'assets/css/pickypal-admin.css',
            array(),
            PICKYPAL_VERSION
        );

        wp_enqueue_script('jquery');

        wp_enqueue_script(
            'pickypal-admin',
            PICKYPAL_PLUGIN_URL . 'assets/js/pickypal-admin.js',
            array('jquery'),
            PICKYPAL_VERSION,
            true
        );

        $nonce            = wp_create_nonce('pickypal_connect_store');
        $disconnect_nonce = wp_create_nonce('pickypal_disconnect_store');

        wp_localize_script('pickypal-admin', 'pickypalAdmin', array(
            'nonce'                => $nonce,
            'disconnectNonce'      => $disconnect_nonce,
            'adminEmail'           => get_option('admin_email'),
            'connecting'           => __('Connecting…', 'pickypal-connector'),
            'agreeConnect'         => __('I agree — Connect store', 'pickypal-connector'),
            'errorGeneric'         => __('Something went wrong. Please try again.', 'pickypal-connector'),
            'disconnectConfirmBtn' => __('Yes, disconnect', 'pickypal-connector'),
            'disconnecting'        => __('Disconnecting…', 'pickypal-connector'),
        ));
    }

    /**
     * Authenticated request headers for PickyPal backend.
     */
    private function get_auth_headers() {
        return pickypal_get_backend_headers(true);
    }

    /**
     * @return array{success:bool,message:string,status_code:int}
     */
    private function parse_backend_response($response, $endpoint) {
        if (is_wp_error($response)) {
            $message = $response->get_error_message();
            pickypal_log('error', 'Backend request failed - ' . $endpoint . ' - ' . $message);
            return array(
                'success' => false,
                'message' => $message,
                'status_code' => 0,
            );
        }

        $status_code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($status_code >= 200 && $status_code < 300) {
            return array(
                'success' => true,
                'message' => $body,
                'status_code' => $status_code,
            );
        }

        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $message = $decoded['message'] ?? $decoded['error'] ?? $body;
            if (strlen($message) > 200) {
                $message = substr($message, 0, 200) . '...';
            }
        } else {
            $message = pickypal_humanize_backend_error($status_code, $body);
        }

        pickypal_log(
            'error',
            'Backend request error - ' . $endpoint . ' - HTTP ' . $status_code . ' - ' . $message
        );

        return array(
            'success' => false,
            'message' => 'HTTP ' . $status_code . ': ' . $message,
            'status_code' => $status_code,
        );
    }

    /**
     * Fetch terms acceptance status from backend, cached for 24 hours.
     *
     * The result is stored in a transient so the backend is not called on
     * every admin page load. The transient is cleared on disconnect.
     */
    public function get_terms_status() {
        $api_key = get_option('pickypal_api_key', '');
        if (empty($api_key)) {
            return false;
        }

        $cached = get_transient('pickypal_terms_status');
        if ($cached !== false) {
            return (bool) $cached;
        }

        $endpoint = pickypal_get_api_base_url() . '/api/woocommerce/terms';
        $response = wp_remote_get($endpoint, array(
            'headers' => $this->get_auth_headers(),
            'timeout' => 30,
        ));

        if (is_wp_error($response)) {
            pickypal_log('warning', 'Terms status check failed - ' . $response->get_error_message());
            return false;
        }

        $status_code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($status_code >= 200 && $status_code < 300 && is_array($body)) {
            $result = !empty($body['termsAndConditionsAccepted']);
            set_transient('pickypal_terms_status', $result ? '1' : '0', DAY_IN_SECONDS);
            return $result;
        }

        return false;
    }

    /**
     * Accept PickyPal terms and conditions for this WooCommerce store.
     *
     * @return array{success:bool,message:string}
     */
    private function accept_terms() {
        $api_key = get_option('pickypal_api_key', '');
        if (empty($api_key)) {
            pickypal_log('warning', 'Terms acceptance skipped - API key not configured');
            return array(
                'success' => false,
                'message' => __('API key could not be created. Please try connecting again.', 'pickypal-connector'),
            );
        }

        $endpoint = pickypal_get_api_base_url() . '/api/woocommerce/terms/accept';
        $response = wp_remote_post($endpoint, array(
            'headers' => $this->get_auth_headers(),
            'body' => '{}',
            'timeout' => 30,
        ));

        $result = $this->parse_backend_response($response, $endpoint);
        if ($result['success']) {
            pickypal_log('info', 'Terms acceptance response - HTTP ' . $result['status_code']);
        }

        return array(
            'success' => $result['success'],
            'message' => $result['success'] ? '' : $result['message'],
        );
    }

    /**
     * Register store with PickyPal backend.
     *
     * @return array{success:bool,message:string}
     */
    public function register_store() {
        $api_key = get_option('pickypal_api_key', '');
        $shop_domain = get_option('pickypal_shop_domain', '');

        // Generate API key only when merchant opts in (Connect), never on activation.
        if (empty($api_key)) {
            $api_key = 'woocommerce_' . wp_generate_password(32, false);
            update_option('pickypal_api_key', $api_key);
        }

        $endpoint = pickypal_get_api_base_url() . '/api/woocommerce/products/register';

        if (empty($shop_domain)) {
            $shop_domain = pickypal_get_shop_host();
        }

        $store_name = get_bloginfo('name');
        $admin_email = get_option('admin_email');
        $profile = function_exists('pickypal_get_shop_profile_payload')
            ? pickypal_get_shop_profile_payload()
            : array();

        $payload = wp_json_encode(array_merge(
            $profile,
            array(
                'domain'     => $shop_domain,
                'storeName'  => $store_name,
                'adminEmail' => $admin_email,
                'apiKey'     => $api_key,
            )
        ));

        pickypal_log('info', 'Attempting to register store - Endpoint: ' . $endpoint);

        $response = wp_remote_post($endpoint, array(
            'headers' => pickypal_get_backend_headers(false),
            'body' => $payload,
            'timeout' => 30,
        ));

        $result = $this->parse_backend_response($response, $endpoint);
        if ($result['success']) {
            pickypal_log('info', 'Store registered successfully');
        }

        return array(
            'success' => $result['success'],
            'message' => $result['success'] ? '' : $result['message'],
        );
    }

    /**
     * Run initial product sync after terms acceptance (register, sync, embeddings, prompt).
     *
     * @return array{success:bool,synced:int,message:string}
     */
    private function run_onboarding_sync() {
        if (!class_exists('Pickypal_Product_Sync')) {
            require_once PICKYPAL_PLUGIN_DIR . 'includes/class-pickypal-product-sync.php';
        }

        $initial_sync_done = get_option('pickypal_initial_sync_done', 'no');
        if ($initial_sync_done === 'yes') {
            pickypal_log('info', 'Onboarding sync skipped - initial sync already completed');
            return array(
                'success' => true,
                'synced' => (int) get_option('pickypal_last_sync_count', 0),
                'message' => __('Products were already synced for this store.', 'pickypal-connector'),
            );
        }

        wp_clear_scheduled_hook('pickypal_initial_full_sync');

        $product_sync = new Pickypal_Product_Sync();
        $sync_result = $product_sync->sync_all_products(50);
        update_option('pickypal_initial_sync_done', 'yes');

        return array(
            'success' => !empty($sync_result['success']),
            'synced' => (int) ($sync_result['synced'] ?? 0),
            'message' => $sync_result['message'] ?? '',
        );
    }

    /**
     * Full onboarding: register store, accept terms, run initial sync.
     *
     * @return array{success:bool,message:string,synced?:int}
     */
    public function connect_store() {
        $backend_url = pickypal_get_backend_url();
        $register_result = $this->register_store();

        if (!$register_result['success']) {
            return array(
                'success' => false,
                'message' => sprintf(
                    /* translators: 1: error message, 2: backend URL */
                    __('Could not connect to PickyPal: %1$s (Backend URL: %2$s)', 'pickypal-connector'),
                    $register_result['message'],
                    $backend_url
                ),
            );
        }

        $accept_result = $this->accept_terms();
        if (!$accept_result['success']) {
            return array(
                'success' => false,
                'message' => sprintf(
                    /* translators: 1: error message, 2: backend URL */
                    __('Could not accept terms: %1$s (Backend URL: %2$s)', 'pickypal-connector'),
                    $accept_result['message'],
                    $backend_url
                ),
            );
        }

        update_option('pickypal_terms_accepted', 'yes');
        update_option('pickypal_enabled', 'yes');
        update_option('pickypal_connected', 'yes');
        update_option('pickypal_connected_email', get_option('admin_email'));
        if (function_exists('pickypal_clear_purge_token')) {
            pickypal_clear_purge_token();
        }

        try {
            $sync_result = $this->run_onboarding_sync();
            pickypal_log(
                'info',
                'Onboarding sync after terms acceptance - ' . wp_json_encode($sync_result)
            );

            return array(
                'success' => true,
                'synced' => $sync_result['synced'],
                'message' => sprintf(
                    /* translators: %d: number of products synced */
                    __('%d products synced. AI embeddings and your store prompt are being generated.', 'pickypal-connector'),
                    $sync_result['synced']
                ),
            );
        } catch (Exception $e) {
            pickypal_log('error', 'Onboarding sync failed - ' . $e->getMessage());
            return array(
                'success' => true,
                'message' => __('Terms accepted, but the initial product sync failed. Please check the error log for details.', 'pickypal-connector'),
            );
        }
    }

    /**
     * Disconnect store from PickyPal backend and reset local connection state.
     *
     * @return array{success:bool,message:string}
     */
    public function disconnect_store() {
        $disconnect_result = pickypal_disconnect_from_backend();

        if (!$disconnect_result['success']) {
            return $disconnect_result;
        }

        pickypal_reset_local_connection_state();
        update_option('pickypal_connected', 'no');
        update_option('pickypal_connected_email', '');

        wp_clear_scheduled_hook('pickypal_process_sync_queue');
        wp_clear_scheduled_hook('pickypal_retry_sync');
        wp_clear_scheduled_hook('pickypal_initial_full_sync');
        delete_transient('pickypal_sync_queue');
        delete_transient('pickypal_terms_status');

        pickypal_log('info', 'Store disconnected by merchant');

        return array(
            'success' => true,
            'message' => __('Store disconnected. Chatbot and dashboard access are paused. Your catalog and settings are kept for when you reconnect.', 'pickypal-connector'),
        );
    }

    /**
     * Save Display Settings form (called before any HTML output).
     */
    private function handle_display_settings_save() {
        if (!isset($_POST['pickypal_save_display_settings'])) {
            return;
        }
        if (!check_admin_referer('pickypal_display_settings', 'pickypal_display_nonce')) {
            return;
        }
        if (!current_user_can('manage_woocommerce')) {
            return;
        }
        $show = !empty($_POST['pickypal_show_powered_by']) ? 'yes' : 'no';
        update_option('pickypal_show_powered_by', $show);
        add_settings_error(
            'pickypal_display_settings',
            'saved',
            __('Display settings saved.', 'pickypal-connector'),
            'updated'
        );
    }

    /**
     * Render settings page
     */
    public function render_settings_page() {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'pickypal-connector'));
        }

        // Process any Display Settings form submission before output
        $this->handle_display_settings_save();

        // Connection state from local opt-in only. Never phone home before Connect.
        $is_connected = get_option('pickypal_terms_accepted', 'no') === 'yes';

        // Optional remote re-check only after the merchant has already consented.
        if ($is_connected && $this->get_terms_status()) {
            update_option('pickypal_terms_accepted', 'yes');
        }

        $connected_email = get_option('pickypal_connected_email', '');
        $shop_domain     = get_option('pickypal_shop_domain', '');
        $last_sync_time  = get_option('pickypal_last_sync_time', '');
        $last_sync_count = get_option('pickypal_last_sync_count', 0);
        $admin_email     = get_option('admin_email');

        if (empty($shop_domain)) {
            $shop_domain = pickypal_get_shop_host();
        }
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

            <?php settings_errors('pickypal_display_settings'); ?>

            <?php $this->render_ai_disclosure(); ?>

            <?php $this->render_connection_panel($is_connected, $connected_email, $admin_email, $shop_domain); ?>

            <?php if ($is_connected): ?>
                <?php $this->render_sync_status($last_sync_time, $last_sync_count); ?>
                <?php $this->render_display_settings(); ?>
            <?php endif; ?>
        </div>

        <?php $this->render_consent_modal($admin_email); ?>
        <?php $this->render_disconnect_modal(); ?>
        <?php
    }


    private function render_ai_disclosure() {
        ?>
        <div
            class="pickypal-ai-disclosure"
            style="
                background:#fff;
                border:1px solid #e0e0e0;
                border-left:4px solid #dba617;
                border-radius:6px;
                padding:20px 24px;
                margin:16px 0 0;
                max-width:620px;
                box-shadow:0 1px 3px rgba(0,0,0,.06);
            "
        >
            <div style="display:flex; align-items:flex-start; gap:10px; margin-bottom:12px;">
                <span
                    class="dashicons dashicons-info-outline"
                    style="font-size:20px; width:20px; height:20px; color:#dba617; margin-top:1px;"
                    aria-hidden="true"
                ></span>
                <h2 style="margin:0; font-size:15px; font-weight:600; color:#1d2327; line-height:1.4;">
                    <?php esc_html_e('About AI Store Interactions', 'pickypal-connector'); ?>
                </h2>
            </div>

            <p style="margin:0 0 16px; font-size:13px; color:#444; line-height:1.65;">
                <?php esc_html_e('PickyPal uses AI to answer customer questions and recommend products on your storefront.', 'pickypal-connector'); ?>
            </p>

            <p style="margin:0 0 8px; font-size:13px; font-weight:600; color:#1d2327;">
                <?php esc_html_e('Please note:', 'pickypal-connector'); ?>
            </p>

            <ul style="
                margin:0 0 16px;
                padding:14px 18px 14px 32px;
                background:#fafafa;
                border:1px solid #eee;
                border-radius:4px;
                list-style:disc;
                font-size:13px;
                color:#444;
                line-height:1.75;
            ">
                <li style="margin-bottom:6px;">
                    <?php esc_html_e('While we do our best to ensure accuracy, AI can make mistakes.', 'pickypal-connector'); ?>
                </li>
                <li style="margin-bottom:6px;">
                    <?php esc_html_e('PickyPal answers questions using your product information and, if provided, your FAQ content.', 'pickypal-connector'); ?>
                </li>
                <li style="margin-bottom:6px;">
                    <?php esc_html_e('The quality of AI responses largely depends on the quality of your product information. Complete, accurate, and detailed product descriptions and FAQs help PickyPal provide better answers and recommendations.', 'pickypal-connector'); ?>
                </li>
                <li style="margin-bottom:6px;">
                    <?php esc_html_e('AI should complement, not replace, human judgment. It is not a substitute for professional or medical advice where applicable.', 'pickypal-connector'); ?>
                </li>
                <li style="margin-bottom:0;">
                    <?php esc_html_e('You can review customer conversations at any time from your PickyPal dashboard.', 'pickypal-connector'); ?>
                </li>
            </ul>

            <p style="margin:0; font-size:12px; color:#555; line-height:1.65;">
                <?php
                printf(
                    /* translators: 1: opening <a> tag for Terms, 2: closing </a>, 3: opening <a> tag for Privacy, 4: closing </a> */
                    esc_html__('By enabling PickyPal, you acknowledge these limitations and agree to our %1$sTerms of Service%2$s and %3$sPrivacy Policy%4$s.', 'pickypal-connector'),
                    '<a href="https://www.pickypal.co/termsofuse" target="_blank" rel="noopener noreferrer">',
                    '</a>',
                    '<a href="https://www.pickypal.co/privacypolicy" target="_blank" rel="noopener noreferrer">',
                    '</a>'
                );
                ?>
            </p>
        </div>
        <?php
    }

    private function render_connection_panel($is_connected, $connected_email, $admin_email, $shop_domain) {
        ?>
        <div style="
            border: 1px solid #ddd;
            border-radius: 6px;
            padding: 24px 28px;
            max-width: 620px;
            margin-top: 16px;
            background: #fff;
            box-shadow: 0 1px 3px rgba(0,0,0,.06);
        ">
            <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:16px;">
                <h2 style="margin:0; font-size:16px;">
                    <?php esc_html_e('PickyPal AI Store Advisor', 'pickypal-connector'); ?>
                </h2>
                <?php if ($is_connected): ?>
                    <span style="
                        display:inline-flex; align-items:center; gap:5px;
                        color:#3a7d44; font-weight:600; font-size:13px;
                    ">
                        <span class="dashicons dashicons-yes-alt" style="font-size:16px;width:16px;height:16px;"></span>
                        <?php esc_html_e('Connected', 'pickypal-connector'); ?>
                    </span>
                <?php else: ?>
                    <span style="color:#888; font-size:13px;">
                        <?php esc_html_e('Not connected', 'pickypal-connector'); ?>
                    </span>
                <?php endif; ?>
            </div>

            <?php if ($is_connected): ?>
                <?php if ($connected_email): ?>
                    <p style="margin:0 0 18px; color:#555; font-size:13px;">
                        <?php esc_html_e('Connected as:', 'pickypal-connector'); ?>
                        <strong><?php echo esc_html($connected_email); ?></strong>
                    </p>
                <?php endif; ?>
                <div style="display:flex; gap:10px; align-items:center; flex-wrap:wrap;">
                    <a
                        href="<?php echo esc_url(pickypal_get_manage_account_url()); ?>"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="button button-secondary"
                    >
                        <?php esc_html_e('Manage account', 'pickypal-connector'); ?>
                        <span class="dashicons dashicons-external" style="font-size:14px;width:14px;height:14px;margin-top:3px;margin-left:2px;"></span>
                    </a>
                    <button id="pickypal-disconnect" class="button" style="color:#b32d2e; border-color:#b32d2e;">
                        <?php esc_html_e('Disconnect', 'pickypal-connector'); ?>
                    </button>
                </div>

            <?php else: ?>
                <p style="margin:0 0 14px; color:#555; font-size:13px; line-height:1.6;">
                    <?php esc_html_e('Connecting will send your store catalog, shop profile, and live order details (including customer contact info from those orders) to PickyPal\'s servers. By connecting, you agree to PickyPal\'s Terms of Service and Privacy Policy.', 'pickypal-connector'); ?>
                </p>
                <p style="margin:0 0 18px; font-size:13px; color:#555;">
                    <?php
                    printf(
                        /* translators: 1: opening <a> tag, 2: closing </a> tag, 3: opening <a> tag, 4: closing </a> tag */
                        esc_html__('Read our %1$sTerms of Service%2$s and %3$sPrivacy Policy%4$s before connecting.', 'pickypal-connector'),
                        '<a href="https://www.pickypal.co/termsofuse" target="_blank" rel="noopener noreferrer">',
                        '</a>',
                        '<a href="https://www.pickypal.co/privacypolicy" target="_blank" rel="noopener noreferrer">',
                        '</a>'
                    );
                    ?>
                </p>
                <button id="pickypal-open-modal" class="button button-primary">
                    <?php esc_html_e('Connect PickyPal', 'pickypal-connector'); ?>
                </button>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_sync_status($last_sync_time, $last_sync_count) {
        ?>
        <div style="max-width:620px; margin-top:20px;">
            <h2 style="font-size:14px; text-transform:uppercase; letter-spacing:.5px; color:#888; margin-bottom:10px;">
                <?php esc_html_e('Sync Status', 'pickypal-connector'); ?>
            </h2>
            <?php if ($last_sync_time): ?>
                <div class="notice notice-info inline" style="margin:0 0 10px;">
                    <p>
                        <strong><?php esc_html_e('Last Sync:', 'pickypal-connector'); ?></strong>
                        <?php echo esc_html($last_sync_time); ?>
                        <?php if ($last_sync_count > 0): ?>
                            &nbsp;|&nbsp;
                            <strong><?php esc_html_e('Products Synced:', 'pickypal-connector'); ?></strong>
                            <?php echo esc_html($last_sync_count); ?>
                        <?php endif; ?>
                    </p>
                </div>
            <?php endif; ?>
            <p class="description">
                <span class="dashicons dashicons-yes-alt" style="color:#46b450; font-size:15px; width:15px; height:15px; vertical-align:middle;"></span>
                <?php esc_html_e('Automatic sync is active. Products sync when created or updated. AI embeddings are generated in the background.', 'pickypal-connector'); ?>
            </p>
        </div>
        <?php
    }

    private function render_display_settings() {
        $show_powered_by = get_option('pickypal_show_powered_by', 'no') === 'yes';
        ?>
        <div style="
            border:1px solid #ddd;
            border-radius:6px;
            padding:20px 28px;
            max-width:620px;
            margin-top:20px;
            background:#fff;
            box-shadow:0 1px 3px rgba(0,0,0,.06);
        ">
            <h2 style="font-size:14px; text-transform:uppercase; letter-spacing:.5px; color:#888; margin:0 0 14px;">
                <?php esc_html_e('Display Settings', 'pickypal-connector'); ?>
            </h2>
            <form method="post" action="">
                <?php wp_nonce_field('pickypal_display_settings', 'pickypal_display_nonce'); ?>
                <input type="hidden" name="pickypal_save_display_settings" value="1" />
                <label style="display:flex; align-items:center; gap:8px; font-size:13px; color:#1d2327; cursor:pointer;">
                    <input
                        type="checkbox"
                        name="pickypal_show_powered_by"
                        value="yes"
                        <?php checked($show_powered_by, true); ?>
                    />
                    <?php esc_html_e('Show "Powered by PickyPal" on the storefront widget', 'pickypal-connector'); ?>
                </label>
                <p class="description" style="margin:8px 0 14px 22px; font-size:12px; color:#666;">
                    <?php esc_html_e('When enabled, a small "Powered by PickyPal" link appears at the bottom of the chatbot. Disabled by default.', 'pickypal-connector'); ?>
                </p>
                <?php submit_button(__('Save display settings', 'pickypal-connector'), 'secondary', 'submit', false); ?>
            </form>
        </div>
        <?php
    }

    private function render_consent_modal($admin_email) {
        ?>
        <div id="pickypal-consent-modal" style="display:none; position:fixed; inset:0; z-index:100000;">
            <!-- Overlay -->
            <div
                id="pickypal-modal-overlay"
                style="position:absolute; inset:0; background:rgba(0,0,0,.55);"
            ></div>

            <!-- Modal box -->
            <div
                id="pickypal-consent-modal-box"
                role="dialog"
                aria-modal="true"
                aria-labelledby="pickypal-consent-modal-title"
                style="
                    position:absolute;
                    top:50%; left:50%;
                    transform:translate(-50%,-50%);
                    background:#fff;
                    border-radius:8px;
                    padding:32px 36px;
                    width:100%;
                    max-width:500px;
                    box-shadow:0 8px 32px rgba(0,0,0,.18);
                "
            >
                <h2 id="pickypal-consent-modal-title" style="margin:0 0 12px; font-size:18px;">
                    <?php esc_html_e('Connect your store to PickyPal', 'pickypal-connector'); ?>
                </h2>
                <p style="margin:0 0 14px; color:#555; font-size:13px; line-height:1.6;">
                    <?php esc_html_e('To recommend products and answer customer questions, PickyPal will securely import the following information from your store:', 'pickypal-connector'); ?>
                </p>
                <ul style="
                    margin:0 0 18px 0;
                    padding:14px 18px;
                    background:#f8f8f8;
                    border:1px solid #e5e5e5;
                    border-radius:4px;
                    list-style:disc;
                    list-style-position:inside;
                    font-size:13px;
                    color:#444;
                    line-height:1.9;
                ">
                    <li><?php esc_html_e('Product names, descriptions, prices, and images', 'pickypal-connector'); ?></li>
                    <li><?php esc_html_e('Store currency, locale, timezone, languages, and money format', 'pickypal-connector'); ?></li>
                    <li><?php esc_html_e('Shop profile details (store name, address, and shop owner display name)', 'pickypal-connector'); ?></li>
                    <li><?php esc_html_e('Store phone if set; otherwise the first administrator\'s WooCommerce billing phone may be used', 'pickypal-connector'); ?></li>
                    <li><?php esc_html_e('New and updated orders, including status, totals, line items, and refunds', 'pickypal-connector'); ?></li>
                    <li><?php esc_html_e('Customer name, email, phone, and billing/shipping addresses from those orders', 'pickypal-connector'); ?></li>
                    <li>
                        <?php
                        printf(
                            /* translators: %s: admin email address */
                            esc_html__('Your administrator email address (%s) to create and manage your PickyPal account', 'pickypal-connector'),
                            '<strong>' . esc_html($admin_email) . '</strong>'
                        );
                        ?>
                    </li>
                </ul>
                <p style="margin:0 0 24px; color:#666; font-size:13px; line-height:1.6;">
                    <?php
                    printf(
                        /* translators: 1: opening <a> tag, 2: closing </a> tag */
                        esc_html__('For more information about how your data is handled, please refer to our %1$sPrivacy Policy%2$s.', 'pickypal-connector'),
                        '<a href="https://www.pickypal.co/privacypolicy" target="_blank" rel="noopener noreferrer">',
                        '</a>'
                    );
                    ?>
                </p>

                <!-- Error message (hidden by default) -->
                <div
                    id="pickypal-modal-error"
                    style="
                        display:none;
                        margin-bottom:16px;
                        padding:10px 14px;
                        background:#fdf0ef;
                        border:1px solid #f5c6c6;
                        border-radius:4px;
                        color:#b32d2e;
                        font-size:13px;
                    "
                ></div>

                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <button id="pickypal-modal-cancel" class="button button-secondary">
                        <?php esc_html_e('Cancel', 'pickypal-connector'); ?>
                    </button>
                    <button id="pickypal-modal-confirm" class="button button-primary">
                        <?php esc_html_e('I agree — Connect store', 'pickypal-connector'); ?>
                    </button>
                </div>
            </div>
        </div>
        <?php
    }

    private function render_disconnect_modal() {
        ?>
        <div id="pickypal-disconnect-modal" style="display:none; position:fixed; inset:0; z-index:100000;">
            <!-- Overlay -->
            <div
                id="pickypal-disconnect-modal-overlay"
                style="position:absolute; inset:0; background:rgba(0,0,0,.55);"
            ></div>

            <!-- Modal box -->
            <div
                id="pickypal-disconnect-modal-box"
                role="dialog"
                aria-modal="true"
                aria-labelledby="pickypal-disconnect-modal-title"
                style="
                    position:absolute;
                    top:50%; left:50%;
                    transform:translate(-50%,-50%);
                    background:#fff;
                    border-radius:8px;
                    padding:32px 36px;
                    width:100%;
                    max-width:500px;
                    box-shadow:0 8px 32px rgba(0,0,0,.18);
                "
            >
                <p style="margin:0 0 6px; font-size:11px; font-weight:600; text-transform:uppercase; letter-spacing:.6px; color:#b32d2e;">
                    <?php esc_html_e('Store disconnect:', 'pickypal-connector'); ?>
                </p>

                <div style="display:flex; align-items:flex-start; gap:10px; margin-bottom:14px;">
                    <span
                        class="dashicons dashicons-warning"
                        style="font-size:24px; width:24px; height:24px; color:#b32d2e; flex-shrink:0; margin-top:1px;"
                        aria-hidden="true"
                    ></span>
                    <h2 id="pickypal-disconnect-modal-title" style="margin:0; font-size:18px; font-weight:600; color:#1d2327; line-height:1.35;">
                        <?php esc_html_e('Disconnect your store?', 'pickypal-connector'); ?>
                    </h2>
                </div>

                <p style="margin:0 0 16px; color:#444; font-size:13px; line-height:1.65;">
                    <?php esc_html_e('Disconnecting pauses PickyPal on your storefront and dashboard. Your synced catalog, orders (including customer contact details), chats, and settings are kept until you uninstall the plugin.', 'pickypal-connector'); ?>
                </p>

                <p style="margin:0 0 8px; font-size:13px; font-weight:600; color:#1d2327;">
                    <?php esc_html_e('What happens when you disconnect:', 'pickypal-connector'); ?>
                </p>

                <ul style="
                    margin:0 0 16px;
                    padding:14px 18px 14px 32px;
                    background:#fdf0ef;
                    border:1px solid #f5c6c6;
                    border-radius:4px;
                    list-style:disc;
                    font-size:13px;
                    color:#5c2a2a;
                    line-height:1.75;
                ">
                    <li style="margin-bottom:6px;">
                        <?php esc_html_e('Chatbot stops on your storefront', 'pickypal-connector'); ?>
                    </li>
                    <li style="margin-bottom:6px;">
                        <?php esc_html_e('Dashboard access is paused', 'pickypal-connector'); ?>
                    </li>
                    <li style="margin-bottom:0;">
                        <?php esc_html_e('Catalog, synced orders/customer details, conversations, and settings are retained for reconnect', 'pickypal-connector'); ?>
                    </li>
                </ul>

                <div style="
                    margin:0 0 20px;
                    padding:12px 14px;
                    background:#f6f7f7;
                    border:1px solid #e0e0e0;
                    border-radius:4px;
                ">
                    <p style="margin:0 0 8px; color:#444; font-size:12px; line-height:1.65;">
                        <?php esc_html_e('Deleting the plugin from WordPress permanently removes PickyPal data for this store.', 'pickypal-connector'); ?>
                    </p>
                    <p style="margin:0; color:#555; font-size:12px; line-height:1.65;">
                        <?php esc_html_e('If you reconnect later, PickyPal can restore access using your retained catalog, order history, and settings.', 'pickypal-connector'); ?>
                    </p>
                </div>

                <!-- Error message (hidden by default) -->
                <div
                    id="pickypal-disconnect-modal-error"
                    style="
                        display:none;
                        margin-bottom:16px;
                        padding:10px 14px;
                        background:#fdf0ef;
                        border:1px solid #f5c6c6;
                        border-radius:4px;
                        color:#b32d2e;
                        font-size:13px;
                    "
                ></div>

                <div style="display:flex; justify-content:flex-end; gap:10px;">
                    <button id="pickypal-disconnect-modal-cancel" class="button button-secondary">
                        <?php esc_html_e('Cancel', 'pickypal-connector'); ?>
                    </button>
                    <button
                        id="pickypal-disconnect-modal-confirm"
                        class="button"
                        style="color:#fff; background:#b32d2e; border-color:#b32d2e;"
                    >
                        <?php esc_html_e('Yes, disconnect', 'pickypal-connector'); ?>
                    </button>
                </div>
            </div>
        </div>
        <?php
    }
}