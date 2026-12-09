<?php
/**
 * PickyPal REST proxy endpoints (frontend connectivity)
 *
 * @package Pickypal_Connector
 */

if (!defined('ABSPATH')) {
    exit;
}

class Pickypal_Rest {
    /**
     * REST namespace
     *
     * @var string
     */
    private $namespace = 'pickypal/v1';

    public function __construct() {
        add_action('rest_api_init', array($this, 'register_routes'));
    }

    public function register_routes() {
        register_rest_route(
            $this->namespace,
            '/config',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_config'),
                'permission_callback' => array($this, 'permission_connected'),
                'args'                => array(
                    'domain' => array(
                        'type'              => 'string',
                        'required'          => false,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/initialize',
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => array($this, 'get_initialize'),
                'permission_callback' => array($this, 'permission_connected'),
                'args'                => array(
                    'domain' => array(
                        'type'              => 'string',
                        'required'          => false,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'platform' => array(
                        'type'              => 'string',
                        'required'          => false,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                    'sessionId' => array(
                        'type'              => 'string',
                        'required'          => false,
                        'sanitize_callback' => 'sanitize_text_field',
                    ),
                ),
            )
        );

        register_rest_route(
            $this->namespace,
            '/chatbot',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'post_chatbot'),
                'permission_callback' => array($this, 'permission_connected'),
            )
        );

        register_rest_route(
            $this->namespace,
            '/track-chatbot-interaction',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'post_track_chatbot_interaction'),
                'permission_callback' => array($this, 'permission_connected'),
            )
        );

