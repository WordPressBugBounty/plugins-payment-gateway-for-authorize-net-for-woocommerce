<?php
if (!defined('ABSPATH'))
    exit;

class EASYAUTHNET_AuthorizeNet_Gateway extends WC_Payment_Gateway_CC {

    const CARD_META_PREFIX = '_authorizenet_card_';
    const CLIENT_KEY_CACHE_PREFIX = 'easyauthnet_authorizenet_client_key_';
    const CLIENT_KEY_CACHE_TTL = HOUR_IN_SECONDS;

    public $enabled;
    public $title;
    public $description;
    public $environment;
    public $tokenization;
    public $transaction_type;
    public $accepted_card_logos;
    public $debug;
    public $live_api_login_id;
    public $live_transaction_key;
    public $live_signature_key;
    public $sandbox_api_login_id;
    public $sandbox_transaction_key;
    public $sandbox_signature_key;
    public $api_login_id;
    public $transaction_key;
    public $signature_key;
    public $client_key;
    public $customer_profile_id;
    private static $easyauthnet_notice_rendered = false;
    private static $cim_skip_token_ids = [];
    private static $hooks_registered = false;

    /**
     * Mark a token ID so that the woocommerce_payment_token_deleted hook will
     * skip the CIM deletion for it. Used by the webhook handler when a profile
     * has already been removed on the Authorize.Net side.
     */
    public static function skip_cim_sync_for_token(int $token_id): void {
        self::$cim_skip_token_ids[$token_id] = true;
    }

    public static function unskip_cim_sync_for_token(int $token_id): void {
        unset(self::$cim_skip_token_ids[$token_id]);
    }

    protected const CUSTOMER_PROFILE_MIGRATION_FLAG = 'easyauthnet_authorizenet_profile_migration_v1';

    public function __construct() {
        $this->id = 'easyauthnet_authorizenet';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin UI routing, no data is processed or saved.
        $subtab = isset($_GET['subtab']) ? sanitize_key(wp_unslash($_GET['subtab'])) : '';
        if ('connection' === $subtab) {
            $this->method_title = __('Authorize.Net - By Easy Payment', 'payment-gateway-for-authorize-net-for-woocommerce');
        } else {
            $this->method_title = __('Authorize.Net Credit Card - By Easy Payment', 'payment-gateway-for-authorize-net-for-woocommerce');
        }
        $this->method_description = __('Securely accept credit cards using Authorize.Net.', 'payment-gateway-for-authorize-net-for-woocommerce');
        $this->has_fields = true;
        $this->supports = [
            'products',
            'refunds',
            'subscriptions',
            'subscription_suspension',
            'subscription_cancellation',
            'subscription_reactivation',
            'subscription_amount_changes',
            'subscription_date_changes',
            'multiple_subscriptions',
            'subscription_payment_method_change_customer',
            'subscription_payment_method_change_admin',
            'pre-orders',
        ];
        $this->init_form_fields();
        $this->init_settings();
        $this->init_properties();
        $this->init_hooks();
        $this->maybe_run_customer_profile_migration_once();
    }

