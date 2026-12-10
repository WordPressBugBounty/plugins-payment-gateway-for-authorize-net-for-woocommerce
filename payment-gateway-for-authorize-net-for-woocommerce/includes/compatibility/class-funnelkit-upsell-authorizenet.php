<?php

if (!defined('ABSPATH')) {
    exit;
}

if (!class_exists('WFOCU_Gateway')) {
    return;
}

class EASYAUTHNET_AuthorizeNet_FunnelKit_Upsell extends WFOCU_Gateway {

    /**
     * FunnelKit gateway key — must match the WooCommerce gateway id.
     *
     * @var string
     */
    public $key = 'easyauthnet_authorizenet';

    /**
     * Last resolved token for the current upsell flow.
     *
     * @var WC_Payment_Token|false
     */
    public $token = false;

    /**
     * Whether this gateway supports offer refunds.
     *
     * @var bool
     */
    public $refund_supported = true;

    /**
     * Singleton instance.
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
     * Check whether the parent order has a reusable saved token.
     *
     * FunnelKit calls this before showing / processing any offer.
     *
     * @param WC_Order $order Parent order.
     * @return bool
     */
    public function has_token($order) {
        $token = $this->get_payment_token_from_order($order);

        if (!$token instanceof WC_Payment_Token) {
            return false;
        }

        $this->token = $token;

        return true;
    }

    /**
     * Process an accepted upsell offer charge.
     *
     * @param WC_Order $order Parent order.
     * @return array
     */
    public function process_charge($order) {
        try {
            if (!$order instanceof WC_Order) {
                return $this->fail_charge($order, __('Invalid order for upsell charge.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Ensure API handler is initialised.
            if (class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
                EASYAUTHNET_AuthorizeNet_API_Handler::init();
            }

            $offer_package = WFOCU_Core()->data->get('_upsell_package');
            $offer_total = isset($offer_package['total']) ? (float) $offer_package['total'] : 0.0;

            if ($offer_total <= 0) {
                return $this->fail_charge($order, __('Invalid upsell offer total.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Prefer the token already resolved in has_token(); fall back to a fresh lookup.
            $token = ($this->token instanceof WC_Payment_Token) ? $this->token : $this->get_payment_token_from_order($order);

            if (!$token instanceof WC_Payment_Token) {
                return $this->fail_charge($order, __('No saved payment method available for the upsell charge.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            $response = EASYAUTHNET_AuthorizeNet_API_Handler::charge_saved_token_for_amount(
                    $order,
                    $token,
                    $offer_total,
                    [
                        'description' => sprintf(
                                /* translators: %s: order number */
                                __('Upsell for Order #%s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                                $order->get_order_number()
                        ),
                        // Post-purchase extra, not the order's payment: it must
                        // not rewrite the order's status or transaction ID.
                        'secondary_charge' => true,
                    ]
            );

            if (is_wp_error($response)) {
                return $this->fail_charge($order, $response->get_error_message());
            }

            $transaction_id = isset($response['transaction_id']) ? (string) $response['transaction_id'] : '';

            if ('' !== $transaction_id) {
                WFOCU_Core()->data->set('_transaction_id', $transaction_id);
            }

            if (!empty($response['held_for_review']) && $order instanceof WC_Order) {
                // Not a decline: the charge exists and settles once the merchant
                // approves the review, so the upsell is accepted with a note.
                /* translators: %s: Authorize.Net transaction ID */
                $order->add_order_note(sprintf(__('Authorize.Net upsell charge was accepted but held for review by Authorize.Net. Transaction ID: %s. It settles once you approve it in the Merchant Interface.', 'payment-gateway-for-authorize-net-for-woocommerce'), $transaction_id));
            }

            return $this->handle_result(true);
        } catch (WFOCU_Payment_Gateway_Exception $e) {
            throw $e;
        } catch (Exception $e) {
            return $this->fail_charge($order, $e->getMessage());
        }
    }

    /**
     * Handle a failed upsell charge: record the reason on the order and
     * surface it to FunnelKit (which logs it and moves the funnel to the
     * failure step) instead of failing silently.
     *
     * @param WC_Order|mixed $order  Parent order (may be invalid).
     * @param string         $reason Failure reason.
     * @return array
     * @throws WFOCU_Payment_Gateway_Exception When supported by FunnelKit.
     */
    protected function fail_charge($order, $reason) {
        $reason = wp_strip_all_tags((string) $reason);

        if ($order instanceof WC_Order) {
            /* translators: %s: failure reason */
            $order->add_order_note(sprintf(__('Authorize.Net upsell charge failed. Reason: %s', 'payment-gateway-for-authorize-net-for-woocommerce'), $reason));
        }

        if (class_exists('WFOCU_Payment_Gateway_Exception')) {
            throw new WFOCU_Payment_Gateway_Exception(esc_html($reason), 400);
        }

        return $this->handle_result(false);
    }

    /**
     * Whether this gateway is enabled in FunnelKit's own upsell settings.
     *
     * @param false|WC_Order $order Optional.
     * @return bool
     */
    public function is_enabled($order = false) {
        $chosen_gateways = WFOCU_Core()->data->get_option('gateways');

        return is_array($chosen_gateways) && in_array($this->key, $chosen_gateways, true);
    }

    /**
     * Refund an accepted offer via Authorize.Net.
     *
     * @param WC_Order $order Offer order.
     * @return bool|string Transaction ID on success, false on failure.
     */
    public function process_refund_offer($order) {
        check_ajax_referer('wfocu_admin_refund_offer', 'nonce');

        if (!current_user_can('manage_woocommerce')) {
            return false;
        }

        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce + capability checked above.
        if (!isset($_POST['amt'], $_POST['txn_id'])) {
            return false;
        }

        $refund_amount = (float) sanitize_text_field(wp_unslash($_POST['amt']));
        $refund_reason = sanitize_text_field(wp_unslash($_POST['refund_reason'] ?? ''));
        $transaction_id = sanitize_text_field(wp_unslash($_POST['txn_id']));
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        if ($refund_amount <= 0 || '' === $transaction_id) {
            return false;
        }

        $order->set_transaction_id($transaction_id);

        $result = EASYAUTHNET_AuthorizeNet_API_Handler::process_refund($order, $refund_amount, $refund_reason);

        if (is_wp_error($result)) {
            return false;
        }

        return $transaction_id;
    }

    /**
     * Build the transaction link shown in FunnelKit's refund metabox.
     *
     * @param string   $transaction_id Transaction ID.
     * @param int|null $order_id       Order ID (unused).
     * @return string
     */
    public function get_transaction_link($transaction_id = '', $order_id = null) {
        if ('' === $transaction_id) {
            return '';
        }

        return sprintf(
                '<span class="wfocu_txn_id">%s</span>',
                esc_html($transaction_id)
        );
    }

    /**
     * Resolve an Authorize.Net payment token for the parent order via the
     * shared resolver (order meta first, then the customer's saved tokens).
     *
     * @param WC_Order $order Order object.
     * @return WC_Payment_Token|false
     */
    protected function get_payment_token_from_order($order) {
        if (!$order instanceof WC_Order || !class_exists('EASYAUTHNET_Subscription_Helper')) {
            return false;
        }

        $token = EASYAUTHNET_Subscription_Helper::resolve_payment_token($order, $this->key, true);

        return $token instanceof WC_Payment_Token ? $token : false;
    }
}

EASYAUTHNET_AuthorizeNet_FunnelKit_Upsell::get_instance();
