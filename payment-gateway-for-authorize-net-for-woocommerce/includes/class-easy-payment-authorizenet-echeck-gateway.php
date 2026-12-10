<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Authorize.Net eCheck (ACH) Gateway.
 *
 * Separate gateway from Credit Card, but reuses the same API credentials/settings.
 */
class EASYAUTHNET_AuthorizeNet_ECheck_Gateway extends WC_Payment_Gateway {

    public $enabled;
    public $title;
    public $description;
    public $debug;
    // eCheck-specific settings
    public $echeck_transaction_type;
    public $echeck_order_status;
    public $echeck_webhook_success_status;
    public $echeck_account_types;
    public $echeck_name_source;
    public $statement_descriptor;

    /** Shared (credit card) settings */
    public $environment;
    public $api_login_id;
    public $transaction_key;
    public $signature_key;
    public $client_key;

    private static $hooks_registered = false;

    public function __construct() {
        $this->id = 'easyauthnet_authorizenet_echeck';
        $this->method_title = __('Authorize.Net eCheck (ACH) - By Easy Payment', 'payment-gateway-for-authorize-net-for-woocommerce');
        $this->has_fields = true;
        $this->supports = [
            'products',
            'refunds',
        ];
        $this->init_form_fields();
        $this->init_settings();
        $this->init_properties();
        $this->init_hooks();
    }

