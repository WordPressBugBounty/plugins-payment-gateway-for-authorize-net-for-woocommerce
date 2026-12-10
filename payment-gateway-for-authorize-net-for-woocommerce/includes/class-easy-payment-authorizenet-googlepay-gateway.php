<?php

if (!defined('ABSPATH')) {
    exit;
}

class EASYAUTHNET_AuthorizeNet_GooglePay_Gateway extends WC_Payment_Gateway {

    const TOKEN_FIELD = 'easyauthnet_authorizenet_googlepay_token';

    public $enabled;
    public $title;
    public $description;
    public $debug;
    public $transaction_type;
    public $googlepay_gateway_id;
    public $googlepay_merchant_name;
    public $google_merchant_id;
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
        $this->id = 'easyauthnet_authorizenet_googlepay';
        $this->method_title = __('Authorize.Net Google Pay - By Easy Payment', 'payment-gateway-for-authorize-net-for-woocommerce');
        $this->has_fields = true;
        $this->order_button_text = __('Pay with Google Pay', 'payment-gateway-for-authorize-net-for-woocommerce');

        $this->supports = [
            'products',
            'refunds',
        ];

        $this->init_form_fields();
        $this->init_settings();
        $this->maybe_prime_googlepay_gateway_id_for_display();
        $this->init_properties();