        register_rest_route(
            $this->namespace,
            '/track-click',
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => array($this, 'post_track_click'),
                'permission_callback' => array($this, 'permission_connected'),
            )
        );
    }

    /**
     * Verify the WP REST nonce passed by the widget as X-WP-Nonce header.
     * Visitors receive a guest nonce via wp_create_nonce('wp_rest') in the
     * page config. This prevents cross-site and bot abuse without requiring login.
     */
    public function allow_same_origin() {
        $nonce = isset($_SERVER['HTTP_X_WP_NONCE'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_WP_NONCE']))
            : '';

        if (empty($nonce) || false === wp_verify_nonce($nonce, 'wp_rest')) {
            return new WP_Error(
                'pickypal_rest_forbidden',
                __('Invalid or missing request token.', 'pickypal-connector'),
                array('status' => 403)
            );
        }

        return true;
    }

    /**
     * Require a valid REST nonce and completed merchant Connect opt-in
     * before any proxy request can phone home to the PickyPal backend.
     *
     * @return true|WP_Error
     */
    public function permission_connected() {
        $nonce_ok = $this->allow_same_origin();
        if (is_wp_error($nonce_ok)) {
            return $nonce_ok;
        }

        if (!pickypal_has_accepted_terms() || empty(get_option('pickypal_api_key', ''))) {
            return new WP_Error(
                'pickypal_not_connected',
                __('PickyPal is not connected. Complete Connect under WooCommerce → PickyPal.', 'pickypal-connector'),
                array('status' => 403)
            );
        }

        return true;
    }

    /**
     * Defense-in-depth: refuse proxying unless Connect opt-in is complete.
     *
     * @return true|WP_Error
     */
    private function ensure_connected_for_proxy() {
        if (!pickypal_has_accepted_terms() || empty(get_option('pickypal_api_key', ''))) {
            return new WP_Error(
                'pickypal_not_connected',
                __('PickyPal is not connected. Complete Connect under WooCommerce → PickyPal.', 'pickypal-connector'),
                array('status' => 403)
            );
        }

        return true;
    }

    private function get_shop_domain_fallback() {
        $shop_domain = get_option('pickypal_shop_domain', '');
        if (!empty($shop_domain)) {
            return trim((string) $shop_domain);
        }
        $host = pickypal_get_shop_host();
        return $host ? (string) $host : '';
    }

    private function proxy_request($method, $path, $query = array(), $body = null) {
        $connected = $this->ensure_connected_for_proxy();
        if (is_wp_error($connected)) {
            return $connected;
        }

        $base = function_exists('pickypal_get_api_base_url') ? pickypal_get_api_base_url() : '';
        $base = is_string($base) ? rtrim($base, '/') : '';
        if ($base === '') {
            return new WP_Error('pickypal_missing_api_url', __('PickyPal API URL is not configured.', 'pickypal-connector'), array('status' => 500));
        }

        $url = $base . $path;
        if (!empty($query)) {
            $url = add_query_arg($query, $url);
        }

        $shop_domain = $this->get_shop_domain_fallback();

        $headers = array_merge(
            pickypal_get_backend_headers(true),
            array(
                'Accept'        => 'application/json',
                'X-Shop-Domain' => $shop_domain,
            )
        );

        $args = array(
            'method'  => strtoupper($method),
            'headers' => $headers,
            'timeout' => 20,
        );

        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);
        if (is_wp_error($response)) {
            pickypal_log('error', 'REST proxy request failed: ' . $response->get_error_message(), array('url' => $url));
            return new WP_Error('pickypal_proxy_failed', __('Unable to reach PickyPal backend.', 'pickypal-connector'), array('status' => 502));
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw    = (string) wp_remote_retrieve_body($response);
        $data   = null;

        if ($raw !== '') {
            $decoded = json_decode($raw, true);
            $data    = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $raw;
        }

        return array(
            'status' => $status,
            'data'   => $data,
        );
    }

    public function get_config(WP_REST_Request $request) {
        $domain = $request->get_param('domain');
        if (!$domain) {
            $domain = $this->get_shop_domain_fallback();
        }

        $res = $this->proxy_request('GET', '/api/woocommerce/chatbot-config', array('domain' => $domain));
        if (is_wp_error($res)) {
            return $res;
        }

        return new WP_REST_Response($res['data'], $res['status']);
    }

    public function get_initialize(WP_REST_Request $request) {
        $domain = $request->get_param('domain');
        if (empty($domain)) {
            $domain = $this->get_shop_domain_fallback();
        }

        $platform = $request->get_param('platform');
        if (empty($platform)) {
            $platform = 'woocommerce';
        }

        $session_id = $request->get_param('sessionId');
        $query = array(
            'domain'   => $domain,
            'platform' => $platform,
        );
        if (!empty($session_id)) {
            $query['sessionId'] = $session_id;
        }

        $res = $this->proxy_request('GET', '/api/woocommerce/initialize', $query);
        if (is_wp_error($res)) {
            return $res;
        }

        return new WP_REST_Response($res['data'], $res['status']);
    }

    public function post_chatbot(WP_REST_Request $request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = array();
        }

        $domain = isset($body['domain']) ? (string) $body['domain'] : '';
        if ($domain === '') {
            $domain = $this->get_shop_domain_fallback();
            $body['domain'] = $domain;
        }

        $res = $this->proxy_request('POST', '/api/woocommerce/chatbot', array('domain' => $domain), $body);
        if (is_wp_error($res)) {
            return $res;
        }

        return new WP_REST_Response($res['data'], $res['status']);
    }

    public function post_track_chatbot_interaction(WP_REST_Request $request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = array();
        }
        if (empty($body['domain'])) {
            $body['domain'] = $this->get_shop_domain_fallback();
        }

        $res = $this->proxy_request('POST', '/api/woocommerce/track-chatbot-interaction', array(), $body);
        if (is_wp_error($res)) {
            return $res;
        }

        return new WP_REST_Response($res['data'], $res['status']);
    }

    public function post_track_click(WP_REST_Request $request) {
        $body = $request->get_json_params();
        if (!is_array($body)) {
            $body = array();
        }

        $res = $this->proxy_request('POST', '/api/woocommerce/track-click', array(), $body);
        if (is_wp_error($res)) {
            return $res;
        }

        return new WP_REST_Response($res['data'], $res['status']);
    }
}

