<?php

if (!defined('ABSPATH'))
    exit;

class EASYAUTHNET_AuthorizeNet_Admin {

    public function __construct() {
        add_action('admin_footer', array($this, 'easy_authorizenet_add_deactivation_feedback_form'));
        add_action('admin_enqueue_scripts', array($this, 'easy_authorizenet_add_deactivation_feedback_form_scripts'));
        add_action('wp_ajax_easy_authorizenet_send_deactivation', array($this, 'easy_authorizenet_handle_plugin_deactivation_request'));
    }

    public function easy_authorizenet_add_deactivation_feedback_form() {
        global $pagenow;
        if ('plugins.php' != $pagenow) {
            return;
        }
        include_once(EASYAUTHNET_AUTHORIZENET_PLUGIN_DIR . '/feedback/deactivation-feedback-form.php');
    }

    public function easy_authorizenet_add_deactivation_feedback_form_scripts() {
        global $pagenow;
        if ('plugins.php' != $pagenow) {
            return;
        }
        wp_enqueue_script('jquery-blockui');
        wp_enqueue_style('deactivation-feedback-modal-authorizenet', EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'feedback/css/deactivation-feedback-modal.css', null, EASYAUTHNET_AUTHORIZENET_VERSION);
        wp_enqueue_script('deactivation-feedback-modal-authorizenet', EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'feedback/js/deactivation-feedback-modal.js', null, EASYAUTHNET_AUTHORIZENET_VERSION, true);
        wp_localize_script('deactivation-feedback-modal-authorizenet', 'authorizenet_feedback_form_ajax_data', array('nonce' => wp_create_nonce('easy_authorizenet-ajax')));
    }

    public function easy_authorizenet_handle_plugin_deactivation_request() {
        $request_method = isset($_SERVER['REQUEST_METHOD']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        if ('POST' !== strtoupper($request_method)) {
            wp_send_json_error(
                    array('message' => __('Invalid request method.', 'payment-gateway-for-authorize-net-for-woocommerce')),
                    405
            );
        }

        // CSRF protection (nonce is generated in wp_localize_script).
        check_ajax_referer('easy_authorizenet-ajax', 'nonce');

        // Only allow admins who can deactivate plugins.
        if (!current_user_can('activate_plugins')) {
            wp_send_json_error(array('message' => 'Unauthorized.'), 403);
        }

        $reason = isset($_POST['reason']) ? sanitize_text_field(wp_unslash($_POST['reason'])) : '';
        $reason_details = isset($_POST['reason_details']) ? sanitize_text_field(wp_unslash($_POST['reason_details'])) : '';

        // ✅ Airtable endpoint + PAT (hardcoded as requested)
        $url = 'https://api.airtable.com/v0/appxxiU87VQWG6rOO/Sheet1';
        $api_key = 'patgeqj8DJfPjqZbS.9223810d432db4efccf27354c08513a7725e4a08d11a85fba75de07a539c8aeb';

        $data = array(
            'reason' => $reason . ($reason_details ? ' : ' . $reason_details : ''),
            'plugin' => 'AuthorizeNet',
            'php_version' => phpversion(),
            'wp_version' => get_bloginfo('version'),
            'wc_version' => defined('WC_VERSION') ? WC_VERSION : '',
            'locale' => get_locale(),
            'theme' => wp_get_theme()->get('Name'),
            'theme_version' => wp_get_theme()->get('Version'),
            'multisite' => is_multisite() ? 'Yes' : 'No',
            'plugin_version' => defined('EASYAUTHNET_AUTHORIZENET_VERSION') ? EASYAUTHNET_AUTHORIZENET_VERSION : '',
        );

        $args = array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $api_key,
                'Content-Type' => 'application/json',
            ),
            'body' => wp_json_encode(array(
                'records' => array(
                    array(
                        'fields' => array(
                            'reason' => wp_json_encode($data),
                            'date' => current_time('mysql'),
                        ),
                    ),
                ),
            )),
            'method' => 'POST',
            'timeout' => 10,
        );

        $response = wp_remote_post($url, $args);

        // ✅ Do not block deactivation UX
        if (is_wp_error($response)) {
            wp_send_json_success(array('message' => 'Feedback received.'));
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        if ($code < 200 || $code >= 300) {
            wp_send_json_success(array('message' => 'Feedback received.'));
        }

        wp_send_json_success(array('message' => 'Feedback received.'));
    }
}

new EASYAUTHNET_AuthorizeNet_Admin();

