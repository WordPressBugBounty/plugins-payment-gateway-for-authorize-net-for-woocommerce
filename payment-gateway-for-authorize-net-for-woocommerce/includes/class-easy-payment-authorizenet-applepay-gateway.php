<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Apple Pay gateway for Authorize.Net.
 *
 * Mirrors the Google Pay gateway: the browser hands us an encrypted payment
 * token which is submitted to Authorize.Net as opaque data
 * (COMMON.APPLE.INAPP.PAYMENT). The Apple-specific pieces are the merchant
 * validation endpoint (Apple Pay JS requires the server to open a mutually
 * authenticated TLS session with Apple using the Merchant Identity
 * Certificate) and the domain-association file Apple uses to verify the
 * store's domain.
 */
class EASYAUTHNET_AuthorizeNet_ApplePay_Gateway extends WC_Payment_Gateway {

    const TOKEN_FIELD = 'easyauthnet_authorizenet_applepay_token';

    public $enabled;
    public $title;
    public $description;
    public $debug;
    public $transaction_type;
    public $apple_merchant_id;
    public $applepay_merchant_name;
    public $merchant_identity_cert;
    public $merchant_identity_key;
    public $domain_association;
    public $button_class;
    public $device_class;
    public $is_mobile;
    public $button_height;
    // Express settings
    public $express_locations = [];
    public $express_button_label;
    public $express_button_color;
    public $express_button_shape;
    public $express_button_width;
    public $express_button_height_opt;

    private static $hooks_registered = false;

    public function __construct() {
        $this->id = 'easyauthnet_authorizenet_applepay';
        $this->method_title = __('Authorize.Net Apple Pay (Beta) - By Easy Payment', 'payment-gateway-for-authorize-net-for-woocommerce');
        $this->has_fields = true;
        $this->order_button_text = __('Pay with Apple Pay', 'payment-gateway-for-authorize-net-for-woocommerce');

        $this->supports = [
            'products',
            'refunds',
        ];

        $this->init_form_fields();
        $this->init_settings();
        $this->init_properties();

        $this->init_hooks();
        $this->prime_api_credentials_from_main_gateway();
    }