        $this->init_hooks();
        $this->prime_api_credentials_from_main_gateway();
    }

    /**
     * Global hooks: registered once per request, not once per instance. This
     * gateway used to be constructed three times (the WooCommerce registry
     * plus the two Blocks integrations), which rendered the express button
     * containers and processed every settings save once per instance.
     */
    protected function init_hooks() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);

        // Classic checkout Google Pay.
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);

        // Express: register early; enqueue when HTML wrapper is printed.
        add_action('wp_enqueue_scripts', [$this, 'register_express_assets'], 5);

        // Express placement.
        add_action('woocommerce_proceed_to_checkout', [$this, 'render_cart_bottom_container'], 25);
        add_action('woocommerce_before_checkout_form', [$this, 'render_top_checkout_page'], 10);

        // Express AJAX endpoints.
        add_action('wp_ajax_nopriv_easyauthnet_gpay_express_quote', [$this, 'ajax_express_quote']);
        add_action('wp_ajax_easyauthnet_gpay_express_quote', [$this, 'ajax_express_quote']);
        add_action('wp_ajax_nopriv_easyauthnet_gpay_express_pay', [$this, 'ajax_express_pay']);
        add_action('wp_ajax_easyauthnet_gpay_express_pay', [$this, 'ajax_express_pay']);
        add_action('admin_notices', [$this, 'easyauthnet_googlepay_admin_currency_notice']);
        add_action('woocommerce_settings_api_sanitized_fields_' . $this->id, [$this, 'validate_admin_settings'], 9, 1);
        add_action('admin_notices', [$this, 'easyauthnet_googlepay_missing_main_creds_notice']);
    }

    public function process_admin_options() {
        // Save the posted settings first
        $saved = parent::process_admin_options();

        if (!$saved) {
            return $saved;
        }

        // Determine current env from main gateway
        $main = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $env = (isset($main['environment']) && (string) $main['environment'] === 'live') ? 'live' : 'sandbox';

        $opt_name = 'woocommerce_' . $this->id . '_settings';
        $settings = get_option($opt_name, []);
        if (!is_array($settings)) {
            $settings = [];
        }

        // Whatever user entered in visible field
        $gw_id = isset($settings['googlepay_gateway_id']) ? trim((string) $settings['googlepay_gateway_id']) : '';

        // Store into env-specific key
        $env_key = ($env === 'live') ? 'googlepay_gateway_id_live' : 'googlepay_gateway_id_sandbox';

        if ($gw_id !== '') {
            $settings[$env_key] = $gw_id;
        }

        // Save back
        update_option($opt_name, $settings, false);

        return $saved;
    }

    protected function maybe_prime_googlepay_gateway_id_for_display(): void {
        // If the main field already has a value, keep it.
        $current = isset($this->settings['googlepay_gateway_id']) ? trim((string) $this->settings['googlepay_gateway_id']) : '';

        if ($current !== '') {
            return;
        }

        // Pull env-specific value from stored settings.
        $env_val = $this->get_env_specific_gateway_id();
        if ($env_val === '') {
            return;
        }

        // Populate runtime settings so the UI field shows it.
        $this->settings['googlepay_gateway_id'] = $env_val;
    }

    public function validate_admin_settings($settings) {
        static $ran = false;

        $gw_id = isset($settings['googlepay_gateway_id']) ? trim((string) $settings['googlepay_gateway_id']) : '';
        $enabled = isset($settings['enabled']) ? (string) $settings['enabled'] : 'no';

        // ✅ Only validate when user tries to enable
        if ($enabled !== 'yes') {
            return $settings;
        }

        // If Woo calls this twice, still force-disable when empty (but only if enabling).
        if ($ran) {
            if ($gw_id === '') {
                $settings['enabled'] = 'no';
            }
            return $settings;
        }

        $ran = true;

        if ($gw_id === '') {
            WC_Admin_Settings::add_error(
                    __('Payment Gateway ID is required to enable Google Pay.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );

            $settings['enabled'] = 'no';
        }

        // Soft warning when going live without a Google Merchant ID.
        $main = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $env = (isset($main['environment']) && (string) $main['environment'] === 'live') ? 'live' : 'sandbox';
        $google_mid = isset($settings['google_merchant_id']) ? trim((string) $settings['google_merchant_id']) : '';

        if ($env === 'live' && $google_mid === '') {
            WC_Admin_Settings::add_message(
                __('Heads up: Google Pay Merchant ID is empty. Live transactions will fail with OR_BIBED_11 until you enter the Merchant ID issued by Google Pay & Wallet Console (https://pay.google.com/business/console).', 'payment-gateway-for-authorize-net-for-woocommerce')
            );
        }

        return $settings;
    }

    /* -------------------------------------------------------------------------
     *  PROPERTIES / SETTINGS UI
     * ---------------------------------------------------------------------- */

    protected function init_properties() {
        $this->enabled = $this->get_option('enabled', 'no');
        $this->title = $this->get_option('title', __('Google Pay', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->description = $this->get_option('description', __('Pay securely using Google Pay.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->debug = $this->get_option('debug', 'yes');
        $this->transaction_type = $this->get_option('transaction_type', 'auth_capture');
        $this->googlepay_gateway_id = trim((string) $this->get_option('googlepay_gateway_id', ''));

        if ($this->googlepay_gateway_id === '') {
            $this->googlepay_gateway_id = $this->get_env_specific_gateway_id();
        }

        $this->googlepay_merchant_name = trim((string) $this->get_option('googlepay_merchant_name', get_bloginfo('name')));
        $this->google_merchant_id = trim((string) $this->get_option('google_merchant_id', ''));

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

    protected function get_env_specific_gateway_id(): string {
        $main = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $env = isset($main['environment']) && (string) $main['environment'] === 'live' ? 'live' : 'sandbox';

        $settings = get_option('woocommerce_' . $this->id . '_settings', []);
        if (!is_array($settings)) {
            $settings = [];
        }

        $key = ($env === 'live') ? 'googlepay_gateway_id_live' : 'googlepay_gateway_id_sandbox';
        $val = isset($settings[$key]) ? trim((string) $settings[$key]) : '';

        return $val;
    }

    public function init_form_fields() {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable Google Pay', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'description' => __(
                        'Make sure Google Pay is enabled in your Authorize.Net account under Account → Digital Payment Solutions.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                ),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __('Title shown at checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => __('Google Pay', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
            ],
            'description' => [
                'title' => __('Description', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'textarea',
                'css' => 'width: 400px;',
                'description' => __('This controls the text shown below the title during checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => __('Pay securely using Google Pay.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'googlepay_gateway_id' => [
                'title' => __('Gateway ID', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __(
                        'You can find it in the Authorize.Net dashboard by clicking your profile icon in the top-right corner.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                ),
                'default' => $this->googlepay_gateway_id,
                'desc_tip' => false,
            ],
            'google_merchant_id' => [
                'title' => __('Google Pay Merchant ID', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => sprintf(
                    /* translators: %s: link to Google Pay & Wallet Console */
                    __(
                        'Required for live transactions only. Get it from the %s. Not the same as the Gateway ID above. Leave empty for sandbox.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                    ),
                    '<a href="https://pay.google.com/business/console" target="_blank" rel="noopener noreferrer">' .
                    esc_html__('Google Pay & Wallet Console', 'payment-gateway-for-authorize-net-for-woocommerce') .
                    '</a>'
                ),
                'default'  => '',
                'desc_tip' => false,
            ],
            'express_locations' => [
                'title' => __('Display Google Pay Button On', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'css' => 'min-width: 350px;',
                'description' => __('Choose where the Google Pay express button appears.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => array('cart', 'checkout_top'),
                'options' => [
                    'cart' => __('Cart', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'checkout_top' => __('Express Checkout', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
            ],
            // ---------- Express Checkout settings (multiselect placement + shared button options) ----------
            'section_checkout' => [
                'title' => __('Additional Settings', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'class' => 'easyauthnet-authorizenet-collapsible-section',
            ],
            'googlepay_merchant_name' => [
                'title' => __('Merchant Name', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __('Displayed inside the Google Pay sheet.', 'payment-gateway-for-authorize-net-for-woocommerce'),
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
                'description' => __('Text and call-to-action shown on the Google Pay button.', 'payment-gateway-for-authorize-net-for-woocommerce'),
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
            // ---------- /Express Checkout settings ----------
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

        // keep your existing merchant/credentials checks
        if (empty($this->googlepay_gateway_id)) {
            return false;
        }

        $currency = $this->easyauthnet_get_context_currency();
        if (!$this->easyauthnet_googlepay_is_currency_allowed($currency)) {
            return false;
        }

        return parent::is_available();
    }

    /* -------------------------------------------------------------------------
     *  CLASSIC CHECKOUT (payment method inside Woo checkout)
     * ---------------------------------------------------------------------- */

    public function payment_fields() {
        if ($this->description) {
            echo wp_kses_post(wpautop($this->description));
        }

        echo '<input type="hidden" name="' . esc_attr(self::TOKEN_FIELD) . '" id="' . esc_attr(self::TOKEN_FIELD) . '" value="" />';

        wp_nonce_field('easyauthnet_authorizenet_googlepay_nonce', 'easyauthnet_authorizenet_googlepay_nonce');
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

        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Third-party script, version controlled by Authorize.Net
        wp_enqueue_script('google-pay-js', 'https://pay.google.com/gp/p/js/pay.js', [], null, true);

        wp_enqueue_script(
                'easyauthnet-googlepay-handler',
                EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/googlepay-handler.js',
                ['jquery', 'google-pay-js'],
                EASYAUTHNET_AUTHORIZENET_VERSION,
                true
        );

        wp_localize_script(
                'easyauthnet-googlepay-handler',
                'easyauthnet_googlepay_params',
                [
                    'debug' => ((defined('WP_DEBUG') && WP_DEBUG) || 'yes' === $this->debug) ? 1 : 0,
                    'total' => number_format((float) $this->easyauthnet_get_order_total(), 2, '.', ''),
                    'nonce' => wp_create_nonce('easyauthnet_googlepay_total'),
                    'gateway_id' => $this->id,
                    'token_field' => self::TOKEN_FIELD,
                    'merchantName' => $this->googlepay_merchant_name,
                    'gatewayMerchantId' => $this->googlepay_gateway_id,
                    'googleMerchantId' => $this->google_merchant_id,
                    'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD',
                    'countryCode' => (function_exists('WC') && WC()->countries) ? WC()->countries->get_base_country() : 'US',
                    'environment' => $this->get_main_gateway_environment(),
                    'i18n' => [
                        'not_ready' => __('Google Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        'failed' => __('Google Pay payment could not be started. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    ],
                ]
        );
    }

    public function validate_fields() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (isset($_POST['easyauthnet_authorizenet_googlepay_nonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_googlepay_nonce']));
            if (!wp_verify_nonce($nonce, 'easyauthnet_authorizenet_googlepay_nonce')) {
                wc_add_notice(__('Security verification failed. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'), 'error');
                return false;
            }
        }
        $currency = $this->easyauthnet_get_context_currency();
        if (!$this->easyauthnet_googlepay_is_currency_allowed($currency)) {
            wc_add_notice(
                sprintf(
                    /* translators: %s is a currency code like USD. */
                    __('Google Pay is not available for %s transactions.', 'payment-gateway-for-authorize-net-for-woocommerce'),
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
            wc_add_notice(__('Please complete Google Pay authorization.', 'payment-gateway-for-authorize-net-for-woocommerce'), 'error');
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
                        'Unexpected error during Google Pay payment processing: ' . $detail . ' ' . $e->getTraceAsString(),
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
                $token = isset($_POST[self::TOKEN_FIELD]) ? sanitize_text_field(wp_unslash($_POST[self::TOKEN_FIELD])) : '';
                $token = is_string($token) ? trim($token) : '';
                $token = preg_replace('/\s+/', '', $token);
            }

            if (empty($token)) {
                throw new Exception(__('Missing Google Pay token.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $opaque_token = [
                'dataDescriptor' => 'COMMON.GOOGLE.INAPP.PAYMENT',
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
                $order->add_order_note(__('Google Pay payment successful (Authorize.Net).', 'payment-gateway-for-authorize-net-for-woocommerce'));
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
     *  EXPRESS: REGISTER + ENQUEUE WITH HTML
     * ---------------------------------------------------------------------- */

    public function register_express_assets() {
        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Third-party script, version controlled by Authorize.Net
        wp_register_script('google-pay-js', 'https://pay.google.com/gp/p/js/pay.js', [], null, true);

        wp_register_script(
                'easyauthnet-googlepay-express',
                EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/googlepay-express.js',
                ['jquery', 'google-pay-js'],
                EASYAUTHNET_AUTHORIZENET_VERSION,
                true
        );
    }

    protected function maybe_enqueue_express_assets($context = 'cart') {
        static $localized = false;

        wp_enqueue_script('google-pay-js');
        wp_enqueue_script('easyauthnet-googlepay-express');

        if ($localized) {
            return;
        }
        $localized = true;

        $needs_shipping = (function_exists('WC') && WC()->cart) ? WC()->cart->needs_shipping() : false;

        wp_localize_script('easyauthnet-googlepay-express', 'easyauthnet_gpay_express', [
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('easyauthnet_gpay_express'),
            'debug' => ((defined('WP_DEBUG') && WP_DEBUG) || 'yes' === $this->debug) ? 1 : 0,
            'environment' => ('live' === $this->get_main_gateway_environment()) ? 'PRODUCTION' : 'TEST',
            'merchantName' => $this->googlepay_merchant_name,
            'gatewayMerchantId' => $this->googlepay_gateway_id,
            'googleMerchantId' => $this->google_merchant_id,
            'currency' => function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD',
            'countryCode' => (function_exists('WC') && WC()->countries) ? WC()->countries->get_base_country() : 'US',
            'needs_shipping' => $needs_shipping ? 1 : 0,
            'context' => (string) $context,
            'button' => [
                'label' => $this->express_button_label,
                'color' => $this->express_button_color,
                'shape' => $this->express_button_shape,
                'width' => $this->express_button_width,
                'height' => (int) $this->express_button_height_opt,
            ],
            'i18n' => [
                'not_ready' => __('Google Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'failed' => __('Google Pay Express could not be started. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'processing' => __('Processing your order…', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
        ]);
    }

    protected function express_enabled_on(string $where): bool {
        if (empty($this->express_locations) || !is_array($this->express_locations)) {
            return false;
        }
        return in_array($where, $this->express_locations, true);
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

        echo '<div class="easyauthnet-button-container ' . esc_attr($width_class) . '">';
        echo '<fieldset>';
        echo '<legend class="express-title" style="margin: 0 auto; display:block;">' . esc_html__('Express Checkout', 'payment-gateway-for-authorize-net-for-woocommerce') . '</legend>';
        echo '<div class="easyauthnet_express_checkout_gateways">';
        echo '<div class="express_payment_method_ppcp ' . esc_attr($this->device_class) . '">';

        echo '<div class="easyauthnet-gpay-express-wrap checkout ' . esc_attr($this->button_class) . ' ' . esc_attr($width_class) . '" style="--button-height:' . (int) $this->button_height . 'px;min-height:' . (int) $this->button_height . 'px;"></div>';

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

        echo '<div class="easyauthnet-proceed-to-checkout-button-separator ' . esc_attr($this->button_class) . '"><span>' . esc_html_x('Or', 'Important', 'payment-gateway-for-authorize-net-for-woocommerce') . '</span></div>';
        echo '<div class="easyauthnet-gpay-express-wrap cart ' . esc_attr($this->button_class) . ' ' . esc_attr($width_class) . '" style="--button-height:' . (int) $this->button_height . 'px;min-height:' . (int) $this->button_height . 'px;"></div>';
    }

    /* -------------------------------------------------------------------------
     *  EXPRESS: ADDRESS HELPERS
     * ---------------------------------------------------------------------- */

    /**
     * Parse a name value from the Google Pay express payload. Accepts either a
     * JSON object {"firstName":"…","lastName":"…"} or a plain "First Last" string.
     */
    protected function parse_gpay_name($raw): array {
        $result = ['firstName' => '', 'lastName' => ''];

        if (!is_string($raw)) {
            return $result;
        }

        $raw = trim($raw);
        if ('' === $raw) {
            return $result;
        }

        if ('{' === $raw[0]) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $result['firstName'] = isset($decoded['firstName']) ? sanitize_text_field((string) $decoded['firstName']) : '';
                $result['lastName'] = isset($decoded['lastName']) ? sanitize_text_field((string) $decoded['lastName']) : '';
                return $result;
            }
        }

        $clean = sanitize_text_field($raw);
        $parts = preg_split('/\s+/', $clean, 2);
        if (is_array($parts)) {
            $result['firstName'] = $parts[0] ?? '';
            $result['lastName'] = $parts[1] ?? '';
        }

        return $result;
    }

    protected function map_gpay_address_to_customer(array $addr): void {
        if (!function_exists('WC') || !WC()->customer) {
            return;
        }

        $country = isset($addr['countryCode']) ? sanitize_text_field($addr['countryCode']) : '';
        $state = isset($addr['administrativeArea']) ? sanitize_text_field($addr['administrativeArea']) : '';
        $city = isset($addr['locality']) ? sanitize_text_field($addr['locality']) : '';
        $postcode = isset($addr['postalCode']) ? sanitize_text_field($addr['postalCode']) : '';

        $address1 = '';
        $address2 = '';

        if (!empty($addr['address1'])) {
            $address1 = sanitize_text_field($addr['address1']);
        } elseif (!empty($addr['addressLines']) && is_array($addr['addressLines'])) {
            $address1 = sanitize_text_field($addr['addressLines'][0] ?? '');
            $address2 = sanitize_text_field($addr['addressLines'][1] ?? '');
        }
        if (!empty($addr['address2'])) {
            $address2 = sanitize_text_field($addr['address2']);
        }

        // Shipping
        WC()->customer->set_shipping_country($country);
        WC()->customer->set_shipping_state($state);
        WC()->customer->set_shipping_city($city);
        WC()->customer->set_shipping_postcode($postcode);
        WC()->customer->set_shipping_address($address1);
        WC()->customer->set_shipping_address_2($address2);

        // Billing
        WC()->customer->set_billing_country($country);
        WC()->customer->set_billing_state($state);
        WC()->customer->set_billing_city($city);
        WC()->customer->set_billing_postcode($postcode);
        WC()->customer->set_billing_address($address1);
        WC()->customer->set_billing_address_2($address2);

        WC()->customer->save();
    }

    /**
     * Normalize a Google Pay address payload (shipping or billing) into the
     * field shape WooCommerce orders expect.
     */
    protected function normalize_gpay_address(array $addr): array {
        $country = isset($addr['countryCode']) ? wc_strtoupper(wc_clean($addr['countryCode'])) : '';
        $state = isset($addr['administrativeArea']) ? wc_clean($addr['administrativeArea']) : '';
        $city = isset($addr['locality']) ? wc_clean($addr['locality']) : '';
        $postcode = isset($addr['postalCode']) ? wc_clean($addr['postalCode']) : '';

        $address1 = '';
        $address2 = '';

        if (!empty($addr['address1'])) {
            $address1 = wc_clean($addr['address1']);
        } elseif (!empty($addr['addressLines']) && is_array($addr['addressLines'])) {
            $address1 = wc_clean($addr['addressLines'][0] ?? '');
            $address2 = wc_clean($addr['addressLines'][1] ?? '');
        }
        if (!empty($addr['address2'])) {
            $address2 = wc_clean($addr['address2']);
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

    protected function set_order_addresses_from_gpay(WC_Order $order, array $addr, array $name = [], array $billing_name = [], array $billing_addr = []): void {
        $first_name = !empty($name['firstName']) ? wc_clean($name['firstName']) : '';
        $last_name = !empty($name['lastName']) ? wc_clean($name['lastName']) : '';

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

        $billing_first = !empty($billing_name['firstName']) ? wc_clean($billing_name['firstName']) : $first_name;
        $billing_last = !empty($billing_name['lastName']) ? wc_clean($billing_name['lastName']) : $last_name;

        // Shipping address — only when Google Pay actually returned one. Carts
        // that don't require shipping won't have a shipping address.
        if (!empty($addr)) {
            $ship = $this->normalize_gpay_address($addr);

            $order->set_shipping_first_name($first_name);
            $order->set_shipping_last_name($last_name);
            $order->set_shipping_address_1($ship['address_1']);
            $order->set_shipping_address_2($ship['address_2']);
            $order->set_shipping_city($ship['city']);
            $order->set_shipping_state($ship['state']);
            $order->set_shipping_postcode($ship['postcode']);
            $order->set_shipping_country($ship['country']);
        }

        // Billing address — prefer the dedicated Google Pay billing address and
        // fall back to the shipping address when it isn't available. Always set
        // so the order (and the Authorize.Net billTo) carries a real address,
        // even for non-shipping carts.
        $bill = [];
        if (!empty($billing_addr)) {
            $bill = $this->normalize_gpay_address($billing_addr);
        } elseif (!empty($addr)) {
            $bill = $this->normalize_gpay_address($addr);
        }

        if (!empty($bill)) {
            $order->set_billing_first_name($billing_first);
            $order->set_billing_last_name($billing_last);
            $order->set_billing_address_1($bill['address_1']);
            $order->set_billing_address_2($bill['address_2']);
            $order->set_billing_city($bill['city']);
            $order->set_billing_state($bill['state']);
            $order->set_billing_postcode($bill['postcode']);
            $order->set_billing_country($bill['country']);
        }
    }

    /* -------------------------------------------------------------------------
     *  EXPRESS: AJAX QUOTE
     * ---------------------------------------------------------------------- */

    public function ajax_express_quote() {
        try {
            $nonce = isset($_POST['nonce']) ? sanitize_text_field(wp_unslash($_POST['nonce'])) : '';
            if (!wp_verify_nonce($nonce, 'easyauthnet_gpay_express')) {
                throw new Exception(__('Security verification failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (!function_exists('WC') || !WC()->cart) {
                throw new Exception(__('Cart not available.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (WC()->cart->is_empty()) {
                throw new Exception(__('Cart is empty.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Shipping address JSON from frontend.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $addr_json = isset($_POST['shippingAddress']) ? wp_kses_post(wp_unslash($_POST['shippingAddress'])) : '';

            if ($addr_json) {
                $addr_arr = json_decode($addr_json, true);
                if (is_array($addr_arr)) {
                    $this->map_gpay_address_to_customer($addr_arr);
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

                    if ($rate_cost > 0) {
                        $price_text = html_entity_decode(wp_strip_all_tags(wc_price($rate_cost)), ENT_QUOTES, 'UTF-8');
                    } else {
                        $price_text = __('Free', 'payment-gateway-for-authorize-net-for-woocommerce');
                    }

                    $shipping_options[] = [
                        'id' => (string) $rate_id,
                        'label' => trim($rate->get_label() . ': ' . $price_text),
                        'description' => '',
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
            }

            // Whether shipping selection is actually mandatory. If the store has
            // no shipping methods configured at all, WooCommerce still allows the
            // order through (no shipping), so we mirror that instead of blocking.
            // Only treat it as unserviceable when methods exist but none serve
            // this address (which would otherwise trigger OR_BIBED_06).
            $needs_shipping = WC()->cart->needs_shipping();
            $has_methods = function_exists('wc_get_shipping_method_count')
                ? (wc_get_shipping_method_count(true, true) > 0)
                : true;
            $shipping_required = $needs_shipping && $has_methods;

            if ($shipping_required && empty($shipping_options) && $addr_json) {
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
            if (!wp_verify_nonce($nonce, 'easyauthnet_gpay_express')) {
                throw new Exception(__('Security verification failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (!function_exists('WC') || !WC()->cart) {
                throw new Exception(__('Cart not available.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            if (WC()->cart->is_empty()) {
                throw new Exception(__('Cart is empty.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Token generated by frontend JS.
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $token = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';

            $token = trim(preg_replace('/\s+/', '', $token));
            if ('' === $token) {
                throw new Exception(__('Missing Google Pay token.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $email = isset($_POST['email']) ? sanitize_email(wp_unslash($_POST['email'])) : '';

            /**
             * Shipping address (JSON)
             */
            $addr_arr = [];
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            if (isset($_POST['shippingAddress'])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON payload validated via json_decode().
                $addr_decoded = json_decode(wp_unslash($_POST['shippingAddress']), true);

                if (is_array($addr_decoded)) {
                    $addr_arr = $addr_decoded;
                    $this->map_gpay_address_to_customer($addr_arr);
                }
            }

            /**
             * Billing address (JSON). Google Pay returns this whenever
             * billingAddressRequired is set, so the order can carry a real
             * billing address even when the cart needs no shipping.
             */
            $billing_addr_arr = [];
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            if (isset($_POST['billingAddress'])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON payload validated via json_decode().
                $billing_decoded = json_decode(wp_unslash($_POST['billingAddress']), true);

                if (is_array($billing_decoded)) {
                    $billing_addr_arr = $billing_decoded;
                }
            }

            /**
             * Shipping & billing names. Accept either a JSON object
             * ({"firstName":"…","lastName":"…"}) or a plain "First Last" string,
             * for compatibility with both the new and old JS payload shapes.
             */
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $shipping_name_raw = isset($_POST['shippingName']) ? wp_unslash($_POST['shippingName']) : '';
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce checkout request.
            $billing_name_raw = isset($_POST['billingName']) ? wp_unslash($_POST['billingName']) : '';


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

            $name_arr = $this->parse_gpay_name($shipping_name_raw);
            $billing_name_arr = $this->parse_gpay_name($billing_name_raw);

            if (!empty($addr_arr) || !empty($billing_addr_arr)) {
                $this->set_order_addresses_from_gpay($order, $addr_arr, $name_arr, $billing_name_arr, $billing_addr_arr);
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

            $order->update_meta_data('_easyauthnet_express_checkout', 'googlepay');
            $order->set_payment_method($this);
            $order->save();

            $opaque_token = [
                'dataDescriptor' => 'COMMON.GOOGLE.INAPP.PAYMENT',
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
                throw new Exception($response->get_error_message() ?: __('Google Pay payment failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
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
                $order->add_order_note(__('Google Pay Express payment successful (Authorize.Net).', 'payment-gateway-for-authorize-net-for-woocommerce'));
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
     * Google Pay allowed currencies.
     * Default: USD only (processor dependent).
     *
     * Filter: easyauthnet_authorizenet_googlepay_allowed_currencies
     */
    protected function easyauthnet_googlepay_allowed_currencies(): array {
        $default = ['USD'];
        $allowed = apply_filters('easyauthnet_authorizenet_googlepay_allowed_currencies', $default, $this);

        if (!is_array($allowed)) {
            $allowed = $default;
        }

        $allowed = array_values(array_unique(array_filter(array_map(function ($c) {
                                    $c = strtoupper((string) $c);
                                    return preg_match('/^[A-Z]{3}$/', $c) ? $c : '';
                                }, $allowed))));

        return $allowed ?: $default;
    }

    protected function easyauthnet_googlepay_is_currency_allowed(string $currency): bool {
        $currency = strtoupper((string) $currency);
        // Never offer a currency Authorize.Net cannot process.
        if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                && !EASYAUTHNET_AuthorizeNet_API_Handler::is_currency_supported($currency)) {
            return false;
        }
        return in_array($currency, $this->easyauthnet_googlepay_allowed_currencies(), true);
    }

    public function easyauthnet_googlepay_admin_currency_notice() {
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
        if ($this->easyauthnet_googlepay_is_currency_allowed($store)) {
            return;
        }

        $allowed = implode(', ', $this->easyauthnet_googlepay_allowed_currencies());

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

    public function easyauthnet_googlepay_missing_main_creds_notice() {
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
