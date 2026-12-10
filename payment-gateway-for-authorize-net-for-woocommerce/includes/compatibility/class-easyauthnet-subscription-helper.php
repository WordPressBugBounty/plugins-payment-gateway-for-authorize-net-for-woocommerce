<?php

if ( ! defined( 'ABSPATH' ) ) exit;

class EASYAUTHNET_Subscription_Helper {

    /**
     * Assign a payment token to both the parent order and its related subscriptions.
     *
     * @param WC_Order $order
     * @param WC_Payment_Token $token
     */
    public static function assign_token_to_order_and_subscriptions($order, $token) {
        if (!is_a($order, 'WC_Order') || !method_exists($order, 'add_payment_token')) {
            if (method_exists($order, 'get_id')) {
                $order = wc_get_order($order->get_id());
            } elseif (is_numeric($order)) {
                $order = wc_get_order($order);
            }
        }
        if (!$order instanceof WC_Order || !$token instanceof WC_Payment_Token) {
            self::log(__METHOD__ . ': Invalid order or token. Skipping.');
            return;
        }
        if (method_exists($order, 'add_payment_token')) {
            $order->add_payment_token($token);
            $order->save();
            self::log(__METHOD__ . ": Token ID {$token->get_id()} assigned to order {$order->get_id()}.");
        } else {
            self::log(__METHOD__ . ": Order object does not support add_payment_token(). Skipping main order.");
        }
        if (!function_exists('wcs_order_contains_subscription') || !function_exists('wcs_is_subscription') || !function_exists('wcs_get_subscriptions_for_order')) {
            return;
        }
        if (!( wcs_order_contains_subscription($order) || wcs_is_subscription($order) )) {
            self::log(__METHOD__ . ": Order {$order->get_id()} is not a subscription. Skipping subscription linking.");
            return;
        }
        $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
        foreach ($subscriptions as $subscription) {
            if (method_exists($subscription, 'add_payment_token')) {
                $subscription->add_payment_token($token);
                $subscription->save();
                self::log(__METHOD__ . ": Token ID {$token->get_id()} assigned to subscription {$subscription->get_id()}.");
            }
        }
    }

    public static function is_subscriptions_active() {
        return function_exists('wcs_order_contains_subscription') && function_exists('wcs_is_subscription') && function_exists('wcs_get_subscriptions_for_order');
    }

    public static function order_contains_subscription($order) {
        return self::is_subscriptions_active() && ( wcs_order_contains_subscription($order) || wcs_is_subscription($order) );
    }

    public static function is_renewal_order($order) {
        return self::is_subscriptions_active() && wcs_order_contains_renewal($order);
    }

    public static function get_subscriptions_for_order($order) {
        if (!self::is_subscriptions_active()) {
            return [];
        }
        return wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
    }

    public static function get_subscription_token($subscription) {
        if (!$subscription instanceof WC_Subscription) {
            $subscription = wcs_get_subscription($subscription);
        }
        if (!$subscription || !$subscription->get_payment_token()) {
            return null;
        }
        return WC_Payment_Tokens::get($subscription->get_payment_token());
    }

    public static function get_authorize_profile_ids($subscription) {
        $token = self::get_subscription_token($subscription);
        if (!$token instanceof WC_Payment_Token) {
            return null;
        }
        return [
            'customer_profile_id' => $token->get_meta('customer_profile_id'),
            'payment_profile_id' => $token->get_token(), // actual paymentProfileId
        ];
    }