    protected function init_properties() {
        $this->enabled = $this->get_option('enabled', 'no');
        $this->title = $this->get_option('title', __('eCheck (ACH)', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->description = $this->get_option('description', __('Pay securely using your bank account.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->debug = $this->get_option('debug', 'yes');

        $this->echeck_transaction_type = $this->get_option('echeck_transaction_type', 'auth_capture');
        $this->echeck_order_status = $this->get_option('echeck_order_status', 'on-hold');
        // ACH is not instantly settled. We recommend keeping orders on-hold immediately after checkout.
        // When Authorize.Net sends a successful auth/capture webhook, moving to Processing is a sensible default.
        $this->echeck_webhook_success_status = $this->get_option('echeck_webhook_success_status', 'processing');
        $this->echeck_account_types = (array) $this->get_option('echeck_account_types', ['checking', 'savings']);
        $this->echeck_name_source = $this->get_option('echeck_name_source', 'billing');
        $this->statement_descriptor = $this->get_option('statement_descriptor', get_bloginfo('name'));

        // Pull credentials from the Credit Card gateway settings to avoid duplication.
        $cc_settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $this->environment = $cc_settings['environment'] ?? 'live';
        $env = $this->environment === 'live' ? 'live' : 'sandbox';

        $this->api_login_id = $cc_settings["{$env}_api_login_id"] ?? '';
        $this->transaction_key = $cc_settings["{$env}_transaction_key"] ?? '';
        $this->signature_key = $cc_settings["{$env}_signature_key"] ?? '';

        // Client key is needed for Accept.js.
        $this->init_client_key();
        add_action('admin_notices', [$this, 'easyauthnet_echeck_admin_currency_notice']);
        add_action('admin_notices', [$this, 'easyauthnet_echeck_missing_main_creds_notice']);
    }

    /**
     */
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

    public function init_form_fields() {
        $this->form_fields = [
            'enabled' => [
                'title' => __('Enable/Disable', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable eCheck (ACH)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'description' => __(
                        'Make sure eCheck (ACH) is enabled in your Authorize.Net merchant account before turning this on.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                ),
                'default' => 'no',
            ],
            'title' => [
                'title' => __('Title', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'default' => __('eCheck (ACH)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'description' => __('This controls the title shown at checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'description' => [
                'title' => __('Description', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'textarea',
                'css' => 'width: 400px;',
                'description' => __('This controls the text shown below the title during checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => __('Pay securely using your bank account.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'section_checkout' => [
                'title' => __('Additional Settings', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'class' => 'easyauthnet-authorizenet-collapsible-section',
            ],
            'echeck_transaction_type' => [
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
            'echeck_order_status' => [
                'title' => __('Order Status After Payment', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'description' => __('Recommended: keep orders on-hold until ACH settlement is confirmed.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'on-hold',
                'options' => wc_get_order_statuses(),
                'desc_tip' => true,
            ],
            'echeck_webhook_success_status' => [
                'title' => __('Webhook Success Status', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'description' => __('When a capture webhook is received for an eCheck transaction, update the order to this status. For ACH, you may prefer to keep it on-hold.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'processing',
                'options' => wc_get_order_statuses(),
                'desc_tip' => true,
            ],
            'echeck_account_types' => [
                'title' => __('Allowed Bank Account Types', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'description' => __('Select which bank account types are allowed.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => ['checking', 'savings'],
                'options' => [
                    'checking' => __('Checking', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'savings' => __('Savings', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'businessChecking' => __('Business Checking', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
                'desc_tip' => true,
            ],
            'echeck_name_source' => [
                'title' => __('Account Holder Name', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'description' => __('Choose which name should be used as the default account holder name.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'billing',
                'options' => [
                    'billing' => __('Billing First & Last Name', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'company' => __('Billing Company Name', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
                'desc_tip' => true,
            ],
            'statement_descriptor' => [
                'title' => __('Statement Descriptor', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __('Optional. Used as the transaction description (trimmed to 255 chars).', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => get_bloginfo('name'),
                'desc_tip' => true,
            ],
            'debug' => [
                'title' => __('Debug Mode', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable logging', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'no',
                'description' => __('Save debug logs for troubleshooting. View them in WooCommerce → Status → Logs.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
        ];
    }

    protected function get_allowed_account_type_options(): array {
        $all = [
            'checking' => __('Checking', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'savings' => __('Savings', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'businessChecking' => __('Business Checking', 'payment-gateway-for-authorize-net-for-woocommerce'),
        ];

        $allowed = array_values(array_intersect(array_keys($all), (array) $this->echeck_account_types));
        if (empty($allowed)) {
            $allowed = ['checking', 'savings'];
        }

        $out = [];
        foreach ($allowed as $key) {
            $out[$key] = $all[$key];
        }
        return $out;
    }

    protected function get_default_account_holder_name(): string {
        if (function_exists('WC') && WC()->customer) {
            $first = (string) WC()->customer->get_billing_first_name();
            $last = (string) WC()->customer->get_billing_last_name();
            $company = (string) WC()->customer->get_billing_company();

            if ($this->echeck_name_source === 'company' && $company !== '') {
                return $company;
            }

            $name = trim($first . ' ' . $last);
            return $name !== '' ? $name : $company;
        }
        return '';
    }

    /**
     * eCheck (ACH) is supported for USD only.
     */
    public function is_available() {
        if ($this->enabled !== 'yes') {
            return false;
        }

        $currency = $this->easyauthnet_get_context_currency();
        if (!$this->easyauthnet_echeck_is_currency_allowed($currency)) {
            return false;
        }

        return parent::is_available();
    }

    /**
     * Refund/Void rules for eCheck:
     * - If transaction is not settled => VOID only (full amount).
     * - If settled => do not attempt automatic refund (bank details are not stored).
     */
    public function process_refund($order_id, $amount = null, $reason = '') {
        $order = wc_get_order($order_id);
        if (!$order) {
            return new WP_Error('easyauthnet_invalid_order', __('Invalid order.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        $trans_id = $order->get_transaction_id();
        if (!$trans_id) {
            return new WP_Error('easyauthnet_no_trans_id', __('Missing transaction ID.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }

        EASYAUTHNET_AuthorizeNet_API_Handler::init();
        $status = EASYAUTHNET_AuthorizeNet_API_Handler::get_transaction_status($trans_id);
        if (is_wp_error($status)) {
            return $status;
        }

        if (!empty($status['settled'])) {
            return new WP_Error(
                    'easyauthnet_echeck_refund_not_supported',
                    __('This eCheck transaction is already settled. Automatic refunds are not supported because bank account details are not stored. Please issue the refund from your Authorize.Net Merchant Interface.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );
        }

        // Not settled => VOID only. Partial refunds are not possible before settlement.
        $order_total = (float) $order->get_total();
        if ($amount !== null && abs(((float) $amount) - $order_total) > 0.01) {
            return new WP_Error(
                    'easyauthnet_echeck_partial_void_not_allowed',
                    __('This eCheck transaction is not settled yet. Only a full void is possible before settlement.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );
        }

        return EASYAUTHNET_AuthorizeNet_API_Handler::process_void($order);
    }

    protected function init_hooks() {
        // Global hooks: registered once per request, not once per instance,
        // so a second gateway instance cannot make each of them run twice.
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
    }

    protected function log($message, $context = []) {
        if ($this->debug !== 'yes') {
            return;
        }
        if (!empty($context)) {
            $message .= ' | ' . wp_json_encode($context);
        }
        wc_get_logger()->info($message, ['source' => 'easyauthnet_authorizenet_echeck']);
    }

    protected function init_client_key() {
        // Prefer the persisted Public Client Key (shared with the Credit Card
        // gateway). Falls back to a live lookup only when none is stored.
        $this->client_key = EASYAUTHNET_AuthorizeNet_API_Handler::get_stored_client_key($this->environment);
        if (!empty($this->client_key)) {
            return;
        }

        if (empty($this->api_login_id) || empty($this->transaction_key) || empty($this->signature_key)) {
            return;
        }

        if (is_checkout() || is_checkout_pay_page() || is_account_page()) {
            $merchant_data = EASYAUTHNET_AuthorizeNet_API_Handler::fetch_merchant_details(
                            $this->api_login_id,
                            $this->transaction_key,
                            $this->signature_key,
                            $this->environment !== 'live'
            );
            $client_key = (!is_wp_error($merchant_data) && isset($merchant_data['publicClientKey']) && is_scalar($merchant_data['publicClientKey']))
                    ? trim((string) $merchant_data['publicClientKey'])
                    : '';
            if ($client_key !== '') {
                $this->client_key = $client_key;
                EASYAUTHNET_AuthorizeNet_API_Handler::store_client_key($this->environment, $client_key);
            }
        }
    }

    protected function credentials_ready(): bool {
        return !empty($this->api_login_id) && !empty($this->transaction_key) && !empty($this->signature_key);
    }

    public function payment_fields() {
        if (!empty($this->description)) {
            echo wpautop(wp_kses_post($this->description)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Description is sanitized with wp_kses_post().
        }
        echo '<fieldset id="wc-' . esc_attr($this->id) . '-echeck-form" class="wc-payment-form">';
        echo '<p class="form-row form-row-wide easyauthnet-echeck-help">
            <span class="easyauthnet-echeck-help-text">'
        . esc_html__('Where can I find my routing and account number?', 'payment-gateway-for-authorize-net-for-woocommerce') .
        '</span>
            <span class="easyauthnet-echeck-tooltip">
              <img
                src="' . esc_url(EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/images/check-routing-account.png') . '"
                alt="' . esc_attr__('Routing and account number on a check', 'payment-gateway-for-authorize-net-for-woocommerce') . '"
              />
            </span>
          </p>';
        $default_name = $this->get_default_account_holder_name();
        echo '<p class="form-row form-row-wide">
            <label for="easyauthnet_echeck_name">' . esc_html__('Name on Account', 'payment-gateway-for-authorize-net-for-woocommerce') . ' <span class="required">*</span></label>
            <input
                id="easyauthnet_echeck_name"
                name="easyauthnet_echeck_name"
                class="input-text"
                type="text"
                autocomplete="name"
                autocapitalize="words"
                spellcheck="false"
                value="' . esc_attr($default_name) . '"
            />
        </p>';
        echo '<p class="form-row form-row-first">
            <label for="easyauthnet_echeck_routing">' . esc_html__('Routing Number', 'payment-gateway-for-authorize-net-for-woocommerce') . ' <span class="required">*</span></label>
            <input
                id="easyauthnet_echeck_routing"
                name="easyauthnet_echeck_routing"
                class="input-text"
                type="tel"
                inputmode="numeric"
                autocomplete="off"
                pattern="[0-9]*"
                maxlength="9"
                placeholder="' . esc_attr__('9 digits', 'payment-gateway-for-authorize-net-for-woocommerce') . '"
            />
        </p>';
        echo '<p class="form-row form-row-last">
            <label for="easyauthnet_echeck_account">' . esc_html__('Account Number', 'payment-gateway-for-authorize-net-for-woocommerce') . ' <span class="required">*</span></label>
            <input
                id="easyauthnet_echeck_account"
                name="easyauthnet_echeck_account"
                class="input-text"
                type="tel"
                inputmode="numeric"
                autocomplete="off"
                pattern="[0-9]*"
            />
        </p>';
        echo '<div class="clear"></div>';
        $type_options = $this->get_allowed_account_type_options();
        echo '<p class="form-row form-row-wide">
        <label for="easyauthnet_echeck_type">' . esc_html__('Account Type', 'payment-gateway-for-authorize-net-for-woocommerce') . ' <span class="required">*</span></label>
        <select id="easyauthnet_echeck_type" name="easyauthnet_echeck_type" class="select">';
        foreach ($type_options as $value => $label) {
            echo '<option value="' . esc_attr($value) . '">' . esc_html($label) . '</option>';
        }
        echo '</select>
        </p>';
        wp_nonce_field('easyauthnet_authorizenet_echeck_nonce', 'easyauthnet_authorizenet_echeck_nonce');
        echo '</fieldset>';
    }

    public function enqueue_scripts() {
        if (!(is_checkout() || is_checkout_pay_page())) {
            return;
        }

        // Load Accept.js only when this gateway is enabled and credentials exist.
        if ($this->enabled !== 'yes' || !$this->credentials_ready()) {
            return;
        }

        $url = $this->environment === 'live' ? 'https://js.authorize.net/v1/Accept.js' : 'https://jstest.authorize.net/v1/Accept.js';

        wp_dequeue_script('easyauthnet_authorizenet_acceptjs');
        wp_deregister_script('easyauthnet_authorizenet_acceptjs');

        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Third-party script, version managed by Authorize.Net
        wp_enqueue_script('easyauthnet_authorizenet_acceptjs', $url, [], null, true);
        wp_enqueue_script(
                'easyauthnet-acceptjs-echeck-handler',
                plugin_dir_url(__FILE__) . '../assets/js/acceptjs-echeck-handler.js',
                ['jquery', 'easyauthnet_authorizenet_acceptjs', 'wp-i18n'],
                EASYAUTHNET_AUTHORIZENET_VERSION,
                true
        );
        wp_localize_script('easyauthnet-acceptjs-echeck-handler', 'easyauthnet_authorizenet_echeck_params', [
            'client_key' => $this->client_key,
            'login_id' => $this->api_login_id,
            'environment' => $this->environment,
            'debug' => ($this->debug === 'yes'),
            'is_order_pay' => function_exists('is_checkout_pay_page') ? is_checkout_pay_page() : false,
        ]);
    }

    public function validate_fields() {
        // Verify nonce when present (classic checkout). For Blocks, nonce is sent in paymentMethodData.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        if (isset($_POST['easyauthnet_authorizenet_echeck_nonce'])) {
            $nonce = sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_echeck_nonce']));
            if (!wp_verify_nonce($nonce, 'easyauthnet_authorizenet_echeck_nonce')) {
                wc_add_notice(__('Security verification failed. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'), 'error');
                return false;
            }
        }

        // Token must be present (generated by Accept.js handler).
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $token = isset($_POST['easyauthnet_authorizenet_echeck_token']) ? sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_echeck_token'])) : '';
        // In some environments the token may be wrapped in quotes. Remove them safely.
        $m = [];
        if (preg_match('/^"(.+)"$/', $token, $m) && isset($m[1])) {
            $token = $m[1];
        }
        if (empty($token)) {
            wc_add_notice(__('Please enter valid bank details.', 'payment-gateway-for-authorize-net-for-woocommerce'), 'error');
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
                        'Unexpected error during eCheck payment processing: ' . $detail . ' ' . $e->getTraceAsString(),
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
        if (!$order) {
            return ['result' => 'failure'];
        }

        try {
            if (class_exists('EASYAUTHNET_AuthorizeNet_ReCaptcha')) {
                $recaptcha_result = EASYAUTHNET_AuthorizeNet_ReCaptcha::verify_checkout_request();
                if (is_wp_error($recaptcha_result)) {
                    return $this->fail_with_error($order, $recaptcha_result->get_error_message());
                }
            }
            // eCheck (ACH) is available for USD only.
            $allowed_currency = strtoupper((string) apply_filters('easyauthnet_authorizenet_echeck_allowed_currency', 'USD'));
            if (strtoupper((string) $order->get_currency()) !== $allowed_currency) {
                return $this->fail_with_error(
                    $order,
                    sprintf(
                        /* translators: %s is a currency code like USD. */
                        __('eCheck (ACH) is available for %s only.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        esc_html($allowed_currency)
                    )
                );

            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $token = isset($_POST['easyauthnet_authorizenet_echeck_token']) ? sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_echeck_token'])) : '';
            if (preg_match('/^"(.+)"$/', $token, $m)) {
                $token = $m[1];
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $posted_descriptor = isset($_POST['easyauthnet_authorizenet_echeck_descriptor']) ? sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_echeck_descriptor'])) : '';
            $m2 = [];
            if (preg_match('/^"(.+)"$/', $posted_descriptor, $m2) && isset($m2[1])) {
                $posted_descriptor = $m2[1];
            }

            if (empty($token)) {
                return $this->fail_with_error($order, __('Payment error: unable to tokenize bank details. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            EASYAUTHNET_AuthorizeNet_API_Handler::init();

            // Accept.js should return COMMON.ACCEPT.INAPP.CHECK for eCheck tokens.
            // However, some merchant setups can return COMMON.ACCEPT.INAPP.PAYMENT even for bank tokenization.
            // To avoid Authorize.Net error 153 (Unable to decrypt data), we forward the descriptor returned by Accept.js
            // after validating it against a strict allowlist.
            $allowed_descriptors = [
                'COMMON.ACCEPT.INAPP.CHECK',
                'COMMON.ACCEPT.INAPP.PAYMENT',
            ];
            $descriptor = 'COMMON.ACCEPT.INAPP.CHECK';
            if ($posted_descriptor && in_array($posted_descriptor, $allowed_descriptors, true)) {
                $descriptor = $posted_descriptor;
            }

            $opaque_token = [
                'dataDescriptor' => $descriptor,
                'dataValue' => $token,
            ];

            $this->log('Processing eCheck payment', [
                'order_id' => $order->get_id(),
                'total' => $order->get_total(),
                'environment' => $this->environment,
            ]);

            $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_transaction($order, $opaque_token, [
                        'transaction_type' => $this->echeck_transaction_type,
                        'statement_descriptor' => $this->statement_descriptor,
            ]);
            if (is_wp_error($response)) {
                $this->log('eCheck charge failed', [
                    'error_code' => $response->get_error_code(),
                    'error_message' => $response->get_error_message(),
                ]);
                return $this->fail_with_error($order, $response);
            }
            if (!is_array($response)) {
                return $this->fail_with_error($order, __('Transaction failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            $transaction_id = $response['transaction_id'] ?? '';
            if (!empty($transaction_id)) {
                $order->update_meta_data('_easyauthnet_authorizenet_echeck_transaction_id', $transaction_id);
                // Also expose the reference through WC_Order::get_transaction_id()
                // so reporting and accounting integrations can tie the order to
                // the Authorize.Net transaction, the same way the card gateway does.
                $order->set_transaction_id($transaction_id);
                $order->save();
            }
            // For eCheck, settlement can be delayed. Keep it on the configured status (default: on-hold).
            if ($order->has_status(['pending', 'failed'])) {
                $status = str_replace('wc-', '', (string) $this->echeck_order_status);
                if ($status === '') {
                    $status = 'on-hold';
                }
                $order->update_status($status, __('eCheck payment initiated. Awaiting settlement/confirmation.', 'payment-gateway-for-authorize-net-for-woocommerce'));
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
        } catch (Throwable $ex) {
            if ($ex instanceof \Automattic\WooCommerce\StoreApi\Exceptions\RouteException) {
                throw $ex;
            }
            return $this->handle_payment_exception($order, $ex);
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
     * eCheck allowed currencies.
     * Default: USD only.
     *
     * Filter: easyauthnet_authorizenet_echeck_allowed_currencies
     */
    protected function easyauthnet_echeck_allowed_currencies(): array {
        $default = ['USD'];
        $allowed = apply_filters('easyauthnet_authorizenet_echeck_allowed_currencies', $default, $this);

        if (!is_array($allowed)) {
            $allowed = $default;
        }

        $allowed = array_values(array_unique(array_filter(array_map(function ($c) {
                                    $c = strtoupper((string) $c);
                                    return preg_match('/^[A-Z]{3}$/', $c) ? $c : '';
                                }, $allowed))));

        return $allowed ?: $default;
    }

    protected function easyauthnet_echeck_is_currency_allowed(string $currency): bool {
        $currency = strtoupper((string) $currency);
        // Never offer a currency Authorize.Net cannot process.
        if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                && !EASYAUTHNET_AuthorizeNet_API_Handler::is_currency_supported($currency)) {
            return false;
        }
        return in_array($currency, $this->easyauthnet_echeck_allowed_currencies(), true);
    }

    public function easyauthnet_echeck_admin_currency_notice() {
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
        if ($this->easyauthnet_echeck_is_currency_allowed($store)) {
            return;
        }

        $allowed = implode(', ', $this->easyauthnet_echeck_allowed_currencies());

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

    public function easyauthnet_echeck_missing_main_creds_notice() {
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
