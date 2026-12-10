<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * CheckoutWC post-purchase one-click bump handler for Authorize.Net.
 *
 * CheckoutWC requires this file (via the path registered in
 * EASYAUTHNET_AuthorizeNet_CheckoutWC_Compat) and calls process_offer_payment /
 * process_offer_refund when a customer accepts or the merchant refunds a
 * post-purchase one-click bump. The charge reuses the card tokenized during
 * the parent checkout (mirroring the reference PayPal integration).
 */
class EASYAUTHNET_AuthorizeNet_CheckoutWC_OneClick {

    const GATEWAY_ID = 'easyauthnet_authorizenet';

    /**
     * Singleton accessor used by CheckoutWC.
     *
     * @return self
     */
    public static function get_instance() {
        static $instance = null;

        if (null === $instance) {
            $instance = new self();
        }

        return $instance;
    }

    /**
     * Refunds are processed through the Authorize.Net API.
     *
     * @return bool
     */
    public function is_api_refund() {
        return true;
    }

    /**
     * Charge an accepted post-purchase bump against the parent order's
     * saved token.
     *
     * @param WC_Order $order   Parent order.
     * @param array    $product Bump product data (price incl. tax, bump_id, ...).
     * @return bool
     */
    public function process_offer_payment(WC_Order $order, array $product): bool {
        try {
            if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
                EASYAUTHNET_AuthorizeNet_API_Handler::init();
            }

            $amount = isset($product['price']) ? (float) $product['price'] : 0.0;
            $bump_id = isset($product['bump_id']) ? $product['bump_id'] : 0;

            if ($amount <= 0) {
                throw new Exception(__('Invalid bump amount.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $token = class_exists('EASYAUTHNET_Subscription_Helper')
                    ? EASYAUTHNET_Subscription_Helper::resolve_payment_token($order, self::GATEWAY_ID, true)
                    : null;

            if (!$token instanceof WC_Payment_Token) {
                throw new Exception(__('No saved payment method available for the one-click charge.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token_for_amount(
                    $order,
                    $token,
                    $amount,
                    [
                        'description' => sprintf(
                                /* translators: %s: order number */
                                __('CheckoutWC bump for Order #%s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                                $order->get_order_number()
                        ),
                        // Post-purchase extra, not the order's payment: it must
                        // not rewrite the order's status or transaction ID.
                        'secondary_charge' => true,
                    ]
            );

            if (is_wp_error($response)) {
                throw new Exception($response->get_error_message());
            }

            $transaction_id = isset($response['transaction_id']) ? (string) $response['transaction_id'] : '';

            $order->update_meta_data('cfw_offer_txn_resp_' . $bump_id, $transaction_id);
            if (!empty($response['held_for_review'])) {
                /* translators: 1: bump id, 2: Authorize.Net transaction ID */
                $order->add_order_note(sprintf(__('Authorize.Net: CheckoutWC bump %1$s was accepted but held for review by Authorize.Net. Transaction ID: %2$s. It settles once you approve it in the Merchant Interface.', 'payment-gateway-for-authorize-net-for-woocommerce'), $bump_id, $transaction_id));
            } else {
                /* translators: 1: bump id, 2: Authorize.Net transaction ID */
                $order->add_order_note(sprintf(__('Authorize.Net: CheckoutWC bump %1$s charged. Transaction ID: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'), $bump_id, $transaction_id));
            }
            $order->save();

            return true;
        } catch (Exception $e) {
            $order->add_order_note(sprintf(
                    /* translators: 1: bump id, 2: failure reason */
                    __('Authorize.Net: CheckoutWC bump %1$s charge failed. Reason: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    isset($product['bump_id']) ? $product['bump_id'] : '?',
                    wp_strip_all_tags($e->getMessage())
            ));

            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                        sprintf('CheckoutWC bump charge failed. Order ID: %1$s. Error: %2$s', $order->get_id(), $e->getMessage()),
                        ['source' => 'easyauthnet-authorizenet-checkoutwc']
                );
            }

            return false;
        }
    }

    /**
     * Refund a bump charge via the Authorize.Net API.
     *
     * @param WC_Order $order      Parent order.
     * @param array    $offer_data Contains transaction_id and refund_amount.
     * @return string|false Refund transaction ID on success, false on failure.
     */
    public function process_offer_refund(WC_Order $order, array $offer_data) {
        $transaction_id = isset($offer_data['transaction_id']) ? (string) $offer_data['transaction_id'] : '';
        $amount = isset($offer_data['refund_amount']) ? (float) $offer_data['refund_amount'] : 0.0;

        if ('' === $transaction_id || $amount <= 0) {
            return false;
        }

        $order->set_transaction_id($transaction_id);

        $result = EASYAUTHNET_AuthorizeNet_API_Handler::process_refund(
                $order,
                $amount,
                __('CheckoutWC bump refund', 'payment-gateway-for-authorize-net-for-woocommerce')
        );

        if (is_wp_error($result)) {
            $order->add_order_note(sprintf(
                    /* translators: %s: failure reason */
                    __('Authorize.Net: CheckoutWC bump refund failed. Reason: %s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    $result->get_error_message()
            ));
            return false;
        }

        return $transaction_id;
    }
}
