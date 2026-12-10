<?php

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * FunnelKit (Checkout + Upsell) compatibility helpers.
 */
class EASYAUTHNET_AuthorizeNet_FunnelKit_Compat {

    /**
     * Bootstrap hooks.
     *
     * @return void
     */
    public static function init() {
        add_filter( 'easyauthnet_authorizenet_should_save_card', [ __CLASS__, 'force_save_card_for_funnelkit_checkout' ], 10, 3 );
        add_filter( 'woocommerce_payment_gateway_supports', [ __CLASS__, 'ensure_tokenization_support_for_funnelkit' ], 10, 3 );
        add_filter( 'wfocu_wc_get_supported_gateways', [ __CLASS__, 'register_gateway_associative' ], 10 );
        add_filter( 'wfocu_subscriptions_get_supported_gateways', [ __CLASS__, 'register_subscription_gateway' ], 10 );
        add_action( 'woocommerce_new_order', [ __CLASS__, 'copy_parent_order_payment_tokens' ], 20 );
    }

    /**
     * Register Authorize.Net in FunnelKit's supported-gateway list
     * using the correct ASSOCIATIVE format: [ 'gateway_id' => 'ClassName' ].
     *
     * FunnelKit iterates this array with foreach ( $gateways as $id => $class )
     * so numeric keys are silently ignored.
     *
     * @param mixed $gateways
     * @return array
     */
    public static function register_gateway_associative( $gateways ) {
        // Normalise to array (some hooks may pass null on first call).
        if ( ! is_array( $gateways ) ) {
            $gateways = [];
        }

        // Map gateway id → integration class name.
        $gateways['easyauthnet_authorizenet'] = 'EASYAUTHNET_AuthorizeNet_FunnelKit_Upsell';

        return $gateways;
    }

    /**
     * Register Authorize.Net as a gateway that supports upsells which create
     * subscriptions (FunnelKit expects a flat list of gateway ids here).
     *
     * @param mixed $gateways
     * @return array
     */
    public static function register_subscription_gateway( $gateways ) {
        if ( ! is_array( $gateways ) ) {
            $gateways = [];
        }

        if ( ! in_array( 'easyauthnet_authorizenet', $gateways, true ) ) {
            $gateways[] = 'easyauthnet_authorizenet';
        }

        return $gateways;
    }

    /**
     * Force tokenization on FunnelKit checkout flows so post-checkout offers
     * can reuse the saved payment method.
     *
     * @param bool                             $should_save
     * @param WC_Order                         $order
     * @param EASYAUTHNET_AuthorizeNet_Gateway $gateway
     * @return bool
     */
    public static function force_save_card_for_funnelkit_checkout( $should_save, $order, $gateway ) {
        if ( $should_save ) {
            return true;
        }

        if ( ! self::is_funnelkit_request() ) {
            return $should_save;
        }

        // Guest FunnelKit checkouts are included on purpose: the token is
        // persisted to the order so post-checkout offers can charge it, even
        // when there is no customer account to attach it to.
        if ( ! $order instanceof WC_Order ) {
            return $should_save;
        }

        return true;
    }

    /**
     * Ensure the gateway appears as tokenization-capable while FunnelKit is active.
     *
     * @param bool               $supports
     * @param string             $feature
     * @param WC_Payment_Gateway $gateway
     * @return bool
     */
    public static function ensure_tokenization_support_for_funnelkit( $supports, $feature, $gateway ) {
        if ( 'tokenization' !== $feature ) {
            return $supports;
        }

        if ( ! $gateway instanceof WC_Payment_Gateway ) {
            return $supports;
        }

        if ( 'easyauthnet_authorizenet' !== $gateway->id ) {
            return $supports;
        }

        if ( ! self::is_funnelkit_active() ) {
            return $supports;
        }

        return true;
    }

    /**
     * Copy payment token metadata from parent to child order for FunnelKit
     * upsell/cross-sell orders that are created as child orders.
     *
     * @param int $order_id
     * @return void
     */
    public static function copy_parent_order_payment_tokens( $order_id ) {
        if ( ! self::is_funnelkit_active() ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order instanceof WC_Order ) {
            return;
        }

        $parent_id = (int) $order->get_parent_id();
        if ( $parent_id <= 0 ) {
            return;
        }

        $parent_order = wc_get_order( $parent_id );
        if ( ! $parent_order instanceof WC_Order ) {
            return;
        }

        if ( 'easyauthnet_authorizenet' !== $parent_order->get_payment_method() ) {
            return;
        }

        if ( 'easyauthnet_authorizenet' !== $order->get_payment_method() ) {
            $order->set_payment_method( 'easyauthnet_authorizenet' );
        }

        $child_tokens = $order->get_payment_tokens();
        if ( empty( $child_tokens ) ) {
            $parent_tokens = $parent_order->get_payment_tokens();
            if ( ! empty( $parent_tokens ) ) {
                EASYAUTHNET_Subscription_Helper::set_payment_token_ids( $order, $parent_tokens );
            }
        }

        $child_token_id = $order->get_meta( '_easyauthnet_authorizenet_token_id', true );
        if ( empty( $child_token_id ) ) {
            $parent_token_id = $parent_order->get_meta( '_easyauthnet_authorizenet_token_id', true );
            if ( ! empty( $parent_token_id ) ) {
                $order->update_meta_data( '_easyauthnet_authorizenet_token_id', $parent_token_id );
            }
        }

        $order->save();
    }

    /**
     * Detect a FunnelKit request context.
     *
     * @return bool
     */
    protected static function is_funnelkit_request() {
        if ( ! self::is_funnelkit_active() ) {
            return false;
        }

        $keys = [ 'wfacp_id', 'wfocu_id', 'wfocu_offer', 'funnelkit_offer' ];

        foreach ( $keys as $key ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if ( isset( $_REQUEST[ $key ] ) && '' !== wp_unslash( $_REQUEST[ $key ] ) ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if any FunnelKit plugin is active.
     *
     * @return bool
     */
    protected static function is_funnelkit_active() {
        // WFACP_Core / WFOCU_Core are FunnelKit FUNCTIONS, so check them as
        // functions and constants first. The class probes stay only as a
        // legacy fallback and MUST pass $autoload = false: probing a
        // non-existent class name through third-party autoloaders can fatal
        // when a sloppy prefix-matching autoloader requires a bogus file.
        if ( function_exists( 'WFACP_Core' ) || function_exists( 'WFOCU_Core' ) ) {
            return true;
        }

        if ( defined( 'WFACP_VERSION' ) || defined( 'WFOCU_VERSION' ) || defined( 'WFFN_VERSION' ) ) {
            return true;
        }

        if ( class_exists( 'WFACP_Core', false ) || class_exists( 'WFOCU_Core', false ) ) {
            return true;
        }

        return false;
    }
}

EASYAUTHNET_AuthorizeNet_FunnelKit_Compat::init();