    protected function init_properties() {
        $this->enabled = $this->get_option('enabled', 'yes');
        $this->title = $this->get_option('title', __('Credit / Debit Card', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->description = $this->get_option('description', __('Pay securely using your credit card.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        $this->environment = $this->get_option('environment', 'environment');
        if ($this->environment === 'live') {
            $this->customer_profile_id = EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_live';
        } else {
            $this->customer_profile_id = EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_sandbox';
        }
        $this->tokenization = $this->get_option('tokenization', 'no');
        $this->transaction_type = $this->get_option('transaction_type', 'auth_capture');
        // Use null as the empty_value so we can tell "never saved" apart from
        // "saved empty". WooCommerce's get_option() replaces a stored '' with the
        // default, which would otherwise make an intentionally-empty selection
        // (all card logos removed) read back as the full default list.
        $saved_card_logos = $this->get_option('accepted_card_logos', null);
        if (is_null($saved_card_logos)) {
            // Never saved yet (fresh install) — default to all card logos.
            $this->accepted_card_logos = ['visa', 'mastercard', 'amex', 'discover', 'jcb', 'diners'];
        } else {
            // Respect the saved selection, including an empty array (no logos).
            $this->accepted_card_logos = is_array($saved_card_logos) ? $saved_card_logos : [];
        }
        $this->debug = $this->get_option('debug', 'yes');
        $this->sandbox_api_login_id = $this->get_option('sandbox_api_login_id', '');
        $this->sandbox_transaction_key = $this->get_option('sandbox_transaction_key', '');
        $this->sandbox_signature_key = $this->get_option('sandbox_signature_key', '');
        $this->live_api_login_id = $this->get_option('live_api_login_id', '');
        $this->live_transaction_key = $this->get_option('live_transaction_key', '');
        $this->live_signature_key = $this->get_option('live_signature_key', '');
        if ($this->environment === 'live') {
            $this->api_login_id = $this->live_api_login_id;
            $this->transaction_key = $this->live_transaction_key;
            $this->signature_key = $this->live_signature_key;
        } else {
            $this->api_login_id = $this->sandbox_api_login_id;
            $this->transaction_key = $this->sandbox_transaction_key;
            $this->signature_key = $this->sandbox_signature_key;
        }
        $this->client_key = class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                ? EASYAUTHNET_AuthorizeNet_API_Handler::get_stored_client_key($this->environment)
                : '';
        if (empty($this->client_key)) {
            $this->init_client_key();
        }
        if ($this->tokenization === 'yes') {
            $this->supports[] = 'tokenization';
        }
    }

    protected function init_client_key() {
        if (is_checkout() || is_checkout_pay_page() || is_account_page()) {
            if (!empty($this->api_login_id) && !empty($this->transaction_key) && !empty($this->signature_key)) {
                $merchant_data = EASYAUTHNET_AuthorizeNet_API_Handler::fetch_merchant_details($this->api_login_id, $this->transaction_key, $this->signature_key, $this->environment === 'sandbox');
                $client_key = (!is_wp_error($merchant_data) && isset($merchant_data['publicClientKey']) && is_scalar($merchant_data['publicClientKey']))
                        ? trim((string) $merchant_data['publicClientKey'])
                        : '';
                if ($client_key !== '') {
                    $this->client_key = $client_key;
                    // Persist so later page loads skip the lookup and survive transient API hiccups.
                    EASYAUTHNET_AuthorizeNet_API_Handler::store_client_key($this->environment, $client_key);
                    $this->log("Successfully retrieved client key", [
                        'client_key' => $this->mask_sensitive_data($this->client_key)
                    ]);
                } else {
                    $this->client_key = '';
                    $error_message = is_wp_error($merchant_data) ? $merchant_data->get_error_message() : 'No publicClientKey in response';
                    $this->log("Failed to retrieve client key", [
                        'error' => $error_message
                    ]);
                }
            } else {
                $this->client_key = '';
                $this->log("Missing credentials for client key initialization", [
                    'has_api_login_id' => !empty($this->api_login_id),
                    'has_transaction_key' => !empty($this->transaction_key),
                    'has_signature_key' => !empty($this->signature_key)
                ]);
            }
        }
    }

    private function card_labels(): array {
        return [
            'visa' => _x('Visa', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'mastercard' => _x('Mastercard', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'maestro' => _x('Maestro', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'amex' => _x('American Express', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'discover' => _x('Discover', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'jcb' => _x('JCB', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'elo' => _x('Elo', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'hiper' => _x('Hiper', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'diners' => _x('Diners Club', 'Name of credit card', 'payment-gateway-for-authorize-net-for-woocommerce'),
        ];
    }

    public function get_icon() {
        $title_options = $this->card_labels();
        $images = [];
        $totalIcons = 0;
        foreach ($title_options as $icon_key => $icon_value) {
            if (in_array($icon_key, $this->accepted_card_logos)) {
                $iconUrl = esc_url(EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL) . 'assets/css/credit-cards/' . esc_attr($icon_key) . '.svg';
                $iconTitle = esc_attr($icon_value);
                // phpcs:ignore PluginCheck.CodeAnalysis.ImageFunctions.NonEnqueuedImage -- Gateway icons use static <img> tags for compatibility
                $images[] = sprintf('<img title="%s" src="%s" class="easyauthnet-card-icon ae-icon-%s" /> ', $iconTitle, $iconUrl, $iconTitle);
                $totalIcons++;
            }
        }
        return implode('', $images) . '<div class="easyauthnet-wc-payment-gateway-card-icons"></div>';
    }

    /**
     * Every hook in here is global, so it must be registered once per request,
     * not once per instance. The gateway is constructed more than once (the
     * WooCommerce registry, third-party plugins listing payment methods), and
     * callbacks bound to different instances are distinct to WordPress: without
     * this guard each hook ran once per instance - a subscription renewal was
     * charged twice, a settings save validated credentials and registered
     * webhooks twice, and an admin capture was submitted twice.
     */
    protected function init_hooks() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;
        add_action('admin_enqueue_scripts', [$this, 'admin_scripts']);
        add_action('wp_enqueue_scripts', [$this, 'public_scripts']);
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, [$this, 'process_admin_options']);
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);
        add_action('woocommerce_scheduled_subscription_payment_easyauthnet_authorizenet', [$this, 'process_scheduled_payment'], 10, 2);
        add_filter('woocommerce_subscription_payment_meta', [$this, 'add_subscription_payment_meta'], 10, 2);
        add_action('woocommerce_subscription_failing_payment_method_updated_easyauthnet_authorizenet', [$this, 'update_failing_payment_method'], 10, 2);
        add_filter('woocommerce_payment_gateway_get_tokenization_title', [$this, 'override_tokenization_title'], 10, 2);
        add_action('woocommerce_order_action_easyauthnet_capture_authorized_payment', [$this, 'process_order_action_capture']);
        add_action('admin_notices', [$this, 'easyauthnet_authorizenet_show_invalid_credentials_notice']);
        add_action('admin_notices', [$this, 'easyauthnet_authorizenet_missing_client_key_notice']);
        add_action('admin_notices', array($this, 'easyauthnet_leaverev'));
        add_action('wp_ajax_easyauthnet_handle_review_action', array($this, 'easyauthnet_handle_review_action'));
        add_action('admin_enqueue_scripts', array($this, 'easyauthnet_enqueue_scripts'));
        add_filter('safe_style_css', array($this, 'easyauthnet_allowed_css_properties'));
        add_action('admin_notices', [$this, 'easyauthnet_cc_missing_creds_notice']);
        add_action('woocommerce_payment_token_deleted', [$this, 'easyauthnet_sync_delete_cim_on_token_removed'], 10, 2);
        add_action('woocommerce_account_payment_methods_endpoint', [$this, 'easyauthnet_prune_stale_tokens_on_account_page']);
        add_action('before_delete_user', [$this, 'easyauthnet_delete_cim_profile_on_user_deleted']);
    }

    public function is_credentials_set() {
        if (!empty($this->api_login_id) && !empty($this->transaction_key) && !empty($this->signature_key)) {
            return true;
        } else {
            return false;
        }
    }

    public function is_available() {
        if ($this->enabled !== 'yes' || !$this->is_credentials_set()) {
            return false;
        }
        $currency = $this->easyauthnet_get_context_currency();
        if (!$this->easyauthnet_cc_is_currency_allowed($currency)) {
            return false;
        }
        return parent::is_available();
    }

    public function easyauthnet_authorizenet_show_invalid_credentials_notice() {
        if ($msg = get_transient('easyauthnet_authorizenet_invalid_credentials_message')) {
            delete_transient('easyauthnet_authorizenet_invalid_credentials_message');
            echo '<div class="notice notice-error"><p>' . esc_html($msg) . '</p></div>';
        }
    }

    /**
     * Warn the admin when Authorize.Net did not return a Public Client Key on save.
     * Without it, Accept.js cannot tokenize cards and checkout fails, so we point
     * the merchant to where they can generate one; it is picked up automatically
     * once they save the connection settings again.
     */
    public function easyauthnet_authorizenet_missing_client_key_notice() {
        $env = get_transient('easyauthnet_authorizenet_missing_client_key_notice');
        if (!$env) {
            return;
        }
        delete_transient('easyauthnet_authorizenet_missing_client_key_notice');

        $env_label  = ('live' === $env) ? __('Live', 'payment-gateway-for-authorize-net-for-woocommerce') : __('Sandbox', 'payment-gateway-for-authorize-net-for-woocommerce');
        $manage_url = ('live' === $env) ? 'https://account.authorize.net/' : 'https://sandbox.authorize.net/';

        echo '<div class="notice notice-warning"><p>';
        printf(
        /* translators: 1: environment label (Sandbox/Live), 2: opening link tag, 3: closing link tag */
                esc_html__('Authorize.Net: We could not automatically retrieve your %1$s Public Client Key, which is required for secure checkout. Generate one in your Authorize.Net account (%2$sAccount → Settings → Security Settings → Manage Public Client Key%3$s), then save your connection settings again so it can be detected.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                esc_html($env_label),
                '<a href="' . esc_url($manage_url) . '" target="_blank" rel="noopener noreferrer">',
                '</a>'
        );
        echo '</p></div>';
    }

    public function validate_authorizenet_credentials_on_save($settings) {

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $subtab = isset($_GET['subtab']) ? sanitize_key(wp_unslash($_GET['subtab'])) : 'connection';

        /**
         * CREDIT CARD TAB
         * ----------------
         * WooCommerce only posts partial fields here.
         * We MUST merge with existing settings or credentials get wiped.
         */
        if ('credit_card' === $subtab) {
            $existing = get_option('woocommerce_' . $this->id . '_settings', []);

            // Merge: keep API credentials + connection settings intact
            return array_merge($existing, $settings);
        }

        /**
         * CONNECTION TAB
         * --------------
         * Full validation allowed here
         */
        $environment = ($settings['environment'] ?? 'sandbox') === 'live' ? 'live' : 'sandbox';
        $api_login_id = sanitize_text_field($settings["{$environment}_api_login_id"] ?? '');
        $transaction_key = sanitize_text_field($settings["{$environment}_transaction_key"] ?? '');
        $signature_key = sanitize_text_field($settings["{$environment}_signature_key"] ?? '');

        $is_enabled = $settings['enabled'] ?? 'no';

        if ('yes' === $is_enabled && (empty($api_login_id) || empty($transaction_key) || empty($signature_key))) {
            WC_Admin_Settings::add_error(
                    __('Please enter the API Login ID, Transaction Key, and Signature Key for Authorize.Net in the selected environment.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );

            // IMPORTANT: still return merged settings
            $existing = get_option('woocommerce_' . $this->id . '_settings', []);
            return array_merge($existing, $settings);
        }

        if (!empty($api_login_id) && !empty($transaction_key)) {
            $is_valid = $this->attempt_authnet_credentials_validation(
                    $api_login_id,
                    $transaction_key,
                    $environment === 'sandbox'
            );

            if (!$is_valid) {
                WC_Admin_Settings::add_error(
                        __('The Authorize.Net API Login ID and Transaction Key you entered are invalid. Ensure you are using the correct credentials for the selected environment.', 'payment-gateway-for-authorize-net-for-woocommerce')
                );
            } else {
                if (!empty($signature_key) && class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
                    $merchant_data = EASYAUTHNET_AuthorizeNet_API_Handler::fetch_merchant_details(
                            $api_login_id,
                            $transaction_key,
                            $signature_key,
                            $environment === 'sandbox'
                    );

                    if (!is_wp_error($merchant_data) && !empty($merchant_data['gatewayId'])) {
                        $this->maybe_store_googlepay_gateway_id($environment, (string) $merchant_data['gatewayId']);
                    }
                }
            }
        }

        return $settings;
    }

    protected function attempt_authnet_credentials_validation($api_login_id, $transaction_key, $is_sandbox = true) {
        $url = $is_sandbox ? 'https://apitest.authorize.net/xml/v1/request.api' : 'https://api.authorize.net/xml/v1/request.api';

        // Suppress XML warnings (like non-absolute namespace URIs)
        libxml_use_internal_errors(true);

        $root_element = 'getMerchantDetailsRequest';
        $xml = new SimpleXMLElement(
                '<?xml version="1.0" encoding="UTF-8"?>' .
                "<$root_element xmlns=\"AnetApi/xml/v1/schema/AnetApiSchema.xsd\"></$root_element>"
        );

        $auth = $xml->addChild('merchantAuthentication');
        $auth->addChild('name', $api_login_id);
        $auth->addChild('transactionKey', $transaction_key);

        $request_xml = $xml->asXML();

        $response = wp_remote_post($url, [
            'headers' => [
                'Content-Type' => 'text/xml',
            ],
            'body' => $request_xml,
            'timeout' => 30,
        ]);

        if (is_wp_error($response)) {
            return false;
        }

        $body_raw = wp_remote_retrieve_body($response);

        // Again suppress errors for response parsing
        libxml_use_internal_errors(true);
        $xml_response = simplexml_load_string($body_raw, 'SimpleXMLElement', LIBXML_NOCDATA);
        if (!$xml_response) {
            return false;
        }

        $json = json_decode(json_encode($xml_response), true);

        return isset($json['messages']['resultCode']) && $json['messages']['resultCode'] === 'Ok';
    }

    public function admin_options() {
        $return_url = admin_url('admin.php?page=wc-settings&tab=checkout');
        if (function_exists('wc_back_header')) {
            wc_back_header($this->get_method_title(), __('Return to payments', 'payment-gateway-for-authorize-net-for-woocommerce'), $return_url);
        } else {
            echo '<h2>' . esc_html($this->method_title) . '</h2>';
            wc_back_link(
                    __('Return to payments', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    admin_url('admin.php?page=wc-settings&tab=checkout')
            );
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only usage for UI.
        $subtab = isset($_GET['subtab']) ? sanitize_key(wp_unslash($_GET['subtab'])) : 'connection';
        if (function_exists('easyauthnet_authorizenet_render_settings_tabs')) {
            easyauthnet_authorizenet_render_settings_tabs($this->id, $subtab);
        }

        //echo wp_kses_post(wpautop($this->get_method_description()));
        // Split base gateway settings into two subtabs: Connection and Credit Card.
        $all_fields = $this->get_form_fields();
        $connection_keys = array(
            'section_one',
            'signup_account',
            'section_sandbox',
            'environment',
            'sandbox_api_login_id',
            'sandbox_transaction_key',
            'sandbox_signature_key',
            'live_api_login_id',
            'live_transaction_key',
            'live_signature_key',
            'section_webhook',
            'webhook_status',
        );
        $credit_card_keys = array(
            'enabled',
            'title',
            'description',
            'section_checkout',
            'tokenization',
            'transaction_type',
            'accepted_card_logos',
            'section_recaptcha',
            'recaptcha_enabled',
            'recaptcha_site_key',
            'recaptcha_secret_key',
            'recaptcha_score',
            'recaptcha_verify_logged_in',
            'debug',
        );

        $keys = ('credit_card' === $subtab) ? $credit_card_keys : $connection_keys;
        $fields = array();
        foreach ($keys as $k) {
            if (isset($all_fields[$k])) {
                $fields[$k] = $all_fields[$k];
            }
        }

        echo '<table class="form-table">' . $this->generate_settings_html($fields, false) . '</table>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Output is safe from WooCommerce Settings API.
    }

    public function process_admin_options() {

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $subtab = isset($_GET['subtab']) ? sanitize_key(wp_unslash($_GET['subtab'])) : 'connection';

        $all_fields = $this->get_form_fields();

        $connection_keys = [
            'section_one',
            'signup_account',
            'section_sandbox',
            'environment',
            'sandbox_api_login_id',
            'sandbox_transaction_key',
            'sandbox_signature_key',
            'live_api_login_id',
            'live_transaction_key',
            'live_signature_key',
        ];

        $credit_card_keys = [
            'enabled',
            'title',
            'description',
            'section_checkout',
            'tokenization',
            'transaction_type',
            'accepted_card_logos',
            'section_recaptcha',
            'recaptcha_enabled',
            'recaptcha_site_key',
            'recaptcha_secret_key',
            'recaptcha_score',
            'recaptcha_verify_logged_in',
            'debug',
        ];

        $active_keys = ($subtab === 'credit_card') ? $credit_card_keys : $connection_keys;

        // Build fields for only the active tab (prevents wiping other tab settings)
        $filtered_fields = [];
        foreach ($active_keys as $key) {
            if (isset($all_fields[$key])) {
                $filtered_fields[$key] = $all_fields[$key];
            }
        }

        /**
         * ✅ Validate BEFORE saving (only on Connection tab)
         */
        $environment = 'sandbox';
        $api_login_id = '';
        $transaction_key = '';
        $signature_key = '';

        if ($subtab === 'connection') {
            $prefix = $this->plugin_id . $this->id . '_';

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $posted_env = isset($_POST[$prefix . 'environment']) ? sanitize_text_field(wp_unslash($_POST[$prefix . 'environment'])) : 'sandbox';

            $environment = ($posted_env === 'live') ? 'live' : 'sandbox';

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $api_login_id = isset($_POST[$prefix . "{$environment}_api_login_id"]) ? sanitize_text_field(wp_unslash($_POST[$prefix . "{$environment}_api_login_id"])) : '';

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $transaction_key = isset($_POST[$prefix . "{$environment}_transaction_key"]) ? sanitize_text_field(wp_unslash($_POST[$prefix . "{$environment}_transaction_key"])) : '';

            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $signature_key = isset($_POST[$prefix . "{$environment}_signature_key"]) ? sanitize_text_field(wp_unslash($_POST[$prefix . "{$environment}_signature_key"])) : '';

            /**
             * If user is updating credentials for selected env, require all 3.
             * (We cannot rely on "enabled" here because enabled is saved on the Credit Card tab.)
             */
            $is_trying_to_update_creds = ($api_login_id !== '' || $transaction_key !== '' || $signature_key !== '');
            if ($is_trying_to_update_creds && (empty($api_login_id) || empty($transaction_key) || empty($signature_key))) {
                WC_Admin_Settings::add_error(
                        __('Please enter API Login ID, Transaction Key, and Signature Key for the selected environment.', 'payment-gateway-for-authorize-net-for-woocommerce')
                );
                return false; // 🚫 DO NOT SAVE partial creds
            }

            // Validate via API (getMerchantDetailsRequest) if we have login+trans key
            if (!empty($api_login_id) && !empty($transaction_key)) {
                $is_valid = $this->attempt_authnet_credentials_validation(
                        $api_login_id,
                        $transaction_key,
                        ($environment === 'sandbox')
                );

                if (!$is_valid) {
                    WC_Admin_Settings::add_error(
                            __('Authorize.Net credentials are invalid for the selected environment. Please re-check API Login ID & Transaction Key.', 'payment-gateway-for-authorize-net-for-woocommerce')
                    );
                    return false; // 🚫 DO NOT SAVE bad creds
                }

                // Force a fresh merchant-details lookup on save so we pick up a
                // newly generated Public Client Key / Google Pay gateway id instead
                // of a stale (possibly empty) cached response.
                if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                        && method_exists('EASYAUTHNET_AuthorizeNet_API_Handler', 'clear_merchant_details_cache')) {
                    EASYAUTHNET_AuthorizeNet_API_Handler::clear_merchant_details_cache($api_login_id, ($environment === 'sandbox'));
                }
            }
        }

        // Save only active tab fields
        $original_fields = $this->form_fields;
        $this->form_fields = $filtered_fields;

        $result = parent::process_admin_options();

        // Restore full fields
        $this->form_fields = $original_fields;

        // After successful save, auto-fetch and store Google Pay Gateway ID (per env)
        // and the Accept.js Public Client Key (per env).
        if ($result && $subtab === 'connection') {
            $this->maybe_prime_googlepay_gateway_id_after_save(
                    $environment,
                    $api_login_id,
                    $transaction_key,
                    $signature_key
            );
            $this->maybe_prime_client_key_after_save(
                    $environment,
                    $api_login_id,
                    $transaction_key,
                    $signature_key
            );
        }

        // Optional: webhook register after successful save (keep your existing behavior)
        if ($result) {
            $this->easyauthnet_register_anet_webhook_on_save();
        }

        return $result;
    }

    public function process_scheduled_payment($amount, $order_id) {
        $order = wc_get_order($order_id);
        $this->log("Processing scheduled subscription payment", ['order_id' => $order_id, 'amount' => $amount, 'order_status' => $order ? $order->get_status() : 'invalid_order']);
        if (!$order || !is_a($order, 'WC_Order')) {
            $this->log("Invalid order for scheduled payment", ['order_id' => $order_id]);
            return;
        }
        // A renewal order that already has a payment must never be charged
        // again, nor marked Failed by a later duplicate attempt - whatever
        // fired it (a double-registered hook, an Action Scheduler re-run).
        // is_paid() covers captured payments; the transaction ID covers
        // auth-only and held-for-review charges, which are not "paid" yet but
        // already carry a transaction. WooCommerce Subscriptions never copies
        // _transaction_id onto a new renewal order, so a fresh renewal always
        // passes this check, and a genuine retry after a failed charge passes
        // too (a failed charge records neither).
        if ($order->is_paid() || $order->get_transaction_id()) {
            $this->log("Skipping scheduled payment - order already has a payment", ['order_id' => $order_id, 'order_status' => $order->get_status(), 'transaction_id' => $order->get_transaction_id()]);
            // translators: %1$s is the Authorize.Net transaction ID already recorded on the order.
            $order->add_order_note(sprintf(__('Duplicate renewal payment attempt was ignored: this order already has a completed payment. Transaction ID: %1$s', 'payment-gateway-for-authorize-net-for-woocommerce'), $order->get_transaction_id()));
            return;
        }
        // Resolve the saved token from the renewal order or its subscriptions.
        // Checks both _payment_tokens and _easyauthnet_authorizenet_token_id meta
        // (the latter is what admins edit via the subscription payment meta) and
        // validates the token belongs to this gateway.
        $token = class_exists('EASYAUTHNET_Subscription_Helper')
                ? EASYAUTHNET_Subscription_Helper::resolve_payment_token($order, $this->id)
                : false;
        $this->log("Token details for scheduled payment", ['token_exists' => (bool) $token, 'token_type' => $token ? $token->get_type() : 'none', 'token_last4' => $token ? $token->get_last4() : 'none', 'token_card_type' => $token ? $token->get_card_type() : 'none']);
        if (!$token || !$token->get_token()) {
            $this->log("No valid saved token found for scheduled payment", ['order_id' => $order_id]);
            $order->update_status('failed', __('Subscription renewal failed: no saved payment method available.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            return;
        }
        $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token($order, $token);
        if (is_wp_error($response)) {
            $this->log("Failed to charge saved token for scheduled payment", ['error_code' => $response->get_error_code(), 'error_message' => $response->get_error_message()]);
            // translators: %1$s is the error message returned during subscription renewal failure.
            $order->update_status('failed', sprintf(__('Subscription renewal payment failed: %1$s', 'payment-gateway-for-authorize-net-for-woocommerce'), $response->get_error_message()));
            return;
        }
        $transaction_id = $response['transaction_id'] ?? 'N/A';
        $this->log("Successfully processed scheduled payment", ['transaction_id' => $transaction_id, 'response_code' => $response['response_code'] ?? null, 'auth_code' => $response['auth_code'] ?? null]);
        EASYAUTHNET_AuthorizeNet_API_Handler::complete_payment($order, $transaction_id);
    }

    public function override_tokenization_title($title, $token) {
        if ($token->get_gateway_id() === 'easyauthnet_authorizenet') {
            // translators: 1: Card type (e.g., VISA), 2: Last 4 digits of the card.
            $title = sprintf(__('Saved Card (%1$s ending in %2$s)', 'payment-gateway-for-authorize-net-for-woocommerce'), strtoupper($token->get_card_type()), $token->get_last4());
        }
        return $title;
    }

    public function enqueue_scripts() {
        if (is_checkout() || is_account_page()) {
            $url = $this->environment === 'live' ? 'https://js.authorize.net/v1/Accept.js' : 'https://jstest.authorize.net/v1/Accept.js';
            $this->log("Enqueueing Accept.js script", ['environment' => $this->environment, 'url' => $url]);
            wp_enqueue_script('wc-credit-card-form');
            wp_dequeue_script('easyauthnet_authorizenet_acceptjs');
            wp_deregister_script('easyauthnet_authorizenet_acceptjs');
            // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Third-party script, version controlled by Authorize.Net
            wp_enqueue_script('easyauthnet_authorizenet_acceptjs', $url, [], null, true);
            wp_enqueue_script('easyauthnet-acceptjs-handler', plugin_dir_url(__FILE__) . '../assets/js/acceptjs-handler.js', ['jquery', 'easyauthnet_authorizenet_acceptjs', 'wp-i18n', 'wc-credit-card-form'], EASYAUTHNET_AUTHORIZENET_VERSION, true);
            wp_localize_script('easyauthnet-acceptjs-handler', 'easyauthnet_authorizenet_params', [
                'client_key' => $this->client_key,
                'login_id' => $this->api_login_id,
                'environment' => $this->environment,
                'debug' => ($this->debug === 'yes') ? true : false,
                'force_save_payment_method' => $this->should_force_save_for_funnelkit(),
                'is_order_pay' => function_exists('is_checkout_pay_page') ? is_checkout_pay_page() : false
            ]);
        }
    }

    public function public_scripts() {
        wp_enqueue_style('easyauthnet-authorizenet-public', plugin_dir_url(__FILE__) . '../assets/css/public.css', [], EASYAUTHNET_AUTHORIZENET_VERSION);
    }

    public function admin_scripts() {
        if (!$this->is_admin_settings_page()) {
            return;
        }
        wp_enqueue_style('easyauthnet-authorizenet-admin', plugin_dir_url(__FILE__) . '../assets/css/admin.css', [], EASYAUTHNET_AUTHORIZENET_VERSION);
        wp_enqueue_script('easyauthnet-authorizenet-admin-js', plugin_dir_url(__FILE__) . '../assets/js/easyauthnet-authorizenet-admin.js', ['jquery'], EASYAUTHNET_AUTHORIZENET_VERSION, true);
        wp_localize_script('easyauthnet-authorizenet-admin-js', 'easyauthnetWebhook', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('easyauthnet_webhook_status'),
            'i18n'    => [
                'checking'  => __('Checking…', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'repairing' => __('Repairing…', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'timeout'   => __('No test notification arrived within 60 seconds. Authorize.Net could not reach this site, or it is still retrying. Check that nothing (security plugin, firewall, CDN, maintenance mode, password protection) blocks POST requests to the webhook URL, then click "Check webhook" to see the delivery status Authorize.Net reports.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'error'     => __('Request failed. Please reload the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
        ]);
    }

    protected function is_admin_settings_page() {
        $allowed_sections = array(
            'easyauthnet_authorizenet',
            'easyauthnet_authorizenet_echeck',
            'easyauthnet_authorizenet_googlepay',
            'easyauthnet_authorizenet_applepay'
        );
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        return isset($_GET['page'], $_GET['section']) && 'wc-settings' === $_GET['page'] && in_array(sanitize_text_field(wp_unslash($_GET['section'])), $allowed_sections, true);
    }

    public function generate_authorizenet_webhook_status_html($field_key, $data) {
        if (!class_exists('EASYAUTHNET_AuthorizeNet_Webhook_Status')) {
            return '';
        }
        return '<tr valign="top"><td colspan="2" class="forminp easyauthnet-webhook-cell">'
                . EASYAUTHNET_AuthorizeNet_Webhook_Status::render_panel()
                . '</td></tr>';
    }

    /**
     * The webhook panel is display-only; never store a value for it.
     */
    public function validate_authorizenet_webhook_status_field($key, $value) {
        return '';
    }

    public function generate_authorizenet_signup_banner_html($field_key, $data) {
        if (isset($data['type']) && $data['type'] === 'authorizenet_signup_banner') {
            $field_key = $this->get_field_key($field_key);
            ob_start();
            ?>
            <tr valign="top">
                <td class="forminp" id="<?php echo esc_attr($field_key); ?>">
                    <?php
                    $signup_url = 'https://account.authorize.net/signUpNow?resellerId=27457';
                    $direct_url = 'https://account.authorize.net/signUpNow?resellerId=27457';
                    ?>

                    <div class="easyauthnet-signup-box" role="region" aria-labelledby="<?php echo esc_attr($field_key); ?>-heading">
                        <!-- For Business Owners -->
                        <h4 id="<?php echo esc_attr($field_key); ?>-heading">
                            <span class="dashicons dashicons-businessperson" aria-hidden="true"></span>
                            <?php esc_html_e('For Business Owners', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                        </h4>
                        <p class="description">
                            <?php esc_html_e('Sign up your business to start accepting payments with Authorize.Net.', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                        </p>
                        <p>
                            <a href="<?php echo esc_url($signup_url); ?>" 
                               class="button button-primary easyauthnet-register-btn" 
                               target="_blank"
                               aria-label="<?php esc_attr_e('Sign up with Authorize.Net', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>">
                                   <?php esc_html_e('Sign Up with Authorize.Net', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                            </a>
                        </p>

                        <hr />

                        <!-- For Developers -->
                        <h4>
                            <span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
                            <?php esc_html_e('For Developers', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                        </h4>
                        <p class="description">
                            <?php esc_html_e('Share this referral link with your client for easy sign-up.', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                        </p>

                        <div class="easyauthnet-copy-wrap">
                            <input type="text"
                                   id="<?php echo esc_attr($field_key); ?>-ref-link"
                                   class="easyauthnet-copy-input"
                                   value="<?php echo esc_attr($direct_url); ?>"
                                   readonly />
                            <button type="button"
                                    class="button easyauthnet-copy-link"
                                    data-link="<?php echo esc_attr($direct_url); ?>">
                                        <?php esc_html_e('Copy Link', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                            </button>
                        </div>
                        <hr />
                        <p class="description">
                            <?php esc_html_e('After signing up, Authorize.Net will provide the API credentials required in the connection section below.', 'payment-gateway-for-authorize-net-for-woocommerce'); ?> <br>
                            <?php esc_html_e('If you already have Authorize.Net API credentials, proceed directly to Step 2.', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                        </p>
                    </div>
                </td>
            </tr>
            <?php
            return ob_get_clean();
        }
    }

    public function init_form_fields() {
        $this->form_fields = [
            'section_one' => [
                'title' => __('Step 1: Create an Authorize.Net Account (optional, for new Authorize.Net users only)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'class' => 'easyauthnet-authorizenet-collapsible-section'
            ],
            'signup_account' => array(
                'type' => 'authorizenet_signup_banner',
            ),
            'section_sandbox' => [
                'title' => __('Step 2: Connect Your Authorize.Net Account', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'class' => 'easyauthnet-authorizenet-collapsible-section'
            ],
            'environment' => [
                'title' => __('Environment', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'description' => __('Select whether to use Sandbox (test mode) or Live (production).', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'options' => [
                    'sandbox' => __('Sandbox (Test Mode)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'live' => __('Live (Production)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
                'default' => 'live',
            ],
            'enabled' => [
                'title' => __('Enable/Disable', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable Credit / Debit Card', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'yes',
            ],
            'title' => [
                'title' => __('Title', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __('This controls the payment method title displayed during checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => __('Credit / Debit Card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'description' => [
                'title' => __('Description', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'textarea',
                'css' => 'width: 400px;',
                'description' => __('This controls the text shown below the title during checkout.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'default' => __('Pay securely using your credit or debit card.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'sandbox_api_login_id' => [
                'title' => __('Sandbox API Login ID', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __(
                        'Get from <a href="https://sandbox.authorize.net/" target="_blank">sandbox.authorize.net</a> → <code>Account → Settings → Security Settings → API Credentials & Keys</code>.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                ),
                'desc_tip' => false,
                'custom_attributes' => ['autocomplete' => 'off'],
            ],
            'sandbox_transaction_key' => [
                'title' => __('Sandbox Transaction Key', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'password',
                'custom_attributes' => ['autocomplete' => 'off'],
            ],
            'sandbox_signature_key' => [
                'title' => __('Sandbox Signature Key', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'password',
                'description' => __('Used to verify the authenticity of Authorize.Net webhook notifications.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'custom_attributes' => ['autocomplete' => 'off'],
            ],
            'live_api_login_id' => [
                'title' => __('Live API Login ID', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'description' => __(
                        'Get from <a href="https://account.authorize.net/" target="_blank">account.authorize.net</a> → <code>Account → Settings → Security Settings → API Credentials & Keys</code>.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                ),
                'desc_tip' => false,
                'custom_attributes' => ['autocomplete' => 'off'],
            ],
            'live_transaction_key' => [
                'title' => __('Live Transaction Key', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'password',
                'custom_attributes' => ['autocomplete' => 'off'],
            ],
            'live_signature_key' => [
                'title' => __('Live Signature Key', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'password',
                'description' => __('Used to verify the authenticity of Authorize.Net webhook notifications.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'desc_tip' => true,
                'custom_attributes' => ['autocomplete' => 'off'],
            ],
            'section_webhook' => [
                'title' => __('Step 3: Webhook Status', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'class' => 'easyauthnet-authorizenet-collapsible-section',
            ],
            'webhook_status' => [
                'type' => 'authorizenet_webhook_status',
            ],
            'section_checkout' => [
                'title' => __('Additional Settings', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'class' => 'easyauthnet-authorizenet-collapsible-section',
            ],
            'tokenization' => [
                'title' => __('Tokenization', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Enable customers to save cards for future purchases.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'no',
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
            'accepted_card_logos' => [
                'title' => __('Card Logos', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'multiselect',
                'class' => 'wc-enhanced-select',
                'css' => 'width: 350px;',
                'description' => __(
                        'Choose which card logos to display at checkout. This controls the displayed icons only — which card brands are actually accepted (e.g. American Express) is governed by your Authorize.Net merchant account.',
                        'payment-gateway-for-authorize-net-for-woocommerce'
                ),
                'desc_tip' => true,
                'default' => ['visa', 'mastercard', 'amex', 'discover', 'jcb', 'diners'],
                'options' => [
                    'visa' => __('Visa', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'mastercard' => __('MasterCard', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'amex' => __('American Express', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'discover' => __('Discover', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'jcb' => __('JCB', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    'diners' => __('Diners Club', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
            ],
            'section_recaptcha' => [
                'title' => __('Fraud Protection - Google reCAPTCHA v3', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'title',
                'description' => __('Protect card and eCheck checkout against card-testing attacks. Create v3 keys at https://www.google.com/recaptcha/admin. Verification applies to checkout payments only.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'recaptcha_enabled' => [
                'title' => __('Enable reCAPTCHA', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Verify checkout payments with Google reCAPTCHA v3', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'no',
                'description' => __('Important: if you use a full-page cache, clear it after enabling or disabling so the checkout page loads the reCAPTCHA script. Test a checkout right after enabling.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'recaptcha_site_key' => [
                'title' => __('reCAPTCHA v3 Site Key', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'text',
                'default' => '',
            ],
            'recaptcha_secret_key' => [
                'title' => __('reCAPTCHA v3 Secret Key', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'password',
                'default' => '',
            ],
            'recaptcha_score' => [
                'title' => __('Minimum Score', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'select',
                'default' => '0.5',
                'options' => [
                    '0.3' => '0.3 (' . __('lenient', 'payment-gateway-for-authorize-net-for-woocommerce') . ')',
                    '0.5' => '0.5 (' . __('recommended', 'payment-gateway-for-authorize-net-for-woocommerce') . ')',
                    '0.7' => '0.7 (' . __('strict', 'payment-gateway-for-authorize-net-for-woocommerce') . ')',
                ],
                'description' => __('Payments scoring below this value are rejected. Google scores 1.0 as very likely human, 0.0 as very likely a bot.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ],
            'recaptcha_verify_logged_in' => [
                'title' => __('Verify Logged-in Customers', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'type' => 'checkbox',
                'label' => __('Also verify payments from logged-in customers', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'default' => 'no',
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

    public function payment_fields() {
        if ($this->supports('tokenization') && is_checkout()) {
            $this->tokenization_script();
            $this->saved_payment_methods();
            $this->form();
            $this->save_payment_method_checkbox();
        } else {
            $this->form();
        }
    }

    public function form() {
        wp_enqueue_script('wc-credit-card-form');
        $id = esc_attr($this->id);
        ?>
        <div id="wc-<?php echo esc_attr($id); ?>-form" class="wc-credit-card-form wc-payment-form">
            <div class="easyauthnet_authorizenet-field full-width">
                <label for="<?php echo esc_attr($id); ?>-card-number">
        <?php echo esc_html_x('Card number', 'Important', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                </label>
                <div id="<?php echo esc_attr($id); ?>-card-number-wrapper">
                    <input
                        id="<?php echo esc_attr($id); ?>-card-number"
                        class="input-text wc-credit-card-form-card-number"
                        type="tel"
                        inputmode="numeric"
                        autocomplete="cc-number"
                        autocorrect="no"
                        autocapitalize="no"
                        spellcheck="no"
                        placeholder="&bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull; &bull;&bull;&bull;&bull;"
        <?php echo $this->field_name('card-number'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped         ?>
                        />
                </div>
            </div>
            <div class="easyauthnet_authorizenet-field half-width">
                <label for="<?php echo esc_attr($id); ?>-card-expiry">
        <?php echo esc_html_x('Expiration date', 'Important', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                </label>
                <div id="<?php echo esc_attr($id); ?>-card-expiry-wrapper">
                    <input
                        id="<?php echo esc_attr($id); ?>-card-expiry"
                        class="input-text wc-credit-card-form-card-expiry"
                        type="tel"
                        inputmode="numeric"
                        autocomplete="cc-exp"
                        autocorrect="no"
                        autocapitalize="no"
                        spellcheck="no"
                        placeholder="<?php echo esc_attr__('MM / YY', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>"
        <?php echo $this->field_name('card-expiry'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped         ?>
                        />
                </div>
            </div>
            <div class="easyauthnet_authorizenet-field half-width">
                <label for="<?php echo esc_attr($id); ?>-card-cvc">
        <?php echo esc_html_x('Security code', 'Important', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
                </label>
                <div class="easyauthnet_authorizenet-cvc-wrapper">
                    <input
                        id="<?php echo esc_attr($id); ?>-card-cvc"
                        class="input-text wc-credit-card-form-card-cvc"
                        type="tel"
                        inputmode="numeric"
                        autocomplete="off"
                        autocorrect="no"
                        autocapitalize="no"
                        spellcheck="no"
                        maxlength="4"
                        placeholder="<?php echo esc_attr__('CVV', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>"
        <?php echo $this->field_name('card-cvc'); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped         ?>
                        />
                    <div class="easyauthnet_authorizenet-parent-card-cvv-icon">
                        <svg class="easyauthnet_authorizenet-card-cvc-icon" width="24" height="24" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" fill="var(--colorIconCardCvc)" role="img" aria-labelledby="cvcDesc">
                        <path opacity=".2" fill-rule="evenodd" clip-rule="evenodd" d="M15.337 4A5.493 5.493 0 0013 8.5c0 1.33.472 2.55 1.257 3.5H4a1 1 0 00-1 1v1a1 1 0 001 1h16a1 1 0 001-1v-.6a5.526 5.526 0 002-1.737V18a2 2 0 01-2 2H3a2 2 0 01-2-2V6a2 2 0 012-2h12.337zm6.707.293c.239.202.46.424.662.663a2.01 2.01 0 00-.662-.663z"></path>
                        <path opacity=".4" fill-rule="evenodd" clip-rule="evenodd" d="M13.6 6a5.477 5.477 0 00-.578 3H1V6h12.6z"></path>
                        <path fill-rule="evenodd" clip-rule="evenodd" d="M18.5 14a5.5 5.5 0 110-11 5.5 5.5 0 010 11zm-2.184-7.779h-.621l-1.516.77v.786l1.202-.628v3.63h.943V6.22h-.008zm1.807.629c.448 0 .762.251.762.613 0 .393-.37.668-.904.668h-.235v.668h.283c.565 0 .95.282.95.691 0 .393-.377.66-.911.66-.393 0-.786-.126-1.194-.37v.786c.44.189.88.291 1.312.291 1.029 0 1.736-.526 1.736-1.288 0-.535-.33-.967-.88-1.14.472-.157.778-.573.778-1.045 0-.738-.652-1.241-1.595-1.241a3.143 3.143 0 00-1.234.267v.77c.378-.212.763-.33 1.132-.33zm3.394 1.713c.574 0 .974.338.974.778 0 .463-.4.785-.974.785-.346 0-.707-.11-1.076-.337v.809c.385.173.778.26 1.163.26.204 0 .392-.032.573-.08a4.313 4.313 0 00.644-2.262l-.015-.33a1.807 1.807 0 00-.967-.252 3 3 0 00-.448.032V6.944h1.132a4.423 4.423 0 00-.362-.723h-1.587v2.475a3.9 3.9 0 01.943-.133z"></path>
                        </svg>

                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    protected function is_using_saved_payment_method() {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        return isset($_POST["wc-{$this->id}-payment-token"]) && 'new' !== $_POST["wc-{$this->id}-payment-token"];
    }

    public function process_payment($order_id) {
        $order = wc_get_order($order_id);

        if (! $order) {
            if ($this->is_store_api_request()) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('AuthorizeNet_API', __('Invalid order.', 'payment-gateway-for-authorize-net-for-woocommerce'), 400);
            }
            wc_add_notice(__('Invalid order.', 'payment-gateway-for-authorize-net-for-woocommerce'), 'error');
            return ['result' => 'failure'];
        }

        try {
            $this->log_start_payment($order);
            if (class_exists('EASYAUTHNET_AuthorizeNet_ReCaptcha')) {
                $recaptcha_result = EASYAUTHNET_AuthorizeNet_ReCaptcha::verify_checkout_request();
                if (is_wp_error($recaptcha_result)) {
                    return $this->fail_with_error($order, $recaptcha_result);
                }
            }
            if ($this->is_change_payment_method_request($order)) {
                return $this->process_change_payment_method($order);
            }
            if ($this->is_pre_order_requiring_tokenization($order)) {
                return $this->process_pre_order_checkout($order);
            }
            if ($this->is_subscription_checkout_missing_token($order)) {
                return $this->fail_due_to_missing_token();
            }
            if ($this->is_using_saved_card()) {
                $order_total = floatval($order->get_total());
                if ($order_total <= 0 && $this->is_subscription_order($order)) {
                    self::log("Subscription order with free trial - skipping charge");
                    $order->payment_complete();
                    return $this->success_redirect($order);
                } else {
                    return $this->process_with_saved_card($order);
                }
            }
            return $this->process_with_new_card($order);
            // Throwable, not Exception: a PHP Error (TypeError, ArgumentCountError,
            // "class not found") is not an Exception, so catching Exception alone
            // let it escape. WC_Checkout::process_checkout() only catches Exception
            // too, so it killed the request, and WooCommerce never got to write the
            // JSON body the checkout script expects. The browser logged "Unable to
            // fix malformed JSON" and the shopper saw the generic checkout error
            // with nothing in the logs to explain it.
        } catch (Throwable $ex) {
            if ($ex instanceof \Automattic\WooCommerce\StoreApi\Exceptions\RouteException) {
                throw $ex;
            }
            return $this->handle_payment_exception($order, $ex);
        }
    }

    protected function log_start_payment($order) {
        $this->log("Starting payment processing", [
            'order_id' => $order->get_id(),
            'amount' => wc_format_decimal($order->get_total(), 2),
            'currency' => $order->get_currency(),
            'customer_id' => $order->get_customer_id(),
            'is_subscription' => $this->is_subscription_order($order),
            'is_renewal' => $this->is_renewal_order($order),
            'payment_method' => $order->get_payment_method()
        ]);
    }

    protected function is_subscription_checkout_missing_token($order) {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $missing = $this->is_subscription_order($order) && !$this->is_using_saved_card() && empty($_POST['easyauthnet_authorizenet_token']);
        if ($missing) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing
            $this->log("Subscription checkout missing token", ['is_using_saved_card' => $this->is_using_saved_card(), 'has_token' => !empty($_POST['easyauthnet_authorizenet_token'])]);
        }
        return $missing;
    }

    protected function fail_due_to_missing_token() {
        $message = __('Saving a payment method is required for subscription purchases.', 'payment-gateway-for-authorize-net-for-woocommerce');
        $this->log("Subscription checkout failed - missing token", ['error' => $message]);
        wc_add_notice($message, 'error');
        // WooCommerce expects 'failure' (not 'fail').
        return ['result' => 'failure'];
    }

    /**
     * Whether this request is a WooCommerce Subscriptions "change payment
     * method" request for a subscription. These requests must never charge
     * the customer - only the payment method is updated.
     *
     * @param WC_Order $order
     * @return bool
     */
    protected function is_change_payment_method_request($order) {
        if (!class_exists('WC_Subscriptions_Change_Payment_Gateway') || !function_exists('wcs_is_subscription')) {
            return false;
        }
        $is_change_request = WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment
                || did_action('woocommerce_subscriptions_pre_update_payment_method');
        return $is_change_request && wcs_is_subscription($order);
    }

    /**
     * Handle a subscription "change payment method" request by assigning a
     * saved (or newly tokenized) payment method to the subscription without
     * charging it.
     *
     * @param WC_Subscription $subscription
     * @return array
     */
    protected function process_change_payment_method($subscription) {
        $this->log('Processing change payment method request', ['subscription_id' => $subscription->get_id()]);

        // Contain tokenization failures here: letting an exception reach
        // process_payment()'s generic handler would call update_status('failed')
        // on the active subscription, which must never happen for a
        // payment-method change.
        try {
            $token = $this->acquire_checkout_token($subscription);
        } catch (Exception $e) {
            $token = new WP_Error('easyauthnet_token_error', wp_strip_all_tags($e->getMessage()));
        }
        if (is_wp_error($token)) {
            wc_add_notice($token->get_error_message(), 'error');
            return ['result' => 'failure'];
        }

        $this->assign_checkout_token($subscription, $token);

        $this->log('Payment method changed for subscription', ['subscription_id' => $subscription->get_id(), 'token_id' => $token->get_id()]);

        return [
            'result' => 'success',
            'redirect' => $this->get_return_url($subscription),
        ];
    }

    /**
     * Resolve the payment token for a no-charge checkout flow: the selected
     * saved card, or a newly tokenized card (saved via CIM, not charged).
     *
     * @param WC_Order $order Order or subscription.
     * @return WC_Payment_Token|WP_Error
     */
    protected function acquire_checkout_token($order) {
        if ($this->is_using_saved_card()) {
            $token_key = 'wc-' . $this->id . '-payment-token';
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified earlier in the request.
            $token_id = isset($_POST[$token_key]) ? absint(wp_unslash($_POST[$token_key])) : 0;
            $token = WC_Payment_Tokens::get($token_id);
            if (!$this->is_token_valid($token)) {
                return new WP_Error('easyauthnet_invalid_token', __('Invalid saved payment method selected.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            return $token;
        }

        $opaque_data = $this->get_opaque_card_data();
        if (empty($opaque_data['gateway_token']['dataValue'])) {
            return new WP_Error('easyauthnet_missing_token', __('Missing or invalid card token. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }
        $token = $this->maybe_save_payment_token($order, $opaque_data);
        if (is_wp_error($token)) {
            return $token;
        }
        if (!$token instanceof WC_Payment_Token) {
            return new WP_Error('easyauthnet_token_not_saved', __('The payment method could not be saved. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }
        return $token;
    }

    /**
     * Point an order/subscription at a single saved token (replace, not
     * append, so later charges always resolve to this token).
     *
     * @param WC_Order         $order
     * @param WC_Payment_Token $token
     */
    protected function assign_checkout_token($order, $token) {
        EASYAUTHNET_Subscription_Helper::set_payment_token_ids($order, [(int) $token->get_id()]);
        $order->update_meta_data('_easyauthnet_authorizenet_token_id', (int) $token->get_id());
        $order->save();
    }

    /**
     * Whether the order contains a WooCommerce Pre-Orders product that is
     * charged upon release, so checkout must tokenize instead of charging.
     *
     * @param WC_Order $order
     * @return bool
     */
    protected function is_pre_order_requiring_tokenization($order) {
        return class_exists('WC_Pre_Orders_Order')
                && WC_Pre_Orders_Order::order_contains_pre_order($order)
                && WC_Pre_Orders_Order::order_requires_payment_tokenization($order);
    }

    /**
     * Handle checkout for a pre-order that is charged upon release: save the
     * payment method now (no charge) and mark the order as pre-ordered. The
     * actual charge happens when the pre-order is released
     * (see EASYAUTHNET_AuthorizeNet_PreOrders_Compat).
     *
     * @param WC_Order $order
     * @return array
     */
    protected function process_pre_order_checkout($order) {
        $this->log('Processing pre-order checkout (tokenize now, charge upon release)', ['order_id' => $order->get_id()]);

        $token = $this->acquire_checkout_token($order);
        if (is_wp_error($token)) {
            wc_add_notice($token->get_error_message(), 'error');
            return ['result' => 'failure'];
        }

        $this->assign_checkout_token($order, $token);

        WC_Pre_Orders_Order::mark_order_as_pre_ordered($order);
        $order->add_order_note(__('Authorize.Net: payment method saved for pre-order. The card will be charged when the pre-order is released.', 'payment-gateway-for-authorize-net-for-woocommerce'));

        return $this->success_redirect($order);
    }

    /**
     * Expose the saved-token meta to WooCommerce Subscriptions so admins can
     * change/repair the payment method on a subscription
     * (supports subscription_payment_method_change_admin).
     *
     * @param array           $payment_meta
     * @param WC_Subscription $subscription
     * @return array
     */
    public function add_subscription_payment_meta($payment_meta, $subscription) {
        $payment_meta[$this->id] = [
            'post_meta' => [
                '_easyauthnet_authorizenet_token_id' => [
                    'value' => $subscription->get_meta('_easyauthnet_authorizenet_token_id', true),
                    'label' => __('Saved payment token ID', 'payment-gateway-for-authorize-net-for-woocommerce'),
                ],
            ],
        ];
        return $payment_meta;
    }

    /**
     * When a failing renewal's payment method is updated, copy the working
     * token meta from the renewal order onto the subscription so future
     * renewals use it.
     *
     * @param WC_Subscription $subscription
     * @param WC_Order        $renewal_order
     */
    public function update_failing_payment_method($subscription, $renewal_order) {
        if (class_exists('EASYAUTHNET_Subscription_Helper')) {
            EASYAUTHNET_Subscription_Helper::copy_token_meta($renewal_order, $subscription);
        }
    }

    protected function is_using_saved_card() {
        $token_key = 'wc-' . $this->id . '-payment-token';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $has_new_opaque = !empty($_POST['easyauthnet_authorizenet_token']);
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        $token_raw = isset($_POST[$token_key]) ? sanitize_text_field(wp_unslash($_POST[$token_key])) : '';
        $is_using_saved = !$has_new_opaque && $token_raw !== 'new' && is_numeric($token_raw) && (int) $token_raw > 0;
        $this->log('Checking if using saved card', [
            'has_new_opaque' => $has_new_opaque,
            'is_using_saved' => $is_using_saved,
            'token_value' => $token_raw,
        ]);
        return $is_using_saved;
    }

    protected function process_with_saved_card($order) {
        $token_key = 'wc-' . $this->id . '-payment-token';
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce is validated earlier
        if (isset($_POST[$token_key])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified earlier in the request
            $token_id = absint(wp_unslash($_POST[$token_key]));
        } else {
            $token_id = 0; // or handle as needed
        }
        $token = WC_Payment_Tokens::get($token_id);
        $this->log("Processing with saved card", ['token_id' => $token_id, 'token_valid' => $this->is_token_valid($token), 'token_type' => $token ? $token->get_type() : 'none', 'token_last4' => $token ? $token->get_last4() : 'none']);
        if (!$this->is_token_valid($token)) {
            $error = __('Invalid saved payment method selected.', 'payment-gateway-for-authorize-net-for-woocommerce');
            $this->log("Invalid token encountered", ['error' => $error]);
            wc_add_notice($error, 'error');
            // WooCommerce expects 'failure' (not 'fail').
            return ['result' => 'failure'];
        }
        $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token($order, $token);
        if (is_wp_error($response)) {
            $this->log("Failed to charge saved token", ['error_code' => $response->get_error_code(), 'error_message' => $response->get_error_message()]);
            return $this->fail_with_error($order, $response);
        }
        $this->log("Successfully charged saved token", ['transaction_id' => $response['transaction_id'] ?? 'N/A', 'response_code' => $response['response_code'] ?? null, 'auth_code' => $response['auth_code'] ?? null]);
        EASYAUTHNET_AuthorizeNet_API_Handler::complete_payment($order, $response['transaction_id']);
        if ($this->is_subscription_order($order)) {
            EASYAUTHNET_Subscription_Helper::assign_token_to_order_and_subscriptions($order, $token);
        }
        return $this->success_redirect($order);
    }

    protected function is_token_valid($token) {
        return $token instanceof WC_Payment_Token
                && $this->id === $token->get_gateway_id()
                && $token->get_user_id() === get_current_user_id();
    }

    protected function process_with_new_card($order) {
        $opaque_data = $this->get_opaque_card_data();
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified earlier in the request
        $card_type = isset($_POST['easyauthnet_authorizenet_card_type']) ? sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_card_type'])) : '';
        $this->log("Processing with new card", ['has_opaque_data' => !empty($opaque_data['gateway_token']['dataValue']), 'card_type' => $card_type]);
        // Card brand acceptance (Visa, Amex, etc.) is enforced authoritatively by the
        // Authorize.Net merchant account, which returns the real decline reason when a
        // brand is not enabled. We deliberately do not gate on the client-detected card
        // type here: doing so produced false declines (e.g. American Express) for cards
        // the gateway would have accepted. The "Accepted Cards" setting now controls only
        // which logos are displayed at checkout.
        if (empty($opaque_data['gateway_token']['dataValue'])) {
            $error = __('Missing or invalid card token. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce');
            $this->log("Missing card token", ['error' => $error]);
            wc_add_notice($error, 'error');
            // WooCommerce expects 'failure' (not 'fail').
            return ['result' => 'failure'];
        }
        if ($this->should_save_card($order)) {
            return $this->save_card_and_charge($order, $opaque_data);
        }
        return $this->charge_without_saving($order, $opaque_data['gateway_token']);
    }

    /**
     * phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce is verified earlier in the request flow.
     * phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Input is explicitly sanitized before use.
     */
    protected function get_opaque_card_data() {
        $token_value = '';
        if (isset($_POST['easyauthnet_authorizenet_token'])) {
            $token_value = wc_clean(wp_unslash($_POST['easyauthnet_authorizenet_token']));
        }
        $last4 = '';
        if (isset($_POST['easyauthnet_authorizenet_card_last4'])) {
            $last4 = sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_card_last4']));
        }
        $card_type = '';
        if (isset($_POST['easyauthnet_authorizenet_card_type'])) {
            $card_type = sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_card_type']));
        }
        $expiry = '';
        if (isset($_POST['easyauthnet_authorizenet_card_expiry'])) {
            $expiry = sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_card_expiry']));
        }
        $data = [
            'gateway_token' => [
                'dataDescriptor' => 'COMMON.ACCEPT.INAPP.PAYMENT',
                'dataValue' => $token_value,
            ],
            'last4' => $last4,
            'card_type' => $card_type,
            'expiry' => $expiry,
        ];
        $this->log(
                'Retrieved opaque card data',
                [
                    'has_token' => !empty($data['gateway_token']['dataValue']),
                    'last4' => !empty($data['last4']) ? '****' . $data['last4'] : 'none',
                    'card_type' => $data['card_type'] ?? 'none',
                    'expiry' => $data['expiry'] ?? 'none',
                ]
        );
        return $data;
    }

    protected function should_save_card($order) {
        $field_key = 'wc-' . $this->id . '-new-payment-method';

        // Sanitize input early
        $field_value = isset($_POST[$field_key]) ? sanitize_text_field(wp_unslash($_POST[$field_key])) : '';

        // Validate against allowed values
        $user_opted_in = in_array($field_value, ['1', 'true'], true);

        // Determine if it's a subscription order
        $is_subscription = $this->is_subscription_order($order);
        $has_customer_account = ($order instanceof WC_Order) && ((int) $order->get_user_id() > 0);

        // Default logic: save only when explicitly required.
        // - User opted in via the "Save payment method" checkbox, OR
        // - Subscription order (requires a reusable token for renewals).
        // Pre-orders charged upon release never reach this method: process_payment()
        // routes them to process_pre_order_checkout(), which always tokenizes.
        $should_save = $user_opted_in || $is_subscription;

        // Guest checkouts cannot save reusable methods to My Account, so the
        // default never saves for guests. Integrations that need a token
        // persisted to the order (FunnelKit, CheckoutWC bumps) force it via
        // the filter below.
        if ($should_save && !$is_subscription && !$has_customer_account) {
            $should_save = false;
        }

        /**
         * Filter whether the Authorize.Net card should be saved.
         *
         * Runs after the default guardrails so integrations (FunnelKit
         * checkout/upsell, CheckoutWC one-click bumps, ...) can deliberately
         * force tokenization - including for guests, where the token is
         * persisted to the order for post-checkout charges.
         *
         * @param bool                              $should_save Current decision.
         * @param WC_Order                          $order       Order object.
         * @param EASYAUTHNET_AuthorizeNet_Gateway  $gateway     Gateway instance.
         */
        $should_save = (bool) apply_filters('easyauthnet_authorizenet_should_save_card', $should_save, $order, $this);

        // Log debug values safely
        $this->log('Checking if should save card', [
            'field_value' => $field_value,
            'user_opted_in' => $user_opted_in,
            'is_subscription' => $is_subscription,
            'has_customer_account' => $has_customer_account,
            'final_should_save' => $should_save,
        ]);

        return $should_save;
    }

    /**
     * Check if the current request is a FunnelKit checkout/offer context.
     *
     * @return bool
     */
    protected function is_funnelkit_checkout_context() {
        if (!class_exists('EASYAUTHNET_AuthorizeNet_FunnelKit_Compat')) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $keys = ['wfacp_id', 'wfocu_id', 'wfocu_offer', 'funnelkit_offer'];
        foreach ($keys as $key) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if (isset($_REQUEST[$key]) && '' !== wp_unslash($_REQUEST[$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether checkout should force the Save payment method checkbox.
     *
     * @return bool
     */
    protected function should_force_save_for_funnelkit() {
        return class_exists('EASYAUTHNET_AuthorizeNet_FunnelKit_Compat') && $this->is_funnelkit_checkout_context();
    }

    protected function save_card_and_charge($order, $opaque_data) {
        $this->log("Attempting to save card and charge");
        $token = $this->maybe_save_payment_token($order, $opaque_data);

        // Graceful fallback: if the card is already saved in CIM, do NOT fail checkout.
        // Instead, skip saving and proceed with charging.
        if (is_wp_error($token)) {
            $error_code = $token->get_error_code();
            $error_data = $token->get_error_data();
            $anet_code  = '';
            if (is_array($error_data) && !empty($error_data['error_code'])) {
                $anet_code = (string) $error_data['error_code'];
            }
            $this->log("Failed to save payment token", ['error_code' => $error_code, 'error_message' => $token->get_error_message()]);

            if ($error_code === 'easyauthnet_ots_token_consumed') {
                $this->log('OTS token was consumed by duplicate-profile check; direct charge not possible — asking customer to retry', [
                    'order_id' => $order->get_id(),
                ]);
                wc_add_notice($token->get_error_message(), 'error');
                return ['result' => 'failure'];
            }

            // Graceful fallback: intermittent Authorize.Net E00114 (Invalid OTS Token).
            // In this scenario, the CIM save fails but we can still charge the order using opaque data.
            // NOTE: For subscriptions, this will successfully charge the initial order but the card will NOT be saved
            // for renewals; we add an order note so the merchant can follow up.
            if ($anet_code === 'E00114' || stripos((string) $token->get_error_message(), 'Invalid OTS Token') !== false) {
                $this->log('CIM save failed with Invalid OTS Token - falling back to one-time charge using opaque data', [
                    'order_id' => $order->get_id(),
                    'wp_error_code' => $error_code,
                    'anet_error_code' => $anet_code ?: 'E00114',
                    'is_subscription' => $this->is_subscription_order($order),
                ]);

                if ($order instanceof WC_Order) {
                    $order->add_order_note(
                        __('Authorize.Net: Card could not be saved to CIM (Invalid OTS Token). Order was charged as a one-time payment. Customer may need to re-add a saved payment method for future renewals.', 'payment-gateway-for-authorize-net-for-woocommerce')
                    );
                }

                return $this->charge_without_saving($order, $opaque_data['gateway_token']);
            }

            if ($error_code === 'easyauthnet_duplicate_payment_profile') {
                $this->log('Duplicate payment profile detected - skipping save and continuing payment flow', [
                    'order_id' => $order->get_id(),
                    'user_id' => $order->get_user_id(),
                    'last4' => !empty($opaque_data['last4']) ? '****' . $opaque_data['last4'] : 'none',
                    'card_type' => $opaque_data['card_type'] ?? 'none',
                ]);

                // If Authorize.Net returned the duplicate payment profile ID, charge via CIM profile.
                // IMPORTANT: do NOT attempt to charge with opaque data here because the token may
                // have already been consumed by the CIM validation step (leading to E00114).
                $dup_customer_profile_id = is_array($error_data) ? ($error_data['customer_profile_id'] ?? '') : '';
                $dup_payment_profile_id  = is_array($error_data) ? ($error_data['customer_payment_profile_id'] ?? '') : '';

                if (!empty($dup_payment_profile_id)) {
                    $user_id = (int) $order->get_user_id();

                    // Try to locate an existing Woo token that matches this CIM payment profile.
                    $existing_by_profile = null;
                    if ($user_id > 0) {
                        $tokens = WC_Payment_Tokens::get_customer_tokens($user_id, $this->id);
                        foreach ($tokens as $t) {
                            if ($t instanceof WC_Payment_Token && (string) $t->get_token() === (string) $dup_payment_profile_id) {
                                $existing_by_profile = $t;
                                break;
                            }
                        }
                    }

                    $token_to_use = $existing_by_profile;

                    // If not found, create a Woo token so renewals/manual reuse can work.
                    if (!$token_to_use && $user_id > 0) {
                        $token_to_use = new WC_Payment_Token_CC();
                        $token_to_use->set_token($dup_payment_profile_id);
                        $token_to_use->set_gateway_id($this->id);
                        $token_to_use->set_card_type(strtolower($opaque_data['card_type'] ?? ''));
                        $token_to_use->set_last4($opaque_data['last4'] ?? '');

                        $expiry = $opaque_data['expiry'] ?? '';
                        if (preg_match('/^(\d{2})\/(\d{2})$/', $expiry, $m)) {
                            $token_to_use->set_expiry_month($m[1]);
                            $token_to_use->set_expiry_year('20' . $m[2]);
                        }

                        $token_to_use->set_user_id($user_id);
                        $token_to_use->set_default(true);
                        if (!empty($dup_customer_profile_id)) {
                            $token_to_use->add_meta_data('customer_profile_id', $dup_customer_profile_id, true);
                        }
                        $token_to_use->add_meta_data('payment_profile_id', $dup_payment_profile_id, true);
                        $token_to_use->add_meta_data('created_via_order_id', $order->get_id(), true);
                        $token_to_use->save();

                        $this->log('Created Woo token for duplicate CIM payment profile', [
                            'token_id' => $token_to_use->get_id(),
                            'payment_profile_id' => $this->mask_sensitive_data($dup_payment_profile_id),
                        ]);
                    }

                    if ($token_to_use) {
                        if ($this->is_subscription_order($order)) {
                            EASYAUTHNET_Subscription_Helper::assign_token_to_order_and_subscriptions($order, $token_to_use);
                        }

                        $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token($order, $token_to_use);
                        if (!is_wp_error($response)) {
                            $this->log('Successfully charged using duplicate CIM payment profile', [
                                'transaction_id' => $response['transaction_id'] ?? 'N/A',
                            ]);
                            EASYAUTHNET_AuthorizeNet_API_Handler::complete_payment($order, $response['transaction_id']);
                            return $this->success_redirect($order);
                        }

                        $this->log('Charge using duplicate CIM payment profile failed', [
                            'error_code' => $response->get_error_code(),
                            'error_message' => $response->get_error_message(),
                        ]);
                        // Fall through to existing-token lookup below, then final fallback.
                    }
                }

                // 1) Try to reuse an existing Woo token for the same card (best for subscriptions).
                $existing = $this->find_existing_token_for_card(
                        (int) $order->get_user_id(),
                        $opaque_data['last4'] ?? '',
                        $opaque_data['expiry'] ?? '',
                        $opaque_data['card_type'] ?? ''
                );

                if ($existing) {
                    $this->log('Found existing saved card token - using it for payment', [
                        'token_id' => $existing->get_id(),
                        'last4' => '****' . $existing->get_last4(),
                    ]);

                    if ($this->is_subscription_order($order)) {
                        EASYAUTHNET_Subscription_Helper::assign_token_to_order_and_subscriptions($order, $existing);
                    }

                    $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token($order, $existing);
                    if (is_wp_error($response)) {
                        $this->log('Charge with existing token failed - falling back to one-time charge', [
                            'error_code' => $response->get_error_code(),
                            'error_message' => $response->get_error_message(),
                        ]);
                    } else {
                        $this->log('Successfully charged using existing token', [
                            'transaction_id' => $response['transaction_id'] ?? 'N/A',
                            'response_code' => $response['response_code'] ?? null,
                            'auth_code' => $response['auth_code'] ?? null,
                        ]);
                        EASYAUTHNET_AuthorizeNet_API_Handler::complete_payment($order, $response['transaction_id']);
                        return $this->success_redirect($order);
                    }
                }

                // 2) Final fallback: as a last resort, attempt a one-time charge.
                // NOTE: If CIM validation already consumed the token, this may still fail with E00114.
                return $this->charge_without_saving($order, $opaque_data['gateway_token']);
            }

            return $this->fail_with_error($order, $token);
        }

        if ($this->is_subscription_order($order)) {
            EASYAUTHNET_Subscription_Helper::assign_token_to_order_and_subscriptions($order, $token);
        }
        $order_total = floatval($order->get_total());
        if ($order_total <= 0 && $this->is_subscription_order($order)) {
            $this->log("Subscription order with free trial - skipping charge");
            $order->payment_complete();
            return $this->success_redirect($order);
        }
        $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token($order, $token);
        if (is_wp_error($response)) {
            $this->log("Failed to charge after saving token", ['error_code' => $response->get_error_code(), 'error_message' => $response->get_error_message()]);
            return $this->fail_with_error($order, $response);
        }
        $this->log("Successfully charged after saving token", ['transaction_id' => $response['transaction_id'] ?? 'N/A', 'response_code' => $response['response_code'] ?? null, 'auth_code' => $response['auth_code'] ?? null]);
        EASYAUTHNET_AuthorizeNet_API_Handler::complete_payment($order, $response['transaction_id']);
        return $this->success_redirect($order);
    }

    /**
     * Attempt to find an existing WooCommerce saved token for the same card.
     *
     * This helps when the CIM payment profile already exists (duplicate), so we can continue
     * without throwing an error and still support subscriptions.
     */
    protected function find_existing_token_for_card($user_id, $last4, $expiry, $card_type = '') {
        $user_id = (int) $user_id;
        $last4 = preg_replace('/\D+/', '', (string) $last4);
        $expiry = preg_replace('/\D+/', '', (string) $expiry); // expected MMYY or MM/YYYY etc.
        $card_type = strtolower((string) $card_type);

        if (!$user_id || strlen($last4) !== 4) {
            return false;
        }

        $exp_month = '';
        $exp_year = '';
        if (strlen($expiry) >= 4) {
            $exp_month = substr($expiry, 0, 2);
            $yy = substr($expiry, -2);
            $exp_year = '20' . $yy;
        }

        $tokens = WC_Payment_Tokens::get_customer_tokens($user_id, $this->id);
        if (empty($tokens)) {
            return false;
        }

        foreach ($tokens as $t) {
            if (!($t instanceof WC_Payment_Token_CC)) {
                continue;
            }
            if ($last4 && $t->get_last4() !== $last4) {
                continue;
            }
            if ($exp_month && $t->get_expiry_month() && $t->get_expiry_month() !== $exp_month) {
                continue;
            }
            if ($exp_year && $t->get_expiry_year() && $t->get_expiry_year() !== $exp_year) {
                continue;
            }
            if ($card_type && $t->get_card_type() && strtolower($t->get_card_type()) !== $card_type) {
                // Card type can vary in naming; do not hard fail unless we have a strong mismatch.
                continue;
            }
            return $t;
        }

        return false;
    }

    protected function charge_without_saving($order, $gateway_token) {
        $this->log("Processing one-time payment without saving card");
        $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_transaction($order, $gateway_token);
        if (is_wp_error($response)) {
            $this->log("Failed to process one-time payment", ['error_code' => $response->get_error_code(), 'error_message' => $response->get_error_message()]);
            return $this->fail_with_error($order, $response);
        }
        $this->log("Successfully processed one-time payment", ['transaction_id' => $response['transaction_id'] ?? 'N/A', 'response_code' => $response['response_code'] ?? null, 'auth_code' => $response['auth_code'] ?? null]);
        EASYAUTHNET_AuthorizeNet_API_Handler::complete_payment($order, $response['transaction_id']);
        return $this->success_redirect($order);
    }

    protected function fail_with_error($order, $error) {
        $message = is_wp_error($error) ? (string) $error->get_error_message() : (string) $error;
        $code    = is_wp_error($error) ? (string) $error->get_error_code() : 'unknown';
        $message = wp_strip_all_tags($message);
        $this->log('Payment processing failed', [
            'order_id' => $order instanceof WC_Order ? $order->get_id() : 0,
            'error_code' => $code,
            'error_message' => $message,
            'is_store_api' => $this->is_store_api_request(),
        ]);
        if ($order instanceof WC_Order) {
            $this->maybe_mark_order_failed($order, $message);
        }
        if ($this->is_store_api_request()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('AuthorizeNet_API', $message, 400);
        }
        wc_add_notice($message, 'error');
        return ['result' => 'failure'];
    }
    
    protected function maybe_mark_order_failed(WC_Order $order, $message) {
        if ($order->has_status(['processing', 'completed', 'cancelled', 'refunded'])) {
            return;
        }
        // Authorize.Net accepted this payment and held it for review. Whatever
        // failed afterwards, the order must not be flipped to failed: the
        // shopper would be told to pay again for a charge that already exists.
        if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                && EASYAUTHNET_AuthorizeNet_API_Handler::is_order_held_for_review($order)) {
            $order->add_order_note(sprintf(
                    /* translators: %s: error message */
                    __('Authorize.Net reported: %s. The order was left on hold because the payment is held for review by Authorize.Net.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    wp_strip_all_tags((string) $message)
            ));
            $order->save();
            return;
        }
        $note = sprintf(
            __('Authorize.Net payment failed: %s', 'payment-gateway-for-authorize-net-for-woocommerce'),
            wp_strip_all_tags((string) $message)
        );
        if (!$order->has_status('failed')) {
            $order->update_status('failed', $note);
        } else {
            $order->add_order_note($note);
        }
        $order->save();
    }

    protected function is_subscription_order($order) {
        $is_subscription = class_exists('EASYAUTHNET_Subscription_Helper') && EASYAUTHNET_Subscription_Helper::order_contains_subscription($order);
        $this->log("Checking if order contains subscription", ['order_id' => $order->get_id(), 'is_subscription' => $is_subscription]);
        return $is_subscription;
    }

    protected function is_renewal_order($order) {
        $is_renewal = class_exists('EASYAUTHNET_Subscription_Helper') && EASYAUTHNET_Subscription_Helper::is_renewal_order($order);
        $this->log("Checking if order is renewal", ['order_id' => $order->get_id(), 'is_renewal' => $is_renewal]);
        return $is_renewal;
    }

    protected function success_redirect($order) {
        $this->log("Payment processing successful - redirecting to thank you page", ['order_id' => $order->get_id(), 'status' => $order->get_status()]);
        return [
            'result' => 'success',
            'redirect' => $this->get_return_url($order),
        ];
    }
    
    protected function is_store_api_request(): bool {
        if (defined('REST_REQUEST') && REST_REQUEST) {
            // Woo Store API endpoints usually include /wc/store/
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
            if ($uri && strpos($uri, '/wc/store/') !== false) {
                return true;
            }
        }
        return false;
    }

    protected function handle_payment_exception($order, $e) {
        // Exceptions raised by this plugin carry deliberate, translated text meant
        // for the shopper. A PHP Error does not: its message names internal classes
        // and argument types, so it is logged and the shopper gets something
        // generic instead.
        $detail = $e instanceof Throwable ? (string) $e->getMessage() : (string) $e;
        $detail = wp_strip_all_tags($detail);

        $is_php_error = ($e instanceof Throwable) && !($e instanceof Exception);

        if ($is_php_error) {
            $detail = sprintf('%1$s: %2$s (%3$s:%4$d)', get_class($e), $detail, $e->getFile(), (int) $e->getLine());
        }

        $message = $is_php_error
                ? __('We could not complete your payment because of an unexpected error on the store. Please try again, and contact us if the problem continues.', 'payment-gateway-for-authorize-net-for-woocommerce')
                : $detail;

        $this->log('Payment processing exception', [
            'order_id' => $order instanceof WC_Order ? $order->get_id() : 0,
            'exception' => is_object($e) ? get_class($e) : 'unknown',
            'message' => $detail,
            'is_store_api' => $this->is_store_api_request(),
        ]);

        if ($is_php_error && function_exists('wc_get_logger')) {
            // Always recorded, whether or not gateway debug logging is switched on:
            // without it this failure leaves no trace at all.
            wc_get_logger()->error(
                    'Unexpected error during payment processing: ' . $detail . ' ' . $e->getTraceAsString(),
                    ['source' => 'easyauthnet-authorizenet']
            );
        }
        if ($order instanceof WC_Order) {
            // The order note gets the full detail - that one is for the merchant.
            // maybe_mark_order_failed() already leaves paid orders alone, which
            // matters here: the error may have been raised after the charge went
            // through, and a paid order must never be flipped to failed.
            $this->maybe_mark_order_failed($order, $detail);
        }
        if ($this->is_store_api_request()) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException('AuthorizeNet_API', $message, 400);
        }
        wc_add_notice($message, 'error');
        return ['result' => 'failure'];
    }

    protected function store_card_details($order) {
        $meta_updates = [];
        if (isset($_POST['easyauthnet_authorizenet_card_last4'])) {
            $last4 = wc_clean(wp_unslash($_POST['easyauthnet_authorizenet_card_last4']));
            $order->update_meta_data(self::CARD_META_PREFIX . 'last4', $last4);
            $meta_updates['last4'] = '****' . $last4;
        }
        if (isset($_POST['easyauthnet_authorizenet_card_expiry'])) {
            $expiry = wc_clean(wp_unslash($_POST['easyauthnet_authorizenet_card_expiry']));
            $order->update_meta_data(self::CARD_META_PREFIX . 'expiry', $expiry);
            $meta_updates['expiry'] = $expiry;
        }
        if (isset($_POST['easyauthnet_authorizenet_card_type'])) {
            $type = wc_clean(wp_unslash($_POST['easyauthnet_authorizenet_card_type']));
            $order->update_meta_data(self::CARD_META_PREFIX . 'type', $type);
            $meta_updates['type'] = $type;
        }
        $order->save();
        $this->log('Stored card details in order meta', $meta_updates);
    }

    public function maybe_save_payment_token($order, $payment_data) {
        $user_id = (int) $order->get_user_id();
        $this->log("Attempting to save payment token", [
            'user_id' => $user_id,
            'has_token_data' => !empty($payment_data['gateway_token']['dataValue']),
            'card_type' => $payment_data['card_type'] ?? 'none',
            'last4' => !empty($payment_data['last4']) ? '****' . $payment_data['last4'] : 'none',
        ]);

        if (empty($payment_data['gateway_token']['dataValue'])) {
            $error = __('Missing token or user information for saving payment method.', 'payment-gateway-for-authorize-net-for-woocommerce');
            $this->log("Cannot save token - missing requirements", ['error' => $error]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new Exception($error);
        }

        $customer_profile_id = $user_id > 0 ? get_user_meta($user_id, $this->customer_profile_id, true) : '';
        if (!$customer_profile_id && $order instanceof WC_Order) {
            $customer_profile_id = $order->get_meta('_easyauthnet_authorizenet_customer_profile_id', true);
        }

        if ($customer_profile_id && !EASYAUTHNET_AuthorizeNet_API_Handler::validate_customer_profile($customer_profile_id)) {
            $this->log("Existing customer profile not valid - recreating", [
                'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
            ]);
            if ($user_id > 0) {
                delete_user_meta($user_id, $this->customer_profile_id);
            }
            if ($order instanceof WC_Order) {
                $order->delete_meta_data('_easyauthnet_authorizenet_customer_profile_id');
            }
            $customer_profile_id = '';
        }

        $payment_profile_id_from_create = '';

        if (!$customer_profile_id) {
            $create_result = EASYAUTHNET_AuthorizeNet_API_Handler::create_customer_profile($order, $payment_data['gateway_token']);
            if (is_wp_error($create_result)) {
                $this->log("Failed to create customer profile", [
                    'error_code' => $create_result->get_error_code(),
                    'error_message' => $create_result->get_error_message(),
                ]);
                if ($create_result->get_error_code() === 'duplicate_profile') {
                    $customer_profile_id = $create_result->get_error_data();
                    $this->log("Using duplicate profile ID", [
                        'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
                    ]);
                } else {
                    return $create_result;
                }
            } else {
                $customer_profile_id = $create_result['customerProfileId'];
                $this->log("Successfully created new customer profile", [
                    'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
                ]);

                if (!empty($create_result['is_duplicate']) && !empty($create_result['token_consumed'])) {
                    if ($user_id > 0) {
                        update_user_meta($user_id, $this->customer_profile_id, $customer_profile_id);
                    }
                    if ($order instanceof WC_Order) {
                        $order->update_meta_data('_easyauthnet_authorizenet_customer_profile_id', $customer_profile_id);
                        $order->save();
                    }
                
                
                    if (!empty($create_result['customerPaymentProfileIdList'])) {
                        $list      = $create_result['customerPaymentProfileIdList'];
                        $candidate = '';
                        if (is_array($list)) {
                            if (isset($list['numericString'])) {
                                $ns        = $list['numericString'];
                                $candidate = is_array($ns) ? (string) reset($ns) : (string) $ns;
                            } else {
                                $candidate = (string) reset($list);
                            }
                        } else {
                            $candidate = (string) $list;
                        }
                        if ($candidate !== '') {
                            $payment_profile_id_from_create = $candidate;
                            $this->log('OTS token consumed by duplicate-profile; reusing payment profile ID returned in response', [
                                'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
                                'payment_profile_id'  => $this->mask_sensitive_data($payment_profile_id_from_create),
                            ]);
                            // Fall through — $payment_profile_id_from_create will be used below.
                        }
                    }
 
                    if (empty($payment_profile_id_from_create)) {
                        $this->log('OTS token consumed by duplicate-profile validation; cannot reuse for payment profile creation', [
                            'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
                        ]);
                        return new WP_Error(
                            'easyauthnet_ots_token_consumed',
                            __('Your payment session has expired. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                            ['customer_profile_id' => $customer_profile_id]
                        );
                    }
                
                }
                if (!empty($create_result['customerPaymentProfileIdList'])) {
                    $list = $create_result['customerPaymentProfileIdList'];
                    $candidate = '';
                    if (is_array($list)) {
                        if (isset($list['numericString'])) {
                            $ns = $list['numericString'];
                            if (is_array($ns)) {
                                $candidate = (string) reset($ns);
                            } else {
                                $candidate = (string) $ns;
                            }
                        } else {
                            $candidate = (string) reset($list);
                        }
                    } else {
                        $candidate = (string) $list;
                    }
                    if ($candidate !== '') {
                        $payment_profile_id_from_create = $candidate;
                        $this->log('Reusing payment profile id returned by createCustomerProfileRequest', [
                            'payment_profile_id' => $this->mask_sensitive_data($payment_profile_id_from_create),
                        ]);
                    }
                }
            }

            if ($user_id > 0) {
                update_user_meta($user_id, $this->customer_profile_id, $customer_profile_id);
            }
            if ($order instanceof WC_Order) {
                $order->update_meta_data('_easyauthnet_authorizenet_customer_profile_id', $customer_profile_id);
            }
        }

        if (!empty($payment_profile_id_from_create)) {
            $payment_profile_id = $payment_profile_id_from_create;
        } else {
            $this->log("Creating new CIM payment profile for saved card", [
                'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
            ]);
            $payment_profile_id = EASYAUTHNET_AuthorizeNet_API_Handler::create_customer_payment_profile(
                    $customer_profile_id,
                    $payment_data['gateway_token'],
                    $order
            );
        }

        if (is_wp_error($payment_profile_id)) {
            $this->log("Failed to create CIM payment profile", [
                'error_code' => $payment_profile_id->get_error_code(),
                'error_message' => $payment_profile_id->get_error_message(),
            ]);
            return $payment_profile_id;
        }

        if (empty($payment_profile_id)) {
            $error = __('Failed to create saved payment method in Authorize.Net CIM.', 'payment-gateway-for-authorize-net-for-woocommerce');
            $this->log("No payment profile ID returned from CIM create", ['error' => $error]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new Exception($error);
        }

        $token = new WC_Payment_Token_CC();
        $token->set_token($payment_profile_id);
        $token->set_gateway_id($this->id);
        $token->set_card_type(strtolower($payment_data['card_type']));
        $token->set_last4($payment_data['last4']);
        $token->set_expiry_month(substr($payment_data['expiry'], 0, 2));
        $token->set_expiry_year('20' . substr($payment_data['expiry'], -2));
        $token->set_user_id($user_id);
        $token->set_default($user_id > 0);
        $token->add_meta_data('customer_profile_id', $customer_profile_id, true);
        $token->add_meta_data('payment_profile_id', $payment_profile_id, true);
        $token->add_meta_data('created_via_order_id', $order->get_id(), true);
        $token->save();

        if ($order instanceof WC_Order) {
            EASYAUTHNET_Subscription_Helper::set_payment_token_ids($order, [(int) $token->get_id()]);
            $order->update_meta_data('_easyauthnet_authorizenet_token_id', (int) $token->get_id());
            $order->update_meta_data('_easyauthnet_authorizenet_customer_profile_id', $customer_profile_id);
            $order->save();
        }

        $this->log("Successfully saved payment token", [
            'token_id' => $token->get_id(),
            'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
            'payment_profile_id' => $this->mask_sensitive_data($payment_profile_id),
            'card_type' => $token->get_card_type(),
            'last4' => $token->get_last4(),
            'expiry' => $token->get_expiry_month() . '/' . substr($token->get_expiry_year(), -2),
        ]);
        return $token;
    }

    public function easyauthnet_sync_delete_cim_on_token_removed($token_id, $token) {
        if (!$token instanceof WC_Payment_Token) {
            $this->log('Skipping CIM delete for invalid token instance', ['token_id' => $token_id]);
            return;
        }

        if ($token->get_gateway_id() !== $this->id) {
            return;
        }

        if (!empty(self::$cim_skip_token_ids[$token_id])) {
            $this->log('Skipping CIM delete for internally pruned token', ['token_id' => $token_id]);
            return;
        }

        $customer_profile_id = (string) $token->get_meta('customer_profile_id');
        $payment_profile_id = (string) $token->get_meta('payment_profile_id');
        if ($payment_profile_id === '') {
            $payment_profile_id = (string) $token->get_token();
        }

        if ($customer_profile_id === '' || $payment_profile_id === '') {
            $this->log('Skipping CIM delete for legacy or incomplete token', [
                'token_id' => $token_id,
                'has_customer_profile_id' => $customer_profile_id !== '',
                'has_payment_profile_id' => $payment_profile_id !== '',
            ]);
            return;
        }

        $result = EASYAUTHNET_AuthorizeNet_API_Handler::delete_customer_payment_profile_from_cim($customer_profile_id, $payment_profile_id);
        if (is_wp_error($result)) {
            $this->log('Failed deleting CIM payment profile after Woo token removal', [
                'token_id' => $token_id,
                'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
                'payment_profile_id' => $this->mask_sensitive_data($payment_profile_id),
                'error_code' => $result->get_error_code(),
                'error_message' => $result->get_error_message(),
            ]);
            return;
        }

        $this->log('Deleted CIM payment profile after Woo token removal', [
            'token_id' => $token_id,
            'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
            'payment_profile_id' => $this->mask_sensitive_data($payment_profile_id),
        ]);

        $this->maybe_delete_customer_profile_meta_if_unused($token->get_user_id(), $customer_profile_id);
    }

    public function easyauthnet_delete_cim_profile_on_user_deleted($user_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0) {
            return;
        }

        $customer_profile_id = (string) get_user_meta($user_id, $this->customer_profile_id, true);
        if ($customer_profile_id === '') {
            return;
        }

        $result = EASYAUTHNET_AuthorizeNet_API_Handler::delete_customer_profile_from_cim($customer_profile_id);
        if (is_wp_error($result)) {
            $this->log('Failed deleting CIM customer profile after WP user deletion', [
                'user_id' => $user_id,
                'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
                'error_code' => $result->get_error_code(),
                'error_message' => $result->get_error_message(),
            ]);
            return;
        }

        $this->log('Deleted CIM customer profile after WP user deletion', [
            'user_id' => $user_id,
            'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
        ]);
    }

    public function easyauthnet_prune_stale_tokens_on_account_page() {
        if (!is_user_logged_in()) {
            return;
        }

        $user_id = get_current_user_id();
        $tokens = WC_Payment_Tokens::get_customer_tokens($user_id, $this->id);
        if (empty($tokens)) {
            return;
        }

        foreach ($tokens as $token) {
            if (!$token instanceof WC_Payment_Token) {
                continue;
            }

            $token_id = $token->get_id();
            $customer_profile_id = (string) $token->get_meta('customer_profile_id');
            $payment_profile_id = (string) $token->get_meta('payment_profile_id');
            if ($payment_profile_id === '') {
                $payment_profile_id = (string) $token->get_token();
            }

            if ($customer_profile_id === '' || $payment_profile_id === '') {
                $this->log('Skipping stale token prune for legacy or incomplete token', [
                    'token_id' => $token_id,
                    'has_customer_profile_id' => $customer_profile_id !== '',
                    'has_payment_profile_id' => $payment_profile_id !== '',
                ]);
                continue;
            }

            $exists = EASYAUTHNET_AuthorizeNet_API_Handler::validate_customer_payment_profile($customer_profile_id, $payment_profile_id);
            if ($exists) {
                continue;
            }

            $this->log('Pruning stale Woo token missing in CIM', [
                'token_id' => $token_id,
                'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
                'payment_profile_id' => $this->mask_sensitive_data($payment_profile_id),
            ]);

            self::$cim_skip_token_ids[$token_id] = true;
            WC_Payment_Tokens::delete($token_id);
            unset(self::$cim_skip_token_ids[$token_id]);

            $this->maybe_delete_customer_profile_meta_if_unused($user_id, $customer_profile_id);
        }
    }

    protected function maybe_delete_customer_profile_meta_if_unused($user_id, $customer_profile_id) {
        $user_id = (int) $user_id;
        if ($user_id <= 0 || $customer_profile_id === '') {
            return;
        }

        $tokens = WC_Payment_Tokens::get_customer_tokens($user_id, $this->id);
        foreach ($tokens as $token) {
            if (!$token instanceof WC_Payment_Token) {
                continue;
            }

            if ((string) $token->get_meta('customer_profile_id') === $customer_profile_id) {
                return;
            }
        }

        delete_user_meta($user_id, $this->customer_profile_id);
        $this->log('Deleted stored CIM customer profile meta after last token removal', [
            'user_id' => $user_id,
            'customer_profile_id' => $this->mask_sensitive_data($customer_profile_id),
        ]);
    }

    public function process_refund($order_id, $amount = null, $reason = '') {
        try {
            $order = wc_get_order($order_id);
            $this->log("Processing refund", ['order_id' => $order_id, 'amount' => $amount, 'reason' => $reason]);
            return EASYAUTHNET_AuthorizeNet_API_Handler::process_payment_refund($order, $amount, $reason);
        } catch (Exception $e) {
            $this->log("Refund processing failed", ['exception' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            return new WP_Error('error', $e->getMessage());
        }
    }

    public function easyauthnet_register_anet_webhook_on_save() {
        try {
            EASYAUTHNET_AuthorizeNet_API_Handler::register_webhook();
        } catch (Exception $ex) {
            
        }
    }

    public function add_payment_method() {
        try {
            $this->log("Attempting to add payment method");
            if (!is_user_logged_in()) {
                throw new Exception(__('You must be logged in to add a payment method.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            $user_id = get_current_user_id();
            $required_fields = [
                'easyauthnet_authorizenet_token' => __('Missing payment token. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'easyauthnet_authorizenet_card_last4' => __('Missing card last 4 digits.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'easyauthnet_authorizenet_card_type' => __('Missing card type.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'easyauthnet_authorizenet_card_expiry' => __('Missing card expiration date.', 'payment-gateway-for-authorize-net-for-woocommerce')
            ];
            foreach ($required_fields as $field => $error_message) {
                if (empty($_POST[$field])) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
                    throw new Exception($error_message);
                }
            }
            $token_data = [
                'dataDescriptor' => 'COMMON.ACCEPT.INAPP.PAYMENT',
                'dataValue' => isset($_POST['easyauthnet_authorizenet_token']) ? wc_clean(wp_unslash($_POST['easyauthnet_authorizenet_token'])) : '',
            ];
            $card_last4 = isset($_POST['easyauthnet_authorizenet_card_last4']) ? sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_card_last4'])) : '';
            $card_type = isset($_POST['easyauthnet_authorizenet_card_type']) ? sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_card_type'])) : '';
            $card_expiry = isset($_POST['easyauthnet_authorizenet_card_expiry']) ? sanitize_text_field(wp_unslash($_POST['easyauthnet_authorizenet_card_expiry'])) : '';
            $expiry_parts = array_map('trim', explode('/', $card_expiry));
            if (count($expiry_parts) !== 2) {
                throw new Exception(__('Invalid card expiration date format. Use MM/YY.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            $expiry_month = str_pad((string) ($expiry_parts[0] ?? ''), 2, '0', STR_PAD_LEFT);
            $expiry_year = '20' . ($expiry_parts[1] ?? '');
            $this->log("Creating customer profile from token", [
                'user_id' => $user_id,
                'card_type' => $card_type,
                'last4' => '****' . $card_last4,
                'expiry' => $expiry_month . '/' . substr($expiry_year, -2)
            ]);
            $token = EASYAUTHNET_AuthorizeNet_API_Handler::create_customer_profile_from_token(
                    $user_id,
                    $token_data,
                    [
                        'last4' => $card_last4,
                        'type' => $card_type,
                        'expiry_month' => $expiry_month,
                        'expiry_year' => $expiry_year
                    ]
            );
            if (is_wp_error($token)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
                throw new Exception($token->get_error_message());
            }
            if (!empty($_POST['wc-' . $this->id . '-new-payment-method-default'])) {
                WC_Payment_Tokens::set_users_default($user_id, $token->get_id());
                $this->log("Set new payment method as default", ['token_id' => $token->get_id()]);
            }
            $this->log("Successfully added payment method", ['token_id' => $token->get_id(), 'card_type' => $card_type, 'last4' => '****' . $card_last4, 'expiry' => $expiry_month . '/' . substr($expiry_year, -2)]);
            return ['result' => 'success', 'redirect' => wc_get_endpoint_url('payment-methods')];
        } catch (Exception $e) {
            $this->log("Failed to add payment method", ['exception' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            wc_add_notice($e->getMessage(), 'error');
            return ['result' => 'failure', 'redirect' => wc_get_endpoint_url('add-payment-method')];
        }
    }

    protected function mask_sensitive_data($data) {
        if (is_string($data) && strlen($data) > 4) {
            return substr($data, 0, 2) . '***' . substr($data, -2);
        }
        return '***MASKED***';
    }

    protected function format_log_message($message, $context = []) {
        $formatted = $message;
        if (!empty($context)) {
            $formatted .= "\n" . json_encode($this->mask_sensitive_data_in_context($context), JSON_PRETTY_PRINT);
        }
        return $formatted;
    }

    protected function mask_sensitive_data_in_context($context) {
        if (!is_array($context)) {
            return $context;
        }
        $masked = [];
        $sensitive_keys = ['key', 'token', 'password', 'login', 'id', 'secret', 'signature'];
        foreach ($context as $key => $value) {
            $should_mask = false;
            foreach ($sensitive_keys as $sensitive) {
                if (stripos($key, $sensitive) !== false) {
                    $should_mask = true;
                    break;
                }
            }
            $masked[$key] = $should_mask ? $this->mask_sensitive_data($value) : $value;
        }
        return $masked;
    }

    protected function log($message, $context = []) {
        if ($this->debug !== 'yes') {
            return;
        }
        $formatted_message = $this->format_log_message($message, $context);
        wc_get_logger()->info($formatted_message, ['source' => 'easyauthnet_authorizenet']);
    }

    public function process_capture($order_id) {
        $order = wc_get_order($order_id);
        $transaction_id = $order->get_meta('_easyauthnet_authorize_net_auth_transaction_id');
        $this->log("Attempting to capture authorized payment", [
            'order_id' => $order_id,
            'transaction_id' => $transaction_id ?: 'none'
        ]);
        if (empty($transaction_id)) {
            $error = __('No authorized transaction found to capture.', 'payment-gateway-for-authorize-net-for-woocommerce');
            $this->log("Capture failed - no transaction ID", ['error' => $error]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception($error);
        }
        $response = EASYAUTHNET_AuthorizeNet_API_Handler::capture_authorized_transaction($order, $transaction_id);
        if (is_wp_error($response)) {
            $this->log("Capture API request failed", ['error_code' => $response->get_error_code(), 'error_message' => $response->get_error_message()]);
            return $response;
        }
        $this->log("Successfully captured authorized payment", ['transaction_id' => $transaction_id, 'response_code' => $response['response_code'] ?? null, 'auth_code' => $response['auth_code'] ?? null]);
        $order->payment_complete($transaction_id);
        // translators: 1: Transaction ID, 2: Authorization code.
        $order->add_order_note(sprintf(__('Authorized payment captured successfully. Transaction ID: %1$s, Auth Code: %2$s.', 'payment-gateway-for-authorize-net-for-woocommerce'), $transaction_id, $response['auth_code'] ?? null));
        return true;
    }

    public function process_order_action_capture($order) {
        $this->log("Processing order capture action", ['order_id' => $order->get_id()]);
        $result = $this->process_capture($order->get_id());
        if (is_wp_error($result)) {
            $this->log("Order capture action failed", ['error_code' => $result->get_error_code(), 'error_message' => $result->get_error_message()]);
            $order->add_order_note(__('Capture failed: ', 'payment-gateway-for-authorize-net-for-woocommerce') . $result->get_error_message(), false, true);
        } else {
            $this->log("Order capture action completed successfully", ['order_id' => $order->get_id()]);
        }
    }

    protected function maybe_run_customer_profile_migration_once() {
        $flag = get_option(self::CUSTOMER_PROFILE_MIGRATION_FLAG, '');
        if (!empty($flag)) {
            return;
        }
        if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler') && method_exists('EASYAUTHNET_AuthorizeNet_API_Handler', 'prime_runtime_credentials')) {
            EASYAUTHNET_AuthorizeNet_API_Handler::prime_runtime_credentials(
                    $this->environment ?? 'sandbox',
                    $this->api_login_id ?? '',
                    $this->transaction_key ?? ''
            );
        }
        try {
            $result = (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler') && method_exists('EASYAUTHNET_AuthorizeNet_API_Handler', 'migrate_customer_profile_ids')) ? EASYAUTHNET_AuthorizeNet_API_Handler::migrate_customer_profile_ids() : ['migrated' => 0, 'failed' => 0, 'total' => 0];
            update_option(
                    self::CUSTOMER_PROFILE_MIGRATION_FLAG,
                    wp_json_encode([
                'done' => true,
                'time' => time(),
                'result' => [
                    'migrated' => (int) ($result['migrated'] ?? 0),
                    'failed' => (int) ($result['failed'] ?? 0),
                    'total' => (int) ($result['total'] ?? 0),
                ],
                    ]),
                    false
            );
            if (method_exists($this, 'log')) {
                $this->log(__METHOD__, 'Customer profile migration finished', $result);
            }
        } catch (\Throwable $e) {
            if (method_exists($this, 'log')) {
                $this->log(__METHOD__, 'Customer profile migration threw', [
                    'exception' => get_class($e),
                    'message' => $e->getMessage(),
                ]);
            }
            update_option(
                    self::CUSTOMER_PROFILE_MIGRATION_FLAG,
                    wp_json_encode([
                'done' => false,
                'time' => time(),
                'error' => $e->getMessage(),
                    ]),
                    false
            );
        }
    }

    public function easyauthnet_leaverev() {
        if (self::$easyauthnet_notice_rendered) {
            return;
        }
        self::$easyauthnet_notice_rendered = true;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin UI routing.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin UI routing.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin UI routing.
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';

        if (
                'wc-settings' !== $page ||
                !in_array($tab, array('payments', 'checkout'), true) || // WC changed tab name across versions
                'easyauthnet_authorizenet' !== $section
        ) {
            return;
        }

        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $plugin_name = 'Authorize.Net Gateway by Easy Payment';
        $review_url = 'https://wordpress.org/support/plugin/payment-gateway-for-authorize-net-for-woocommerce/reviews/#new-post';

        // Ensure activation time exists
        $activation_time = (int) get_option('easyauthnet_activation_time');
        if (empty($activation_time)) {
            $activation_time = time();
            update_option('easyauthnet_activation_time', $activation_time);
        }

        $hide_state = get_option('easyauthnet_review_notice_hide_v1', ''); // '', 'later', 'never'
        $next_show_time = (int) get_option('easyauthnet_next_show_time', time());
        $since_activation = time() - $activation_time;

        // Show after 1 day from activation; respect snooze; skip if permanently hidden
        $required_activation_delay = DAY_IN_SECONDS;
        if ('never' === $hide_state || $since_activation < $required_activation_delay || time() < $next_show_time) {
            return;
        }

        // Notice HTML
        $html = '<div class="notice notice-success easyauthnet-review-notice">';
        $html .= '<p style="font-size:100%"></p>';
        $html .= '<h2 style="margin:0" class="title">' .
                sprintf(
                        /* translators: %s: plugin name */
                        esc_html__('Thank you for using %s 💕', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        '<b>' . esc_html($plugin_name) . '</b>'
                ) .
                '</h2>';

        $html .= '<p>' .
                sprintf(
                        wp_kses(
                                /* translators: %1$s: URL to the plugin review page */
                                __(
                                        'If you have a moment, we’d love it if you could leave us a <b><a target="_blank" href="%1$s">quick review</a>.</b> It motivates us and helps us keep improving. 💫 <br>Have feature ideas? Include them in your review — your feedback shapes our roadmap, and we love turning your ideas into reality.',
                                        'payment-gateway-for-authorize-net-for-woocommerce'
                                ),
                                [
                                    'b' => [],
                                    'a' => [
                                        'href' => [],
                                        'target' => [],
                                    ],
                                    'br' => [],
                                ]
                        ),
                        esc_url($review_url)
                ) .
                '</p>';

        $html .= '<div style="padding:5px 0 12px 0;display:flex;align-items:center;">';
        $html .= '<a target="_blank" class="button button-primary easyauthnet-action-button" data-action="reviewed" style="margin-right:10px;" href="' . esc_url($review_url) . '">✏️ ' .
                esc_html__('Write Review', 'payment-gateway-for-authorize-net-for-woocommerce') .
                '</a>';
        $html .= '<button type="button" class="button button-secondary easyauthnet-action-button" data-action="never" style="margin-right:10px;">✌️ ' .
                esc_html__('Done!', 'payment-gateway-for-authorize-net-for-woocommerce') .
                '</button>';
        $html .= '<div style="flex:auto;"></div>';
        $html .= '<button type="button" class="button button-secondary easyauthnet-action-button" data-action="later" style="margin-right:10px;">⏰ ' .
                esc_html__('Remind me later', 'payment-gateway-for-authorize-net-for-woocommerce') .
                '</button>';
        $html .= '<a href="#" class="button-link easyauthnet-action-button" data-action="never" style="font-size:small;">' .
                esc_html__('Hide', 'payment-gateway-for-authorize-net-for-woocommerce') .
                '</a>';
        $html .= '</div>';
        $html .= '</div>';

        echo wp_kses($html, [
            'div' => ['class' => [], 'style' => []],
            'p' => ['style' => []],
            'h2' => ['class' => [], 'style' => []],
            'b' => [],
            'br' => [],
            'a' => ['href' => [], 'target' => [], 'class' => [], 'style' => [], 'data-action' => []],
            'button' => ['type' => [], 'class' => [], 'style' => [], 'data-action' => []],
            'span' => ['style' => [], 'class' => []],
        ]);
    }

    public function easyauthnet_handle_review_action() {
        check_ajax_referer('easyauthnet_review_nonce', 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error('Unauthorized', 403);
        }

        $action = isset($_POST['review_action']) ? sanitize_text_field(wp_unslash($_POST['review_action'])) : '';

        if ($action === 'later') {
            // Snooze 7 days
            update_option('easyauthnet_next_show_time', time() + (7 * DAY_IN_SECONDS));
            update_option('easyauthnet_review_notice_hide_v1', 'later');
        } elseif ($action === 'never' || $action === 'reviewed') {
            update_option('easyauthnet_review_notice_hide_v1', 'never');
        } else {
            wp_send_json_error('Invalid action');
        }

        wp_send_json_success();
    }

    public function easyauthnet_enqueue_scripts($hook) {
        // Enqueue JS only on the Authorize.Net section
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin UI routing.
        if (!isset($_GET['page'], $_GET['tab'], $_GET['section']) || $_GET['page'] !== 'wc-settings' || $_GET['tab'] !== 'checkout' || $_GET['section'] !== 'easyauthnet_authorizenet') {
            return;
        }

        wp_enqueue_script(
                'easyauthnet-review-ajax',
                EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . '/assets/js/easyauthnet-review-ajax.js',
                array('jquery'),
                '1.0',
                true
        );

        wp_localize_script('easyauthnet-review-ajax', 'easyauthnetAjax', array(
            'ajax_url' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('easyauthnet_review_nonce'),
            'review_url' => 'https://wordpress.org/support/plugin/payment-gateway-for-authorize-net-for-woocommerce/reviews/#new-post'
        ));
    }

    public function easyauthnet_allowed_css_properties($styles) {
        $styles[] = 'display';
        $styles[] = 'align-items';
        $styles[] = 'flex';
        $styles[] = 'auto';
        $styles[] = 'margin';
        $styles[] = 'padding';
        return $styles;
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
     * Credit Card allowed currencies.
     * Default: store currency only (safe for single-currency merchant accounts).
     *
     * Filter: easyauthnet_authorizenet_cc_allowed_currencies
     */
    protected function easyauthnet_cc_allowed_currencies(): array {
        $store = $this->easyauthnet_get_store_currency();
        $default = [$store ?: 'USD'];
        $allowed = apply_filters('easyauthnet_authorizenet_cc_allowed_currencies', $default, $this);
        if (!is_array($allowed)) {
            $allowed = $default;
        }
        $allowed = array_values(array_unique(array_filter(array_map(function ($c) {
                                    $c = strtoupper((string) $c);
                                    return preg_match('/^[A-Z]{3}$/', $c) ? $c : '';
                                }, $allowed))));

        return $allowed ?: $default;
    }

    protected function easyauthnet_cc_is_currency_allowed(string $currency): bool {
        $currency = strtoupper((string) $currency);
        // Never offer a currency Authorize.Net cannot process.
        if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')
                && !EASYAUTHNET_AuthorizeNet_API_Handler::is_currency_supported($currency)) {
            return false;
        }
        return in_array($currency, $this->easyauthnet_cc_allowed_currencies(), true);
    }

    public static function easyauthnet_get_missing_creds_notice_html(string $current_section = ''): string {
        $settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $env = isset($settings['environment']) && $settings['environment'] === 'live' ? 'live' : 'sandbox';

        $api_login_id = trim((string) ($settings["{$env}_api_login_id"] ?? ''));
        $transaction_key = trim((string) ($settings["{$env}_transaction_key"] ?? ''));
        $signature_key = trim((string) ($settings["{$env}_signature_key"] ?? ''));

        if ($api_login_id && $transaction_key && $signature_key) {
            return '';
        }

        $url = admin_url(
                'admin.php?page=wc-settings&tab=checkout&section=easyauthnet_authorizenet&subtab=connection'
        );

        return '<div class="notice notice-warning is-dismissible"><p>'
                . '<strong>Authorize.Net Connection Required:</strong> '
                . 'Please enter your API Login ID, Transaction Key, and Signature Key in the  '
                . '<a href="' . esc_url($url) . '">Authorize.Net Connection</a> '
                . 'to begin accepting payments.'
                . '</button></div>';
    }

    public function easyauthnet_cc_missing_creds_notice() {
        static $rendered = false;

        if ($rendered || !is_admin()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $section = isset($_GET['section']) ? sanitize_key(wp_unslash($_GET['section'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $subtab = isset($_GET['subtab']) ? sanitize_key(wp_unslash($_GET['subtab'])) : 'connection';

        if ($page !== 'wc-settings' || $section !== $this->id) {
            return;
        }

        // Only show on credit_card subtab (optional)
        if ($subtab !== 'credit_card') {
            return;
        }

        $html = self::easyauthnet_get_missing_creds_notice_html($section);
        if ($html) {
            $rendered = true;
            echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        }
    }

    /**
     * Fetch gatewayId via getMerchantDetails and store it in Google Pay gateway settings.
     * Stores separately for live vs sandbox.
     */
    protected function maybe_prime_googlepay_gateway_id_after_save(string $environment, string $api_login_id, string $transaction_key, string $signature_key): void {
        $environment = ($environment === 'live') ? 'live' : 'sandbox';

        if (empty($api_login_id) || empty($transaction_key) || empty($signature_key)) {
            return;
        }

        if (!class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
            return;
        }

        $merchant_data = EASYAUTHNET_AuthorizeNet_API_Handler::fetch_merchant_details(
                $api_login_id,
                $transaction_key,
                $signature_key,
                ($environment === 'sandbox')
        );

        if (is_wp_error($merchant_data)) {
            $this->log('Failed to fetch merchant details for gatewayId', [
                'environment' => $environment,
                'error' => $merchant_data->get_error_message(),
            ]);
            return;
        }

        $gateway_id = isset($merchant_data['gatewayId']) ? trim((string) $merchant_data['gatewayId']) : '';
        if ($gateway_id === '') {
            $this->log('Merchant details response missing gatewayId', [
                'environment' => $environment,
            ]);
            return;
        }

        $this->maybe_store_googlepay_gateway_id($environment, $gateway_id);

        $this->log('Stored Google Pay Gateway ID', [
            'environment' => $environment,
            'gateway_id' => $this->mask_sensitive_data($gateway_id),
        ]);
    }

    /**
     * Store gateway id into Google Pay settings (separate per env).
     */
    protected function maybe_store_googlepay_gateway_id(string $environment, string $gateway_id): void {
        $gateway_id = trim((string) $gateway_id);
        if ($gateway_id === '') {
            return;
        }

        $opt_name = 'woocommerce_easyauthnet_authorizenet_googlepay_settings';
        $gp_settings = get_option($opt_name, []);
        if (!is_array($gp_settings)) {
            $gp_settings = [];
        }

        // Store separately per env
        $key = ($environment === 'live') ? 'googlepay_gateway_id_live' : 'googlepay_gateway_id_sandbox';

        // Do not overwrite if already same value
        if (!empty($gp_settings[$key]) && (string) $gp_settings[$key] === $gateway_id) {
            return;
        }

        $gp_settings[$key] = $gateway_id;
        update_option($opt_name, $gp_settings, false);
    }

    /**
     * After a successful connection save, detect and persist the account's
     * Accept.js Public Client Key so checkout never silently breaks when
     * Authorize.Net does not return one on a later page load. The stored key is
     * refreshed here because the credentials it belongs to were just saved.
     */
    protected function maybe_prime_client_key_after_save(string $environment, string $api_login_id, string $transaction_key, string $signature_key): void {
        $environment = ($environment === 'live') ? 'live' : 'sandbox';

        if (empty($api_login_id) || empty($transaction_key) || empty($signature_key)) {
            return;
        }

        if (!class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
            return;
        }

        $merchant_data = EASYAUTHNET_AuthorizeNet_API_Handler::fetch_merchant_details(
                $api_login_id,
                $transaction_key,
                $signature_key,
                ($environment === 'sandbox')
        );

        if (is_wp_error($merchant_data)) {
            $this->log('Failed to fetch merchant details for client key', [
                'environment' => $environment,
                'error' => $merchant_data->get_error_message(),
            ]);
            return;
        }

        $client_key = (isset($merchant_data['publicClientKey']) && is_scalar($merchant_data['publicClientKey']))
                ? trim((string) $merchant_data['publicClientKey'])
                : '';

        if ($client_key !== '') {
            // Credentials were just saved, so refresh the stored key for this account.
            EASYAUTHNET_AuthorizeNet_API_Handler::store_client_key($environment, $client_key);
            $this->log('Stored Accept.js Public Client Key', [
                'environment' => $environment,
                'client_key' => $this->mask_sensitive_data($client_key),
            ]);
            return;
        }

        $this->log('Merchant details response missing publicClientKey', [
            'environment' => $environment,
        ]);

        // Only alert when nothing is stored to fall back on, so a transient empty
        // response on re-save does not raise a false alarm.
        if (EASYAUTHNET_AuthorizeNet_API_Handler::get_stored_client_key($environment) === '') {
            set_transient('easyauthnet_authorizenet_missing_client_key_notice', $environment, 5 * MINUTE_IN_SECONDS);
        }
    }
}
