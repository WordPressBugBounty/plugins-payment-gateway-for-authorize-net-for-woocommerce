<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * WooCommerce Pre-Orders compatibility.
 *
 * Flow (aligned with reference gateway integrations):
 *  - Checkout: when an order contains a pre-order charged upon release, the
 *    gateway tokenizes the card instead of charging and marks the order as
 *    pre-ordered (see EASYAUTHNET_AuthorizeNet_Gateway::process_pre_order_checkout()).
 *  - Release: WC Pre-Orders fires
 *    wc_pre_orders_process_pre_order_completion_payment_{gateway_id}; the saved
 *    token is charged for the order total here.
 */
class EASYAUTHNET_AuthorizeNet_PreOrders_Compat {

    const GATEWAY_ID = 'easyauthnet_authorizenet';

    public static function init() {
        add_action('wc_pre_orders_process_pre_order_completion_payment_' . self::GATEWAY_ID, [__CLASS__, 'process_pre_order_payment']);
    }

    public static function is_active() {
        return class_exists('WC_Pre_Orders');
    }

    /**
     * Charge the saved token when the pre-order is released.
     *
     * @param WC_Order $order
     */
    public static function process_pre_order_payment($order) {
        if (!is_a($order, 'WC_Order')) {
            return;
        }
        if ($order->is_paid()) {
            self::log('Pre-order release skipped: order already paid. Order ID: ' . $order->get_id());
            return;
        }

        $token = self::resolve_order_token($order);
        if (!$token instanceof WC_Payment_Token) {
            $order->update_status('failed');
            $order->add_order_note(__('Pre-order payment failed: no saved payment method available for this order.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            return;
        }

        $result = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token($order, $token);
        if (is_wp_error($result)) {
            $order->update_status('failed');
            /* translators: %s: error message returned by Authorize.Net */
            $order->add_order_note(sprintf(__('Pre-order payment failed. Reason: %s', 'payment-gateway-for-authorize-net-for-woocommerce'), $result->get_error_message()));
            return;
        }

        $transaction_id = isset($result['transaction_id']) ? (string) $result['transaction_id'] : '';

        // Held for review by Authorize.Net's fraud filters: the charge exists
        // but is not settled, and the order is already on hold with a note
        // explaining it. Completing it here would claim the money is in.
        if (!empty($result['held_for_review']) || EASYAUTHNET_AuthorizeNet_API_Handler::is_order_held_for_review($order)) {
            self::log('Pre-order release charge held for review by Authorize.Net. Order ID: ' . $order->get_id());
            return;
        }

        $order->payment_complete($transaction_id);
        /* translators: %s: Authorize.Net transaction ID */
        $order->add_order_note(sprintf(__('Pre-order payment completed. Transaction ID: %s', 'payment-gateway-for-authorize-net-for-woocommerce'), $transaction_id));
    }

    /**
     * Resolve the payment token saved for this order via the shared resolver.
     *
     * Deliberately no customer-token fallback: the release charge must only
     * use the card the customer presented at pre-order checkout. If the order
     * meta is missing, failing (with an order note) is safer than silently
     * charging a different saved card.
     *
     * @param WC_Order $order
     * @return WC_Payment_Token|null
     */
    protected static function resolve_order_token($order) {
        return EASYAUTHNET_Subscription_Helper::resolve_payment_token($order, self::GATEWAY_ID);
    }

    protected static function log($message) {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->info($message, ['source' => 'easyauthnet-authorizenet-preorders']);
        }
    }
}

EASYAUTHNET_AuthorizeNet_PreOrders_Compat::init();
