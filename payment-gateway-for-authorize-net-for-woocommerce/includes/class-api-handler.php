<?php

if (!defined('ABSPATH')) {
    exit;
}

class EASYAUTHNET_AuthorizeNet_API_Handler {

    const API_VERSION = '1.0';
    const CACHE_PREFIX = 'easyauthnet_authorizenet_';
    const CACHE_TTL = HOUR_IN_SECONDS;
    // Persisted Accept.js Public Client Key, stored per environment so checkout
    // never depends on a per-request getMerchantDetails lookup.
    const CLIENT_KEY_OPTION = 'easyauthnet_authorizenet_public_client_key';
    // transactionResponse.responseCode values returned by Authorize.Net.
    // 1 = approved, 2 = declined, 3 = error, 4 = held for review.
    //
    // A held transaction is NOT a decline. Per the Merchant Integration Guide
    // (Table 9), code 4 pairs with reason code 252 - "The transaction was
    // accepted, but is being held for merchant review" - or 253, "accepted and
    // was authorized, but is being held for merchant review". The Fraud
    // Detection Suite's declines are code 2 instead: 251 when a filter declines
    // a transaction outright, 254 when the merchant declines it on review. So
    // code 4 must never fail the order, and code 2 always must.
    const RESPONSE_CODE_APPROVED = '1';
    const RESPONSE_CODE_HELD = '4';
    // Set on the order while an Authorize.Net transaction is held for review.
    const HELD_META = '_easyauthnet_authorize_net_held_for_review';

    // Statuses a held transaction never moves an order out of: the payment
    // question is already settled one way or the other.
    const SETTLED_ORDER_STATUSES = ['on-hold', 'processing', 'completed', 'cancelled', 'refunded'];

    protected static $logger = null;
    protected static $debug_enabled = null;
    protected static $api_login_id = null;
    protected static $transaction_key = null;
    protected static $client_key = null;
    protected static $signature_key = null;
    protected static $environment = 'sandbox';
    protected static $transaction_type = 'auth_capture';
    protected static $debug_mode = 'no';
    protected static $solution_id = '';
    protected static $customer_profile_id;

    protected static function init_settings() {
        if (self::$api_login_id === null) {
            $settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
            self::$environment = $settings['environment'] ?? 'live';
            $env = self::$environment;
            if ($env === 'live') {
                self::$customer_profile_id = EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_live';
            } else {
                self::$customer_profile_id = EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_sandbox';
            }
            self::$transaction_type = $settings['transaction_type'] ?? 'auth_capture';
            self::$debug_mode = $settings['debug'] ?? 'no';
            $sandbox_api_login_id = $settings['sandbox_api_login_id'] ?? '';
            $sandbox_transaction_key = $settings['sandbox_transaction_key'] ?? '';
            $sandbox_signature_key = $settings['sandbox_signature_key'] ?? '';
            $live_api_login_id = $settings['live_api_login_id'] ?? '';
            $live_transaction_key = $settings['live_transaction_key'] ?? '';
            $live_signature_key = $settings['live_signature_key'] ?? '';
            if (self::$environment === 'live') {
                self::$api_login_id = $live_api_login_id;
                self::$transaction_key = $live_transaction_key;
                self::$signature_key = $live_signature_key;
                self::$solution_id = 'AAA201062';
            } else {
                self::$api_login_id = $sandbox_api_login_id;
                self::$transaction_key = $sandbox_transaction_key;
                self::$signature_key = $sandbox_signature_key;
                self::$solution_id = 'AAA100302';
            }
        }
    }

    public static function init() {
        self::init_settings();
    }

    public static function log($method, $message, $context = []) {
        $essential = (strpos($message, 'Charge request context') !== false) || (strpos($message, 'Built charge request') !== false) || (strpos($message, 'Charge failed') !== false);
        $wp_debug = defined('WP_DEBUG') && WP_DEBUG;
        if (self::$debug_mode !== 'yes' && !$essential && !$wp_debug) {
            return;
        }
        if (!empty($context)) {
            $context = self::mask_sensitive_data($context);
            $message .= ' | ' . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        wc_get_logger()->info("{$method}: {$message}", ['source' => 'easyauthnet_authorizenet']);
    }

    protected static function mask_sensitive_data($data) {
        if (is_array($data)) {
            $masked = [];
            $sensitive_keys = [
                'transactionKey',
                'api_login_id',
                'dataValue',
                'cardNumber',
                'expirationDate',
                'routingNumber',
                'accountNumber',
                'name',
            ];
            foreach ($data as $key => $value) {
                if (is_array($value)) {
                    $masked[$key] = self::mask_sensitive_data($value);
                } else {
                    $should_mask = false;
                    foreach ($sensitive_keys as $sensitive) {
                        if (stripos($key, $sensitive) !== false) {
                            $should_mask = true;
                            break;
                        }
                    }
                    $masked[$key] = $should_mask ? self::mask_value($value) : $value;
                }
            }
            return $masked;
        }
        return $data;
    }

    protected static function mask_value($value) {
        if (is_string($value) && strlen($value) > 4) {
            return substr($value, 0, 2) . '***' . substr($value, -2);
        }
        return '***MASKED***';
    }

    /**
     * Get the Authorize.Net XML API endpoint.
     *
     * @param bool|null $is_sandbox Optional. Force sandbox/live. If null, uses the initialized environment.
     *
     * @return string
     */
    protected static function get_api_endpoint($is_sandbox = null) {
        $sandbox = is_bool($is_sandbox) ? $is_sandbox : (self::$environment === 'sandbox');
        // Official endpoints: https://apitest.authorize.net/xml/v1/request.api (sandbox), https://api.authorize.net/xml/v1/request.api (live)
        return $sandbox ? 'https://apitest.authorize.net/xml/v1/request.api' : 'https://api.authorize.net/xml/v1/request.api';
    }

    /**
     * Currencies that Authorize.Net is able to process.
     *
     * A single Authorize.Net account is configured for one currency. The set
     * below matches the currencies documented for the API `currencyCode` field
     * (Charge a Credit Card): USD, CAD, GBP, DKK, NOK, PLN, SEK, EUR, AUD, NZD.
     * Reference: https://developer.authorize.net/api/reference/index.html#payment-transactions-charge-a-credit-card
     *
     * Filterable so a merchant whose account supports a currency not listed
     * here can opt in: easyauthnet_authorizenet_supported_currencies.
     *
     * @return string[] Uppercase ISO 4217 currency codes.
     */
    public static function get_supported_currencies(): array {
        $default = ['AUD', 'CAD', 'DKK', 'EUR', 'GBP', 'NOK', 'NZD', 'PLN', 'SEK', 'USD'];

        $list = apply_filters('easyauthnet_authorizenet_supported_currencies', $default);
        if (!is_array($list) || empty($list)) {
            $list = $default;
        }

        $list = array_values(array_unique(array_filter(array_map(function ($code) {
            $code = strtoupper((string) $code);
            return preg_match('/^[A-Z]{3}$/', $code) ? $code : '';
        }, $list))));

        return $list ?: $default;
    }

    /**
     * Whether Authorize.Net can process the given currency.
     *
     * @param string $currency ISO 4217 currency code.
     */
    public static function is_currency_supported($currency): bool {
        return in_array(strtoupper((string) $currency), self::get_supported_currencies(), true);
    }

    /**
     * Charge a transaction using Accept.js opaque data.
     *
     * $opaque_token supports:
     * - dataValue (string) REQUIRED
     * - dataDescriptor (string) OPTIONAL. Defaults to card payments.
     *
     * $args supports:
     * - transaction_type (string) OPTIONAL. 'auth_capture' or 'auth_only'.
     * - statement_descriptor (string) OPTIONAL. Used as order description (trimmed to 255 chars).
     */
    public static function charge_transaction($order, $opaque_token, $args = []) {
        self::init_settings();

        $endpoint = self::get_api_endpoint();
        try {
            $transaction_type = (!empty($args['transaction_type']) && in_array($args['transaction_type'], ['auth_capture', 'auth_only'], true)) ? (string) $args['transaction_type'] : (string) self::$transaction_type;

            $statement_descriptor = isset($args['statement_descriptor']) ? (string) $args['statement_descriptor'] : '';

            self::log(__METHOD__, 'Initiating charge transaction', [
                'order_id' => $order->get_id(),
                'amount' => wc_format_decimal($order->get_total(), 2),
                'currency' => $order->get_currency(),
                'environment' => self::$environment
            ]);
            $request = self::build_charge_request($order, $opaque_token, $transaction_type, $statement_descriptor);

            // Helpful debug context (no sensitive data).
            $descriptor = isset($opaque_token['dataDescriptor']) ? (string) $opaque_token['dataDescriptor'] : '';
            $token_preview = isset($opaque_token['dataValue']) ? substr((string) $opaque_token['dataValue'], 0, 12) : '';
            $endpoint_host = wp_parse_url($endpoint, PHP_URL_HOST);
            self::log(__METHOD__, 'Charge request context', [
                'endpoint' => (string) $endpoint_host,
                'opaque_descriptor' => $descriptor,
                'opaque_token_prefix' => $token_preview,
                'order_currency' => $order->get_currency(),
            ]);
            self::log(__METHOD__, 'Built charge request', [
                'request_type' => $request['transactionRequest']['transactionType'],
                'order_number' => $order->get_id()
            ]);
            $response = self::send_request($endpoint, $request);
            if (is_wp_error($response)) {
                self::log(__METHOD__, 'Charge request failed', [
                    'error' => $response->get_error_message(),
                    'error_data' => $response->get_error_data()
                ]);
                return $response;
            }
            self::log(__METHOD__, 'Received charge response', [
                'response_code' => $response['transactionResponse']['responseCode'] ?? 'none',
                'auth_code' => $response['transactionResponse']['authCode'] ?? 'none'
            ]);
            $response_data = self::process_charge_response($order, $response);
            if (is_wp_error($response_data)) {
                self::log(__METHOD__, 'Charge processing failed', [
                    'error' => $response_data->get_error_message(),
                    'error_code' => $response_data->get_error_code()
                ]);
                return $response_data;
            }
            self::log(__METHOD__, 'Charge processed successfully', [
                'transaction_id' => $response_data['transaction_id'] ?? 'none',
                'auth_only' => $transaction_type === 'auth_only'
            ]);
            $response_data['opaque_token'] = $opaque_token;
            return $response_data;
        } catch (Exception $e) {
            self::log(__METHOD__, 'Charge transaction exception', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine()
            ]);
            return new WP_Error('easyauthnet_authorizenet_error', $e->getMessage());
        }
    }

    protected static function build_charge_request($order, $opaque_token, $transaction_type, $statement_descriptor = '') {
        $data_descriptor = !empty($opaque_token['dataDescriptor']) ? (string) $opaque_token['dataDescriptor'] : 'COMMON.ACCEPT.INAPP.PAYMENT';

        $descriptor = trim($statement_descriptor);
        if ($descriptor === '') {
            $descriptor = get_bloginfo('name') . ' - Order ' . $order->get_order_number();
        } else {
            $descriptor = $descriptor . ' - Order ' . $order->get_order_number();
        }

        $request = [
            'root_element' => 'createTransactionRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'refId' => $order->get_id(),
            'transactionRequest' => [
                'transactionType' => $transaction_type === 'auth_only' ? 'authOnlyTransaction' : 'authCaptureTransaction',
                'amount' => wc_format_decimal($order->get_total(), 2),
                // Use the order currency (supports multi-currency plugins).
                'currencyCode' => $order->get_currency(),
                'payment' => [
                    'opaqueData' => [
                        'dataDescriptor' => $data_descriptor,
                        'dataValue' => $opaque_token['dataValue'],
                    ],
                ],
                'solution' => ['id' => self::$solution_id],
                'order' => [
                    'invoiceNumber' => self::limit_field('invoiceNumber', $order->get_order_number()),
                    'description' => self::limit_field('description', $descriptor),
                ],
                // The XSD is order-sensitive: customer must sit between order
                // and billTo. Removed below when the order has no email.
                'customer' => self::get_customer_data($order),
                'billTo' => self::get_billing_data($order),
                // The XSD is order-sensitive: shipTo must sit between billTo
                // and customerIP.
                'shipTo' => self::get_shipping_data($order),
                'customerIP' => WC_Geolocation::get_ip_address(),
            ],
        ];

        if (empty($request['transactionRequest']['customer'])) {
            unset($request['transactionRequest']['customer']);
        }
        if (empty($request['transactionRequest']['shipTo'])) {
            unset($request['transactionRequest']['shipTo']);
        }

        $transaction_settings = self::get_transaction_settings($order, $transaction_type);
        if (!empty($transaction_settings)) {
            $request['transactionRequest']['transactionSettings'] = ['setting' => $transaction_settings];
        }

        return $request;
    }

    /**
     * transactionSettings sent with a charge.
     *
     * The plugin has always sent duplicateWindow 0, which switches off
     * Authorize.Net's duplicate-transaction detection: the same card, amount and
     * invoice can be submitted again immediately. That default is unchanged, but
     * a store can now put the protection back with:
     *
     *     add_filter('easyauthnet_authorizenet_duplicate_window', function () {
     *         return 120; // seconds; Authorize.Net accepts 0-28800
     *     });
     *
     * Returning an empty string or null omits the setting entirely, leaving
     * Authorize.Net's own 120-second default in force.
     *
     * @param WC_Order $order
     * @param string   $transaction_type 'auth_capture' or 'auth_only'.
     * @return array
     */
    protected static function get_transaction_settings($order, $transaction_type): array {
        $duplicate_window = apply_filters('easyauthnet_authorizenet_duplicate_window', '0', $order, $transaction_type);

        if ($duplicate_window === null || $duplicate_window === '' || $duplicate_window === false) {
            return [];
        }

        // Authorize.Net rejects anything outside 0-28800 seconds.
        $seconds = max(0, min(28800, (int) $duplicate_window));

        return [
            [
                'settingName' => 'duplicateWindow',
                'settingValue' => (string) $seconds,
            ],
        ];
    }

