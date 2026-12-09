<?php
/**
 * PickyPal Frontend Integration
 *
 * @package Pickypal_Connector
 */

if (!defined('ABSPATH')) {
    exit;
}

class Pickypal_Frontend {
    /**
     * Constructor
     */
    public function __construct() {
        // Enqueue the bundled widget script and config on the frontend.
        add_action('wp_enqueue_scripts', array($this, 'enqueue_assets'));
        // Render the container where the widget will attach.
        add_action('wp_footer', array($this, 'render_chatbot'));
    }

    /**
     * Enqueue chatbot assets and bootstrap config for the widget.
     */
    public function enqueue_assets() {
        $enabled = get_option('pickypal_enabled', 'no');
        $api_key = get_option('pickypal_api_key', '');
        $shop_domain = get_option('pickypal_shop_domain', '');

        // Only load after merchant Connect opt-in (terms + enabled + API key).
        if (!pickypal_has_accepted_terms() || $enabled !== 'yes' || empty($api_key)) {
            return;
        }

        $logging_enabled = get_option('pickypal_logging_enabled', 'no') === 'yes';
        $show_powered_by = get_option('pickypal_show_powered_by', 'no') === 'yes';

        // Auto-detect shop domain if not set
        if (empty($shop_domain)) {
            $shop_domain = pickypal_get_shop_host();
        }
        $shop_domain = trim($shop_domain);

        wp_enqueue_style(
            'pickypal-frontend',
            PICKYPAL_PLUGIN_URL . 'assets/css/pickypal-frontend.css',
            array(),
            PICKYPAL_VERSION
        );

        wp_enqueue_style(
            'pickypal-widget',
            PICKYPAL_PLUGIN_URL . 'assets/css/pickypal-widget.css',
            array('pickypal-frontend'),
            PICKYPAL_VERSION
        );

        // Enqueue the bundled widget script from the plugin assets.
        wp_enqueue_script(
            'pickypal-widget',
            PICKYPAL_PLUGIN_URL . 'assets/js/pickypal-widget.js',
            array(),
            PICKYPAL_VERSION,
            true
        );

        $assets_base_url = PICKYPAL_PLUGIN_URL . 'assets/images';
        if (function_exists('set_url_scheme') && function_exists('is_ssl')) {
            $assets_base_url = set_url_scheme($assets_base_url, is_ssl() ? 'https' : 'http');
        }

        // Route widget traffic through the WP REST proxy so the merchant API
        // key never appears in storefront HTML/JS.
        $config = array(
            'proxyBaseUrl'  => esc_url_raw(rest_url('pickypal/v1')),
            'nonce'         => wp_create_nonce('wp_rest'),
            'shopDomain'    => $shop_domain,
            'platform'      => 'woocommerce',
            'debug'         => $logging_enabled,
            'showPoweredBy' => $show_powered_by,
            'assetsBaseUrl' => $assets_base_url,
            'i18n'          => array(
                'welcomeTitle'     => __('How can we help you today?', 'pickypal-connector'),
                'suggestionsTitle' => __('Suggestions', 'pickypal-connector'),
                'loaderText'       => __('Picking your products...', 'pickypal-connector'),
                'toggleLabel'      => __('Guide me', 'pickypal-connector'),
                'poweredBy'        => __('Powered by', 'pickypal-connector'),
                'placeholder'      => __('Ask me anything', 'pickypal-connector'),
                'addToCart'        => __('Add to cart', 'pickypal-connector'),
                'addedToCart'      => __('Added to cart', 'pickypal-connector'),
                'viewCart'         => __('View cart', 'pickypal-connector'),
                'checkout'         => __('Checkout', 'pickypal-connector'),
            ),
        );

        $inline = 'window.PickyPal = window.PickyPal || {};'
            . 'window.PickyPal.config = Object.assign({}, window.PickyPal.config || {}, '
            . wp_json_encode($config)
            . ');'
            . 'if (window.PickyPal.init) {'
            . '  window.PickyPal.init(Object.assign({}, window.PickyPal.config, { container: "#pickypal-chatbot-container" }));'
            . '}';

        wp_add_inline_script('pickypal-widget', $inline, 'after');
    }

    /**
     * Render chatbot widget container in the footer.
     */
    public function render_chatbot() {
        $enabled = get_option('pickypal_enabled', 'no');
        $api_key = get_option('pickypal_api_key', '');

        if (!pickypal_has_accepted_terms() || $enabled !== 'yes' || empty($api_key)) {
            return;
        }

        echo '<div id="pickypal-chatbot-container"></div>';
    }
}