    /**
     * Global hooks: registered once per request, not once per instance (the
     * gateway is constructed by the WooCommerce registry plus the Blocks
     * integrations - see the Google Pay gateway for the history).
     */
    protected function init_hooks() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);

        // Classic checkout Apple Pay.
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);

        // Express: register early; enqueue when HTML wrapper is printed.
        add_action('wp_enqueue_scripts', [$this, 'register_express_assets'], 5);

        // Express placement. Google Pay hooks the same spots at 25/10; Apple
        // renders right after it so both buttons stack in one express area.
        add_action('woocommerce_proceed_to_checkout', [$this, 'render_cart_bottom_container'], 26);
        add_action('woocommerce_before_checkout_form', [$this, 'render_top_checkout_page'], 11);

        // Merchant validation (required by Apple Pay JS before the sheet can
        // authorize) - used by classic checkout, Blocks and express flows.
        add_action('wp_ajax_nopriv_easyauthnet_applepay_validate', [$this, 'ajax_validate_merchant']);
        add_action('wp_ajax_easyauthnet_applepay_validate', [$this, 'ajax_validate_merchant']);

        // Express AJAX endpoints.
        add_action('wp_ajax_nopriv_easyauthnet_applepay_express_quote', [$this, 'ajax_express_quote']);
        add_action('wp_ajax_easyauthnet_applepay_express_quote', [$this, 'ajax_express_quote']);
        add_action('wp_ajax_nopriv_easyauthnet_applepay_express_pay', [$this, 'ajax_express_pay']);
        add_action('wp_ajax_easyauthnet_applepay_express_pay', [$this, 'ajax_express_pay']);

        add_action('admin_notices', [$this, 'easyauthnet_applepay_admin_currency_notice']);
        add_action('woocommerce_settings_api_sanitized_fields_' . $this->id, [$this, 'validate_admin_settings'], 9, 1);
        add_action('admin_notices', [$this, 'easyauthnet_applepay_missing_main_creds_notice']);
    }

    public function validate_admin_settings($settings) {
        static $ran = false;

        $merchant_id = isset($settings['apple_merchant_id']) ? trim((string) $settings['apple_merchant_id']) : '';
        $cert = isset($settings['merchant_identity_cert']) ? trim((string) $settings['merchant_identity_cert']) : '';
        $key = isset($settings['merchant_identity_key']) ? trim((string) $settings['merchant_identity_key']) : '';
        $enabled = isset($settings['enabled']) ? (string) $settings['enabled'] : 'no';

        // Only validate when the merchant tries to enable the method.
        if ($enabled !== 'yes') {
            return $settings;
        }

        $missing = ('' === $merchant_id || '' === $cert || '' === $key);

        // If Woo calls this twice, still force-disable when incomplete.
        if ($ran) {
            if ($missing) {
                $settings['enabled'] = 'no';
            }
            return $settings;
        }

        $ran = true;

        if ($missing) {
            WC_Admin_Settings::add_error(
                    __('Apple Pay Merchant ID, Merchant Identity Certificate and Merchant Identity Key are required to enable Apple Pay.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );
            $settings['enabled'] = 'no';
        }

        $domain_assoc = isset($settings['domain_association']) ? trim((string) $settings['domain_association']) : '';
        if ('' === $domain_assoc) {
            WC_Admin_Settings::add_message(
                __('Heads up: the Domain Association File field is empty. Apple Pay only works on domains verified with Apple - paste the contents of the apple-developer-merchantid-domain-association file from your Apple Developer account, or host the file yourself at /.well-known/.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );
        }

        return $settings;
    }

    /* -------------------------------------------------------------------------
     *  PROPERTIES / SETTINGS UI
     * ---------------------------------------------------------------------- */

    protected function init_properties() {
        $this->enabled = $this->get_option('enabled', 'no');
        $this->title = $this->get_option('title', __('Apple Pay', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->description = $this->get_option('description', __('Pay securely using Apple Pay.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->debug = $this->get_option('debug', 'yes');
        $this->transaction_type = $this->get_option('transaction_type', 'auth_capture');
        $this->apple_merchant_id = trim((string) $this->get_option('apple_merchant_id', ''));
        $this->applepay_merchant_name = trim((string) $this->get_option('applepay_merchant_name', get_bloginfo('name')));
        $this->merchant_identity_cert = trim((string) $this->get_option('merchant_identity_cert', ''));
        $this->merchant_identity_key = trim((string) $this->get_option('merchant_identity_key', ''));
        $this->domain_association = trim((string) $this->get_option('domain_association', ''));

        // Express settings
        $loc = $this->get_option('express_locations', array('cart', 'checkout_top'));
        $this->express_locations = is_array($loc) ? array_values(array_filter(array_map('sanitize_key', $loc))) : array();

        if (empty($this->express_locations)) {
            $this->express_locations = array('cart', 'checkout_top');
        }

        $this->express_button_label = sanitize_key($this->get_option('express_button_label', 'pay'));
        $this->express_button_color = sanitize_key($this->get_option('express_button_color', 'black'));
        $this->express_button_shape = sanitize_key($this->get_option('express_button_shape', 'rect'));
        $this->express_button_width = sanitize_key($this->get_option('express_button_width', 'full'));

        $this->express_button_height_opt = absint($this->get_option('express_button_height', 48));
        if ($this->express_button_height_opt < 32) {
            $this->express_button_height_opt = 32;
        }
        if ($this->express_button_height_opt > 64) {
            $this->express_button_height_opt = 64;
        }
    }

    public function init_form_fields() {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable Apple Pay', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'description' => __(
                        'Make sure Apple Pay is enabled in your Authorize.Net account under Account → Digital Payment Solutions, and that your Apple Pay Payment Processing Certificate was created from the CSR generated there.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                ),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __('Title shown at checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => __('Apple Pay', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
            ],
            'description' => [
                'title' => __('Description', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'textarea',
                'css' => 'width: 400px;',
                'description' => __('This controls the text shown below the title during checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => __('Pay securely using Apple Pay.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'apple_merchant_id' => [
                'title' => __('Apple Pay Merchant ID', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => sprintf(
                    /* translators: %s: link to Apple Developer portal */
                    __('Your Apple Merchant Identifier (e.g. merchant.com.yourstore), created in the %s. The same identifier must be entered when enabling Apple Pay in your Authorize.Net Merchant Interface.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    '<a href="https://developer.apple.com/account/resources/identifiers/list/merchant" target="_blank" rel="noopener noreferrer">' .
                    esc_html__('Apple Developer portal', 'payment-gateway-for-authorize-net-for-woocommerce') .
                    '</a>'
                ),
                'default' => '',
                'desc_tip' => false,
            ],
            'merchant_identity_cert' => [
                'title' => __('Merchant Identity Certificate (PEM)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'textarea',
                'css' => 'width: 400px; height: 120px; font-family: monospace;',
                'description' => __('Paste the PEM-encoded Apple Pay Merchant Identity Certificate (-----BEGIN CERTIFICATE-----). Created in your Apple Developer account for this Merchant ID and used only server-to-server to validate the Apple Pay session. This is NOT the Payment Processing Certificate (that one lives in Authorize.Net).', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => '',
                'desc_tip' => false,
            ],
            'merchant_identity_key' => [
                'title' => __('Merchant Identity Key (PEM)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'textarea',
                'css' => 'width: 400px; height: 120px; font-family: monospace;',
                'description' => __('Paste the PEM-encoded private key (-----BEGIN PRIVATE KEY-----) that belongs to the Merchant Identity Certificate above. The key must not be password protected. Stored in your WordPress database - keep your site and database access secure.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => '',
                'desc_tip' => false,
            ],
            'domain_association' => [
                'title' => __('Domain Association File', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'textarea',
                'css' => 'width: 400px; height: 90px; font-family: monospace;',
                'description' => sprintf(
                    /* translators: %s: well-known path */
                    __('Paste the contents of the apple-developer-merchantid-domain-association file downloaded while verifying this domain in your Apple Developer account. The plugin serves it automatically at %s. Leave empty if you host the file yourself.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    '<code>/.well-known/apple-developer-merchantid-domain-association</code>'
                ),
                'default' => '',
                'desc_tip' => false,
            ],
            'express_locations' => [
                'title' => __('Display Apple Pay Button On', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'css' => 'min-width: 350px;',
                'description' => __('Choose where the Apple Pay express button appears.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => array('cart', 'checkout_top'),
                'options' => [
                    'cart' => __('Cart', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'checkout_top' => __('Express Checkout', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
            ],
            // ---------- Additional settings ----------
            'section_checkout' => [
                'title' => __('Additional Settings', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'class' => 'easyauthnet-authorizenet-collapsible-section',
            ],
            'applepay_merchant_name' => [
                'title' => __('Merchant Name', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __('Displayed inside the Apple Pay sheet as the payment recipient.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => get_bloginfo('name'),
                'desc_tip' => true,
            ],
            'transaction_type' => [
                'title' => __('Transaction Type', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'description' => __('Choose whether to authorize only or to authorize and capture the payment immediately.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => 'auth_capture',
                'options' => [
                    'auth_only' => __('Authorize Only — capture manually later', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'auth_capture' => __('Authorize & Capture — charge immediately', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
            ],
            'express_button_label' => [
                'title' => __('Button Label', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'description' => __('Text and call-to-action shown on the Apple Pay button.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'pay',
                'options' => [
                    'plain' => __('Plain', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'buy' => __('Buy', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'checkout' => __('Checkout', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'donate' => __('Donate', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'book' => __('Book', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'order' => __('Order', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'pay' => __('Pay', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'subscribe' => __('Subscribe', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
                'desc_tip' => true,
            ],
            'express_button_color' => [
                'title' => __('Button Color', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'default' => 'black',
                'options' => [
                    'black' => __('Black', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'white' => __('White', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'white-outline' => __('White with outline', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
            ],
            'express_button_shape' => [
                'title' => __('Button Shape', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'default' => 'rect',
                'options' => [
                    'rect' => __('Rectangle', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'pill' => __('Pill', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
            ],
            'express_button_width' => [
                'title' => __('Button Width', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'description' => __('Full width fills the available space; Auto sizes the button to its content.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'full',
                'options' => [
                    'full' => __('Full width', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'auto' => __('Auto', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
                'desc_tip' => true,
            ],
            'express_button_height' => [
                'title' => __('Button Height (px)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'number',
                'description' => __('Button height in pixels (32-64).', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 48,
                'custom_attributes' => [
                    'min' => 32,
                    'max' => 64,
                    'step' => 1,
                ],
                'desc_tip' => true,
            ],
            // ---------- /Additional settings ----------
            'debug' => [
                'title' => __('Debug Mode', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable logging', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'no',
                'description' => __('Save debug logs for troubleshooting. View them in WooCommerce → Status → Logs.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
        ];
    }

    public function admin_options() {
        $return_url = admin_url('admin.php?page=wc-settings&tab=checkout');

        if (function_exists('wc_back_header')) {
            wc_back_header($this->get_method_title(), __('Return to payments', 'payment-gateway-for-authorize-net-for-woocommerce'), $return_url);
        } else {
            echo '<h2>' . esc_html($this->method_title) . '</h2>';
            wc_back_link(__('Return to payments', 'payment-gateway-for-authorize-net-for-woocommerce'), $return_url);
        }

        if (function_exists('easyauthnet_authorizenet_render_settings_tabs')) {
            easyauthnet_authorizenet_render_settings_tabs($this->id, '');
        }

        echo '<table class="form-table">' . $this->generate_settings_html($this->get_form_fields(), false) . '</table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    public function is_available() {
        if ($this->enabled !== 'yes') {
            return false;
        }

        if (empty($this->apple_merchant_id) || empty($this->merchant_identity_cert) || empty($this->merchant_identity_key)) {
            return false;
        }

        // Apple Pay JS only runs in a secure context.
        $require_https = apply_filters('easyauthnet_authorizenet_applepay_require_https', true);
        if ($require_https && !is_ssl() && !is_admin()) {
            return false;
        }

        $currency = $this->easyauthnet_get_context_currency();
        if (!$this->easyauthnet_applepay_is_currency_allowed($currency)) {
            return false;
        }

        return parent::is_available();
    }

    /**
     * Card networks offered in the Apple Pay sheet.
     *
     * Filter: easyauthnet_authorizenet_applepay_supported_networks
     */
    public function get_supported_networks(): array {
        $default = ['visa', 'masterCard', 'amex', 'discover'];
        $networks = apply_filters('easyauthnet_authorizenet_applepay_supported_networks', $default, $this);
        return is_array($networks) && !empty($networks) ? array_values($networks) : $default;
    }

    /* -------------------------------------------------------------------------
     *  CLASSIC CHECKOUT (payment method inside Woo checkout)
     * ---------------------------------------------------------------------- */

    public function payment_fields() {
        if ($this->description) {
            echo wp_kses_post(wpautop($this->description));
        }

        echo '<input type="hidden" name="' . esc_attr(self::TOKEN_FIELD) . '" id="' . esc_attr(self::TOKEN_FIELD) . '" value="" />';

        wp_nonce_field('easyauthnet_authorizenet_applepay_nonce', 'easyauthnet_authorizenet_applepay_nonce');
    }

    public function easyauthnet_get_order_total() {
        $total = 0.0;

        // Product page
        if (function_exists('is_product') && is_product()) {
            $product = wc_get_product(get_the_ID());
            if ($product) {
                $total = (float) wc_get_price_to_display($product);
            }
            return $total;
        }

        // Order Pay page
        $order_id = absint(get_query_var('order-pay'));
        if ($order_id > 0) {
            $order = wc_get_order($order_id);
            if ($order) {
                return (float) $order->get_total();
            }
            return 0.0;
        }

        // Normal checkout/cart
        if (function_exists('WC') && WC()->cart) {
            WC()->cart->calculate_totals();
            $raw_total = WC()->cart->get_total('edit');
            $total = is_numeric($raw_total) ? (float) $raw_total : (float) WC()->cart->total;
        }

        return (float) $total;
    }

    public function enqueue_scripts() {
        if (!is_checkout()) {
            return;
        }
        if (!$this->is_available()) {
            return;
        }

        wp_enqueue_script(
                'easyauthnet-applepay-handler',
                EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/applepay-handler.js',
                ['jquery'],
                EASYAUTHNET_AUTHORIZENET_VERSION,
                true
        );

        wp_localize_script(
                'easyauthnet-applepay-handler',
                'easyauthnet_applepay_params',
                [
                    'debug' => ((defined('WP_DEBUG') && WP_DEBUG) || 'yes' === $this->debug) ? 1 : 0,
                    'total' => number_format((float) $this->easyauthnet_get_order_total(), 2, '.', ''),
                    'ajax_url' => admin_url('admin-ajax.php'),
                    'nonce' => wp_create_nonce('easyauthnet_applepay_express'),
                    'gateway_id' => $this->id,
                    'token_field' => self::TOKEN_FIELD,
                    'merchantName' => $this->applepay_merchant_name,
                    'currency' => $this->easyauthnet_get_context_currency(),
                    'countryCode' => (function_exists('WC') && WC()->countries) ? WC()->countries->get_base_country() : 'US',
                    'supportedNetworks' => $this->get_supported_networks(),
                    'is_order_pay' => absint(get_query_var('order-pay')) > 0 ? 1 : 0,
                    'i18n' => [
                        'not_ready' => __('Apple Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        'failed' => __('Apple Pay payment could not be started. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    ],
                ]
        );
    }

    public function validate_fields() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (isset($_POST['easyauthnet_authorizenet_applepay_nonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_applepay_nonce']));
            if (!wp_verify_nonce($nonce, 'easyauthnet_authorizenet_applepay_nonce')) {
                wc_add_notice(__('Security verification failed. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'), 'error');
                return false;
            }
        }
        $currency = $this->easyauthnet_get_context_currency();
        if (!$this->easyauthnet_applepay_is_currency_allowed($currency)) {
            wc_add_notice(
                sprintf(
                    /* translators: %s is a currency code like USD. */
                    __('Apple Pay is not available for %s transactions.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    esc_html($currency)
                ),
                'error'
            );
            return false;
        }
        // Token must be present (generated by JS handler).
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $token = isset($_POST[self::TOKEN_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::TOKEN_FIELD])) : '';

        if (empty($token)) {
            wc_add_notice(__('Please complete Apple Pay authorization.', 'payment-gateway-for-authorize-net-for-woocommerce'), 'error');
            return false;
        }
        return true;
    }

    protected function is_store_api_request(): bool {
        if (defined('REST_REQUEST') && REST_REQUEST) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
            return ($uri && strpos($uri, '/wc/store/') !== false);
        }
        return false;
    }

    protected function maybe_mark_order_failed(WC_Order $order, string $message): void {
        if ($order->has_status(['processing', 'completed', 'cancelled', 'refunded'])) {
            return;
        }
        // Held for review by Authorize.Net: the payment was accepted, so the
        // order keeps its on-hold status and only records the message.
        if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                && EASYAUTHNET_AuthorizeNet_API_Handler::is_order_held_for_review($order)) {
            $order->add_order_note(sprintf(
                    /* translators: %s: error message */
                    __('Authorize.Net reported: %s. The order was left on hold because the payment is held for review by Authorize.Net.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    wp_strip_all_tags($message)
            ));
            $order->save();
            return;
        }
        $note = sprintf(
            __('Authorize.Net payment failed: %s', 'payment-gateway-for-authorize-net-for-woocommerce'),
            wp_strip_all_tags($message)
        );
        if (!$order->has_status('failed')) {
            $order->update_status('failed', $note);
        } else {
            $order->add_order_note($note);
        }
        $order->save();
    }

    protected function fail_with_error(WC_Order $order, $error) {
        $message = is_wp_error($error) ? (string) $error->get_error_message() : (string) $error;
        $message = wp_strip_all_tags($message);
        $this->maybe_mark_order_failed($order, $message);
        if ($this->is_store_api_request()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('AuthorizeNet_API', $message, 400);
        }
        wc_add_notice($message, 'error');
        return ['result' => 'failure'];
    }

    /**
     * The second parameter is deliberately untyped: it takes any Throwable, so a
     * PHP Error caught in process_payment() can be reported here. Typed against
     * Exception it would raise a TypeError of its own while handling one.
     *
     * @param WC_Order   $order
     * @param \Throwable $e
     * @return array
     */
    protected function handle_payment_exception(WC_Order $order, $e) {
        $detail = wp_strip_all_tags((string) $e->getMessage());

        // A PHP Error's message names internal classes and argument types, so it
        // is logged rather than shown; plugin Exceptions carry text written for
        // the shopper and pass through unchanged.
        $is_php_error = ($e instanceof Throwable) && !($e instanceof Exception);

        if ($is_php_error) {
            $detail = sprintf('%1$s: %2$s (%3$s:%4$d)', get_class($e), $detail, $e->getFile(), (int) $e->getLine());
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                        'Unexpected error during Apple Pay payment processing: ' . $detail . ' ' . $e->getTraceAsString(),
                        ['source' => 'easyauthnet-authorizenet']
                );
            }
        }

        $message = $is_php_error
                ? __('We could not complete your payment because of an unexpected error on the store. Please try again, and contact us if the problem continues.', 'payment-gateway-for-authorize-net-for-woocommerce')
                : $detail;

        $this->maybe_mark_order_failed($order, $detail);
        if ($this->is_store_api_request()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('AuthorizeNet_API', $message, 400);
        }
        wc_add_notice($message, 'error');
        return ['result' => 'failure'];
    }

    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        // Handled before the try block: handle_payment_exception() is typed
        // against WC_Order, so throwing here with no order would raise a
        // TypeError instead of reporting the real problem.
        if (!$order) {
            $message = __('Invalid order.', 'payment-gateway-for-authorize-net-for-woocommerce');
            if ($this->is_store_api_request()) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('AuthorizeNet_API', $message, 400);
            }
            wc_add_notice($message, 'error');
            return ['result' => 'failure'];
        }

        try {
            if ($order->is_paid()) {
                return [
                    'result' => 'success',
                    'redirect' => $this->get_return_url($order),
                ];
            }

            $token = '';
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            if (isset($_POST[self::TOKEN_FIELD])) {
                // Token must be present (generated by JS handler).
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout payment request.
                $token = sanitize_text_field(wp_unslash($_POST[self::TOKEN_FIELD]));
                $token = is_string($token) ? trim($token) : '';
                $token = preg_replace('/\s+/', '', $token);
            }

            if (empty($token)) {
                throw new Exception(__('Missing Apple Pay token.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $opaque_token = [
                'dataDescriptor' => 'COMMON.APPLE.INAPP.PAYMENT',
                'dataValue' => $token,
            ];

            $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_transaction(
                            $order,
                            $opaque_token,
                            [
                                'transaction_type' => $this->transaction_type,
                                'statement_descriptor' => '',
                            ]
            );

            if (is_wp_error($response)) {
                return $this->fail_with_error($order, $response);
            }

            if (!is_array($response)) {
                throw new Exception(__('Transaction failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $trans_id = '';
            if (!empty($response['trans_id'])) {
                $trans_id = $response['trans_id'];
            } elseif (!empty($response['transaction_id'])) {
                $trans_id = $response['transaction_id'];
            } elseif (!empty($response['transId'])) {
                $trans_id = $response['transId'];
            }

            $ok = false;
            if (isset($response['success'])) {
                $ok = (bool) $response['success'];
            }
            if (!$ok && !empty($response['response_code']) && (string) $response['response_code'] === '1') {
                $ok = true;
            }
            if (!$ok && !empty($trans_id)) {
                $ok = true;
            }

            if (!$ok) {
                $message = !empty($response['message']) ? $response['message'] : __('Transaction failed.', 'payment-gateway-for-authorize-net-for-woocommerce');
                // Use the unified handler so order becomes Failed + note,
                // and Blocks gets RouteException while Classic gets wc notice.
                return $this->fail_with_error($order, $message);
            }

            // A transaction held for review by the Advanced Fraud Detection Suite
            // is already on hold with its own note; paying the order here would
            // mark it processing before the merchant has approved the review.
            if (!EASYAUTHNET_AuthorizeNet_API_Handler::is_order_held_for_review($order)) {
                $order->payment_complete($trans_id);
                $order->add_order_note(__('Apple Pay payment successful (Authorize.Net).', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (function_exists('WC') && WC()->cart) {
                WC()->cart->empty_cart();
            }

            return [
                'result' => 'success',
                'redirect' => $this->get_return_url($order),
            ];
            // Throwable, not Exception: a PHP Error is not an Exception, and
            // WC_Checkout::process_checkout() does not catch one either, so it
            // would kill the request before WooCommerce could write the JSON body
            // the checkout script expects.
        } catch (Throwable $e) {
            if ($e instanceof \Automattic\WooCommerce\StoreApi\Exceptions\RouteException) {
                throw $e;
            }
            return $this->handle_payment_exception($order, $e);
        }
    }

    public function process_refund($order_id, $amount = null, $reason = '') {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error('invalid_order', __('Invalid order.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        return EASYAUTHNET_AuthorizeNet_API_Handler::process_refund($order, $amount, $reason);
    }

    /* -------------------------------------------------------------------------
     *  MERCHANT VALIDATION
     * ---------------------------------------------------------------------- */

    /**
     * Apple Pay JS onvalidatemerchant handler endpoint.
     *
     * Opens a mutually authenticated TLS session with Apple's validation URL
     * using the Merchant Identity Certificate and returns the resulting
     * merchant session object, which the browser passes to
     * completeMerchantValidation().
     */
    public function ajax_validate_merchant() {
        try {
            $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
            if (!wp_verify_nonce($nonce, 'easyauthnet_applepay_express')) {
                throw new Exception(__('Security verification failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $validation_url = isset($_POST['validation_url']) ? esc_url_raw(wp_unslash($_POST['validation_url'])) : '';

            if ('' === $validation_url) {
                throw new Exception(__('Missing Apple Pay validation URL.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Only ever open the client-certificate session against Apple.
            $parts = wp_parse_url($validation_url);
            $host = isset($parts['host']) ? strtolower((string) $parts['host']) : '';
            $scheme = isset($parts['scheme']) ? strtolower((string) $parts['scheme']) : '';
            $is_apple_host = ('apple.com' === $host) || (substr($host, -strlen('.apple.com')) === '.apple.com');
            if ('https' !== $scheme || !$is_apple_host) {
                throw new Exception(__('Invalid Apple Pay validation URL.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (empty($this->apple_merchant_id) || empty($this->merchant_identity_cert) || empty($this->merchant_identity_key)) {
                throw new Exception(__('Apple Pay is not fully configured on this store.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $domain = (string) wp_parse_url(home_url(), PHP_URL_HOST);
            $domain = apply_filters('easyauthnet_authorizenet_applepay_initiative_context', $domain);

            $payload = wp_json_encode([
                'merchantIdentifier' => $this->apple_merchant_id,
                'displayName' => $this->applepay_merchant_name ? $this->applepay_merchant_name : get_bloginfo('name'),
                'initiative' => 'web',
                'initiativeContext' => $domain,
            ]);

            $session = $this->request_apple_merchant_session($validation_url, $payload);

            wp_send_json_success(['merchant_session' => $session]);
        } catch (Exception $e) {
            $this->log_debug('Merchant validation failed: ' . $e->getMessage());
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }
    }

    /**
     * POST the validation payload to Apple over mutually authenticated TLS.
     *
     * Uses cURL directly: the WordPress HTTP API has no support for client
     * certificates. The PEM material from the settings is written to transient
     * files with owner-only permissions for the duration of the request.
     *
     * @param string $validation_url Apple validation URL (verified by caller).
     * @param string $payload        JSON payload.
     * @return array Decoded merchant session.
     * @throws Exception When the session cannot be established.
     */
    protected function request_apple_merchant_session(string $validation_url, string $payload): array {
        if (!function_exists('curl_init')) {
            throw new Exception(__('Apple Pay requires the PHP cURL extension on this server.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        $cert_file = wp_tempnam('easyauthnet-applepay-cert');
        $key_file = wp_tempnam('easyauthnet-applepay-key');

        if (!$cert_file || !$key_file) {
            throw new Exception(__('Unable to prepare the Apple Pay merchant certificate.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        try {
            // phpcs:disable WordPress.WP.AlternativeFunctions -- client-certificate TLS requires cURL; temp files hold the PEM material only for this request.
            @chmod($cert_file, 0600);
            @chmod($key_file, 0600);
            file_put_contents($cert_file, $this->merchant_identity_cert . "\n");
            file_put_contents($key_file, $this->merchant_identity_key . "\n");

            $ch = curl_init($validation_url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $payload,
                CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 30,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_SSLCERT => $cert_file,
                CURLOPT_SSLKEY => $key_file,
            ]);

            $body = curl_exec($ch);
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            $http_code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            // phpcs:enable WordPress.WP.AlternativeFunctions
        } finally {
            if (file_exists($cert_file)) {
                wp_delete_file($cert_file);
            }
            if (file_exists($key_file)) {
                wp_delete_file($key_file);
            }
        }

        if ($errno) {
            $this->log_debug('Apple validation cURL error ' . $errno . ': ' . $error);
            // 58 = problem with the local certificate.
            if (58 === $errno || 403 === $http_code) {
                throw new Exception(__('Apple rejected the Merchant Identity Certificate. Check the certificate and key in the Apple Pay settings.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            throw new Exception(__('Could not reach Apple Pay servers to validate the merchant session.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        $session = json_decode((string) $body, true);

        if ($http_code < 200 || $http_code >= 300 || !is_array($session) || empty($session['merchantSessionIdentifier'])) {
            $this->log_debug('Apple validation unexpected response (' . $http_code . '): ' . substr((string) $body, 0, 500));
            throw new Exception(__('Apple Pay merchant validation failed. Verify the Merchant ID, certificate and that this domain is verified with Apple.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        return $session;
    }

    protected function log_debug(string $message): void {
        if ('yes' !== $this->debug && !(defined('WP_DEBUG') && WP_DEBUG)) {
            return;
        }
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->debug('[ApplePay] ' . $message, ['source' => 'easyauthnet-authorizenet']);
        }
    }

    /* -------------------------------------------------------------------------
     *  EXPRESS: REGISTER + ENQUEUE WITH HTML
     * ---------------------------------------------------------------------- */

    public function register_express_assets() {
        wp_register_script(
                'easyauthnet-applepay-express',
                EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/applepay-express.js',
                ['jquery'],
                EASYAUTHNET_AUTHORIZENET_VERSION,
                true
        );
    }

    protected function maybe_enqueue_express_assets($context = 'cart') {
        static $localized = false;

        wp_enqueue_script('easyauthnet-applepay-express');

        if ($localized) {
            return;
        }
        $localized = true;

        $needs_shipping = (function_exists('WC') && WC()->cart) ? WC()->cart->needs_shipping() : false;

        wp_localize_script('easyauthnet-applepay-express', 'easyauthnet_applepay_express', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('easyauthnet_applepay_express'),
            'debug' => ((defined('WP_DEBUG') && WP_DEBUG) || 'yes' === $this->debug) ? 1 : 0,
            'merchantName' => $this->applepay_merchant_name,
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD',
            'countryCode' => (function_exists('WC') && WC()->countries) ? WC()->countries->get_base_country() : 'US',
            'supportedNetworks' => $this->get_supported_networks(),
            'needs_shipping' => $needs_shipping ? 1 : 0,
            'total' => (function_exists('WC') && WC()->cart) ? wc_format_decimal(WC()->cart->total, 2) : '0.00',
            'context' => (string) $context,
            'button' => [
                'label' => $this->express_button_label,
                'color' => $this->express_button_color,
                'shape' => $this->express_button_shape,
                'width' => $this->express_button_width,
                'height' => (int) $this->express_button_height_opt,
            ],
            'i18n' => [
                'not_ready' => __('Apple Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'failed' => __('Apple Pay Express could not be started. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'processing' => __('Processing your order…', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'no_shipping' => __('No shipping methods are available for this address.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
        ]);
    }

    protected function express_enabled_on(string $where): bool {
        if (empty($this->express_locations) || !is_array($this->express_locations)) {
            return false;
        }
        return in_array($where, $this->express_locations, true);
    }

    /**
     * Whether the Google Pay gateway renders the shared express container at
     * the given location. When it does, this gateway renders only its button
     * wrap (the JS moves it inside Google Pay's container) so shoppers see a
     * single "Express Checkout" area instead of two stacked ones.
     */
    protected function googlepay_renders_express(string $where): bool {
        if (!function_exists('WC') || !WC()->payment_gateways()) {
            return false;
        }
        $gateways = WC()->payment_gateways()->payment_gateways();
        $gpay = isset($gateways['easyauthnet_authorizenet_googlepay']) ? $gateways['easyauthnet_authorizenet_googlepay'] : null;
        if (!$gpay || !is_callable([$gpay, 'is_available']) || !$gpay->is_available()) {
            return false;
        }
        $locations = isset($gpay->express_locations) ? (array) $gpay->express_locations : [];
        return in_array($where, $locations, true);
    }

    public function render_top_checkout_page() {
        static $rendered_top = false;
        if ($rendered_top) {
            return;
        }
        $rendered_top = true;

        if (!function_exists('is_checkout') || !is_checkout()) {
            return;
        }
        if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
            return;
        }
        if (!$this->is_available()) {
            return;
        }
        if (!$this->express_enabled_on('checkout_top')) {
            return;
        }

        $this->maybe_enqueue_express_assets('checkout');

        $this->is_mobile = wp_is_mobile();
        $this->device_class = $this->is_mobile ? 'mobile' : 'desktop';
        $this->button_class = $this->device_class . ' responsive';
        $this->button_height = ($this->express_button_height_opt ?: 48);

        $width_class = ('auto' === $this->express_button_width) ? 'easyauthnet-btn-auto' : 'easyauthnet_full_width';

        $wrap = '<div class="easyauthnet-applepay-express-wrap checkout ' . esc_attr($this->button_class) . ' ' . esc_attr($width_class) . '" style="--button-height:' . (int) $this->button_height . 'px;min-height:' . (int) $this->button_height . 'px;display:none;"></div>';

        if ($this->googlepay_renders_express('checkout_top')) {
            // Google Pay already prints the Express Checkout fieldset; the JS
            // relocates this wrap inside it when Apple Pay is capable.
            echo $wrap; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
            return;
        }

        echo '<div class="easyauthnet-button-container easyauthnet-applepay-express-container ' . esc_attr($width_class) . '" style="display:none;">';
        echo '<fieldset>';
        echo '<legend class="express-title" style="margin: 0 auto; display:block;">' . esc_html__('Express Checkout', 'payment-gateway-for-authorize-net-for-woocommerce') . '</legend>';
        echo '<div class="easyauthnet_express_checkout_gateways">';
        echo '<div class="express_payment_method_ppcp ' . esc_attr($this->device_class) . '">';

        echo $wrap; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.

        echo '</div>';
        echo '</div>';
        echo '</fieldset>';
        echo '<span class="express-divider">' . esc_html__('Or continue below', 'payment-gateway-for-authorize-net-for-woocommerce') . '</span>';
        echo '</div>';
    }

    public function render_cart_bottom_container() {
        static $rendered = false;
        if ($rendered) {
            return;
        }
        $rendered = true;

        if (!function_exists('is_cart') || !is_cart()) {
            return;
        }
        if (!function_exists('WC') || !WC()->cart || WC()->cart->is_empty()) {
            return;
        }
        if (!$this->is_available()) {
            return;
        }
        if (!$this->express_enabled_on('cart')) {
            return;
        }

        $this->maybe_enqueue_express_assets('cart');

        $this->is_mobile = wp_is_mobile();
        $this->device_class = $this->is_mobile ? 'mobile' : 'desktop';
        $this->button_class = $this->device_class . ' responsive';
        $this->button_height = ($this->express_button_height_opt ?: 48);

        $width_class = ('auto' === $this->express_button_width) ? 'easyauthnet-btn-auto' : 'easyauthnet_full_width';

        if (!$this->googlepay_renders_express('cart')) {
            // Google Pay prints the "Or" separator when it renders; only add
            // our own when Apple Pay is the sole express method on the cart.
            echo '<div class="easyauthnet-proceed-to-checkout-button-separator easyauthnet-applepay-express-separator ' . esc_attr($this->button_class) . '" style="display:none;"><span>' . esc_html_x('Or', 'Important', 'payment-gateway-for-authorize-net-for-woocommerce') . '</span></div>';
        }
        echo '<div class="easyauthnet-applepay-express-wrap cart ' . esc_attr($this->button_class) . ' ' . esc_attr($width_class) . '" style="--button-height:' . (int) $this->button_height . 'px;min-height:' . (int) $this->button_height . 'px;display:none;"></div>';
    }

    /* -------------------------------------------------------------------------
     *  EXPRESS: ADDRESS HELPERS
     * ---------------------------------------------------------------------- */

    /**
     * Map an Apple Pay shipping contact (possibly redacted, pre-authorization)
     * onto the WooCommerce customer so shipping rates can be calculated.
     *
     * ApplePayPaymentContact fields: givenName, familyName, addressLines[],
     * locality, administrativeArea, postalCode, countryCode, country,
     * emailAddress, phoneNumber.
     */
    protected function map_applepay_contact_to_customer(array $contact): void {
        if (!function_exists('WC') || !WC()->customer) {
            return;
        }

        $addr = $this->normalize_applepay_contact($contact);

        // Shipping
        WC()->customer->set_shipping_country($addr['country']);
        WC()->customer->set_shipping_state($addr['state']);
        WC()->customer->set_shipping_city($addr['city']);
        WC()->customer->set_shipping_postcode($addr['postcode']);
        WC()->customer->set_shipping_address($addr['address_1']);
        WC()->customer->set_shipping_address_2($addr['address_2']);

        // Billing
        WC()->customer->set_billing_country($addr['country']);
        WC()->customer->set_billing_state($addr['state']);
        WC()->customer->set_billing_city($addr['city']);
        WC()->customer->set_billing_postcode($addr['postcode']);
        WC()->customer->set_billing_address($addr['address_1']);
        WC()->customer->set_billing_address_2($addr['address_2']);

        WC()->customer->save();
    }

    /**
     * Normalize an Apple Pay contact payload into the field shape WooCommerce
     * orders expect.
     */
    protected function normalize_applepay_contact(array $contact): array {
        $country = isset($contact['countryCode']) ? wc_strtoupper(wc_clean($contact['countryCode'])) : '';
        $state = isset($contact['administrativeArea']) ? wc_clean($contact['administrativeArea']) : '';
        $city = isset($contact['locality']) ? wc_clean($contact['locality']) : '';
        $postcode = isset($contact['postalCode']) ? wc_clean($contact['postalCode']) : '';

        $address1 = '';
        $address2 = '';

        if (!empty($contact['addressLines']) && is_array($contact['addressLines'])) {
            $address1 = wc_clean($contact['addressLines'][0] ?? '');
            $address2 = wc_clean($contact['addressLines'][1] ?? '');
        }

        return [
            'address_1' => $address1,
            'address_2' => $address2,
            'city' => $city,
            'state' => $state,
            'postcode' => $postcode,
            'country' => $country,
        ];
    }

    protected function contact_first_name(array $contact): string {
        return !empty($contact['givenName']) ? wc_clean((string) $contact['givenName']) : '';
    }

    protected function contact_last_name(array $contact): string {
        return !empty($contact['familyName']) ? wc_clean((string) $contact['familyName']) : '';
    }

    protected function set_order_addresses_from_applepay(WC_Order $order, array $shipping_contact, array $billing_contact): void {
        $first_name = $this->contact_first_name($shipping_contact);
        $last_name = $this->contact_last_name($shipping_contact);

        if ('' === $first_name && '' === $last_name) {
            $first_name = $this->contact_first_name($billing_contact);
            $last_name = $this->contact_last_name($billing_contact);
        }

        if ('' === $first_name && '' === $last_name) {
            $user_id = $order->get_user_id();
            if ($user_id) {
                $u = get_user_by('id', $user_id);
                if ($u) {
                    $first_name = (string) get_user_meta($user_id, 'first_name', true);
                    $last_name = (string) get_user_meta($user_id, 'last_name', true);
                    if ('' === $first_name && '' === $last_name) {
                        $first_name = $u->display_name ? $u->display_name : '';
                    }
                }
            }
        }

        if ('' === $first_name && '' === $last_name) {
            $first_name = __('Customer', 'payment-gateway-for-authorize-net-for-woocommerce');
        }

        $billing_first = $this->contact_first_name($billing_contact);
        $billing_last = $this->contact_last_name($billing_contact);
        if ('' === $billing_first && '' === $billing_last) {
            $billing_first = $first_name;
            $billing_last = $last_name;
        }

        // Shipping address — only when Apple Pay actually returned one. Carts
        // that don't require shipping won't have a shipping address.
        $ship = $this->normalize_applepay_contact($shipping_contact);
        if ('' !== $ship['country'] || '' !== $ship['address_1'] || '' !== $ship['postcode']) {
            $order->set_shipping_first_name($first_name);
            $order->set_shipping_last_name($last_name);
            $order->set_shipping_address_1($ship['address_1']);
            $order->set_shipping_address_2($ship['address_2']);
            $order->set_shipping_city($ship['city']);
            $order->set_shipping_state($ship['state']);
            $order->set_shipping_postcode($ship['postcode']);
            $order->set_shipping_country($ship['country']);
        }

        // Billing address — prefer the dedicated Apple Pay billing contact and
        // fall back to the shipping contact, so the order (and the
        // Authorize.Net billTo) carries a real address even for non-shipping
        // carts.
        $bill = $this->normalize_applepay_contact($billing_contact);
        if ('' === $bill['country'] && '' === $bill['address_1'] && '' === $bill['postcode']) {
            $bill = $ship;
        }

        if ('' !== $bill['country'] || '' !== $bill['address_1'] || '' !== $bill['postcode']) {
            $order->set_billing_first_name($billing_first);
            $order->set_billing_last_name($billing_last);
            $order->set_billing_address_1($bill['address_1']);
            $order->set_billing_address_2($bill['address_2']);
            $order->set_billing_city($bill['city']);
            $order->set_billing_state($bill['state']);
            $order->set_billing_postcode($bill['postcode']);
            $order->set_billing_country($bill['country']);
        }

        if (!empty($shipping_contact['phoneNumber'])) {
            $order->set_billing_phone(wc_clean((string) $shipping_contact['phoneNumber']));
        }
    }

    /* -------------------------------------------------------------------------
     *  EXPRESS: AJAX QUOTE
     * ---------------------------------------------------------------------- */

    /**
     * Totals + shipping methods for the Apple Pay sheet.
     *
     * Unlike Google Pay, Apple expects each shipping method's amount as its own
     * decimal field, so the response carries label and amount separately.
     */
    public function ajax_express_quote() {
        try {
            $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
            if (!wp_verify_nonce($nonce, 'easyauthnet_applepay_express')) {
                throw new Exception(__('Security verification failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (!function_exists('WC') || !WC()->cart) {
                throw new Exception(__('Cart not available.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (WC()->cart->is_empty()) {
                throw new Exception(__('Cart is empty.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Shipping contact JSON from the sheet (redacted before authorization).
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $contact_json = isset($_POST['shippingContact']) ? wp_kses_post(wp_unslash($_POST['shippingContact'])) : '';

            if ($contact_json) {
                $contact_arr = json_decode($contact_json, true);
                if (is_array($contact_arr)) {
                    $this->map_applepay_contact_to_customer($contact_arr);
                }
            }

            $selected_rate_id = isset($_POST['shipping_option_id']) ? sanitize_text_field(wp_unslash($_POST['shipping_option_id'])) : '';
            if ($selected_rate_id) {
                WC()->session->set('chosen_shipping_methods', [$selected_rate_id]);
            }

            WC()->cart->calculate_shipping();
            WC()->cart->calculate_totals();

            $shipping_options = [];
            $default_rate_id = '';

            if (WC()->cart->needs_shipping()) {
                $packages = WC()->shipping()->get_packages();
                $rates = !empty($packages[0]['rates']) ? $packages[0]['rates'] : [];

                $include_tax = WC()->cart->display_prices_including_tax();

                foreach ($rates as $rate_id => $rate) {
                    $rate_cost = (float) $rate->get_cost();
                    if ($include_tax) {
                        $rate_taxes = $rate->get_taxes();
                        if (is_array($rate_taxes)) {
                            $rate_cost += array_sum($rate_taxes);
                        }
                    }

                    $shipping_options[] = [
                        'id' => (string) $rate_id,
                        'label' => (string) $rate->get_label(),
                        'amount' => (string) wc_format_decimal($rate_cost, 2),
                        'detail' => '',
                    ];
                    if (!$default_rate_id) {
                        $default_rate_id = (string) $rate_id;
                    }
                }

                $chosen = WC()->session->get('chosen_shipping_methods', []);
                if ($selected_rate_id) {
                    $default_rate_id = $selected_rate_id;
                } elseif (!empty($chosen[0])) {
                    $default_rate_id = (string) $chosen[0];
                }

                if ($default_rate_id) {
                    $exists = false;
                    foreach ($shipping_options as $opt) {
                        if ($opt['id'] === $default_rate_id) {
                            $exists = true;
                            break;
                        }
                    }
                    if (!$exists && !empty($shipping_options[0]['id'])) {
                        $default_rate_id = $shipping_options[0]['id'];
                    }
                }

                // Apple applies the first listed method by default: put the
                // default first so sheet selection and server totals agree.
                if ($default_rate_id && !empty($shipping_options)) {
                    usort($shipping_options, function ($a, $b) use ($default_rate_id) {
                        if ($a['id'] === $default_rate_id) {
                            return -1;
                        }
                        if ($b['id'] === $default_rate_id) {
                            return 1;
                        }
                        return 0;
                    });
                }
            }

            // Whether shipping selection is actually mandatory. Mirrors the
            // Google Pay quote: if the store has no shipping methods configured
            // at all, WooCommerce still allows the order through.
            $needs_shipping = WC()->cart->needs_shipping();
            $has_methods = function_exists('wc_get_shipping_method_count')
                ? (wc_get_shipping_method_count(true, true) > 0)
                : true;
            $shipping_required = $needs_shipping && $has_methods;

            if ($shipping_required && empty($shipping_options) && $contact_json) {
                throw new Exception(__('No shipping methods are available for this address.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            wp_send_json_success([
                'total' => (string) wc_format_decimal(WC()->cart->total, 2),
                'currency' => function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'USD',
                'shipping_options' => $shipping_options,
                'default_shipping_option_id' => (string) $default_rate_id,
                'shipping_required' => $shipping_required ? 1 : 0,
            ]);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }
    }

    /* -------------------------------------------------------------------------
     *  EXPRESS: AJAX PAY
     * ---------------------------------------------------------------------- */

    public function ajax_express_pay() {
        try {
            $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
            if (!wp_verify_nonce($nonce, 'easyauthnet_applepay_express')) {
                throw new Exception(__('Security verification failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (!function_exists('WC') || !WC()->cart) {
                throw new Exception(__('Cart not available.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (WC()->cart->is_empty()) {
                throw new Exception(__('Cart is empty.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Token generated by frontend JS (base64 of the Apple paymentData).
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';

            $token = trim(preg_replace('/\s+/', '', $token));
            if ('' === $token) {
                throw new Exception(__('Missing Apple Pay token.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';

            /**
             * Shipping contact (JSON) — the full, unredacted contact Apple
             * returns on authorization.
             */
            $shipping_contact = [];
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            if (isset($_POST['shippingContact'])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON payload validated via json_decode().
                $decoded = json_decode(wp_unslash($_POST['shippingContact']), true);
                if (is_array($decoded)) {
                    $shipping_contact = $decoded;
                    $this->map_applepay_contact_to_customer($shipping_contact);
                }
            }

            /**
             * Billing contact (JSON). Apple returns it whenever
             * requiredBillingContactFields includes postalAddress, so the order
             * carries a real billing address even when the cart needs no
             * shipping.
             */
            $billing_contact = [];
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            if (isset($_POST['billingContact'])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON payload validated via json_decode().
                $decoded = json_decode(wp_unslash($_POST['billingContact']), true);
                if (is_array($decoded)) {
                    $billing_contact = $decoded;
                }
            }

            if ('' === $email && !empty($shipping_contact['emailAddress'])) {
                $email = sanitize_email((string) $shipping_contact['emailAddress']);
            }

            $selected_rate_id = isset($_POST['shipping_option_id']) ? sanitize_text_field(wp_unslash($_POST['shipping_option_id'])) : '';
            if ($selected_rate_id) {
                WC()->session->set('chosen_shipping_methods', [$selected_rate_id]);
            }

            WC()->cart->calculate_shipping();
            WC()->cart->calculate_totals();

            $order = wc_create_order();
            if (!$order) {
                throw new Exception(__('Unable to create order.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            foreach (WC()->cart->get_cart() as $cart_item_key => $values) {
                $product = $values['data'];
                $qty = (int) ($values['quantity'] ?? 0);
                if (!$product || $qty < 1) {
                    continue;
                }

                $order->add_product($product, $qty, [
                    'variation' => $values['variation'] ?? [],
                    'totals' => [
                        'subtotal' => $values['line_subtotal'] ?? 0,
                        'subtotal_tax' => $values['line_subtotal_tax'] ?? 0,
                        'total' => $values['line_total'] ?? 0,
                        'tax' => $values['line_tax'] ?? 0,
                        'tax_data' => $values['line_tax_data'] ?? [],
                    ],
                ]);
            }

            foreach (WC()->cart->get_fees() as $fee) {
                $item = new WC_Order_Item_Fee();
                $item->set_name($fee->name);
                $item->set_amount($fee->amount);
                $item->set_total($fee->total);
                $item->set_tax_class($fee->tax_class);
                $item->set_tax_status($fee->taxable ? 'taxable' : 'none');
                $item->set_total_tax($fee->total_tax);
                $item->set_taxes(['total' => $fee->tax_data ?? []]);
                $order->add_item($item);
            }

            $coupons = WC()->cart->get_coupons();
            if (!empty($coupons)) {
                foreach ($coupons as $code => $coupon) {
                    $c_item = new WC_Order_Item_Coupon();
                    $c_item->set_code($code);
                    $c_item->set_discount(WC()->cart->get_coupon_discount_amount($code));
                    $c_item->set_discount_tax(WC()->cart->get_coupon_discount_tax_amount($code));
                    $order->add_item($c_item);
                }
            }

            if (WC()->cart->needs_shipping()) {
                $packages = WC()->shipping()->get_packages();
                $chosen = WC()->session->get('chosen_shipping_methods', []);
                if (!empty($packages[0]['rates']) && !empty($chosen[0])) {
                    $rate_id = (string) $chosen[0];
                    if (isset($packages[0]['rates'][$rate_id])) {
                        $order->add_shipping($packages[0]['rates'][$rate_id]);
                    }
                }
            }

            if (!empty($shipping_contact) || !empty($billing_contact)) {
                $this->set_order_addresses_from_applepay($order, $shipping_contact, $billing_contact);
            }

            if ($email) {
                $order->set_billing_email($email);
            }

            $order->set_currency(function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD');
            $order->set_shipping_total(WC()->cart->get_shipping_total());
            $order->set_discount_total(WC()->cart->get_discount_total());
            $order->set_discount_tax(WC()->cart->get_discount_tax());
            $order->set_cart_tax(WC()->cart->get_cart_contents_tax());
            $order->set_shipping_tax(WC()->cart->get_shipping_tax());
            $order->set_total(WC()->cart->total);

            $order->update_meta_data('_easyauthnet_express_checkout', 'applepay');
            $order->set_payment_method($this);
            $order->save();

            $opaque_token = [
                'dataDescriptor' => 'COMMON.APPLE.INAPP.PAYMENT',
                'dataValue' => $token,
            ];

            $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_transaction(
                            $order,
                            $opaque_token,
                            [
                                'transaction_type' => $this->transaction_type,
                                'statement_descriptor' => '',
                            ]
            );

            if (is_wp_error($response)) {
                throw new Exception($response->get_error_message() ?: __('Apple Pay payment failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $trans_id = '';
            if (is_array($response)) {
                $trans_id = $response['trans_id'] ?? ($response['transaction_id'] ?? ($response['transId'] ?? ''));
            }

            if (!$trans_id) {
                throw new Exception(__('Transaction failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Held for review by Authorize.Net: charge_transaction() has already
            // put the order on hold with a note. The customer still lands on the
            // order-received page - the payment did go through - but the order
            // is not marked paid until the merchant approves the review.
            if (!EASYAUTHNET_AuthorizeNet_API_Handler::is_order_held_for_review($order)) {
                $order->payment_complete($trans_id);
                $order->add_order_note(__('Apple Pay Express payment successful (Authorize.Net).', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            WC()->cart->empty_cart();

            wp_send_json_success([
                'redirect' => $order->get_checkout_order_received_url(),
                'order_id' => $order->get_id(),
            ]);
        } catch (Exception $e) {
            wp_send_json_error(['message' => $e->getMessage()], 400);
        }
    }

    /* -------------------------------------------------------------------------
     *  ENV + PRIME CREDS
     * ---------------------------------------------------------------------- */

    protected function get_main_gateway_environment() {
        $settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $env = isset($settings['environment']) ? (string) $settings['environment'] : 'sandbox';
        return in_array($env, ['sandbox', 'live'], true) ? $env : 'sandbox';
    }

    protected function prime_api_credentials_from_main_gateway() {
        if (!class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
            return;
        }

        $settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $env = isset($settings['environment']) ? (string) $settings['environment'] : 'sandbox';

        $api_login_id = '';
        $transaction_key = '';

        if ('live' === $env) {
            $api_login_id = isset($settings['live_api_login_id']) ? (string) $settings['live_api_login_id'] : '';
            $transaction_key = isset($settings['live_transaction_key']) ? (string) $settings['live_transaction_key'] : '';
        } else {
            $api_login_id = isset($settings['sandbox_api_login_id']) ? (string) $settings['sandbox_api_login_id'] : '';
            $transaction_key = isset($settings['sandbox_transaction_key']) ? (string) $settings['sandbox_transaction_key'] : '';
        }

        if (method_exists('EASYAUTHNET_AuthorizeNet_API_Handler', 'prime_runtime_credentials')) {
            EASYAUTHNET_AuthorizeNet_API_Handler::prime_runtime_credentials($env, $api_login_id, $transaction_key);
        }
    }

    protected function easyauthnet_get_context_currency(): string {
        $order_id = absint(get_query_var('order-pay'));
        if ($order_id > 0) {
            $order = wc_get_order($order_id);
            if ($order) {
                return strtoupper((string) $order->get_currency());
            }
        }
        return strtoupper(function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'USD');
    }

    protected function easyauthnet_get_store_currency(): string {
        return strtoupper(function_exists('get_woocommerce_currency') ? (string) get_woocommerce_currency() : 'USD');
    }

    /**
     * Apple Pay allowed currencies.
     * Default: USD only (processor dependent).
     *
     * Filter: easyauthnet_authorizenet_applepay_allowed_currencies
     */
    protected function easyauthnet_applepay_allowed_currencies(): array {
        $default = ['USD'];
        $allowed = apply_filters('easyauthnet_authorizenet_applepay_allowed_currencies', $default, $this);

        if (!is_array($allowed)) {
            $allowed = $default;
        }

        $allowed = array_values(array_unique(array_filter(array_map(function ($c) {
                                    $c = strtoupper((string) $c);
                                    return preg_match('/^[A-Z]{3}$/', $c) ? $c : '';
                                }, $allowed))));

        return $allowed ?: $default;
    }

    protected function easyauthnet_applepay_is_currency_allowed(string $currency): bool {
        $currency = strtoupper((string) $currency);
        // Never offer a currency Authorize.Net cannot process.
        if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                && !EASYAUTHNET_AuthorizeNet_API_Handler::is_currency_supported($currency)) {
            return false;
        }
        return in_array($currency, $this->easyauthnet_applepay_allowed_currencies(), true);
    }

    public function easyauthnet_applepay_admin_currency_notice() {
        if (!is_admin() || $this->enabled !== 'yes') {
            return;
        }

        static $rendered = false;
        if ($rendered) {
            return;
        }
        $rendered = true;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';

        if ($page !== 'wc-settings' || $section !== $this->id) {
            return;
        }

        $store = $this->easyauthnet_get_store_currency();
        if ($this->easyauthnet_applepay_is_currency_allowed($store)) {
            return;
        }

        $allowed = implode(', ', $this->easyauthnet_applepay_allowed_currencies());

        echo '<div class="notice notice-warning"><p>' .
        esc_html(sprintf(
                        /* translators: 1: gateway title, 2: store currency, 3: allowed currencies */
                        __('%1$s is enabled but your store currency is %2$s. This payment method will be hidden unless currency is one of: %3$s.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        $this->get_title(),
                        $store,
                        $allowed
                )) .
        '</p></div>';
    }

    public function easyauthnet_applepay_missing_main_creds_notice() {
        static $rendered = false;

        if ($rendered || !is_admin()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';

        if ($page !== 'wc-settings' || $section !== $this->id) {
            return;
        }

        if (class_exists('EASYAUTHNET_AuthorizeNet_Gateway') && method_exists('EASYAUTHNET_AuthorizeNet_Gateway', 'easyauthnet_get_missing_creds_notice_html')) {
            $html = EASYAUTHNET_AuthorizeNet_Gateway::easyauthnet_get_missing_creds_notice_html($section);
            if ($html) {
                $rendered = true;
                echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML built above.
            }
        }
    }
}
