<?php

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * CheckoutWC (Checkout for WooCommerce) compatibility.
 *
 * Standard checkout fields work in CheckoutWC without special code; this
 * integration adds support for CheckoutWC's post-purchase one-click order
 * bumps (aligned with the reference PayPal integration):
 *  - registers a one-click gateway handler so accepted bumps are charged
 *    against the customer's tokenized card, and
 *  - forces card tokenization at checkout whenever a published post-purchase
 *    one-click bump exists, so there is a token to charge.
 */
class EASYAUTHNET_AuthorizeNet_CheckoutWC_Compat {

    const GATEWAY_ID = 'easyauthnet_authorizenet';

    public static function init() {
        add_filter('cfw_one_click_supported_gateways', [__CLASS__, 'register_one_click_gateway']);
        add_filter('easyauthnet_authorizenet_should_save_card', [__CLASS__, 'force_save_card_for_post_purchase_bumps'], 10, 3);
    }

    public static function is_active() {
        return defined('CFW_NAME');
    }

    /**
     * Register the Authorize.Net one-click handler with CheckoutWC.
     * CheckoutWC requires the file at 'path' and uses 'class' to process
     * accepted post-purchase bumps.
     *
     * @param mixed $gateways
     * @return array
     */
    public static function register_one_click_gateway($gateways) {
        if (!is_array($gateways)) {
            $gateways = [];
        }

        $gateways[self::GATEWAY_ID] = [
            'path'  => EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-checkoutwc-one-click-authorizenet.php',
            'class' => 'EASYAUTHNET_AuthorizeNet_CheckoutWC_OneClick',
        ];

        return $gateways;
    }

    /**
     * Force card tokenization when a published post-purchase one-click bump
     * exists, so the accepted bump can be charged after checkout.
     *
     * @param bool     $should_save
     * @param WC_Order $order
     * @param WC_Payment_Gateway $gateway
     * @return bool
     */
    public static function force_save_card_for_post_purchase_bumps($should_save, $order, $gateway) {
        if ($should_save || !self::is_active()) {
            return $should_save;
        }

        return self::has_post_purchase_bumps();
    }

    /**
     * Whether any published, displayable post-purchase one-click bump exists.
     *
     * @return bool
     */
    protected static function has_post_purchase_bumps() {
        if (!class_exists('\Objectiv\Plugins\Checkout\Features\OrderBumps') || !class_exists('\Objectiv\Plugins\Checkout\Factories\BumpFactory')) {
            return false;
        }

        foreach (\Objectiv\Plugins\Checkout\Factories\BumpFactory::get_all() as $bump) {
            if ('post_purchase_one_click' === $bump->get_display_location() && $bump->is_displayable() && $bump->is_published()) {
                return true;
            }
        }

        return false;
    }
}

EASYAUTHNET_AuthorizeNet_CheckoutWC_Compat::init();