    /**
     * Pull the error code and text out of a response that carries no
     * transactionResponse.responseCode: transaction-level errors first, then
     * the top-level messages block (e.g. E00114 Invalid OTS Token).
     *
     * @param array $response Decoded createTransactionResponse.
     * @return array [error code, error text]; either may be ''.
     */
    protected static function get_request_error($response): array {
        $errs = $response['transactionResponse']['errors']['error'] ?? null;
        if (is_array($errs)) {
            $first = isset($errs[0]) ? $errs[0] : $errs;
            if (!empty($first['errorText'])) {
                return [(string) ($first['errorCode'] ?? ''), (string) $first['errorText']];
            }
        }

        $msg = $response['messages']['message'] ?? null;
        if (is_array($msg)) {
            $first = isset($msg[0]) ? $msg[0] : $msg;
            if (!empty($first['text'])) {
                return [(string) ($first['code'] ?? ''), (string) $first['text']];
            }
        }

        return ['', ''];
    }

    /**
     * Shopper-facing (and order note) message for a request Authorize.Net
     * rejected before creating a transaction.
     *
     * @param string $error_code
     * @param string $error_text
     * @return string
     */
    protected static function describe_request_error($error_code, $error_text): string {
        // E00114 Invalid OTS Token / E00117 OTS Service Error: the one-time
        // Accept.js payment token was already used, expired (15 minutes) or
        // could not be read. Re-entering the details produces a new one.
        if (in_array($error_code, ['E00114', 'E00117'], true)) {
            $message = __('Your payment details have expired. Please re-enter your payment details and try again. You have not been charged.', 'payment-gateway-for-authorize-net-for-woocommerce');
        } else {
            $message = __('The payment could not be processed. Please check your payment details and try again.', 'payment-gateway-for-authorize-net-for-woocommerce');
        }

        if ($error_text === '') {
            return $message;
        }

        return sprintf(
                /* translators: 1: friendly message, 2: Authorize.Net error code, 3: Authorize.Net error text */
                __('%1$s (Authorize.Net %2$s: %3$s)', 'payment-gateway-for-authorize-net-for-woocommerce'),
                $message,
                $error_code !== '' ? $error_code : __('error', 'payment-gateway-for-authorize-net-for-woocommerce'),
                $error_text
        );
    }

