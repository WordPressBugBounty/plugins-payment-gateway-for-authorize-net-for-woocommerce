<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Google reCAPTCHA v3 protection for Authorize.Net checkout payments.
 *
 * Modeled on the reference Payment Plugins ReCaptchaController: the v3 script
 * runs at checkout, a fresh token is fetched at submit time and posted with
 * the payment, and the gateways verify it server-side (score threshold)
 * before charging. Protects the card and eCheck methods against card-testing
 * attacks.
 *
 * Verification only applies to checkout requests (classic checkout POST and
 * Store API checkout). Order-pay, add-payment-method, and subscription
 * payment-method changes are not gated, so those flows keep working even
 * though the reCAPTCHA script does not run there.
 */
class EASYAUTHNET_AuthorizeNet_ReCaptcha {

    const TOKEN_FIELD = 'easyauthnet_recaptcha_token';
    const ACTION = 'easyauthnet_checkout';

    public static function init() {
        add_action('wp_enqueue_scripts', [__CLASS__, 'enqueue_scripts']);
    }

    protected static function get_settings() {
        static $settings = null;
        if (null === $settings) {
            $settings = (array) get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        }
        return $settings;
    }

    protected static function get_setting($key, $default = '') {
        $settings = self::get_settings();
        return isset($settings[$key]) ? $settings[$key] : $default;
    }

    public static function is_enabled() {
        return 'yes' === self::get_setting('recaptcha_enabled', 'no')
                && '' !== trim((string) self::get_setting('recaptcha_site_key'))
                && '' !== trim((string) self::get_setting('recaptcha_secret_key'));
    }

    /**
     * Whether this payment request should be verified. The logged-in skip is
     * decided here (at POST time) rather than at page load so the script and
     * the server can never disagree about whether a token was required.
     *
     * A request that just created the customer's account is treated as a
     * guest: otherwise ticking "create an account" would bypass verification.
     *
     * @return bool
     */
    protected static function should_verify_request() {
        if (!self::is_enabled()) {
            return false;
        }
        if ('yes' === self::get_setting('recaptcha_verify_logged_in', 'no')) {
            return true;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check only; WooCommerce verifies the nonce.
        $created_account = !empty($_POST['createaccount']);
        return !is_user_logged_in() || $created_account;
    }

    public static function enqueue_scripts() {
        // The script loads for every visitor whenever the feature is enabled,
        // so a token is always obtainable client-side even if the login state
        // changes between page load and checkout submission.
        if (!function_exists('is_checkout') || !is_checkout() || !self::is_enabled()) {
            return;
        }

        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- external SDK, unversioned by design.
        wp_enqueue_script(
                'easyauthnet-recaptcha-sdk',
                add_query_arg(['render' => rawurlencode((string) self::get_setting('recaptcha_site_key'))], 'https://www.google.com/recaptcha/api.js'),
                [],
                null,
                true
        );

        wp_enqueue_script(
                'easyauthnet-recaptcha',
                EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/easyauthnet-recaptcha.js',
                ['jquery', 'easyauthnet-recaptcha-sdk'],
                EASYAUTHNET_AUTHORIZENET_VERSION,
                true
        );

        wp_localize_script('easyauthnet-recaptcha', 'easyauthnet_recaptcha_params', [
            'site_key' => (string) self::get_setting('recaptcha_site_key'),
            'action' => self::ACTION,
            'field' => self::TOKEN_FIELD,
            'gateways' => ['easyauthnet_authorizenet', 'easyauthnet_authorizenet_echeck'],
        ]);
    }

    /**
     * Verify the reCAPTCHA token for a checkout payment request.
     *
     * Applies only to checkout submissions (classic checkout POST or Store
     * API checkout); all other contexts pass. Returns true when verification
     * passes or does not apply, WP_Error when the payment must be rejected.
     *
     * @return true|WP_Error
     */
    public static function verify_checkout_request() {
        if (!self::should_verify_request() || !self::is_checkout_request()) {
            return true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checkout nonce is verified by WooCommerce.
        $token = isset($_POST[self::TOKEN_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::TOKEN_FIELD])) : '';

        if ('' === $token) {
            self::log('Missing reCAPTCHA token on checkout payment request.');
            return self::failure();
        }

        $response = wp_remote_post('https://www.google.com/recaptcha/api/siteverify', [
            'timeout' => 10,
            'body' => [
                'secret' => (string) self::get_setting('recaptcha_secret_key'),
                'response' => $token,
            ],
        ]);

        if (is_wp_error($response)) {
            self::log('reCAPTCHA siteverify request failed: ' . $response->get_error_message());
            return new WP_Error('easyauthnet_recaptcha_error', __('reCAPTCHA verification request failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        if (empty($body) || empty($body['success'])) {
            $codes = isset($body['error-codes']) ? implode(',', (array) $body['error-codes']) : 'none';
            self::log('reCAPTCHA verification failed. Error codes: ' . $codes);
            return self::failure();
        }

        $min_score = (float) self::get_setting('recaptcha_score', '0.5');
        $score = isset($body['score']) ? (float) $body['score'] : 0.0;
        if ($score < $min_score) {
            self::log(sprintf('reCAPTCHA verification failed due to low score. Score: %1$s, minimum: %2$s', $score, $min_score));
            return self::failure();
        }

        return true;
    }

    /**
     * Whether the current request is a checkout submission.
     *
     * @return bool
     */
    protected static function is_checkout_request() {
        // Classic checkout POST.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Presence check only; WooCommerce verifies the nonce.
        if (isset($_POST['woocommerce-process-checkout-nonce']) || isset($_POST['_wpnonce'], $_POST['woocommerce_checkout_place_order'])) {
            return true;
        }
        // Store API (block checkout).
        if (defined('REST_REQUEST') && REST_REQUEST) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only route check.
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
            if ($uri && false !== strpos($uri, '/wc/store/') && false !== strpos($uri, 'checkout')) {
                return true;
            }
        }
        return false;
    }

    protected static function failure() {
        // "Refresh the page" is deliberate: it recovers the stale-cache case
        // where the page HTML predates enabling reCAPTCHA and never loaded
        // the script, so no token could be fetched.
        return new WP_Error('easyauthnet_recaptcha_failed', __('reCAPTCHA verification failed. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
    }

    protected static function log($message) {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info($message, ['source' => 'easyauthnet-authorizenet-recaptcha']);
        }
    }
}

EASYAUTHNET_AuthorizeNet_ReCaptcha::init();
