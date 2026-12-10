<?php

if (!defined('ABSPATH'))
    exit;

class EASYAUTHNET_AuthorizeNet_Webhook_Handler {

    protected static $debug_mode = 'no';
    protected static $environment = 'sandbox';
    protected static $transaction_type = 'auth_capture';

    protected static function get_echeck_settings(): array {
        $settings = get_option('woocommerce_easyauthnet_authorizenet_echeck_settings', []);
        return is_array($settings) ? $settings : [];
    }

    protected static function get_order_status_slug($maybe_wc_status): string {
        $status = (string) $maybe_wc_status;
        $status = str_replace('wc-', '', $status);
        return $status !== '' ? $status : 'on-hold';
    }

    protected static function force_delete_token_rows(int $token_id): void {
        if ($token_id <= 0) {
            return;
        }

        global $wpdb;

        $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "{$wpdb->prefix}woocommerce_payment_tokenmeta",
            ['payment_token_id' => $token_id],
            ['%d']
        );

        $wpdb->delete( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            "{$wpdb->prefix}woocommerce_payment_tokens",
            ['token_id' => $token_id],
            ['%d']
        );
    }

    public static function handle(WP_REST_Request $request = null) {
        $settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        self::$debug_mode = isset($settings['debug']) ? sanitize_text_field($settings['debug']) : 'no';
        self::$environment = isset($settings['environment']) ? sanitize_text_field($settings['environment']) : 'sandbox';
        self::$transaction_type = isset($settings['transaction_type']) ? sanitize_text_field($settings['transaction_type']) : 'auth_capture';

        $raw_body = file_get_contents('php://input');

        if (empty($raw_body)) {
            return new WP_REST_Response(['status' => 'missing_body'], 400);
        }

        $data = json_decode($raw_body, true);

        if (!is_array($data)) {
            return new WP_REST_Response(['status' => 'invalid_json'], 400);
        }

        self::log(
                'Webhook Raw Data',
                is_array($data) ? array_map(
                                function ($v) {
                                    return is_scalar($v) ? sanitize_text_field(wp_unslash($v)) : $v;
                                },
                                $data
                        ) : []
        );

        $signature_header = isset($_SERVER['HTTP_X_ANET_SIGNATURE']) ? wp_unslash($_SERVER['HTTP_X_ANET_SIGNATURE']) : '';

        if (empty($signature_header)) {
            if (!empty($data['eventType'])) {
                self::record_rejected(__('The request had no X-ANET-Signature header. A proxy or security plugin may be stripping it.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            return new WP_REST_Response(['status' => 'invalid_payload_or_signature'], 400);
        }

        if (!self::verify_signature($raw_body, $signature_header)) {
            self::log('Signature mismatch — webhook rejected', [], 'warning');
            return new WP_REST_Response(['status' => 'unauthorized'], 401);
        }

        if (class_exists('EASYAUTHNET_AuthorizeNet_Webhook_Status')) {
            EASYAUTHNET_AuthorizeNet_Webhook_Status::record_received(
                    isset($data['eventType']) ? sanitize_text_field((string) $data['eventType']) : '',
                    isset($data['notificationId']) ? sanitize_text_field((string) $data['notificationId']) : '',
                    self::$environment
            );
        }

        if (empty($data['eventType']) || empty($data['payload'])) {
            // Authentic but nothing to act on (e.g. a test ping). Acknowledge it
            // so Authorize.Net does not keep retrying.
            return new WP_REST_Response(['status' => 'ignored'], 200);
        }

        $event_type = sanitize_text_field($data['eventType']);
        $payload = is_array($data['payload']) ? $data['payload'] : [];

        self::log("Webhook received: {$event_type}", $payload);

        switch ($event_type) {
            case 'net.authorize.payment.authcapture.created':
            case 'net.authorize.payment.priorAuthCapture.created':
                self::handle_capture($payload);
                break;
            case 'net.authorize.payment.void.created':
                self::handle_void($payload);
                break;
            case 'net.authorize.payment.refund.created':
                self::handle_refund($payload);
                break;
            case 'net.authorize.payment.fraud.held':
                self::handle_fraud_held($payload);
                break;
            case 'net.authorize.payment.fraud.approved':
                self::handle_fraud_approved($payload);
                break;
            case 'net.authorize.payment.fraud.declined':
                self::handle_fraud_declined($payload);
                break;
            case 'net.authorize.customer.deleted':
                self::handle_customer_deleted($payload);
                break;
            case 'net.authorize.customer.paymentProfile.deleted':
                self::handle_payment_profile_deleted($payload);
                break;
            default:
                do_action('easyauthnet_authorizenet_webhook_' . $event_type, $payload);
                break;
        }

        return new WP_REST_Response(['status' => 'ok'], 200);
    }

    protected static function verify_signature($rawPayload, $receivedSignature) {
        $settings = get_option('woocommerce_easyauthnet_authorizenet_settings', []);
        $signatureKey = self::$environment === 'live' ? sanitize_text_field($settings['live_signature_key'] ?? '') : sanitize_text_field($settings['sandbox_signature_key'] ?? '');

        if (empty($signatureKey)) {
            self::log("Missing signature key for environment: " . self::$environment, [], 'warning');
            self::record_rejected(__('No Signature Key is saved for the current environment.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            http_response_code(401);
            return false;
        }

        $calculatedHash = strtoupper(hash_hmac('sha512', $rawPayload, $signatureKey));
        $expectedSignature = "sha512={$calculatedHash}";

        self::log("Expected Signature: {$expectedSignature}", [], 'debug');
        self::log("Received Signature: {$receivedSignature}", [], 'debug');

        if (hash_equals($expectedSignature, $receivedSignature)) {
            self::log("✅ Webhook signature verified successfully.");
            http_response_code(200);
            return true;
        }

        self::log("❌ Webhook signature mismatch.", [], 'warning');
        self::record_rejected(__('The signature did not match. The Signature Key saved here is not the current one in your Authorize.Net account (generating a new key replaces the old one).', 'payment-gateway-for-authorize-net-for-woocommerce'));
        http_response_code(401);
        return false;
    }

    protected static function handle_capture($payload) {
        $transaction_id = sanitize_text_field($payload['id'] ?? '');
        $capture_amount = floatval($payload['authAmount'] ?? 0);
        $order = self::resolve_order($payload, $transaction_id);

        if (!$order) {
            self::log('Capture webhook: no order on this store records the transaction; nothing changed', ['transaction_id' => $transaction_id], 'warning');
            return;
        }

        $order_id = $order->get_id();

        $current_status = $order->get_status();
        $order_total = $order->get_total();

        $is_echeck = $order->get_payment_method() === 'easyauthnet_authorizenet_echeck';
        $echeck_settings = $is_echeck ? self::get_echeck_settings() : [];
        $echeck_webhook_status = $is_echeck ? self::get_order_status_slug($echeck_settings['echeck_webhook_success_status'] ?? 'on-hold') : '';

        if ($capture_amount <= 0) {
            $capture_amount = $order_total;
            self::log("Amount not found in capture webhook, using order total", [
                'order_total' => $order_total,
                'used_amount' => $capture_amount
                    ], 'warning');
        }

        if (in_array($current_status, ['pending', 'on-hold', 'processing'], true)) {
            if (abs($capture_amount - $order_total) < 0.01) {
                if ($is_echeck) {
                    // eCheck keeps the merchant-configured status (settlement
                    // rules differ from cards), but the settled transaction
                    // reference still belongs on the order so accounting
                    // integrations can match it.
                    $order->set_transaction_id($transaction_id);
                    $order->save();
                    $order->update_status($echeck_webhook_status);
                } else {
                    $order->payment_complete($transaction_id);
                }
                $note = sprintf(
                        /* translators: 1: transaction ID, 2: captured amount */
                        __('Payment captured by Authorize.Net. Transaction ID: %1$s. Amount: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        esc_html($transaction_id),
                        wp_kses_post(wc_price($capture_amount))
                );

                self::log("Order #{$order_id} fully captured from webhook", [
                    'transaction_id' => $transaction_id,
                    'amount' => $capture_amount
                ]);
            } else {
                $order->update_status('on-hold');
                $note = sprintf(
                        /* translators: 1: transaction ID, 2: captured amount */
                        __('Partial payment captured by Authorize.Net. Transaction ID: %1$s. Amount: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        esc_html($transaction_id),
                        wp_kses_post(wc_price($capture_amount))
                );

                self::log("Order #{$order_id} partially captured from webhook", [
                    'transaction_id' => $transaction_id,
                    'captured_amount' => $capture_amount,
                    'order_total' => $order_total
                ]);
            }

            $order->add_order_note($note);
        } else {
            self::log("Capture webhook skipped for order #{$order_id} with status: {$current_status}", [
                'transaction_id' => $transaction_id
            ]);
        }
    }

    protected static function handle_void($payload) {
        $transaction_id = sanitize_text_field($payload['id'] ?? '');
        $void_amount = floatval($payload['authAmount'] ?? 0);
        $order = self::resolve_linked_order($payload, $transaction_id);

        if (!$order) {
            self::log('Void webhook: no order on this store records the voided transaction; nothing changed', ['transaction_id' => $transaction_id], 'warning');
            return;
        }

        $order_id = $order->get_id();

        $current_status = $order->get_status();
        $order_total = $order->get_total();

        if ($void_amount <= 0) {
            self::log("Void webhook missing authAmount; leaving order #{$order_id} status unchanged", [
                'transaction_id' => $transaction_id,
                'current_status' => $current_status,
                    ], 'warning');
            $order->add_order_note(sprintf(
                    /* translators: %s: transaction ID */
                    __('Authorize.Net void webhook received without amount. Transaction ID: %s. Order status left unchanged; please verify in Authorize.Net.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    esc_html($transaction_id)
            ));
            return;
        }

        if (in_array($current_status, ['pending', 'on-hold', 'processing'], true)) {
            if (abs($void_amount - $order_total) < 0.01) {
                $order->update_status('cancelled');
                $note = sprintf(
                        /* translators: 1: transaction ID, 2: voided amount */
                        __('Payment voided by Authorize.Net. Transaction ID: %1$s. Amount: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        esc_html($transaction_id),
                        wp_kses_post(wc_price($void_amount))
                );

                self::log("Order #{$order_id} fully voided from webhook", [
                    'transaction_id' => $transaction_id,
                    'amount' => $void_amount
                ]);
            } else {
                $order->update_status('on-hold');
                $note = sprintf(
                        /* translators: 1: transaction ID, 2: voided amount */
                        __('Partial payment voided by Authorize.Net. Transaction ID: %1$s. Amount: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        esc_html($transaction_id),
                        wp_kses_post(wc_price($void_amount))
                );

                self::log("Order #{$order_id} partially voided from webhook", [
                    'transaction_id' => $transaction_id,
                    'voided_amount' => $void_amount,
                    'order_total' => $order_total
                ]);
            }

            $order->add_order_note($note);
        } else {
            self::log("Void webhook skipped for order #{$order_id} with status: {$current_status}", [
                'transaction_id' => $transaction_id
            ]);
        }
    }

    protected static function handle_refund($payload) {
        $transaction_id = sanitize_text_field($payload['id'] ?? '');
        $refund_amount = floatval($payload['authAmount'] ?? 0);
        $order = self::resolve_linked_order($payload, $transaction_id);

        if (!$order) {
            self::log('Refund webhook: the refund could not be linked to a payment on this store; nothing changed', ['transaction_id' => $transaction_id], 'warning');
            return;
        }

        $order_id = $order->get_id();

        $current_status = $order->get_status();
        $order_total = $order->get_total();
        $remaining_balance = $order_total - $order->get_total_refunded();

        if ($refund_amount <= 0) {
            $refund_amount = $remaining_balance;
            self::log("Amount not found in refund webhook, using remaining balance", [
                'order_total' => $order_total,
                'already_refunded' => $order->get_total_refunded(),
                'remaining_balance' => $remaining_balance,
                'used_amount' => $refund_amount
                    ], 'warning');
        }

        if ($current_status !== 'refunded') {
            if (abs($refund_amount - $remaining_balance) < 0.01) {
                $order->update_status('refunded');
                $note = sprintf(
                        /* translators: 1: transaction ID, 2: refunded amount */
                        __('Order refunded by Authorize.Net. Transaction ID: %1$s. Amount: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        esc_html($transaction_id),
                        wp_kses_post(wc_price($refund_amount))
                );

                self::log("Order #{$order_id} fully refunded from webhook", [
                    'transaction_id' => $transaction_id,
                    'amount' => $refund_amount
                ]);
            } else {
                $note = sprintf(
                        /* translators: 1: transaction ID, 2: refunded amount */
                        __('Partial refund processed by Authorize.Net. Transaction ID: %1$s. Amount: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        esc_html($transaction_id),
                        wp_kses_post(wc_price($refund_amount))
                );

                self::log("Order #{$order_id} partially refunded from webhook", [
                    'transaction_id' => $transaction_id,
                    'refunded_amount' => $refund_amount,
                    'order_total' => $order_total,
                    'remaining_balance' => $remaining_balance
                ]);
            }

            $order->add_order_note($note);
        } else {
            self::log("Refund webhook skipped for order #{$order_id} (already refunded)", [
                'transaction_id' => $transaction_id
            ]);
        }
    }

    /**
     * Gateways whose orders a payment webhook may update.
     */
    const PLUGIN_GATEWAYS = [
        'easyauthnet_authorizenet',
        'easyauthnet_authorizenet_echeck',
        'easyauthnet_authorizenet_googlepay',
        'easyauthnet_authorizenet_applepay',
    ];

    /**
     * Order meta holding an Authorize.Net transaction ID this store created.
     * WC_Order::get_transaction_id() is checked as well.
     */
    const TRANSACTION_META_KEYS = [
        '_easyauthnet_authorize_net_transaction_id',
        '_easyauthnet_authorize_net_auth_transaction_id',
        '_easyauthnet_authorizenet_echeck_transaction_id',
        '_authorizenet_void_id',
    ];

    /**
     * IDs of refunds issued from this store (written by the API handler).
     */
    const REFUND_IDS_META = '_easyauthnet_authorize_net_refund_ids';

    /**
     * Every Authorize.Net transaction ID this store recorded on the order.
     *
     * @param WC_Order $order
     * @param bool     $include_refunds Also the IDs of refunds issued from this store.
     * @return string[]
     */
    protected static function order_transaction_ids($order, $include_refunds = false) {
        $ids = [(string) $order->get_transaction_id()];
        foreach (self::TRANSACTION_META_KEYS as $key) {
            $value = $order->get_meta($key);
            $ids[] = is_scalar($value) ? (string) $value : '';
        }
        if ($include_refunds) {
            $refund_ids = $order->get_meta(self::REFUND_IDS_META);
            if (is_array($refund_ids)) {
                foreach ($refund_ids as $refund_id) {
                    $ids[] = is_scalar($refund_id) ? (string) $refund_id : '';
                }
            }
        }

        return array_values(array_unique(array_filter($ids, 'strlen')));
    }

    /**
     * Whether the order is this plugin's and records the transaction itself.
     *
     * Transaction IDs are unique across the whole merchant account, so this is
     * what tells two stores sharing one account apart. An order ID or invoice
     * number does not: both stores can have an order #12345.
     */
    protected static function order_owns_transaction($order, $transaction_id, $include_refunds = false) {
        return $order
                && (string) $transaction_id !== ''
                && in_array($order->get_payment_method(), self::PLUGIN_GATEWAYS, true)
                && in_array((string) $transaction_id, self::order_transaction_ids($order, $include_refunds), true);
    }

    /**
     * Orders on this store that record the transaction ID.
     *
     * @return WC_Order[] Keyed by order ID.
     */
    protected static function find_orders_by_transaction_id($transaction_id, $include_refunds = false) {
        if ($transaction_id === '' || !function_exists('wc_get_orders')) {
            return [];
        }

        // Portable between the posts table and HPOS: transaction_id is a core
        // query var, the rest are this plugin's own meta.
        $base = ['limit' => 2, 'status' => 'any', 'type' => 'shop_order'];
        $queries = [$base + ['transaction_id' => $transaction_id]];
        foreach (self::TRANSACTION_META_KEYS as $key) {
            $queries[] = $base + [
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    ['key' => $key, 'value' => $transaction_id],
                ],
            ];
        }
        if ($include_refunds) {
            // Stored as a serialized array; the exact match in
            // order_owns_transaction() discards any partial hit.
            $queries[] = $base + [
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    ['key' => self::REFUND_IDS_META, 'value' => '"' . $transaction_id . '"', 'compare' => 'LIKE'],
                ],
            ];
        }

        $found = [];
        // A failed lookup must not turn into a 500 for Authorize.Net to retry:
        // the caller logs the miss and leaves the order alone.
        try {
            foreach ($queries as $query) {
                foreach ((array) wc_get_orders($query) as $order) {
                    if (self::order_owns_transaction($order, $transaction_id, $include_refunds)) {
                        $found[$order->get_id()] = $order;
                    }
                }
            }
        } catch (Throwable $e) {
            self::log('Order lookup by transaction ID failed', [
                'transaction_id' => $transaction_id,
                'error' => $e->getMessage(),
                    ], 'warning');
            return [];
        }

        return $found;
    }

    /**
     * Resolve the order a payment webhook belongs to.
     *
     * An order is matched only on a transaction ID it recorded itself (at
     * checkout, capture, void or refund). merchantReferenceId/invoiceNumber
     * only pick which order to try first: stores that share a merchant account
     * all receive every webhook, signed with the same key, and can have the
     * same order numbers, so a reference alone never proves the transaction
     * is this store's. An order that records no transaction ID, or a
     * transaction recorded on more than one order, is left alone.
     *
     * @param array  $payload
     * @param string $transaction_id
     * @param bool   $include_refunds Also match refund IDs issued from this store.
     * @return WC_Order|false
     */
    protected static function resolve_order($payload, $transaction_id, $include_refunds = false) {
        $transaction_id = (string) $transaction_id;
        if ($transaction_id === '') {
            return false;
        }

        $order_id = absint($payload['merchantReferenceId'] ?? $payload['invoiceNumber'] ?? 0);
        if ($order_id && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
            if (self::order_owns_transaction($order, $transaction_id, $include_refunds)) {
                return $order;
            }
        }

        $orders = self::find_orders_by_transaction_id($transaction_id, $include_refunds);
        if (count($orders) === 1) {
            return reset($orders);
        }
        if (count($orders) > 1) {
            self::log('Webhook transaction is recorded on more than one order; none was updated', [
                'transaction_id' => $transaction_id,
                'order_ids' => array_keys($orders),
                    ], 'warning');
        }

        return false;
    }

    /**
     * Resolve the order a refund or void belongs to.
     *
     * A refund has a transaction ID of its own. When it was issued from this
     * store the order records it. When it was issued in the Merchant
     * Interface it is linked to the original payment through its refTransId,
     * read from Authorize.Net, and that original payment must be recorded on
     * the order.
     *
     * @return WC_Order|false
     */
    protected static function resolve_linked_order($payload, $transaction_id) {
        $order = self::resolve_order($payload, $transaction_id, true);
        if ($order) {
            return $order;
        }

        $original_id = self::get_original_transaction_id((string) $transaction_id);
        if ($original_id === '' || $original_id === (string) $transaction_id) {
            return false;
        }

        self::log('Linked webhook transaction to its original payment', [
            'transaction_id' => $transaction_id,
            'original_transaction_id' => $original_id,
        ]);

        return self::resolve_order($payload, $original_id);
    }

    /**
     * refTransId of a refund or void, from getTransactionDetails.
     *
     * @return string Empty when it cannot be read.
     */
    protected static function get_original_transaction_id($transaction_id) {
        // Authorize.Net transaction IDs are numeric; nothing else is sent on
        // to the API.
        if (!preg_match('/^\d{1,30}$/', $transaction_id)) {
            return '';
        }
        if (!class_exists('EASYAUTHNET_AuthorizeNet_API_Handler') && defined('EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH')) {
            require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-api-handler.php';
        }
        if (!class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
            return '';
        }

        try {
            EASYAUTHNET_AuthorizeNet_API_Handler::init();
            $details = EASYAUTHNET_AuthorizeNet_API_Handler::get_transaction_status($transaction_id);
        } catch (Throwable $e) {
            $details = null;
        }

        $original_id = is_array($details) && isset($details['raw']['refTransId']) && is_scalar($details['raw']['refTransId'])
                ? sanitize_text_field((string) $details['raw']['refTransId'])
                : '';

        if ($original_id === '') {
            self::log('Could not read the original transaction of a refund or void webhook', [
                'transaction_id' => $transaction_id,
                'error' => is_wp_error($details) ? $details->get_error_message() : '',
                    ], 'warning');
        }

        return $original_id;
    }

    /**
     * Advanced Fraud Detection Suite held a transaction for review.
     *
     * The checkout response already puts the order on hold; this webhook covers
     * the cases where no checkout response was processed (ARB renewals, or a
     * request that timed out after Authorize.Net accepted the transaction).
     */
    protected static function handle_fraud_held($payload) {
        $transaction_id = sanitize_text_field($payload['id'] ?? '');
        $order = self::resolve_order($payload, $transaction_id);

        if (!$order) {
            self::log('Fraud held webhook: no matching order', ['transaction_id' => $transaction_id], 'warning');
            return;
        }

        $order->update_meta_data('_easyauthnet_authorize_net_held_for_review', 'yes');
        if ($transaction_id !== '' && !$order->get_transaction_id()) {
            $order->set_transaction_id($transaction_id);
        }
        if ($transaction_id !== '' && !$order->get_meta('_easyauthnet_authorize_net_transaction_id')) {
            $order->update_meta_data('_easyauthnet_authorize_net_transaction_id', $transaction_id);
        }
        $order->save();

        $note = sprintf(
                /* translators: %s: transaction ID */
                __('Authorize.Net held this payment for review (Advanced Fraud Detection Suite). Transaction ID: %s. Approve or decline it in the Authorize.Net Merchant Interface; the order is updated automatically once you do.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                esc_html($transaction_id)
        );

        // Same rule as the checkout path: anything not already settled goes to
        // on-hold, so an order cannot sit in a draft status with a real charge
        // against it.
        if (!$order->has_status(['on-hold', 'processing', 'completed', 'cancelled', 'refunded'])) {
            $order->update_status('on-hold', $note);
        } else {
            $order->add_order_note($note);
        }

        self::log("Order #{$order->get_id()} held for review from webhook", [
            'transaction_id' => $transaction_id,
            'order_status' => $order->get_status(),
        ]);
    }

    /**
     * The merchant approved a held transaction, so it goes to settlement.
     *
     * Authorize.Net does not send authcapture.created for a transaction it held,
     * which is why the order is completed from this event instead.
     */
    protected static function handle_fraud_approved($payload) {
        $transaction_id = sanitize_text_field($payload['id'] ?? '');
        $order = self::resolve_order($payload, $transaction_id);

        if (!$order) {
            self::log('Fraud approved webhook: no matching order', ['transaction_id' => $transaction_id], 'warning');
            return;
        }

        $order->delete_meta_data('_easyauthnet_authorize_net_held_for_review');
        $order->save();

        $note = sprintf(
                /* translators: %s: transaction ID */
                __('Authorize.Net review approved. Transaction ID: %s.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                esc_html($transaction_id)
        );

        // Only an order still waiting on this payment is completed here. One the
        // merchant has already paid, cancelled or refunded gets the note and
        // nothing else - an approval must never resurrect a cancelled order.
        if (!$order->has_status(['pending', 'on-hold', 'failed'])) {
            $order->add_order_note($note);
            self::log("Fraud approved webhook: order #{$order->get_id()} left as is", [
                'transaction_id' => $transaction_id,
                'order_status' => $order->get_status(),
            ]);
            return;
        }

        // The transaction-type meta is missing when the hold was only ever seen
        // through the webhook, so the authorization ID stands in for it.
        $is_authorize_only = (string) $order->get_meta('_easyauthnet_authorize_net_transaction_type') === 'auth_only'
                || (string) $order->get_meta('_easyauthnet_authorize_net_auth_transaction_id') !== '';
        $is_echeck = $order->get_payment_method() === 'easyauthnet_authorizenet_echeck';

        if ($is_authorize_only) {
            // Still an authorization: capturing it is a separate merchant action.
            $order->add_order_note($note . ' ' . __('The payment is authorized and awaiting capture.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            return;
        }

        if ($is_echeck) {
            // eCheck keeps the merchant-configured status: settlement rules
            // differ from cards, exactly as handle_capture() treats it.
            $echeck_settings = self::get_echeck_settings();
            $status = self::get_order_status_slug($echeck_settings['echeck_webhook_success_status'] ?? 'on-hold');
            if ($transaction_id !== '') {
                $order->set_transaction_id($transaction_id);
                $order->save();
            }
            if (!$order->has_status($status)) {
                $order->update_status($status);
            }
            $order->add_order_note($note);
            return;
        }

        $order->payment_complete($transaction_id);
        $order->add_order_note($note);

        self::log("Order #{$order->get_id()} completed after fraud review approval", [
            'transaction_id' => $transaction_id,
            'order_status' => $order->get_status(),
        ]);
    }

    /**
     * The merchant declined a held transaction; Authorize.Net voids it, so the
     * order is cancelled and its stock returned.
     */
    protected static function handle_fraud_declined($payload) {
        $transaction_id = sanitize_text_field($payload['id'] ?? '');
        $order = self::resolve_order($payload, $transaction_id);

        if (!$order) {
            self::log('Fraud declined webhook: no matching order', ['transaction_id' => $transaction_id], 'warning');
            return;
        }

        $order->delete_meta_data('_easyauthnet_authorize_net_held_for_review');
        $order->save();

        $note = sprintf(
                /* translators: %s: transaction ID */
                __('Authorize.Net review declined; the transaction was voided and no funds were captured. Transaction ID: %s.', 'payment-gateway-for-authorize-net-for-woocommerce'),
                esc_html($transaction_id)
        );

        if ($order->has_status(['pending', 'on-hold', 'failed'])) {
            $order->update_status('cancelled', $note);
        } else {
            $order->add_order_note($note);
        }

        self::log("Order #{$order->get_id()} cancelled after fraud review decline", [
            'transaction_id' => $transaction_id,
            'order_status' => $order->get_status(),
        ]);
    }

    protected static function handle_customer_deleted($payload) {
        $customer_profile_id = sanitize_text_field($payload['id'] ?? $payload['customerProfileId'] ?? $payload['profileId'] ?? '');

        if (empty($customer_profile_id)) {
            self::log('Customer deleted webhook: missing customer profile ID in payload', [], 'warning');
            return;
        }

        self::log('Customer deleted webhook received', ['customer_profile_id' => $customer_profile_id]);

        $user_ids_live    = get_users([
            'meta_key'   => EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_live',
            'meta_value' => $customer_profile_id,
            'fields'     => 'ID',
            'number'     => -1,
        ]);
        $user_ids_sandbox = get_users([
            'meta_key'   => EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_sandbox',
            'meta_value' => $customer_profile_id,
            'fields'     => 'ID',
            'number'     => -1,
        ]);

        $user_ids = array_values(array_unique(array_merge(
            array_map('intval', (array) $user_ids_live),
            array_map('intval', (array) $user_ids_sandbox)
        )));

        $token_map         = [];
        $affected_user_ids = [];

        foreach ($user_ids as $user_id) {
            if ($user_id <= 0) {
                continue;
            }
            $affected_user_ids[] = $user_id;

            $user_tokens = WC_Payment_Tokens::get_customer_tokens($user_id, 'easyauthnet_authorizenet');
            foreach ($user_tokens as $token) {
                if (!$token instanceof WC_Payment_Token) {
                    continue;
                }
                if ((string) $token->get_meta('customer_profile_id') !== $customer_profile_id) {
                    continue;
                }
                $token_map[(int) $token->get_id()] = $token;
            }
        }

        if (empty($token_map)) {
            self::log('Customer deleted webhook: no local tokens found for profile', ['customer_profile_id' => $customer_profile_id]);
        }

        foreach ($token_map as $token_id => $token) {
            $token_id = (int) $token_id;

            if (!$token instanceof WC_Payment_Token) {
                self::force_delete_token_rows($token_id);
                self::log('Force-deleted local token rows for customer-deleted webhook (invalid token object)', [
                    'token_id'            => $token_id,
                    'customer_profile_id' => $customer_profile_id,
                ], 'warning');
                continue;
            }

            $affected_user_ids[] = (int) $token->get_user_id();

            if (class_exists('EASYAUTHNET_AuthorizeNet_Gateway')) {
                EASYAUTHNET_AuthorizeNet_Gateway::skip_cim_sync_for_token($token_id);
            }

            WC_Payment_Tokens::delete($token_id);

            if (class_exists('EASYAUTHNET_AuthorizeNet_Gateway')) {
                EASYAUTHNET_AuthorizeNet_Gateway::unskip_cim_sync_for_token($token_id);
            }

            self::log('Deleted local token for Authorize.Net customer-deleted webhook', [
                'token_id'            => $token_id,
                'customer_profile_id' => $customer_profile_id,
            ]);
        }

        foreach (array_unique($affected_user_ids) as $user_id) {
            delete_user_meta($user_id, EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_live');
            delete_user_meta($user_id, EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_sandbox');
            self::log('Deleted customer profile user meta after Authorize.Net customer-deleted webhook', [
                'user_id'             => $user_id,
                'customer_profile_id' => $customer_profile_id,
            ]);
        }
    }

    protected static function handle_payment_profile_deleted($payload) {
        $payment_profile_id  = sanitize_text_field($payload['id'] ?? '');
        $customer_profile_id = sanitize_text_field($payload['customerProfileId'] ?? $payload['profileId'] ?? '');

        if (empty($payment_profile_id)) {
            self::log('Payment profile deleted webhook: missing payment profile ID in payload', [], 'warning');
            return;
        }

        self::log('Payment profile deleted webhook received', [
            'payment_profile_id'  => $payment_profile_id,
            'customer_profile_id' => $customer_profile_id,
        ]);

        $matching_tokens = [];

        if (!empty($customer_profile_id)) {
            $user_ids_live    = get_users([
                'meta_key'   => EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_live',
                'meta_value' => $customer_profile_id,
                'fields'     => 'ID',
                'number'     => -1,
            ]);
            $user_ids_sandbox = get_users([
                'meta_key'   => EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID . '_sandbox',
                'meta_value' => $customer_profile_id,
                'fields'     => 'ID',
                'number'     => -1,
            ]);
            $user_ids = array_values(array_unique(array_merge(
                array_map('intval', (array) $user_ids_live),
                array_map('intval', (array) $user_ids_sandbox)
            )));

            foreach ($user_ids as $user_id) {
                if ($user_id <= 0) {
                    continue;
                }
                foreach (WC_Payment_Tokens::get_customer_tokens($user_id, 'easyauthnet_authorizenet') as $token) {
                    if (!$token instanceof WC_Payment_Token) {
                        continue;
                    }
                    if (
                        (string) $token->get_meta('payment_profile_id') === $payment_profile_id ||
                        (string) $token->get_token() === $payment_profile_id
                    ) {
                        $matching_tokens[(int) $token->get_id()] = $token;
                    }
                }
            }
        } else {
            foreach (WC_Payment_Tokens::get_tokens(['gateway_id' => 'easyauthnet_authorizenet']) as $token) {
                if (!$token instanceof WC_Payment_Token) {
                    continue;
                }
                if (
                    (string) $token->get_meta('payment_profile_id') === $payment_profile_id ||
                    (string) $token->get_token() === $payment_profile_id
                ) {
                    $matching_tokens[(int) $token->get_id()] = $token;
                }
            }
        }

        if (empty($matching_tokens)) {
            self::log('Payment profile deleted webhook: no local tokens found for payment profile', [
                'payment_profile_id' => $payment_profile_id,
            ]);
            return;
        }

        foreach ($matching_tokens as $token_id => $token) {
            $token_id = (int) $token_id;
            $user_id  = (int) $token->get_user_id();

            if (class_exists('EASYAUTHNET_AuthorizeNet_Gateway')) {
                EASYAUTHNET_AuthorizeNet_Gateway::skip_cim_sync_for_token($token_id);
            }

            WC_Payment_Tokens::delete($token_id);

            if (class_exists('EASYAUTHNET_AuthorizeNet_Gateway')) {
                EASYAUTHNET_AuthorizeNet_Gateway::unskip_cim_sync_for_token($token_id);
            }

            self::log('Deleted local token for Authorize.Net payment-profile-deleted webhook', [
                'token_id'            => $token_id,
                'payment_profile_id'  => $payment_profile_id,
                'customer_profile_id' => $customer_profile_id,
            ]);
        }
    }

    protected static function record_rejected(string $reason): void {
        if (class_exists('EASYAUTHNET_AuthorizeNet_Webhook_Status')) {
            EASYAUTHNET_AuthorizeNet_Webhook_Status::record_rejected($reason, self::$environment);
        }
    }

    protected static function log($message, $context = [], $level = 'info') {
        if (!class_exists('WC_Logger')) {
            return;
        }

        if (!in_array($level, ['warning', 'error'], true) && self::$debug_mode !== 'yes') {
            return;
        }

        $logger = wc_get_logger();
        $log_context = ['source' => 'easyauthnet_authorizenet'];
        $formatted_context = !empty($context) ? wp_json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '';
        $full_message = $message . ($formatted_context ? "\n" . $formatted_context : '');

        if (method_exists($logger, $level)) {
            $logger->{$level}($full_message, $log_context);
        } else {
            $logger->info($full_message, $log_context);
        }
    }
}