    /**
     * Resolve the saved payment token for an order or subscription.
     *
     * Checks, in order, on the order itself and then on its related
     * subscriptions:
     *  1. _payment_tokens meta (WooCommerce tokenization)
     *  2. _easyauthnet_authorizenet_token_id meta (explicit / admin payment meta)
     *
     * Every candidate is validated against the gateway id so a token that
     * belongs to another gateway is never charged.
     *
     * @param WC_Order|WC_Subscription $order
     * @param string $gateway_id
     * @param bool $fallback_to_customer Also try the order's customer saved tokens.
     * @return WC_Payment_Token|null
     */
    public static function resolve_payment_token($order, $gateway_id = 'easyauthnet_authorizenet', $fallback_to_customer = false) {
        if (!$order instanceof WC_Order) {
            return null;
        }

        $candidate_ids = self::collect_token_ids($order);

        if (self::is_subscriptions_active()) {
            $subscriptions = [];
            if (function_exists('wcs_get_subscriptions_for_renewal_order') && wcs_order_contains_renewal($order)) {
                $subscriptions = wcs_get_subscriptions_for_renewal_order($order);
            } elseif (wcs_order_contains_subscription($order) || wcs_is_subscription($order)) {
                $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
            }
            foreach ($subscriptions as $subscription) {
                $candidate_ids = array_merge($candidate_ids, self::collect_token_ids($subscription));
            }
        }

        foreach (array_unique(array_filter(array_map('absint', $candidate_ids))) as $token_id) {
            $token = WC_Payment_Tokens::get($token_id);
            if ($token instanceof WC_Payment_Token && $token->get_token() && $gateway_id === $token->get_gateway_id()) {
                return $token;
            }
        }

        if ($fallback_to_customer) {
            $user_id = (int) $order->get_user_id();
            if ($user_id > 0) {
                foreach (WC_Payment_Tokens::get_customer_tokens($user_id, $gateway_id) as $token) {
                    if ($token instanceof WC_Payment_Token && $token->get_token()) {
                        return $token;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Gather token id candidates stored on an order/subscription.
     *
     * @param WC_Order $order
     * @return array
     */
    protected static function collect_token_ids($order) {
        $ids = [];
        // The explicit meta is the admin-editable subscription payment meta,
        // so it wins over the _payment_tokens array when they disagree.
        $explicit = $order->get_meta('_easyauthnet_authorizenet_token_id', true);
        if (!empty($explicit)) {
            $ids[] = $explicit;
        }
        $tokens = $order->get_payment_tokens();
        if (is_array($tokens) && !empty($tokens)) {
            $ids = array_merge($ids, array_values($tokens));
        }
        return $ids;
    }

    /**
     * Replace an order's (or subscription's) saved-token ids.
     *
     * _payment_tokens is internal order data: reading or writing it through
     * get_meta()/update_meta_data() triggers WooCommerce's "called
     * incorrectly" notice. The order data stores (CPT, HPOS, and the
     * Subscriptions stores built on them) expose update_payment_token_ids().
     *
     * @param WC_Order $order
     * @param int[]    $token_ids
     */
    public static function set_payment_token_ids($order, array $token_ids) {
        if (!$order instanceof WC_Order) {
            return;
        }
        $token_ids = array_values(array_map('intval', $token_ids));
        $data_store = $order->get_data_store();
        if ($data_store && is_callable([$data_store, 'update_payment_token_ids'])) {
            $data_store->update_payment_token_ids($order, $token_ids);
            return;
        }
        foreach ($token_ids as $token_id) {
            $token = WC_Payment_Tokens::get($token_id);
            if ($token) {
                $order->add_payment_token($token);
            }
        }
    }

    /**
     * Copy saved-token metadata from one order to another (e.g. renewal order
     * to subscription when a failing payment method is updated).
     *
     * @param WC_Order $source
     * @param WC_Order $destination
     */
    public static function copy_token_meta($source, $destination) {
        if (!$source instanceof WC_Order || !$destination instanceof WC_Order) {
            return;
        }
        $tokens = $source->get_payment_tokens();
        if (is_array($tokens) && !empty($tokens)) {
            self::set_payment_token_ids($destination, $tokens);
        }
        $explicit = $source->get_meta('_easyauthnet_authorizenet_token_id', true);
        if (!empty($explicit)) {
            $destination->update_meta_data('_easyauthnet_authorizenet_token_id', $explicit);
        }
        $destination->save();
    }

    protected static function log($message) {
        if (class_exists('WC_Logger')) {
            wc_get_logger()->info($message, ['source' => 'easyauthnet-authorizenet-subscriptions']);
        }
    }
}