    /**
     * @param WC_Order $order
     * @param array    $response Decoded createTransactionResponse.
     * @param array    $args     'secondary_charge' => true for a charge that is
     *                           not the order's own payment (bump, upsell), so
     *                           it never touches the order's status or payment
     *                           references.
     * @return array|WP_Error
     */
    protected static function process_charge_response($order, $response, $args = []) {
        if (empty($response['transactionResponse']['responseCode'])) {
            // Authorize.Net rejected the request before creating a transaction
            // (spent or expired Accept.js token, bad credentials, ...). The reason
            // is only in the top-level messages block, so surface it.
            list($error_code, $error_text) = self::get_request_error($response);
            $message = self::describe_request_error($error_code, $error_text);
            self::log(__METHOD__, 'Charge failed - request rejected without a transaction', [
                'result_code' => $response['messages']['resultCode'] ?? 'none',
                'error_code' => $error_code,
                'error_message' => $error_text,
                'raw_response' => $response
            ]);
            return new WP_Error('easyauthnet_authorizenet_error', $message);
        }
        $response_code = (string) $response['transactionResponse']['responseCode'];
        // Response code 4 means the Advanced Fraud Detection Suite held the
        // transaction for merchant review. The money side already happened, so
        // it is handled with the approved codes further down and put on hold -
        // treating it as a decline is what made shoppers pay two and three
        // times for the same order.
        $held_for_review = ($response_code === self::RESPONSE_CODE_HELD);
        if ($response_code !== self::RESPONSE_CODE_APPROVED && !$held_for_review) {

            $error_code = 'unknown';
            $message = null;

            // 1) Prefer transaction-level errors
            if (!empty($response['transactionResponse']['errors'])) {
                $errs = $response['transactionResponse']['errors'];

                // Normalize to an array of error objects
                if (isset($errs['error'])) {
                    // Could be a single object or an array of objects
                    $errs = is_array($errs['error']) && isset($errs['error'][0]) ? $errs['error'] : [$errs['error']];
                } elseif (isset($errs[0])) {
                    // Already an array of error objects
                    // leave as-is
                } else {
                    // Unexpected shape – treat entire block as a single error object
                    $errs = [$errs];
                }

                $first = $errs[0] ?? [];
                $error_code = $first['errorCode'] ?? $error_code;
                $message = $first['errorText'] ?? null;
            }

            // 2) Fallback to top-level messages (e.g., E00027)
            if ($message === null && !empty($response['messages']['message'])) {
                $msg = $response['messages']['message'];
                if (isset($msg['text'])) {
                    $error_code = $msg['code'] ?? $error_code;
                    $message = $msg['text'];
                } elseif (is_array($msg) && isset($msg[0]['text'])) {
                    $error_code = $msg[0]['code'] ?? $error_code;
                    $message = $msg[0]['text'];
                }
            }

            // 3) Final fallback
            if ($message === null) {
                $message = __('Transaction failed.', 'payment-gateway-for-authorize-net-for-woocommerce');
            }

            // Optional: include the code in the returned message for clarity
            $display_message = $error_code !== 'unknown' ? sprintf(
                            /* translators: 1: error code, 2: error message */
                            __('Error %1$s: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                            $error_code,
                            $message
                    ) : $message;

            self::log(__METHOD__, 'Charge failed - transaction declined or errored', [
                'response_code' => $response_code,
                'error_code' => $error_code,
                'error_message' => $message,
                'raw_response' => $response
            ]);
            return new WP_Error('easyauthnet_authorizenet_error', $display_message);
        }
        $transaction_id = $response['transactionResponse']['transId'] ?? '';
        $auth_code = $response['transactionResponse']['authCode'] ?? '';
        $last4 = isset($response['transactionResponse']['accountNumber']) ? substr($response['transactionResponse']['accountNumber'], -4) : '';
        $card_type = $response['transactionResponse']['accountType'] ?? '';
        $order->update_meta_data('_authorizenet_transaction_details', [
            'authCode' => $auth_code,
            'accountNumber' => $last4,
            'accountType' => $card_type,
            'networkTransId' => $response['transactionResponse']['networkTransId'] ?? '',
        ]);
        $authorize_only = self::$transaction_type === 'auth_only';
        self::log(__METHOD__, 'Transaction processed successfully', [
            'transaction_id' => $transaction_id,
            'auth_code' => $auth_code,
            'last4' => $last4,
            'card_type' => $card_type,
            'authorize_only' => $authorize_only,
            'held_for_review' => $held_for_review
        ]);
        // A charge that is not the order's own payment - a post-purchase bump or
        // upsell, or any charge against an order that is already paid - must not
        // touch its status, payment references or held-for-review marker.
        $secondary_charge = !empty($args['secondary_charge'])
                || (method_exists($order, 'is_paid') && $order->is_paid());
        if ($held_for_review) {
            return self::handle_held_for_review($order, $response, [
                'transaction_id' => $transaction_id,
                'auth_code' => $auth_code,
                'last4' => $last4,
                'card_type' => $card_type,
                'authorize_only' => $authorize_only,
                'secondary_charge' => $secondary_charge,
            ]);
        }
        if (!$secondary_charge) {
            // A previous attempt on this order may have been held; the approval
            // clears the flag so complete_payment() pays the order as usual.
            $order->delete_meta_data(self::HELD_META);
        }
        if ($authorize_only) {
            if ($secondary_charge) {
                // A post-purchase authorization is not the order's payment. It
                // must not take over the order's status or transaction ID - the
                // order has its own, and "Capture Authorized Payment" acts on
                // that one. The merchant gets a note instead, because this
                // authorization needs capturing separately.
                $order->add_order_note(sprintf(
                        /* translators: %s: Authorize.Net transaction ID */
                        __('Authorize.Net: an additional charge on this order was authorized but not captured. Transaction ID: %s. Capture it in the Authorize.Net Merchant Interface; the order\'s own payment is unaffected.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        $transaction_id
                ));
                $order->save();
                return [
                    'authorized' => true,
                    'transaction_id' => $transaction_id,
                    'auth_code' => $auth_code,
                    'last4' => $last4,
                    'card_type' => $card_type,
                ];
            }
            $order->update_meta_data('_easyauthnet_authorize_net_auth_transaction_id', $transaction_id);
            // Record the gateway reference on the order itself, not only in
            // plugin-private meta. Accounting/ERP integrations (QuickBooks
            // connectors and similar) read WC_Order::get_transaction_id() and
            // have nothing to key a payment record on when it is empty.
            $order->set_transaction_id($transaction_id);
            $order->update_status('on-hold', __('Payment authorized but not captured. To capture it, use “Capture Authorized Payment” from the Order actions dropdown.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            $order->save();
            return [
                'authorized' => true,
                'transaction_id' => $transaction_id,
                'auth_code' => $auth_code,
                'last4' => $last4,
                'card_type' => $card_type,
            ];
        }
        $order->save();
        return [
            'transaction_id' => $transaction_id,
            'auth_code' => $auth_code,
            'last4' => $last4,
            'card_type' => $card_type,
        ];
    }

    /**
     * Put an order on hold for a transaction the Advanced Fraud Detection Suite
     * held for review (transactionResponse.responseCode 4).
     *
     * The transaction was accepted by Authorize.Net - reason code 252 (accepted,
     * pending review) or 253 (authorized, pending review) - and settles once the
     * merchant approves it in the Merchant Interface or through the Fraud
     * Management API. Failing the order here would tell a shopper who has
     * already been charged that the payment did not go through, which is exactly
     * what made them submit the same order again.
     *
     * @param WC_Order $order
     * @param array    $response Decoded createTransactionResponse.
     * @param array    $details  transaction_id, auth_code, last4, card_type,
     *                           authorize_only, secondary_charge.
     * @return array
     */
    protected static function handle_held_for_review($order, $response, $details) {
        $transaction_id = (string) ($details['transaction_id'] ?? '');
        $authorize_only = !empty($details['authorize_only']);
        $is_secondary_charge = !empty($details['secondary_charge']);

        if (!$is_secondary_charge) {
            $order->update_meta_data(self::HELD_META, 'yes');
            if ($transaction_id !== '') {
                $order->update_meta_data('_easyauthnet_authorize_net_transaction_id', $transaction_id);
                $order->update_meta_data('_easyauthnet_authorize_net_transaction_type', $authorize_only ? 'auth_only' : 'auth_capture');
                if ($authorize_only) {
                    $order->update_meta_data('_easyauthnet_authorize_net_auth_transaction_id', $transaction_id);
                }
                if (!$order->get_transaction_id()) {
                    // Accounting/ERP integrations read WC_Order::get_transaction_id();
                    // the charge is real, so the reference belongs on the order.
                    $order->set_transaction_id($transaction_id);
                }
            }
        }

        $reason = self::get_transaction_response_message($response);
        $note = sprintf(
                /* translators: 1: Authorize.Net transaction ID, 2: reason reported by Authorize.Net */
                __('Authorize.Net held this payment for review (Advanced Fraud Detection Suite). Transaction ID: %1$s. %2$s The payment was accepted and is waiting for you to approve or decline it in the Authorize.Net Merchant Interface, under Tools > Fraud Management. Do not ask the customer to pay again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                $transaction_id !== '' ? $transaction_id : __('unknown', 'payment-gateway-for-authorize-net-for-woocommerce'),
                $reason
        );
        // The reason is empty when Authorize.Net sends no transaction message.
        $note = trim((string) preg_replace('/\s{2,}/', ' ', $note));

        // Anything not already settled moves to on-hold. This is deliberately
        // not a list of pre-payment statuses: block checkout, third-party
        // checkouts and Pay for Order all start from different ones, and an
        // order left in a draft status while its card has been charged is the
        // worst outcome available.
        // update_status() drops its note when the status does not actually
        // change, so the note is always added separately.
        if (!$is_secondary_charge && !$order->has_status(self::SETTLED_ORDER_STATUSES)) {
            $order->update_status('on-hold');
        }
        $order->add_order_note($note);
        $order->save();

        self::log(__METHOD__, 'Transaction held for review', [
            'order_id' => $order->get_id(),
            'transaction_id' => $transaction_id,
            'authorize_only' => $authorize_only,
            'reason' => $reason,
            'order_status' => $order->get_status(),
        ]);

        return [
            'held_for_review' => true,
            'authorized' => true,
            'transaction_id' => $transaction_id,
            'auth_code' => (string) ($details['auth_code'] ?? ''),
            'last4' => (string) ($details['last4'] ?? ''),
            'card_type' => (string) ($details['card_type'] ?? ''),
        ];
    }

    /**
     * Whether an Authorize.Net transaction for this order is held for review.
     *
     * @param WC_Order|mixed $order
     */
    public static function is_order_held_for_review($order): bool {
        return is_object($order)
                && method_exists($order, 'get_meta')
                && (string) $order->get_meta(self::HELD_META) === 'yes';
    }

    /**
     * Refunds and voids while the payment is still under review.
     *
     * A transaction pending fraud review cannot be refunded (nothing has
     * settled) or voided - Authorize.Net expects it to be approved or declined
     * first, through the Merchant Interface or updateHeldTransactionRequest.
     * Sending one anyway just returns a gateway error the merchant has to
     * decode, so it is refused here with an answer instead.
     *
     * Held orders only became refundable with the fix that stops them being
     * marked Failed: before it they had no transaction ID to refund against.
     *
     * @param WC_Order|mixed $order
     * @return WP_Error|null Null when the order is not held.
     */
    protected static function refuse_if_held_for_review($order) {
        if (!self::is_order_held_for_review($order)) {
            return null;
        }

        self::log(__METHOD__, 'Refund/void refused: payment still held for review', [
            'order_id' => is_object($order) && method_exists($order, 'get_id') ? $order->get_id() : 0,
        ]);

        return new WP_Error(
                'easyauthnet_held_for_review',
                __('Authorize.Net is still holding this payment for review, so it cannot be refunded or voided yet. Approve or decline it in the Authorize.Net Merchant Interface, under Tools > Fraud Management: approving sends it for settlement and the order can then be refunded, declining voids it and no funds are taken.', 'payment-gateway-for-authorize-net-for-woocommerce')
        );
    }

    /**
     * Human-readable text from transactionResponse.messages.
     *
     * Held transactions report their reason there (code 252/253), not in
     * transactionResponse.errors. The top-level messages block is deliberately
     * not used as a fallback: it describes the API call, so on a held
     * transaction it reads "I00001: Successful", which means nothing to a
     * merchant reading an order note.
     *
     * @param array $response Decoded createTransactionResponse.
     */
    protected static function get_transaction_response_message($response): string {
        $messages = $response['transactionResponse']['messages'] ?? [];
        if (empty($messages) || !is_array($messages)) {
            return '';
        }

        // Normalise the shapes the XML-to-array conversion can produce.
        if (isset($messages['message'])) {
            $messages = $messages['message'];
        }
        if (isset($messages['description']) || isset($messages['code'])) {
            $messages = [$messages];
        }
        $first = is_array($messages) ? ($messages[0] ?? []) : [];
        if (!is_array($first)) {
            return '';
        }

        $code = isset($first['code']) ? trim((string) $first['code']) : '';
        $text = isset($first['description']) ? trim((string) $first['description']) : '';
        if ($text === '') {
            return $code !== '' ? sprintf('(%s)', $code) : '';
        }

        return $code !== '' ? sprintf('%s: %s', $code, $text) : $text;
    }

    public static function get_transaction_status($trans_id) {
        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Checking transaction status', [
            'transaction_id' => $trans_id,
            'environment' => self::$environment
        ]);
        try {
            $xml = @new SimpleXMLElement('
                <getTransactionDetailsRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
                    <merchantAuthentication>
                        <name>' . self::$api_login_id . '</name>
                        <transactionKey>' . self::$transaction_key . '</transactionKey>
                    </merchantAuthentication>
                    <transId>' . $trans_id . '</transId>
                </getTransactionDetailsRequest>
            ');
            $args = [
                'headers' => [
                    'Content-Type' => 'application/xml',
                    'User-Agent' => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
                ],
                'body' => $xml->asXML(),
                'timeout' => 30,
            ];
            $response = wp_remote_post($endpoint, $args);
            if (is_wp_error($response)) {
                throw new Exception($response->get_error_message());
            }
            $body = wp_remote_retrieve_body($response);
            $previous_setting = libxml_use_internal_errors(true);
            $xml_response = simplexml_load_string($body);
            libxml_use_internal_errors($previous_setting);
            if ($xml_response === false) {
                throw new Exception('Failed to parse XML response');
            }
            $response = json_decode(json_encode($xml_response), true);
            if ($response['messages']['resultCode'] !== 'Ok') {
                throw new Exception($response['messages']['message']['text'] ?? 'Unknown API error');
            }
            if (empty($response['transaction'])) {
                throw new Exception('Empty transaction details in response');
            }
            $transaction = $response['transaction'];
            self::log(__METHOD__, 'Transaction status retrieved', [
                'transaction_id' => $trans_id,
                'status' => $transaction['transactionStatus'] ?? 'unknown',
                'settled' => ($transaction['transactionStatus'] === 'settledSuccessfully'),
                'amount' => floatval($transaction['settleAmount'] ?? 0)
            ]);
            return [
                'status' => $transaction['transactionStatus'] ?? 'unknown',
                'settled' => ($transaction['transactionStatus'] === 'settledSuccessfully'),
                'settleAmount' => floatval($transaction['settleAmount'] ?? 0),
                'authAmount' => floatval($transaction['authAmount'] ?? 0),
                'transId' => $trans_id,
                'raw' => $transaction
            ];
        } catch (Exception $e) {
            self::log(__METHOD__, 'Error getting transaction status', [
                'transaction_id' => $trans_id,
                'error' => $e->getMessage(),
                'environment' => self::$environment
            ]);
            return new WP_Error('easyauthnet_api_error', $e->getMessage());
        }
    }

    public static function process_void($order) {
        $held = self::refuse_if_held_for_review($order);
        if ($held) {
            return $held;
        }
        self::init_settings();
        $trans_id = $order->get_transaction_id();
        if (!$trans_id) {
            $error_msg = __('Missing transaction ID.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, $error_msg, ['order_id' => $order->get_id()]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception($error_msg);
        }
        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Processing void transaction', [
            'order_id' => $order->get_id(),
            'transaction_id' => $trans_id,
            'environment' => self::$environment
        ]);
        try {
            $xml = @new SimpleXMLElement('
                <createTransactionRequest xmlns="AnetApi/xml/v1/schema/AnetApiSchema.xsd">
                    <merchantAuthentication>
                        <name>' . htmlspecialchars((string) self::$api_login_id, ENT_XML1) . '</name>
                        <transactionKey>' . htmlspecialchars((string) self::$transaction_key, ENT_XML1) . '</transactionKey>
                    </merchantAuthentication>
                    <refId>' . htmlspecialchars(self::limit_field('refId', $order->get_id()), ENT_XML1) . '</refId>
                    <transactionRequest>
                        <transactionType>voidTransaction</transactionType>
                        <solution>
                            <id>' . htmlspecialchars((string) self::$solution_id, ENT_XML1) . '</id>
                        </solution>
                        <refTransId>' . htmlspecialchars((string) $trans_id, ENT_XML1) . '</refTransId>
                    </transactionRequest>
                </createTransactionRequest>
            ');
            $request_args = [
                'headers' => [
                    'Content-Type' => 'application/xml',
                    'User-Agent' => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
                ],
                'body' => $xml->asXML(),
                'timeout' => 30,
                'redirection' => 0
            ];
            $response = wp_remote_post($endpoint, $request_args);
            if (is_wp_error($response)) {
                throw new Exception(__('API connection error: ', 'payment-gateway-for-authorize-net-for-woocommerce') . $response->get_error_message());
            }
            $response_code = wp_remote_retrieve_response_code($response);
            $response_body = wp_remote_retrieve_body($response);
            if ($response_code != 200) {
                // translators: %d is the HTTP response code returned from the API request.
                throw new Exception(sprintf(__('Invalid HTTP response code: %d', 'payment-gateway-for-authorize-net-for-woocommerce'), $response_code));
            }
            $previous_setting = libxml_use_internal_errors(true);
            $xml_response = simplexml_load_string($response_body);
            libxml_use_internal_errors($previous_setting);
            if ($xml_response === false) {
                throw new Exception(__('Failed to parse XML response', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            $response = json_decode(wp_json_encode($xml_response), true);
            self::log(__METHOD__, 'Received void response', [
                'response_code' => $response_code,
                'result_code' => $response['messages']['resultCode'] ?? 'none'
            ]);
            if (!isset($response['messages']['resultCode']) || $response['messages']['resultCode'] !== 'Ok') {
                $error_text = $response['messages']['message']['text'] ?? __('Unknown API error', 'payment-gateway-for-authorize-net-for-woocommerce');
                // translators: %1$s is the API error message, %2$s is the API error code.
                throw new Exception(sprintf(__('API error: %1$s (Code: %2$s)', 'payment-gateway-for-authorize-net-for-woocommerce'), $error_text, $response['messages']['message']['code'] ?? 'N/A'));
            }
            if (!isset($response['transactionResponse']['responseCode']) || $response['transactionResponse']['responseCode'] !== '1') {
                $error_text = $response['transactionResponse']['errors'][0]['errorText'] ?? __('Void transaction failed', 'payment-gateway-for-authorize-net-for-woocommerce');
                $error_code = $response['transactionResponse']['errors'][0]['errorCode'] ?? 'unknown';
                // translators: %1$s is the error message, %2$s is the error code returned by the API.
                throw new Exception(sprintf(__('Void failed: %1$s (Error code: %2$s)', 'payment-gateway-for-authorize-net-for-woocommerce'), $error_text, $error_code));
            }
            $void_id = $response['transactionResponse']['transId'];
            $auth_code = $response['transactionResponse']['authCode'] ?? 'N/A';
            $order->update_meta_data('_authorizenet_void_id', $void_id);
            $order->update_meta_data('_authorizenet_void_date', current_time('mysql'));
            $order->update_meta_data('_authorizenet_void_amount', $order->get_total());
            $order->save();
            // translators: %1$s is the void transaction ID, %2$s is the authorization code.
            $order->add_order_note(sprintf(__('Authorized payment voided successfully. Transaction ID: %1$s, Auth Code: %2$s. This payment was voided before settlement.', 'payment-gateway-for-authorize-net-for-woocommerce'), $void_id, $auth_code));
            self::log(__METHOD__, 'Void processed successfully', ['order_id' => $order->get_id(), 'transaction_id' => $trans_id, 'void_id' => $void_id, 'auth_code' => $auth_code]);
            return true;
        } catch (Exception $e) {
            $error_data = ['order_id' => $order->get_id(), 'transaction_id' => $trans_id, 'error' => $e->getMessage(), 'stack_trace' => $e->getTraceAsString()];
            self::log(__METHOD__, 'Void processing failed', $error_data);
            // translators: %s is the error message returned when voiding the payment fails.
            $order->add_order_note(sprintf(__('Void failed: %s', 'payment-gateway-for-authorize-net-for-woocommerce'), $e->getMessage()));
            return new WP_Error('easyauthnet_void_error', $e->getMessage(), $error_data);
        }
    }

    public static function process_refund_or_void($order, $amount = null, $reason = '') {
        // Refused before the status lookup: no point asking Authorize.Net about
        // a transaction it will not let us touch yet.
        $held = self::refuse_if_held_for_review($order);
        if ($held) {
            return $held;
        }
        $trans_id = $order->get_transaction_id();
        if (!$trans_id) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception('easyauthnet_no_trans_id', __('Missing transaction ID.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }
        self::log(__METHOD__, 'Checking whether to refund or void', ['order_id' => $order->get_id(), 'transaction_id' => $trans_id, 'amount' => $amount, 'reason' => $reason]);
        $status = self::get_transaction_status($trans_id);
        if (is_wp_error($status)) {
            return $status;
        }
        if ($status['settled']) {
            self::log(__METHOD__, 'Transaction is settled - processing refund', $status);
            return self::process_refund($order, $amount, $reason);
        }

        // A void cancels the whole transaction whatever amount was asked for, and
        // Authorize.Net does not accept partial refunds before settlement. Voiding
        // for a partial refund gave the shopper all of their money back while
        // WooCommerce recorded only the partial amount, so refuse it instead.
        $authorized = !empty($status['authAmount']) ? (float) $status['authAmount'] : (float) $order->get_total();
        if ($amount !== null && abs(((float) $amount) - $authorized) > 0.01) {
            self::log(__METHOD__, 'Partial refund refused - transaction not settled', ['amount' => $amount, 'authorized' => $authorized, 'status' => $status['status']]);
            return new WP_Error(
                    'easyauthnet_partial_refund_unsettled',
                    __('This payment has not settled yet, so Authorize.Net only allows cancelling (voiding) the full amount. Refund the full amount to void it now, or wait until the payment settles (usually within 24 hours) to issue a partial refund.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );
        }

        self::log(__METHOD__, 'Transaction not settled - processing void', $status);
        return self::process_void($order);
    }

    public static function process_payment_refund($order, $amount = null, $reason = '') {
        if (!$order) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception(__('Invalid order.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }
        self::log(__METHOD__, 'Processing payment refund/void', ['order_id' => $order->get_id(), 'amount' => $amount, 'reason' => $reason]);
        $result = self::process_refund_or_void($order, $amount, $reason);
        if (is_wp_error($result)) {
            $order->add_order_note(__('Refund/Void failed: ', 'payment-gateway-for-authorize-net-for-woocommerce') . $result->get_error_message());
            self::log(__METHOD__, 'Refund/void failed', ['order_id' => $order->get_id(), 'error' => $result->get_error_message(), 'error_code' => $result->get_error_code()]);
            return $result;
        }
        self::log(__METHOD__, 'Refund/void processed successfully', [
            'order_id' => $order->get_id(),
            'result' => $result
        ]);
        return true;
    }

    public static function process_refund($order, $amount = null, $reason = '') {
        $held = self::refuse_if_held_for_review($order);
        if ($held) {
            return $held;
        }
        $trans_id = $order->get_transaction_id();
        if (!$trans_id) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception(__('Missing transaction ID.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }
        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Processing refund', ['order_id' => $order->get_id(), 'transaction_id' => $trans_id, 'amount' => $amount, 'reason' => $reason]);
        try {
            $request = self::build_refund_request($order, $trans_id, $amount);
            self::log(__METHOD__, 'Built refund request', ['amount' => $request['transactionRequest']['amount'], 'last4' => $request['transactionRequest']['payment']['creditCard']['cardNumber'] ?? 'none']);
            $response = self::send_request($endpoint, $request);
            self::log(__METHOD__, 'Received refund response', ['response_code' => $response['transactionResponse']['responseCode'] ?? 'none', 'auth_code' => $response['transactionResponse']['authCode'] ?? 'none']);
            return self::process_refund_response($order, $response, $request['transactionRequest']['amount'] ?? $amount);
        } catch (Exception $e) {
            self::log(__METHOD__, 'Refund processing failed', ['exception' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return new WP_Error('easyauthnet_refund_error', $e->getMessage());
        }
    }

    /**
     * Build refund request
     */
    protected static function build_refund_request($order, $trans_id, $amount) {
        $transaction_details = $order->get_meta('_authorizenet_transaction_details');
        $last_four = $transaction_details['accountNumber'] ?? $order->get_meta('_authorizenet_card_last4');
        $last_four = preg_replace('/[^0-9]/', '', (string) $last_four);
        $card_number = substr($last_four, -4);
        $expiry = $order->get_meta('_authorizenet_card_expiry');
        $formatted_expiry = 'XXXX';
        if (!empty($expiry)) {
            $expiry = preg_replace('/[^0-9\/]/', '', (string) $expiry);
            $expiry_parts = explode('/', $expiry);
            if (count($expiry_parts) === 2) {
                $month = str_pad(trim($expiry_parts[0]), 2, '0', STR_PAD_LEFT);
                $year = substr(trim($expiry_parts[1]), -2);
                $formatted_expiry = $month . $year;
            }
        }
        $request = [
            'root_element' => 'createTransactionRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'refId' => $order->get_id(),
            'transactionRequest' => [
                'transactionType' => 'refundTransaction',
                'amount' => wc_format_decimal($amount, 2),
                'payment' => [
                    'creditCard' => [
                        'cardNumber' => $card_number,
                        'expirationDate' => $formatted_expiry,
                    ],
                ],
                'solution' => array('id' => self::$solution_id),
                'refTransId' => $trans_id,
                'order' => [
                    'invoiceNumber' => self::limit_field('invoiceNumber', $order->get_order_number()),
                ],
                // Accounts whose Payment Form settings make Bill To fields
                // required reject a refund without them ("Bill To First Name
                // is required"), so send the same customer/billTo blocks as the
                // payment. The XSD is order-sensitive: customer, then billTo,
                // both after order.
                'customer' => self::get_customer_data($order),
                'billTo' => self::get_billing_data($order),
            ],
        ];

        if (empty($request['transactionRequest']['customer'])) {
            unset($request['transactionRequest']['customer']);
        }

        return $request;
    }

    protected static function process_refund_response($order, $response, $requested_amount = null) {
        if (empty($response['transactionResponse']['responseCode'])) {
            $message = __('Refund failed with no response code.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, 'Refund failed - no response code', ['raw_response' => $response]);
            return new WP_Error('easyauthnet_refund_error', $message);
        }
        if ($response['transactionResponse']['responseCode'] !== '1') {
            // Decoded XML nests errors as errors.error (an object, or a list of them).
            list($error_code, $error_text) = self::get_request_error($response);
            $error_msg = $error_text !== '' ? $error_text : __('Refund failed.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, 'Refund failed', ['response_code' => $response['transactionResponse']['responseCode'], 'error_code' => $error_code !== '' ? $error_code : 'unknown', 'error_message' => $error_msg, 'raw_response' => $response]);
            return new WP_Error('easyauthnet_refund_failed', $error_msg);
        }
        $refund_id = $response['transactionResponse']['transId'];
        // The refund webhook carries the refund's own transaction ID. Recording
        // it ties that webhook to this order, and only this order, even when
        // another store shares the merchant account.
        if (is_scalar($refund_id) && (string) $refund_id !== '') {
            $refund_ids = $order->get_meta('_easyauthnet_authorize_net_refund_ids');
            $refund_ids = is_array($refund_ids) ? $refund_ids : [];
            $refund_ids[] = (string) $refund_id;
            $order->update_meta_data('_easyauthnet_authorize_net_refund_ids', array_values(array_unique($refund_ids)));
            $order->save();
        }
        // createTransactionResponse carries no amount; report what was requested.
        $refund_amount = wc_price((float) ($requested_amount ?? 0), ['currency' => $order->get_currency()]);
        // translators: %1$s is the refund transaction ID, %2$s is the refunded amount.
        $order->add_order_note(sprintf(__('Authorize.Net refund processed. Refund ID: %1$s, Amount: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'), $refund_id, $refund_amount));
        self::log(__METHOD__, 'Refund processed successfully', ['order_id' => $order->get_id(), 'refund_id' => $refund_id, 'amount' => $refund_amount]);
        return true;
    }

    /**
     * Maximum field lengths accepted by the Authorize.Net API, taken from the
     * official AnetApiSchema.xsd. Sending a longer value makes the API reject
     * the whole transaction with error E00003 ("The actual length is greater
     * than the MaxLength value"), so every value we send is truncated to its
     * limit first. Reference:
     * https://developer.authorize.net/api/reference/index.html
     *
     * @var array<string,int>
     */
    protected static $field_max_lengths = [
        'firstName'           => 50,
        'lastName'            => 50,
        'company'             => 50,
        'address'             => 60,
        'city'                => 40,
        'state'               => 40,
        'zip'                 => 20,
        'country'             => 60,
        'phoneNumber'         => 25,
        'faxNumber'           => 25,
        'email'               => 255,
        'invoiceNumber'       => 20,
        'description'         => 255,
        'purchaseOrderNumber' => 25,
        'merchantCustomerId'  => 20,
        'itemId'              => 31,
        'name'                => 31,
        'refId'               => 20,
    ];

    /**
     * Truncate a value to the Authorize.Net maxLength for the given field.
     *
     * Truncation is multibyte-aware so the character count matches what the API
     * enforces (XSD maxLength counts characters, not bytes) and multibyte
     * sequences are never split into invalid UTF-8.
     *
     * @param string $field Field name as listed in self::$field_max_lengths.
     * @param mixed  $value Raw value destined for the API.
     *
     * @return string
     */
    protected static function limit_field($field, $value) {
        $value = (string) $value;
        if (!isset(self::$field_max_lengths[$field])) {
            return $value;
        }
        $max = self::$field_max_lengths[$field];
        if (function_exists('mb_substr')) {
            if (mb_strlen($value) > $max) {
                $value = mb_substr($value, 0, $max);
            }
        } elseif (strlen($value) > $max) {
            $value = substr($value, 0, $max);
        }
        return $value;
    }

    /**
     * Apply the Authorize.Net maxLength limits to a billTo/shipTo address array,
     * truncating only the keys that have a known limit.
     *
     * @param array $address Address fields keyed by Authorize.Net field name.
     *
     * @return array
     */
    protected static function limit_address_fields(array $address) {
        foreach ($address as $key => $value) {
            if (is_scalar($value)) {
                $address[$key] = self::limit_field($key, $value);
            }
        }
        return $address;
    }

    /**
     * billTo block (customerAddressType) for transactions and payment profiles.
     *
     * Address line 2 (apartment/suite) is folded into `address`, the same way
     * get_shipping_data() does it: Authorize.Net has a single street field, and
     * sending line 1 alone made billTo differ from shipTo on any order with an
     * apartment number, which tripped the shipping/billing-mismatch fraud
     * filter. Company and phone are optional and only sent when present; the
     * XSD is order-sensitive, so they sit where customerAddressType puts them.
     *
     * @param WC_Order $order
     * @return array
     */
    protected static function get_billing_data($order) {
        $bill_to = [
            'firstName' => $order->get_billing_first_name(),
            'lastName' => $order->get_billing_last_name(),
        ];
        $company = trim((string) $order->get_billing_company());
        if ($company !== '') {
            $bill_to['company'] = $company;
        }
        $bill_to['address'] = trim($order->get_billing_address_1() . ' ' . $order->get_billing_address_2());
        $bill_to['city'] = $order->get_billing_city();
        $bill_to['state'] = $order->get_billing_state();
        $bill_to['zip'] = $order->get_billing_postcode();
        $bill_to['country'] = $order->get_billing_country() ?: 'USA';
        $phone = trim((string) $order->get_billing_phone());
        if ($phone !== '') {
            $bill_to['phoneNumber'] = $phone;
        }
        return self::limit_address_fields($bill_to);
    }

    /**
     * customer block for a transaction request: the billing email, so it shows
     * on the transaction in the Authorize.Net Merchant Interface (and the
     * gateway's own customer receipt can be sent if the merchant enables it).
     * Returns [] when the order has no valid email so the element is omitted.
     *
     * @param WC_Order $order
     * @return array
     */
    protected static function get_customer_data($order) {
        $email = trim((string) $order->get_billing_email());
        if ($email === '' || !is_email($email)) {
            return [];
        }
        return ['email' => self::limit_field('email', $email)];
    }

    /**
     * shipTo block for a transaction request, or [] when the order carries no
     * usable shipping address (virtual/downloadable orders) so the element is
     * omitted entirely. Authorize.Net's fraud filters (AFDS) compare shipTo
     * against the shipping-address rules, and transactions that arrive without
     * one can be flagged, so every charge sends it whenever WooCommerce has one.
     *
     * @param WC_Order $order
     * @return array
     */
    protected static function get_shipping_data($order) {
        $address = trim($order->get_shipping_address_1() . ' ' . $order->get_shipping_address_2());
        $ship_to = array_filter([
            'firstName' => $order->get_shipping_first_name(),
            'lastName' => $order->get_shipping_last_name(),
            'company' => $order->get_shipping_company(),
            'address' => $address,
            'city' => $order->get_shipping_city(),
            'state' => $order->get_shipping_state(),
            'zip' => $order->get_shipping_postcode(),
            'country' => $order->get_shipping_country(),
        ]);
        // A name alone gives the fraud filters nothing to check; only send the
        // element when there is an actual address behind it.
        if (empty($ship_to['address']) && empty($ship_to['city']) && empty($ship_to['zip'])) {
            return [];
        }
        return self::limit_address_fields($ship_to);
    }

    protected static function send_request($endpoint, $request_data) {
        $xml = self::array_to_xml($request_data);
        self::log(__METHOD__, 'Sending API request', ['endpoint' => $endpoint, 'request_type' => $request_data['root_element']]);
        $args = [
            'headers' => [
                'Content-Type' => 'application/xml',
                'User-Agent' => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
            ],
            'body' => $xml,
            'timeout' => 30,
        ];
        $max_retries = 3;
        $attempt = 0;
        while ($attempt < $max_retries) {
            $response = wp_remote_post($endpoint, $args);
            if (!is_wp_error($response)) {
                break;
            }
            $attempt++;
            sleep(1); // Wait before retry
            self::log(__METHOD__, 'API request attempt failed, retrying', ['attempt' => $attempt, 'error' => $response->get_error_message()]);
        }
        if (is_wp_error($response)) {
            self::log(__METHOD__, 'API request failed after retries', ['error' => $response->get_error_message(), 'error_data' => $response->get_error_data()]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
            throw new Exception($response->get_error_message());
        }
        $body = wp_remote_retrieve_body($response);
        try {
            $previous_setting = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body);
            libxml_use_internal_errors($previous_setting);
            if ($xml === false) {
                throw new Exception('Failed to parse XML response');
            }
            $decoded = json_decode(json_encode($xml), true);
            self::log(__METHOD__, 'API response received', [
                'response_code' => wp_remote_retrieve_response_code($response),
                'result_code' => $decoded['messages']['resultCode'] ?? 'none',
                'full_log' => $decoded
            ]);
            return $decoded;
        } catch (Exception $e) {
            self::log(__METHOD__, 'API response parse error', ['exception' => get_class($e), 'message' => $e->getMessage(), 'raw_response' => substr($body, 0, 1000)]);
            throw new Exception('Failed to parse API response');
        }
    }

    protected static function array_to_xml($data) {
        if (!is_array($data)) {
            self::log(__METHOD__, 'Expected array, received: ' . wp_json_encode($data));
            return new WP_Error('invalid_array_format', 'Data passed to array_to_xml is not an array.');
        }
        if (!isset($data['root_element'])) {
            self::log(__METHOD__, 'Missing root_element in data: ' . wp_json_encode($data));
            return new WP_Error('missing_root_element', 'Root element is required in API request.');
        }
        $root_element = $data['root_element'];
        unset($data['root_element']);
        try {
            $xml = @new SimpleXMLElement(
                            '<?xml version="1.0" encoding="UTF-8"?>' .
                            "<$root_element xmlns=\"AnetApi/xml/v1/schema/AnetApiSchema.xsd\"></$root_element>"
                    );
            if (!empty($data['merchantAuthentication'])) {
                $auth = $xml->addChild('merchantAuthentication');
                $auth->addChild('name', htmlspecialchars((string) ($data['merchantAuthentication']['name'] ?? '')));
                $auth->addChild('transactionKey', htmlspecialchars((string) ($data['merchantAuthentication']['transactionKey'] ?? '')));
                unset($data['merchantAuthentication']);
            }
            if (!empty($data['refId'])) {
                $xml->addChild('refId', htmlspecialchars(self::limit_field('refId', $data['refId'])));
                unset($data['refId']);
            }
            foreach ($data as $key => $value) {
                self::add_xml_node_recursive($xml, $key, $value);
            }
            return $xml->asXML();
        } catch (Exception $e) {
            self::log(__METHOD__, 'XML generation error', ['exception' => get_class($e), 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return new WP_Error('xml_generation_error', $e->getMessage());
        }
    }

    /**
     * Recursively serialize a request array into the SimpleXML request body.
     *
     * Every scalar leaf is passed through self::limit_field(), so any field with
     * a known Authorize.Net maxLength (see self::$field_max_lengths) is truncated
     * here as a final safety net — even if a caller forgot to truncate it at
     * build time. This keeps new/edited request builders from re-introducing the
     * "length is greater than the MaxLength value" (E00003) rejection. Fields not
     * in the map (IDs, tokens, amounts, etc.) pass through unchanged.
     */
    protected static function add_xml_node_recursive(SimpleXMLElement $parent, $key, $value) {
        if ($key === 'transactionSettings') {
            $settingsNode = $parent->addChild($key);
            if (!empty($value['setting']) && is_array($value['setting'])) {
                foreach ($value['setting'] as $setting) {
                    $settingNode = $settingsNode->addChild('setting');
                    $settingNode->addChild('settingName', htmlspecialchars((string) ($setting['settingName'] ?? '')));
                    $settingNode->addChild('settingValue', htmlspecialchars((string) ($setting['settingValue'] ?? '')));
                }
            }
            return;
        }

        // ✅ Add this block to handle 'solution' explicitly
        if ($key === 'solution' && isset($value['id'])) {
            $solutionNode = $parent->addChild('solution');
            $solutionNode->addChild('id', htmlspecialchars((string) $value['id']));
            return;
        }

        if (is_array($value)) {
            if (array_keys($value) === range(0, count($value) - 1)) {
                foreach ($value as $item) {
                    if (is_array($item)) {
                        $child = $parent->addChild($key);
                        foreach ($item as $subKey => $subValue) {
                            self::add_xml_node_recursive($child, $subKey, $subValue);
                        }
                    } else {
                        $parent->addChild($key, htmlspecialchars(self::limit_field($key, $item)));
                    }
                }
            } else {
                $child = $parent->addChild($key);
                foreach ($value as $subKey => $subValue) {
                    self::add_xml_node_recursive($child, $subKey, $subValue);
                }
            }
        } else {
            $parent->addChild($key, htmlspecialchars(self::limit_field($key, $value)));
        }
    }

    public static function fetch_merchant_details($api_login_id, $transaction_key, $signature_key, $is_sandbox = true) {
        self::init_settings();

        $cache_key = self::CACHE_PREFIX . 'merchant_details_' . ($is_sandbox ? 'sandbox' : 'live') . '_' . md5($api_login_id);
        static $memory_cache = [];
        static $logged_already = [];
        if (isset($memory_cache[$cache_key])) {
            return $memory_cache[$cache_key];
        }
        $cached = get_transient($cache_key);
        if ($cached !== false) {
            if (!isset($logged_already[$cache_key])) {
                $logged_already[$cache_key] = true;
            }
            $memory_cache[$cache_key] = $cached;
            return $cached;
        }
        if (empty($api_login_id) || empty($transaction_key) || empty($signature_key)) {
            return new WP_Error('easyauthnet_authorizenet_missing_credentials', __('Missing API credentials.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }
        $endpoint = self::get_api_endpoint($is_sandbox);
        $request = [
            'root_element' => 'getMerchantDetailsRequest',
            'merchantAuthentication' => [
                'name' => $api_login_id,
                'transactionKey' => $transaction_key,
            ],
        ];
        self::log(__METHOD__, 'Fetching merchant details for client key', ['environment' => $is_sandbox ? 'sandbox' : 'live', 'api_login_id' => self::mask_value($api_login_id)]);
        try {
            $xml = self::array_to_xml($request);
            $response = wp_remote_post($endpoint, [
                'headers' => [
                    'Content-Type' => 'application/xml',
                    'User-Agent' => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
                ],
                'body' => $xml,
                'timeout' => 20,
            ]);
            if (is_wp_error($response)) {
                throw new Exception($response->get_error_message());
            }
            $body_raw = wp_remote_retrieve_body($response);
            if (strpos($body_raw, "\xEF\xBB\xBF") === 0) {
                $body_raw = substr($body_raw, 3);
            }
            $previous_setting = libxml_use_internal_errors(true);
            $xml = simplexml_load_string($body_raw);
            libxml_use_internal_errors($previous_setting);
            if ($xml === false) {
                throw new Exception('Failed to parse XML response');
            }
            $body = json_decode(json_encode($xml), true);
            if (isset($body['messages']['resultCode']) && $body['messages']['resultCode'] === 'Ok') {
                set_transient($cache_key, $body, self::CACHE_TTL);
                $memory_cache[$cache_key] = $body;
                self::log(__METHOD__, 'Successfully retrieved client key', ['client_key' => isset($body['publicClientKey']) ? self::mask_value($body['publicClientKey']) : 'none']);
                return $body;
            }
            $error = $body['messages']['message'][0]['text'] ?? __('Unknown error from Authorize.Net.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, 'Failed to fetch merchant details', ['error' => $error, 'result_code' => $body['messages']['resultCode'] ?? 'none']);
            return new WP_Error('easyauthnet_authorizenet_api_error', $error);
        } catch (Exception $e) {
            self::log(__METHOD__, 'Merchant details error', ['exception' => get_class($e), 'message' => $e->getMessage(), 'stack_trace' => $e->getTraceAsString()]);
            return new WP_Error('easyauthnet_authorizenet_api_error', $e->getMessage());
        }
    }

    /**
     * Delete the cached getMerchantDetails response for a given account/environment.
     *
     * Used when saving credentials so the next lookup reflects a freshly generated
     * Public Client Key instead of a stale (possibly empty) cached value.
     */
    public static function clear_merchant_details_cache($api_login_id, $is_sandbox = true) {
        if (empty($api_login_id)) {
            return;
        }
        $cache_key = self::CACHE_PREFIX . 'merchant_details_' . ($is_sandbox ? 'sandbox' : 'live') . '_' . md5($api_login_id);
        delete_transient($cache_key);
    }

    /**
     * Read the persisted Accept.js Public Client Key for an environment.
     *
     * @param string $environment 'live' or 'sandbox'.
     * @return string Stored key, or '' when none has been saved yet.
     */
    public static function get_stored_client_key($environment) {
        $environment = ('live' === $environment) ? 'live' : 'sandbox';
        $stored = get_option(self::CLIENT_KEY_OPTION, []);
        if (is_array($stored) && !empty($stored[$environment])) {
            return (string) $stored[$environment];
        }
        return '';
    }

    /**
     * Persist the Accept.js Public Client Key for an environment.
     *
     * No-ops on an empty key or when the stored value is already identical, so it
     * is safe to call on every successful runtime lookup.
     *
     * @param string $environment 'live' or 'sandbox'.
     * @param string $client_key  Public Client Key returned by Authorize.Net.
     * @return void
     */
    public static function store_client_key($environment, $client_key) {
        $environment = ('live' === $environment) ? 'live' : 'sandbox';
        $client_key = trim((string) $client_key);
        if ('' === $client_key) {
            return;
        }
        $stored = get_option(self::CLIENT_KEY_OPTION, []);
        if (!is_array($stored)) {
            $stored = [];
        }
        if (isset($stored[$environment]) && (string) $stored[$environment] === $client_key) {
            return;
        }
        $stored[$environment] = $client_key;
        update_option(self::CLIENT_KEY_OPTION, $stored);
    }

    public static function create_customer_profile($order, $opaque_data) {
        self::init_settings();

        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Creating customer profile', [
            'order_id' => $order->get_id(),
            'customer_id' => $order->get_customer_id(),
            'email' => $order->get_billing_email(),
        ]);
        $request = [
            'root_element' => 'createCustomerProfileRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'refId' => (string) $order->get_id(),
            'profile' => [
                'merchantCustomerId' => self::limit_field('merchantCustomerId', 'WC-' . $order->get_customer_id()),
                'email' => self::limit_field('email', $order->get_billing_email()),
                'paymentProfiles' => [[
                'billTo' => self::get_billing_data($order),
                'payment' => [
                    'opaqueData' => [
                        'dataDescriptor' => $opaque_data['dataDescriptor'],
                        'dataValue' => $opaque_data['dataValue'],
                    ],
                ],
                    ]],
            ],
            'validationMode' => self::$environment === 'live' ? 'liveMode' : 'testMode',
        ];
        $response = self::send_request($endpoint, $request);
        if (!empty($response['messages']['resultCode']) && $response['messages']['resultCode'] === 'Ok') {
            self::log(__METHOD__, 'Successfully created customer profile', [
                'profile_id' => $response['customerProfileId'] ?? 'none',
                'payment_profile_ids' => $response['customerPaymentProfileIdList'] ?? [],
            ]);
            return $response;
        }
        $code = $response['messages']['message']['code'] ?? '';
        if ($code === 'E00039') {
            $text = $response['messages']['message']['text'] ?? '';
            $dup_id = null;
            if ($text && preg_match('/\bID\s*[:=]?\s*(\d+)\b/i', $text, $m)) {
                $dup_id = $m[1];
            }
            if ($dup_id) {
                $user_id = (int) $order->get_user_id();
                $env = (self::$environment === 'live') ? 'live' : 'sandbox';
                $meta_key = EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_' . $env;
                update_user_meta($user_id, $meta_key, $dup_id);

                $validation_list = $response['validationDirectResponseList'] ?? [];
                $token_consumed  = !empty($validation_list) && $validation_list !== [];

                self::log(__METHOD__, 'Duplicate profile detected; reusing existing profile id', [
                    'user_id' => $user_id,
                    'profile_id' => $dup_id,
                    'env' => $env,
                    'token_consumed' => $token_consumed,
                ]);
                return [
                    'customerProfileId' => $dup_id,
                    'customerPaymentProfileIdList' => $response['customerPaymentProfileIdList'] ?? [],
                    'customerShippingAddressIdList' => $response['customerShippingAddressIdList'] ?? [],
                    'messages' => [
                        'resultCode' => 'Ok',
                        'message' => [
                            [
                                'code' => 'I00001',
                                'text' => 'Using existing customer profile (duplicate detected).',
                            ],
                        ],
                    ],
                    'is_duplicate'    => true,
                    'token_consumed'  => $token_consumed,
                ];
            }
        }
        $error = $response['messages']['message']['text'] ?? __('Unknown error.', 'payment-gateway-for-authorize-net-for-woocommerce');
        self::log(__METHOD__, 'Failed to create customer profile', [
            'error' => $error,
            'error_code' => $response['messages']['message']['code'] ?? 'none',
        ]);
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
        throw new \Exception($error);
    }

    public static function find_existing_customer_profile_id($order) {
        $profile_id = get_user_meta($order->get_user_id(), self::$customer_profile_id, true);
        self::log(__METHOD__, 'Found existing customer profile', ['user_id' => $order->get_user_id(), 'profile_id' => $profile_id]);
        return $profile_id;
    }

    /**
     * Charge an order's own total against a saved card.
     *
     * Deliberately does NOT pass 'secondary_charge': this IS the order's
     * payment - saved-card checkout, a subscription renewal, a pre-order
     * release - so a held transaction must put the order on hold and record its
     * transaction ID like any other charge.
     */
    public static function charge_saved_token($order, $token) {
        return self::charge_saved_token_for_amount($order, $token, $order->get_total());
    }

    /**
     * Charge a specific amount using a saved Authorize.Net customer/payment profile token.
     *
     * @param WC_Order         $order  Order object used for billing/profile context.
     * @param WC_Payment_Token $token  WooCommerce payment token.
     * @param float|string     $amount Amount to charge.
     * @param array            $args   Optional request args. 'description' for
     *                                 the order description; 'secondary_charge'
     *                                 => true when this is a post-purchase extra
     *                                 (bump, upsell) rather than the order's own
     *                                 payment, so it never rewrites the order's
     *                                 status or payment references.
     *
     * @return array|WP_Error
     */
    public static function charge_saved_token_for_amount($order, $token, $amount, $args = []) {
        self::init_settings();

        $authorize_only = (self::$transaction_type === 'auth_only');
        $endpoint = self::get_api_endpoint();
        $customer_profile_id = get_user_meta($order->get_user_id(), self::$customer_profile_id, true);
        if (!$customer_profile_id && is_object($token) && method_exists($token, 'get_meta')) {
            $customer_profile_id = $token->get_meta('customer_profile_id');
        }
        if (!$customer_profile_id && $order instanceof WC_Order) {
            $customer_profile_id = $order->get_meta('_easyauthnet_authorizenet_customer_profile_id', true);
        }
        $payment_profile_id = is_object($token) && method_exists($token, 'get_token') ? $token->get_token() : '';
        $charge_amount = wc_format_decimal($amount, 2);
        $description = !empty($args['description']) ? (string) $args['description'] : (get_bloginfo('name') . ' - Order ' . $order->get_order_number());

        self::log(__METHOD__, 'Charging saved token for custom amount', [
            'order_id' => $order->get_id(),
            'customer_profile_id' => $customer_profile_id,
            'payment_profile_id' => $payment_profile_id,
            'authorize_only' => $authorize_only,
            'amount' => $charge_amount,
        ]);

        if (!$customer_profile_id || !$payment_profile_id) {
            $error = __('Saved payment method is missing or invalid.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, $error, ['has_customer_profile' => (bool) $customer_profile_id, 'has_payment_profile' => (bool) $payment_profile_id]);
            throw new Exception($error);
        }

        if ((float) $charge_amount <= 0) {
            $error = __('Invalid charge amount.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, $error, ['amount' => $charge_amount]);
            throw new Exception($error);
        }

        $request = [
            'root_element' => 'createTransactionRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'refId' => (string) $order->get_id(),
            'transactionRequest' => [
                'transactionType' => $authorize_only ? 'authOnlyTransaction' : 'authCaptureTransaction',
                'amount' => $charge_amount,
                'currencyCode' => $order->get_currency(),
                'profile' => [
                    'customerProfileId' => $customer_profile_id,
                    'paymentProfile' => [
                        'paymentProfileId' => $payment_profile_id,
                    ],
                ],
                'solution' => ['id' => self::$solution_id],
                'order' => [
                    'invoiceNumber' => self::limit_field('invoiceNumber', $order->get_order_number()),
                    'description' => self::limit_field('description', $description),
                ],
                // The XSD is order-sensitive: shipTo must sit between order
                // and customerIP. Removed below when the order has none.
                'shipTo' => self::get_shipping_data($order),
                'customerIP' => WC_Geolocation::get_ip_address(),
                // No transactionSettings here, deliberately. Checkout charges
                // (build_charge_request()) send duplicateWindow 0, which turns
                // Authorize.Net's duplicate-transaction detection off; this
                // request omits the setting so the gateway's own 120-second
                // window stays active. These are unattended charges -
                // subscription renewals, pre-order releases, bumps - and that
                // window is the last line of defense against the same charge
                // being submitted twice (it is what turned the duplicated
                // renewal hook into a rejected Error 11 instead of a customer
                // charged twice). Do not "harmonize" this with the checkout
                // request builder.
            ],
        ];

        if (empty($request['transactionRequest']['shipTo'])) {
            unset($request['transactionRequest']['shipTo']);
        }

        try {
            $response = self::send_request($endpoint, $request);
            self::log(__METHOD__, 'Received charge_saved_token_for_amount response', ['response_code' => $response['transactionResponse']['responseCode'] ?? 'none', 'auth_code' => $response['transactionResponse']['authCode'] ?? 'none']);
            // Only the caller knows whether this charge is the order's payment
            // (charge_saved_token(): checkout, renewals, pre-orders) or a
            // post-purchase extra (CheckoutWC bumps, FunnelKit upsells).
            return self::process_charge_response($order, $response, [
                'secondary_charge' => !empty($args['secondary_charge']),
            ]);
        } catch (Exception $e) {
            self::log(__METHOD__, 'Charge with saved token failed', ['exception' => get_class($e), 'message' => $e->getMessage(), 'file' => $e->getFile(), 'line' => $e->getLine()]);
            return new WP_Error('easyauthnet_charge_error', $e->getMessage());
        }
    }

    public static function get_auth() {
        return ['name' => self::$api_login_id, 'transactionKey' => self::$transaction_key];
    }

    public static function create_customer_payment_profile($customer_profile_id, $opaque_data, $order) {
        self::init_settings();

        $endpoint = self::get_api_endpoint();

        self::log(
                __METHOD__,
                'Creating customer payment profile',
                [
                    'customer_profile_id' => $customer_profile_id,
                    'order_id' => is_object($order) ? $order->get_id() : null,
                ]
        );

        $request = [
            'root_element' => 'createCustomerPaymentProfileRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'refId' => is_object($order) ? $order->get_id() : '',
            'customerProfileId' => $customer_profile_id,
            'paymentProfile' => [
                'billTo' => self::get_billing_data($order),
                'payment' => [
                    'opaqueData' => [
                        'dataDescriptor' => $opaque_data['dataDescriptor'] ?? '',
                        'dataValue' => $opaque_data['dataValue'] ?? '',
                    ],
                ],
            ],
            'validationMode' => (self::$environment === 'live') ? 'liveMode' : 'testMode',
        ];

        $response = self::send_request($endpoint, $request);

        // If send_request() returns WP_Error, bubble up.
        if (is_wp_error($response)) {
            self::log(
                    __METHOD__,
                    'Payment profile request failed (WP_Error)',
                    [
                        'error_code' => $response->get_error_code(),
                        'error_message' => $response->get_error_message(),
                    ]
            );
            return $response;
        }

        $result_code = $response['messages']['resultCode'] ?? null;
        $message_code = $response['messages']['message']['code'] ?? '';
        $message_text = $response['messages']['message']['text'] ?? __('Payment profile creation failed.', 'payment-gateway-for-authorize-net-for-woocommerce');
        $profile_id = $response['customerPaymentProfileId'] ?? null;

        self::log(
                __METHOD__,
                'Payment profile response',
                [
                    'result_code' => $result_code ?: 'none',
                    'message_code' => $message_code ?: 'none',
                    'profile_id' => $profile_id ?: 'none',
                ]
        );

        if ($result_code !== 'Ok') {
            // ✅ Authorize.Net duplicate payment profile (E00039) — do NOT throw; return WP_Error with the duplicate id if present.
            if ($message_code === 'E00039') {
                self::log(
                        __METHOD__,
                        'Duplicate payment profile detected; skipping creation.',
                        [
                            'customer_profile_id' => $customer_profile_id,
                            'duplicate_payment_profile_id' => $profile_id,
                            'message' => $message_text,
                        ]
                );

                return new WP_Error(
                        'easyauthnet_duplicate_payment_profile',
                        $message_text,
                        [
                    'error_code' => $message_code,
                    'customer_profile_id' => $customer_profile_id,
                    'customer_payment_profile_id' => $profile_id,
                    'response' => $response, // optional: helpful for debugging
                        ]
                );
            }

            self::log(
                    __METHOD__,
                    'Payment profile creation failed',
                    [
                        'message_code' => $message_code,
                        'message' => $message_text,
                    ]
            );

            return new WP_Error(
                    'easyauthnet_create_payment_profile_failed',
                    $message_text,
                    [
                'error_code' => $message_code,
                'customer_profile_id' => $customer_profile_id,
                'response' => $response, // optional
                    ]
            );
        }

        // Success but missing ID.
        if (empty($profile_id)) {
            $error = __('Missing payment profile ID in Authorize.Net response.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, $error, ['response' => $response]);

            return new WP_Error(
                    'easyauthnet_missing_payment_profile_id',
                    $error,
                    [
                'customer_profile_id' => $customer_profile_id,
                'response' => $response,
                    ]
            );
        }

        self::log(
                __METHOD__,
                'Successfully created payment profile',
                [
                    'payment_profile_id' => $profile_id,
                ]
        );

        return $profile_id;
    }

    public static function get_or_create_customer_profile($order, $opaque_data) {
        $user_id = $order->get_user_id();
        if (!$user_id) {
            $error = __('User ID is required for customer profiles', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, $error);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception($error);
        }
        $customer_profile_id = get_user_meta($user_id, self::$customer_profile_id, true);
        if ($customer_profile_id) {
            $profile = self::get_customer_profile($customer_profile_id);
            if (!is_wp_error($profile) && isset($profile['profile']['customerProfileId'])) {
                self::log(__METHOD__, 'Using existing customer profile', ['profile_id' => $customer_profile_id]);
                return $customer_profile_id;
            }
        }
        self::log(__METHOD__, 'Creating new customer profile', ['user_id' => $user_id, 'order_id' => $order->get_id()]);
        $result = self::create_customer_profile($order, $opaque_data);
        if (is_wp_error($result)) {
            return $result;
        }
        if (!empty($result['customer_profile_id'])) {
            update_user_meta($user_id, self::$customer_profile_id, $result['customer_profile_id']);
            self::log(__METHOD__, 'Successfully created new customer profile', ['profile_id' => $result['customer_profile_id']]);
            return $result['customer_profile_id'];
        }
        $error = __('Failed to create customer profile', 'payment-gateway-for-authorize-net-for-woocommerce');
        self::log(__METHOD__, $error, ['response' => $result]);
        // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
        throw new Exception($error);
    }

    public static function get_customer_profile($customer_profile_id) {
        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Getting customer profile', ['profile_id' => $customer_profile_id]);
        $request = [
            'root_element' => 'getCustomerProfileRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'customerProfileId' => $customer_profile_id,
            'unmaskExpirationDate' => true,
        ];
        return self::send_request($endpoint, $request);
    }

    public static function get_latest_payment_profile_id($customer_profile_id) {
        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Getting latest payment profile', ['customer_profile_id' => $customer_profile_id]);
        $request = [
            'root_element' => 'getCustomerProfileRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'customerProfileId' => $customer_profile_id,
        ];
        $response = self::send_request($endpoint, $request);
        if (isset($response['messages']['resultCode']) && $response['messages']['resultCode'] === 'Ok' && isset($response['profile']['paymentProfiles'])) {
            $profiles = $response['profile']['paymentProfiles'];
            if (!is_array($profiles) || isset($profiles['customerPaymentProfileId'])) {
                $profiles = [$profiles];
            }
            if (!empty($profiles[0]['customerPaymentProfileId'])) {
                self::log(__METHOD__, 'Found payment profile', ['payment_profile_id' => $profiles[0]['customerPaymentProfileId']]);
                return $profiles[0]['customerPaymentProfileId'];
            }
        }
        self::log(__METHOD__, 'Failed to get payment profile', ['response' => $response]);
        return false;
    }

    public static function create_customer_profile_from_token($user_id, $token_data, $card_details = []) {
        $endpoint = self::get_api_endpoint();
        $user = get_user_by('id', $user_id);
        if (!$user) {
            $error = __('Invalid user ID.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, $error, ['user_id' => $user_id]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception($error);
        }
        $customer_profile_id = get_user_meta($user_id, self::$customer_profile_id, true);
        $is_new_profile = empty($customer_profile_id);
        self::log(__METHOD__, 'Creating customer profile from token', ['user_id' => $user_id, 'is_new_profile' => $is_new_profile, 'has_card_details' => !empty($card_details)]);
        try {
            $billing_address = [
                'firstName' => get_user_meta($user_id, 'billing_first_name', true) ?: $user->first_name,
                'lastName' => get_user_meta($user_id, 'billing_last_name', true) ?: $user->last_name,
                'address' => get_user_meta($user_id, 'billing_address_1', true) ?: '',
                'city' => get_user_meta($user_id, 'billing_city', true) ?: '',
                'state' => get_user_meta($user_id, 'billing_state', true) ?: '',
                'zip' => get_user_meta($user_id, 'billing_postcode', true) ?: '',
                'country' => get_user_meta($user_id, 'billing_country', true) ?: ''
            ];
            $address_2 = get_user_meta($user_id, 'billing_address_2', true);
            if (!empty($address_2)) {
                $billing_address['address'] .= ' ' . $address_2;
            }
            // customerAddressType puts phoneNumber after country.
            $billing_phone = get_user_meta($user_id, 'billing_phone', true);
            if (!empty($billing_phone)) {
                $billing_address['phoneNumber'] = $billing_phone;
            }
            $billing_address = self::limit_address_fields($billing_address);
            if ($is_new_profile) {
                $request = [
                    'root_element' => 'createCustomerProfileRequest',
                    'merchantAuthentication' => self::get_auth(),
                    'refId' => 'wc-' . $user_id . '-' . time(),
                    'profile' => [
                        'merchantCustomerId' => self::limit_field('merchantCustomerId', (string) $user_id),
                        'email' => self::limit_field('email', $user->user_email),
                        'paymentProfiles' => [
                            [
                                'customerType' => 'individual',
                                'billTo' => array_filter($billing_address), // Remove empty values
                                'payment' => [
                                    'opaqueData' => [
                                        'dataDescriptor' => $token_data['dataDescriptor'],
                                        'dataValue' => $token_data['dataValue'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'validationMode' => self::$environment === 'live' ? 'liveMode' : 'testMode',
                ];
                $response = self::send_request($endpoint, $request);
                if (is_wp_error($response)) {
                    throw new Exception($response->get_error_message());
                }
                if (isset($response['messages']['resultCode']) && $response['messages']['resultCode'] === 'Error') {
                    if (isset($response['messages']['message']['code']) && $response['messages']['message']['code'] === 'E00039') {
                        preg_match('/\d+/', $response['messages']['message']['text'], $matches);
                        if (!empty($matches[0])) {
                            $customer_profile_id = $matches[0];
                            update_user_meta($user_id, self::$customer_profile_id, $customer_profile_id);
                            $is_new_profile = false;
                            self::log(__METHOD__, 'Found existing customer profile', ['profile_id' => $customer_profile_id]);
                        } else {
                            throw new Exception(__('Customer profile already exists but could not retrieve profile ID.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                        }
                    } else {
                        $error = $response['messages']['message']['text'] ?? __('Failed to create customer profile.', 'payment-gateway-for-authorize-net-for-woocommerce');
                        throw new Exception($error);
                    }
                } elseif (isset($response['customerProfileId'])) {
                    $customer_profile_id = $response['customerProfileId'];
                    update_user_meta($user_id, self::$customer_profile_id, $customer_profile_id);
                    self::log(__METHOD__, 'Successfully created new customer profile', [
                        'profile_id' => $customer_profile_id
                    ]);
                } else {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
                    throw new Exception(__('Failed to create customer profile - missing profile ID in response.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                }
            }
            if (!$is_new_profile) {
                $request = [
                    'root_element' => 'createCustomerPaymentProfileRequest',
                    'merchantAuthentication' => self::get_auth(),
                    'refId' => 'wc-' . $user_id . '-' . time(),
                    'customerProfileId' => $customer_profile_id,
                    'paymentProfile' => [
                        'customerType' => 'individual',
                        'billTo' => array_filter($billing_address), // Remove empty values
                        'payment' => [
                            'opaqueData' => [
                                'dataDescriptor' => $token_data['dataDescriptor'],
                                'dataValue' => $token_data['dataValue'],
                            ],
                        ],
                    ],
                    'validationMode' => self::$environment === 'live' ? 'liveMode' : 'testMode',
                ];
                $response = self::send_request($endpoint, $request);
                if (is_wp_error($response)) {
                    throw new Exception($response->get_error_message());
                }
                if (!isset($response['customerPaymentProfileId'])) {
                    $error = $response['messages']['message']['text'] ?? __('Failed to create payment profile.', 'payment-gateway-for-authorize-net-for-woocommerce');
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
                    throw new Exception($error);
                }
            }
            $payment_profile_id = $is_new_profile ? $response['customerPaymentProfileIdList']['numericString'] ?? '' : $response['customerPaymentProfileId'];
            if (empty($payment_profile_id)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
                throw new Exception(__('Failed to retrieve payment profile ID.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            self::log(__METHOD__, 'Creating WC payment token', ['payment_profile_id' => $payment_profile_id, 'customer_profile_id' => $customer_profile_id]);
            return self::create_wc_payment_token($user_id, $payment_profile_id, $customer_profile_id, $card_details);
        } catch (Exception $e) {
            self::log(__METHOD__, 'Error creating customer profile from token', ['user_id' => $user_id, 'exception' => get_class($e), 'message' => $e->getMessage(), 'stack_trace' => $e->getTraceAsString()]);
            return new WP_Error('api_error', $e->getMessage());
        }
    }

    protected static function create_wc_payment_token($user_id, $payment_profile_id, $customer_profile_id, $card_details) {
        $token = new WC_Payment_Token_CC();
        $token->set_token($payment_profile_id);
        $token->set_gateway_id('easyauthnet_authorizenet');
        $token->set_user_id($user_id);
        if (!empty($card_details)) {
            $token->set_last4($card_details['last4'] ?? '');
            $token->set_expiry_month($card_details['expiry_month'] ?? '');
            $token->set_expiry_year($card_details['expiry_year'] ?? '');
            $token->set_card_type(strtolower($card_details['type'] ?? ''));
        }
        $tokens = WC_Payment_Tokens::get_customer_tokens($user_id, 'easyauthnet_authorizenet');
        $token->set_default(empty($tokens));
        $token->add_meta_data('customer_profile_id', $customer_profile_id, true);
        $token->add_meta_data('payment_profile_id', $payment_profile_id, true);
        if (!$token->save()) {
            // translators: Exception message shown when saving the payment token fails.
            throw new Exception(esc_html__('Failed to save payment token.', 'payment-gateway-for-authorize-net-for-woocommerce'));
        }
        self::log(__METHOD__, 'Successfully created WC payment token', ['token_id' => $token->get_id(), 'user_id' => $user_id, 'is_default' => $token->is_default(), 'card_type' => $token->get_card_type(), 'last4' => $token->get_last4()]);
        return $token;
    }

    public static function capture_authorized_transaction($order, $transaction_id) {
        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Capturing authorized transaction', ['order_id' => $order->get_id(), 'transaction_id' => $transaction_id, 'amount' => $order->get_total()]);
        $request = [
            'root_element' => 'createTransactionRequest',
            'merchantAuthentication' => [
                'name' => self::$api_login_id,
                'transactionKey' => self::$transaction_key,
            ],
            'refId' => $order->get_id(),
            'transactionRequest' => [
                'transactionType' => 'priorAuthCaptureTransaction',
                'amount' => wc_format_decimal($order->get_total(), 2),
                'solution' => array('id' => self::$solution_id),
                'refTransId' => $transaction_id,
            ],
        ];
        $response = self::send_request($endpoint, $request);
        if (empty($response['transactionResponse']['responseCode']) || $response['transactionResponse']['responseCode'] !== '1') {
            $error = $response['transactionResponse']['errors'][0]['errorText'] ?? __('Capture failed.', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, 'Capture failed', ['response_code' => $response['transactionResponse']['responseCode'] ?? 'none', 'error' => $error]);
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is sanitized and escaped at output time.
            throw new Exception($error);
        }
        self::log(__METHOD__, 'Successfully captured transaction', ['transaction_id' => $response['transactionResponse']['transId'] ?? $transaction_id, 'auth_code' => $response['transactionResponse']['authCode'] ?? '']);
        return [
            'transaction_id' => $response['transactionResponse']['transId'] ?? $transaction_id,
            'auth_code' => $response['transactionResponse']['authCode'] ?? '',
        ];
    }

    public static function complete_payment($order, $transaction_id, $args = []) {
        // A transaction held for review by the Advanced Fraud Detection Suite is
        // already on hold with its own order note (see handle_held_for_review()).
        // Paying the order here would mark it processing/completed even though
        // the funds are not settled and the merchant may still decline it.
        if (!empty($args['held_for_review']) || self::is_order_held_for_review($order)) {
            self::log(__METHOD__, 'Payment held for review - order left on hold', [
                'order_id' => $order->get_id(),
                'transaction_id' => $transaction_id,
                'order_status' => $order->get_status(),
            ]);
            return;
        }
        if (empty($transaction_id)) {
            $order->update_status('failed', __('Payment failed: missing transaction ID', 'payment-gateway-for-authorize-net-for-woocommerce'));
            $order->save();
            self::log(__METHOD__, 'Payment failed - missing transaction ID', ['order_id' => $order->get_id()]);
            return;
        }
        $authorize_only = (self::$transaction_type === 'auth_only');
        self::log(__METHOD__, 'Completing payment', ['order_id' => $order->get_id(), 'transaction_id' => $transaction_id, 'authorize_only' => $authorize_only]);
        if ($authorize_only) {
            // translators: %1$s is the authorized transaction ID.
            $order->update_status('on-hold', sprintf(__('Payment authorized. Transaction ID: %1$s. Capture this payment in WooCommerce when ready.', 'payment-gateway-for-authorize-net-for-woocommerce'), $transaction_id));
            $order->update_meta_data('_easyauthnet_authorize_net_auth_transaction_id', $transaction_id);
            // See charge_transaction(): authorized-only orders still need the
            // gateway reference exposed via WC_Order::get_transaction_id().
            $order->set_transaction_id($transaction_id);
        } else {
            $order->payment_complete($transaction_id);
            // translators: %1$s is the transaction ID.
            $order->add_order_note(sprintf(__('Payment completed. Transaction ID: %1$s', 'payment-gateway-for-authorize-net-for-woocommerce'), $transaction_id));
        }
        $order->update_meta_data('_easyauthnet_authorize_net_transaction_id', $transaction_id);
        $order->update_meta_data('_easyauthnet_authorize_net_transaction_type', $authorize_only ? 'auth_only' : 'auth_capture');
        $order->save();
        self::log(__METHOD__, 'Payment completed successfully', ['order_id' => $order->get_id(), 'status' => $order->get_status(), 'transaction_id' => $transaction_id]);
    }

    /**
     * Full list of Authorize.Net event types this plugin handles.
     * Any change here is automatically applied to existing webhook registrations
     * via update_webhook_event_types_if_needed().
     */
    protected static function get_required_webhook_event_types(): array {
        return array_merge(self::get_core_webhook_event_types(), self::get_fraud_webhook_event_types());
    }

    /**
     * Event types the plugin has always subscribed to. A store must end up with
     * these whatever else happens.
     */
    protected static function get_core_webhook_event_types(): array {
        return [
            'net.authorize.payment.authcapture.created',
            'net.authorize.payment.authorization.created',
            'net.authorize.payment.priorAuthCapture.created',
            'net.authorize.payment.void.created',
            'net.authorize.payment.refund.created',
            'net.authorize.customer.deleted',
            'net.authorize.customer.paymentProfile.deleted',
        ];
    }

    /**
     * Advanced Fraud Detection Suite events, kept separate because they are the
     * only ones an account might not be entitled to.
     *
     * Authorize.Net does not send authcapture.created for a transaction it
     * holds, so without these an order held for review never leaves 'on hold'
     * on its own - but a store that cannot subscribe to them must still get a
     * working webhook for captures, voids and refunds. See register_webhook().
     */
    protected static function get_fraud_webhook_event_types(): array {
        return [
            'net.authorize.payment.fraud.held',
            'net.authorize.payment.fraud.approved',
            'net.authorize.payment.fraud.declined',
        ];
    }

    /**
     * Bring an already-registered webhook's event list up to date.
     *
     * Unlike register_webhook() this never creates one. A plugin update must
     * not be able to add a second registration for a store whose local webhook
     * option was lost - that would double every notification the store
     * receives. Creating a webhook stays where it has always been: saving the
     * gateway settings.
     */
    public static function sync_webhook_event_types(): void {
        self::init_settings();

        if (!self::$api_login_id || !self::$transaction_key) {
            self::log(__METHOD__, 'Webhook sync skipped: missing credentials');
            return;
        }

        $is_sandbox = (self::$environment === 'sandbox');
        $option_key = $is_sandbox ? 'easyauthnet_anet_webhook_id_sandbox' : 'easyauthnet_anet_webhook_id_live';
        $webhook_id = get_option($option_key);

        if (!$webhook_id) {
            self::log(__METHOD__, 'Webhook sync skipped: nothing registered yet', ['option_key' => $option_key]);
            return;
        }

        self::update_webhook_event_types_if_needed((string) $webhook_id, $is_sandbox);
    }

    public static function register_webhook() {
        self::init_settings();
        self::log(__METHOD__, 'Starting webhook registration via REST API...');
        $api_login_id = self::$api_login_id;
        $transaction_key = self::$transaction_key;
        $environment = self::$environment;
        $is_sandbox = ($environment === 'sandbox');
        self::log(__METHOD__, 'Parsed credentials/environment', ['api_login_id_present' => !empty($api_login_id), 'transaction_key_present' => !empty($transaction_key), 'environment' => $environment, 'is_sandbox' => $is_sandbox,]);
        if (!$api_login_id || !$transaction_key) {
            self::log(__METHOD__, 'Webhook registration skipped: Missing credentials');
            return;
        }
        $option_key = $is_sandbox ? 'easyauthnet_anet_webhook_id_sandbox' : 'easyauthnet_anet_webhook_id_live';
        $existing_webhook_id = get_option($option_key);
        self::log(__METHOD__, 'Checking existing webhook', ['option_key' => $option_key, 'existing_webhook_id' => $existing_webhook_id]);
        if ($existing_webhook_id) {
            // Webhook already registered — ensure event types are up to date.
            self::update_webhook_event_types_if_needed($existing_webhook_id, $is_sandbox);
            return;
        }
        $webhook_url = home_url('/wp-json/easyauthnet-authorizenet/v1/webhook');
        $endpoint = $is_sandbox ? 'https://apitest.authorize.net/rest/v1/webhooks' : 'https://api.authorize.net/rest/v1/webhooks';
        $auth_header = 'Basic ' . base64_encode("{$api_login_id}:{$transaction_key}");

        $webhook_id = self::create_webhook($endpoint, $auth_header, $webhook_url, self::get_required_webhook_event_types());

        if (!$webhook_id) {
            // The fraud events are the only ones an account might not be
            // entitled to, and Authorize.Net rejects a subscription as a whole.
            // Losing captures, voids and refunds because fraud review is
            // unavailable would be a far worse trade, so the store gets the
            // list it has always had instead.
            self::log(__METHOD__, 'Retrying webhook registration without the fraud events');
            $webhook_id = self::create_webhook($endpoint, $auth_header, $webhook_url, self::get_core_webhook_event_types());
        }

        if ($webhook_id) {
            update_option($option_key, $webhook_id);
            self::log(__METHOD__, 'Webhook registered successfully', ['webhook_id' => $webhook_id, 'saved_to_option' => $option_key]);
        }
    }

    /**
     * Create a webhook subscription.
     *
     * @return string Webhook ID, or '' when Authorize.Net did not create one.
     */
    protected static function create_webhook($endpoint, $auth_header, $webhook_url, array $event_types): string {
        $body = [
            'url'        => $webhook_url,
            'eventTypes' => $event_types,
            'status'     => 'active',
        ];
        self::log(__METHOD__, 'Prepared REST request', ['endpoint' => $endpoint, 'webhook_url' => $webhook_url, 'event_types' => $event_types]);
        try {
            $response = wp_remote_post($endpoint, [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $auth_header,
                    'User-Agent' => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
                ],
                'body' => wp_json_encode($body),
                'timeout' => 20,
            ]);
            if (is_wp_error($response)) {
                throw new Exception($response->get_error_message());
            }
            $raw = wp_remote_retrieve_body($response);
            $parsed = json_decode($raw, true);
            self::log(__METHOD__, 'Received REST response', ['body' => $parsed]);
            if (!empty($parsed['webhookId'])) {
                return (string) $parsed['webhookId'];
            }
            $error = $parsed['error']['message'] ?? __('Unknown error during webhook registration.', 'payment-gateway-for-authorize-net-for-woocommerce');
            throw new Exception($error);
        } catch (Exception $e) {
            self::log(__METHOD__, 'Webhook registration failed', ['message' => $e->getMessage(), 'event_types' => $event_types]);
            return '';
        }
    }

    /**
     * Update an existing Authorize.Net webhook subscription if its event-type
     * list differs from get_required_webhook_event_types(). This ensures that
     * sites which registered the webhook with an older version of the plugin
     * automatically receive any newly required events on the next settings save.
     */
    protected static function update_webhook_event_types_if_needed(string $webhook_id, bool $is_sandbox): void {
        $api_login_id  = self::$api_login_id;
        $transaction_key = self::$transaction_key;
        $base_endpoint = $is_sandbox ? 'https://apitest.authorize.net/rest/v1/webhooks' : 'https://api.authorize.net/rest/v1/webhooks';
        $auth_header   = 'Basic ' . base64_encode("{$api_login_id}:{$transaction_key}");

        // Fetch the current webhook definition.
        try {
            $get_response = wp_remote_get("{$base_endpoint}/{$webhook_id}", [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $auth_header,
                    'User-Agent' => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
                ],
                'timeout' => 15,
            ]);

            if (is_wp_error($get_response)) {
                throw new Exception($get_response->get_error_message());
            }

            $get_http_code = (int) wp_remote_retrieve_response_code($get_response);
            $current = json_decode(wp_remote_retrieve_body($get_response), true);

            // If the webhook no longer exists on Authorize.Net's side (404 or missing webhookId),
            // clear the stored option so register_webhook() creates a fresh one next time.
            if ($get_http_code !== 200 || empty($current['webhookId'])) {
                $option_key = $is_sandbox ? 'easyauthnet_anet_webhook_id_sandbox' : 'easyauthnet_anet_webhook_id_live';
                delete_option($option_key);
                self::log(__METHOD__, 'Stored webhook no longer exists in Authorize.Net — cleared option for re-registration', [
                    'webhook_id'  => $webhook_id,
                    'http_status' => $get_http_code,
                    'option_key'  => $option_key,
                ]);
                return;
            }

            $current_types = isset($current['eventTypes']) && is_array($current['eventTypes'])
                ? $current['eventTypes']
                : [];

            $required_types = self::get_required_webhook_event_types();

            $missing = array_diff($required_types, $current_types);

            if (empty($missing)) {
                self::log(__METHOD__, 'Webhook event types are already up to date', ['webhook_id' => $webhook_id]);
                return;
            }

            // Add to the subscription rather than replace it. Authorize.Net's
            // API takes the full list on update, so sending only the plugin's
            // own events would silently drop any a store has added to this
            // webhook for its own integrations - they arrive at the same
            // endpoint and fire easyauthnet_authorizenet_webhook_{eventType}.
            $updated_types = array_values(array_unique(array_merge($current_types, $required_types)));

            self::log(__METHOD__, 'Updating webhook with missing event types', [
                'webhook_id'    => $webhook_id,
                'missing_types' => array_values($missing),
                'kept_types'    => array_values(array_diff($current_types, $required_types)),
            ]);

            // PATCH the existing webhook with the full list.
            $patch_response = wp_remote_request("{$base_endpoint}/{$webhook_id}", [
                'method'  => 'PUT',
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $auth_header,
                    'User-Agent' => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
                ],
                'body'    => wp_json_encode([
                    'url'        => isset($current['url']) ? $current['url'] : home_url('/wp-json/easyauthnet-authorizenet/v1/webhook'),
                    'eventTypes' => $updated_types,
                    'status'     => 'active',
                ]),
                'timeout' => 20,
            ]);

            if (is_wp_error($patch_response)) {
                throw new Exception($patch_response->get_error_message());
            }

            $http_code = wp_remote_retrieve_response_code($patch_response);
            self::log(__METHOD__, 'Webhook update response', [
                'webhook_id'  => $webhook_id,
                'http_status' => $http_code,
            ]);
        } catch (Exception $e) {
            self::log(__METHOD__, 'Failed to update webhook event types', [
                'webhook_id' => $webhook_id,
                'message'    => $e->getMessage(),
            ]);
        }
    }

    protected static function get_valid_line_items($order) {
        $line_items = [];
        $items = $order->get_items();
        if (empty($items)) {
            return $line_items;
        }
        $item_count = 0;
        foreach ($items as $item_id => $item) {
            if (!$item instanceof WC_Order_Item_Product || $item->get_quantity() <= 0) {
                continue;
            }
            $product = $item->get_product();
            $item_count++;
            $line_items[] = [
                'itemId' => self::limit_field('itemId', $item_id),
                'name' => self::limit_field('name', $item->get_name()),
                'description' => self::limit_field('description', $product ? $product->get_description() : ''),
                'quantity' => $item->get_quantity(),
                'unitPrice' => $order->get_item_subtotal($item, false, true),
            ];
            if ($item_count >= 30) {
                break;
            }
        }
        return ['lineItem' => $line_items];
    }

    public static function validate_customer_profile($customer_profile_id) {
        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Validating customer profile', ['profile_id' => $customer_profile_id]);
        try {
            $request = [
                'root_element' => 'getCustomerProfileRequest',
                'merchantAuthentication' => [
                    'name' => self::$api_login_id,
                    'transactionKey' => self::$transaction_key,
                ],
                'customerProfileId' => $customer_profile_id,
            ];
            $response = self::send_request($endpoint, $request);
            if (isset($response['messages']['resultCode']) && $response['messages']['resultCode'] === 'Ok') {
                self::log(__METHOD__, 'Customer profile validated successfully', ['profile_id' => $customer_profile_id]);
                return true;
            }
            $error = $response['messages']['message']['text'] ?? __('Customer profile validation failed', 'payment-gateway-for-authorize-net-for-woocommerce');
            self::log(__METHOD__, 'Customer profile validation failed', ['error' => $error, 'profile_id' => $customer_profile_id]);
            return false;
        } catch (Exception $e) {
            self::log(__METHOD__, 'Exception during profile validation', ['exception' => get_class($e), 'message' => $e->getMessage(), 'profile_id' => $customer_profile_id]);
            return false;
        }
    }

    public static function delete_customer_profile_from_cim($customer_profile_id) {
        self::init_settings();

        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Deleting customer profile from CIM', [
            'customer_profile_id' => $customer_profile_id,
        ]);

        try {
            $request = [
                'root_element' => 'deleteCustomerProfileRequest',
                'merchantAuthentication' => [
                    'name' => self::$api_login_id,
                    'transactionKey' => self::$transaction_key,
                ],
                'customerProfileId' => $customer_profile_id,
            ];

            $response = self::send_request($endpoint, $request);
            $result_code = $response['messages']['resultCode'] ?? '';
            $message_code = $response['messages']['message']['code'] ?? '';
            $message_text = $response['messages']['message']['text'] ?? '';

            // E00040 = record not found — treat as success (already deleted on their side).
            if ($result_code === 'Ok' || $message_code === 'E00040') {
                self::log(__METHOD__, 'Customer profile delete treated as success', [
                    'customer_profile_id' => $customer_profile_id,
                    'message_code' => $message_code ?: 'I00001',
                    'message_text' => $message_text,
                ]);
                return true;
            }

            self::log(__METHOD__, 'Customer profile delete failed', [
                'customer_profile_id' => $customer_profile_id,
                'result_code' => $result_code ?: 'none',
                'message_code' => $message_code ?: 'none',
                'message_text' => $message_text ?: __('Unknown error.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ]);

            return new WP_Error(
                'easyauthnet_delete_customer_profile_failed',
                $message_text ?: __('Failed to delete customer profile from Authorize.Net CIM.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                [
                    'customer_profile_id' => $customer_profile_id,
                    'response' => $response,
                ]
            );
        } catch (Exception $e) {
            self::log(__METHOD__, 'Exception deleting customer profile', [
                'customer_profile_id' => $customer_profile_id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return new WP_Error('easyauthnet_delete_customer_profile_exception', $e->getMessage());
        }
    }

    public static function delete_customer_payment_profile_from_cim($customer_profile_id, $payment_profile_id) {
        self::init_settings();

        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Deleting customer payment profile from CIM', [
            'customer_profile_id' => $customer_profile_id,
            'payment_profile_id' => $payment_profile_id,
        ]);

        try {
            $request = [
                'root_element' => 'deleteCustomerPaymentProfileRequest',
                'merchantAuthentication' => [
                    'name' => self::$api_login_id,
                    'transactionKey' => self::$transaction_key,
                ],
                'customerProfileId' => $customer_profile_id,
                'customerPaymentProfileId' => $payment_profile_id,
            ];

            $response = self::send_request($endpoint, $request);
            $result_code = $response['messages']['resultCode'] ?? '';
            $message_code = $response['messages']['message']['code'] ?? '';
            $message_text = $response['messages']['message']['text'] ?? '';

            if ($result_code === 'Ok' || $message_code === 'E00040') {
                self::log(__METHOD__, 'Customer payment profile delete treated as success', [
                    'customer_profile_id' => $customer_profile_id,
                    'payment_profile_id' => $payment_profile_id,
                    'message_code' => $message_code ?: 'I00001',
                    'message_text' => $message_text,
                ]);
                return true;
            }

            self::log(__METHOD__, 'Customer payment profile delete failed', [
                'customer_profile_id' => $customer_profile_id,
                'payment_profile_id' => $payment_profile_id,
                'result_code' => $result_code ?: 'none',
                'message_code' => $message_code ?: 'none',
                'message_text' => $message_text ?: __('Unknown error.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ]);

            return new WP_Error(
                'easyauthnet_delete_payment_profile_failed',
                $message_text ?: __('Failed to delete payment profile from Authorize.Net CIM.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                [
                    'customer_profile_id' => $customer_profile_id,
                    'payment_profile_id' => $payment_profile_id,
                    'response' => $response,
                ]
            );
        } catch (Exception $e) {
            self::log(__METHOD__, 'Exception deleting customer payment profile', [
                'customer_profile_id' => $customer_profile_id,
                'payment_profile_id' => $payment_profile_id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return new WP_Error('easyauthnet_delete_payment_profile_exception', $e->getMessage());
        }
    }

    public static function validate_customer_payment_profile($customer_profile_id, $payment_profile_id) {
        self::init_settings();

        $endpoint = self::get_api_endpoint();
        self::log(__METHOD__, 'Validating customer payment profile', [
            'customer_profile_id' => $customer_profile_id,
            'payment_profile_id' => $payment_profile_id,
        ]);

        try {
            $request = [
                'root_element' => 'getCustomerPaymentProfileRequest',
                'merchantAuthentication' => [
                    'name' => self::$api_login_id,
                    'transactionKey' => self::$transaction_key,
                ],
                'customerProfileId' => $customer_profile_id,
                'customerPaymentProfileId' => $payment_profile_id,
            ];

            $response = self::send_request($endpoint, $request);
            $result_code = $response['messages']['resultCode'] ?? '';
            $message_code = $response['messages']['message']['code'] ?? '';

            if ($result_code === 'Ok') {
                self::log(__METHOD__, 'Customer payment profile exists', [
                    'customer_profile_id' => $customer_profile_id,
                    'payment_profile_id' => $payment_profile_id,
                ]);
                return true;
            }

            if ($message_code === 'E00040') {
                self::log(__METHOD__, 'Customer payment profile not found', [
                    'customer_profile_id' => $customer_profile_id,
                    'payment_profile_id' => $payment_profile_id,
                ]);
                return false;
            }

            self::log(__METHOD__, 'Customer payment profile validation failed open after API response', [
                'customer_profile_id' => $customer_profile_id,
                'payment_profile_id' => $payment_profile_id,
                'result_code' => $result_code ?: 'none',
                'message_code' => $message_code ?: 'none',
                'message_text' => $response['messages']['message']['text'] ?? '',
            ]);

            return true;
        } catch (Exception $e) {
            self::log(__METHOD__, 'Exception validating customer payment profile - failing open', [
                'customer_profile_id' => $customer_profile_id,
                'payment_profile_id' => $payment_profile_id,
                'exception' => get_class($e),
                'message' => $e->getMessage(),
            ]);

            return true;
        }
    }

    public static function prime_runtime_credentials($environment, $api_login_id, $transaction_key) {
        self::$environment = $environment;
        self::$api_login_id = $api_login_id;
        self::$transaction_key = $transaction_key;
    }

    protected static function determine_profile_environment($profile_id, $user_id) {
        if (method_exists(__CLASS__, 'log')) {
            self::log(__METHOD__, 'Determining profile environment', [
                'profile_id' => $profile_id,
                'user_id' => $user_id,
            ]);
        }
        $original_environment = self::$environment ?? 'sandbox';
        $original_api_login_id = self::$api_login_id ?? '';
        $original_transaction_key = self::$transaction_key ?? '';
        $settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $live_api_login_id = $settings['live_api_login_id'] ?? '';
        $live_transaction_key = $settings['live_transaction_key'] ?? '';
        $sandbox_api_login_id = $settings['sandbox_api_login_id'] ?? '';
        $sandbox_transaction_key = $settings['sandbox_transaction_key'] ?? '';
        if ($live_api_login_id && $live_transaction_key) {
            self::$environment = 'live';
            self::$api_login_id = $live_api_login_id;
            self::$transaction_key = $live_transaction_key;
            if (self::validate_customer_profile($profile_id)) {
                if (method_exists(__CLASS__, 'log')) {
                    self::log(__METHOD__, 'Profile validated in live environment', [
                        'profile_id' => $profile_id,
                        'user_id' => $user_id,
                    ]);
                }
                self::$environment = $original_environment;
                self::$api_login_id = $original_api_login_id;
                self::$transaction_key = $original_transaction_key;
                return 'live';
            }
        }
        if ($sandbox_api_login_id && $sandbox_transaction_key) {
            self::$environment = 'sandbox';
            self::$api_login_id = $sandbox_api_login_id;
            self::$transaction_key = $sandbox_transaction_key;
            if (self::validate_customer_profile($profile_id)) {
                if (method_exists(__CLASS__, 'log')) {
                    self::log(__METHOD__, 'Profile validated in sandbox environment', [
                        'profile_id' => $profile_id,
                        'user_id' => $user_id,
                    ]);
                }
                self::$environment = $original_environment;
                self::$api_login_id = $original_api_login_id;
                self::$transaction_key = $original_transaction_key;
                return 'sandbox';
            }
        }

        self::$environment = $original_environment;
        self::$api_login_id = $original_api_login_id;
        self::$transaction_key = $original_transaction_key;
        if (method_exists(__CLASS__, 'log')) {
            self::log(__METHOD__, 'Could not validate profile in either environment', [
                'profile_id' => $profile_id,
                'user_id' => $user_id,
            ]);
        }
        return false;
    }

    public static function migrate_customer_profile_ids() {
        if (method_exists(__CLASS__, 'init_settings')) {
            self::init_settings();
        }
        $old_meta_key = '_easyauthnet_authorizenet_customer_profile_id';
        $new_meta_key_live = EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_live';
        $new_meta_key_sandbox = EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_sandbox';
        if (method_exists(__CLASS__, 'log')) {
            self::log(__METHOD__, 'Starting customer profile ID migration', [
                'old_key' => $old_meta_key,
                'new_live_key' => $new_meta_key_live,
                'new_sandbox_key' => $new_meta_key_sandbox,
                'current_environment' => self::$environment ?? 'live',
            ]);
        }
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Required for bulk usermeta migration; not run on frontend.
        $users_with_old_key = $wpdb->get_results(
                $wpdb->prepare(
                        "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s",
                        $old_meta_key
                )
        );
        if (method_exists(__CLASS__, 'log')) {
            self::log(__METHOD__, 'Found users with old meta key', ['count' => count($users_with_old_key)]);
        }
        $migrated_count = 0;
        $failed_count = 0;
        foreach ($users_with_old_key as $user_meta) {
            $user_id = (int) $user_meta->user_id;
            $profile_id = trim((string) $user_meta->meta_value);
            if ($profile_id === '') {
                continue;
            }
            if (method_exists(__CLASS__, 'log')) {
                self::log(__METHOD__, 'Processing user migration', [
                    'user_id' => $user_id,
                    'profile_id' => $profile_id,
                ]);
            }
            $environment = self::determine_profile_environment($profile_id, $user_id);
            if ($environment === 'live') {
                update_user_meta($user_id, $new_meta_key_live, $profile_id);
                delete_user_meta($user_id, $old_meta_key);
                $migrated_count++;
                if (method_exists(__CLASS__, 'log')) {
                    self::log(__METHOD__, 'Migrated to live environment', [
                        'user_id' => $user_id,
                        'profile_id' => $profile_id,
                    ]);
                }
            } elseif ($environment === 'sandbox') {
                update_user_meta($user_id, $new_meta_key_sandbox, $profile_id);
                delete_user_meta($user_id, $old_meta_key);
                $migrated_count++;
                if (method_exists(__CLASS__, 'log')) {
                    self::log(__METHOD__, 'Migrated to sandbox environment', [
                        'user_id' => $user_id,
                        'profile_id' => $profile_id,
                    ]);
                }
            } else {
                if (method_exists(__CLASS__, 'log')) {
                    self::log(__METHOD__, 'Failed to determine environment for profile', [
                        'user_id' => $user_id,
                        'profile_id' => $profile_id,
                    ]);
                }
                $failed_count++;
            }
        }
        if (method_exists(__CLASS__, 'log')) {
            self::log(__METHOD__, 'Migration completed', [
                'migrated' => $migrated_count,
                'failed' => $failed_count,
                'total' => count($users_with_old_key),
            ]);
        }
        return [
            'migrated' => $migrated_count,
            'failed' => $failed_count,
            'total' => count($users_with_old_key),
        ];
    }
}

EASYAUTHNET_AuthorizeNet_API_Handler::init();
