<?php

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce Blocks support for Authorize.Net gateways.
 */

abstract class EASYAUTHNET_Abstract_AuthorizeNet_Block_Support extends AbstractPaymentMethodType {

    /** @var WC_Payment_Gateway */
    protected $gateway;

    /** @var string */
    protected $asset_url;

    /**
     * Child classes must return a gateway instance.
     *
     * @return WC_Payment_Gateway
     */
    abstract protected function build_gateway();

    /**
     * Reuse the gateway instance WooCommerce has already constructed.
     *
     * Constructing a fresh gateway here is not harmless: the gateway
     * constructors register global hooks, so a second instance ran every one
     * of them twice. Worst of all was the WooCommerce Subscriptions renewal
     * handler - every renewal charge was submitted twice, Authorize.Net
     * rejected the duplicate (Error 11), and that rejection marked the
     * already-paid renewal order as Failed and suspended the subscription.
     *
     * @param string $gateway_id Gateway id as registered with WooCommerce.
     * @param string $class_name Gateway class; used to type-check what the
     *                           registry returns and to construct a fallback
     *                           if the registry has no instance.
     * @return WC_Payment_Gateway
     */
    protected function gateway_from_registry( $gateway_id, $class_name ) {
        if ( function_exists( 'WC' ) && WC() && is_callable( [ WC(), 'payment_gateways' ] ) ) {
            $registry = WC()->payment_gateways();
            if ( $registry ) {
                $gateways = $registry->payment_gateways();
                if ( isset( $gateways[ $gateway_id ] ) && $gateways[ $gateway_id ] instanceof $class_name ) {
                    return $gateways[ $gateway_id ];
                }
            }
        }
        return new $class_name();
    }

    public function initialize() {
        $this->gateway   = $this->build_gateway();
        $this->asset_url = EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL;
    }

    public function is_active() {
        return $this->gateway && $this->gateway->is_available();
    }

    /**
     * Main gateway settings.
     *
     * @return array
     */
    protected function get_main_settings() {
        return (array) get_option( 'woocommerce_easyauthnet_authorizenet_settings', [] );
    }

    /**
     * Environment string: 'live' or 'sandbox'.
     *
     * @return string
     */
    protected function get_environment() {
        $main_settings = $this->get_main_settings();
        return isset( $main_settings['environment'] ) ? (string) $main_settings['environment'] : 'sandbox';
    }

    /**
     * Register shared helper script used by all Blocks payment methods.
     *
     * @return void
     */
    protected function register_blocks_common_script() {
        wp_register_script(
            'easyauthnet-authorizenet-blocks-common',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/blocks/blocks-common.js',
            [ 'wp-element', 'wp-i18n', 'wp-html-entities', 'wc-settings', 'wc-blocks-registry' ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );
    }

    /**
     * Register Accept.js and our helpers (for card/eCheck).
     *
     * @param string $env 'live' or 'sandbox'.
     * @param bool   $with_credit_card_form Whether to include wc-credit-card-form.
     * @return void
     */
    protected function register_acceptjs_assets( $env, $with_credit_card_form = false ) {
        $accept_url = ( 'live' === $env ) ? 'https://js.authorize.net/v1/Accept.js' : 'https://jstest.authorize.net/v1/Accept.js';

        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
        wp_register_script( 'easyauthnet_authorizenet_acceptjs', $accept_url, [], null, true );

        $handler_deps = [ 'jquery', 'easyauthnet_authorizenet_acceptjs', 'wp-i18n' ];

        // WooCommerce only registers wc-credit-card-form on the front end. WooCommerce Blocks
        // also attaches our handles to the Checkout block's editor script, so listing an
        // unregistered dependency in wp-admin stops the editor script from loading and the
        // block editor reports that the Checkout block is not supported.
        if ( $with_credit_card_form && wp_script_is( 'wc-credit-card-form', 'registered' ) ) {
            $handler_deps[] = 'wc-credit-card-form';
            wp_enqueue_script( 'wc-credit-card-form' );
        }

        wp_register_script(
            'easyauthnet-acceptjs-handler',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/acceptjs-handler.js',
            $handler_deps,
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );

        wp_register_script(
            'easyauthnet-acceptjs-echeck-handler',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/acceptjs-echeck-handler.js',
            [ 'jquery', 'easyauthnet_authorizenet_acceptjs', 'wp-i18n' ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );
    }

    /**
     * Register Google Pay SDK.
     *
     * @return void
     */
    protected function register_googlepay_sdk() {
        // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion
        wp_register_script( 'easyauthnet_googlepay_sdk', 'https://pay.google.com/gp/p/js/pay.js', [], null, true );
    }

    /**
     * Localize shared params for Blocks scripts.
     *
     * @param string $handle Script handle.
     * @return void
     */
    protected function localize_blocks_params( $handle ) {
        $main_settings = $this->get_main_settings();
        $env           = $this->get_environment();

        // Client Key resolution order: persisted Public Client Key -> gateway's
        // resolved key -> live getMerchantDetails lookup. For Blocks we localize
        // the same values the classic checkout uses.
        $client_key      = '';
        $api_login_id    = '';
        $transaction_key = '';
        $signature_key   = '';

        if ( 'live' === $env ) {
            $api_login_id    = isset( $main_settings['live_api_login_id'] ) ? (string) $main_settings['live_api_login_id'] : '';
            $transaction_key = isset( $main_settings['live_transaction_key'] ) ? (string) $main_settings['live_transaction_key'] : '';
            $signature_key   = isset( $main_settings['live_signature_key'] ) ? (string) $main_settings['live_signature_key'] : '';
        } else {
            $api_login_id    = isset( $main_settings['sandbox_api_login_id'] ) ? (string) $main_settings['sandbox_api_login_id'] : '';
            $transaction_key = isset( $main_settings['sandbox_transaction_key'] ) ? (string) $main_settings['sandbox_transaction_key'] : '';
            $signature_key   = isset( $main_settings['sandbox_signature_key'] ) ? (string) $main_settings['sandbox_signature_key'] : '';
        }

        // Prefer the persisted Public Client Key so Accept.js works without a
        // per-request lookup.
        if ( class_exists( 'EASYAUTHNET_AuthorizeNet_API_Handler' ) ) {
            $client_key = EASYAUTHNET_AuthorizeNet_API_Handler::get_stored_client_key( $env );
        }

        // Otherwise use the gateway's resolved client key (it already performs fetch + logging).
        if ( empty( $client_key ) && isset( $this->gateway ) && is_object( $this->gateway ) && ! empty( $this->gateway->client_key ) ) {
            $client_key = (string) $this->gateway->client_key;
        }

        // Fallback: fetch client key (publicClientKey) if not available yet.
        if ( empty( $client_key ) && ! empty( $api_login_id ) && ! empty( $transaction_key ) && ! empty( $signature_key ) && class_exists( 'EASYAUTHNET_AuthorizeNet_API_Handler' ) ) {
            $merchant_data = EASYAUTHNET_AuthorizeNet_API_Handler::fetch_merchant_details(
                $api_login_id,
                $transaction_key,
                $signature_key,
                ( 'live' !== $env )
            );
            if ( ! is_wp_error( $merchant_data ) && isset( $merchant_data['publicClientKey'] ) && is_scalar( $merchant_data['publicClientKey'] ) ) {
                $client_key = trim( (string) $merchant_data['publicClientKey'] );
                // Persist so later loads skip the lookup and survive transient API hiccups.
                EASYAUTHNET_AuthorizeNet_API_Handler::store_client_key( $env, $client_key );
            }
        }

        wp_localize_script( $handle, 'easyauthnet_authorizenet_params', [
            'client_key'   => $client_key,
            'login_id'     => $api_login_id,
            'environment'  => $env,
            'debug'        => ( isset( $main_settings['debug'] ) && 'yes' === $main_settings['debug'] ),
            'is_order_pay' => function_exists( 'is_checkout_pay_page' ) ? is_checkout_pay_page() : false,
        ] );
    }
}

final class EASYAUTHNET_AuthorizeNet_Card_Block_Support extends EASYAUTHNET_Abstract_AuthorizeNet_Block_Support {
    protected $name = 'easyauthnet_authorizenet';

    protected function build_gateway() {
        return $this->gateway_from_registry( 'easyauthnet_authorizenet', 'EASYAUTHNET_AuthorizeNet_Gateway' );
    }

    public function get_payment_method_script_handles() {
        $env = $this->get_environment();

        $this->register_blocks_common_script();
        $this->register_acceptjs_assets( $env, true );

        wp_register_script(
            'easyauthnet-authorizenet-blocks-card',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/blocks/authorizenet-card.js',
            [
                'jquery',
                'easyauthnet-authorizenet-blocks-common',
                'easyauthnet-acceptjs-handler',
            ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );

        $this->localize_blocks_params( 'easyauthnet-authorizenet-blocks-card' );

        return [ 'easyauthnet-authorizenet-blocks-card' ];
    }

    public function get_payment_method_data() {
        $supports_tokenization = $this->gateway->supports( 'tokenization' );
        $icons                 = [];
        foreach ( (array) $this->gateway->accepted_card_logos as $card_type ) {
            $icons[] = [
                'src' => $this->asset_url . "assets/css/credit-cards/{$card_type}.svg",
                'alt' => ucfirst( $card_type ),
            ];
        }

        return [
            'title'       => $this->gateway->title,
            'description' => $this->gateway->description,
            'icons'       => $icons,
            'ariaLabel'   => __( 'Authorize.Net payment method', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            'supports'    => [
                'showSavedCards' => $supports_tokenization,
                'showSaveOption' => $supports_tokenization,
                'features'       => $this->gateway->supports,
            ],
        ];
    }
}

final class EASYAUTHNET_AuthorizeNet_Echeck_Block_Support extends EASYAUTHNET_Abstract_AuthorizeNet_Block_Support {
    protected $name = 'easyauthnet_authorizenet_echeck';

    protected function build_gateway() {
        return $this->gateway_from_registry( 'easyauthnet_authorizenet_echeck', 'EASYAUTHNET_AuthorizeNet_ECheck_Gateway' );
    }

    public function get_payment_method_script_handles() {
        $env = $this->get_environment();

        $this->register_blocks_common_script();
        $this->register_acceptjs_assets( $env, false );

        wp_register_script(
            'easyauthnet-authorizenet-blocks-echeck',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/blocks/authorizenet-echeck.js',
            [
                'jquery',
                'easyauthnet-authorizenet-blocks-common',
                'easyauthnet-acceptjs-echeck-handler',
            ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );

        $this->localize_blocks_params( 'easyauthnet-authorizenet-blocks-echeck' );

        return [ 'easyauthnet-authorizenet-blocks-echeck' ];
    }

    public function get_payment_method_data() {
        return [
            'title'       => $this->gateway->title,
            'description' => $this->gateway->description,
            'icons'       => [],
            'ariaLabel'   => __( 'Authorize.Net eCheck payment method', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            'supports'    => [ 'features' => $this->gateway->supports ],
            'nonce'       => wp_create_nonce( 'easyauthnet_authorizenet_echeck_nonce' ),
        ];
    }
}

final class EASYAUTHNET_AuthorizeNet_GooglePay_Block_Support extends EASYAUTHNET_Abstract_AuthorizeNet_Block_Support {
    protected $name = 'easyauthnet_authorizenet_googlepay';

    protected function build_gateway() {
        return $this->gateway_from_registry( 'easyauthnet_authorizenet_googlepay', 'EASYAUTHNET_AuthorizeNet_GooglePay_Gateway' );
    }

    public function get_payment_method_script_handles() {
        $this->register_blocks_common_script();
        $this->register_googlepay_sdk();

        wp_register_script(
            'easyauthnet-authorizenet-blocks-googlepay',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/blocks/authorizenet-googlepay.js',
            [
                'jquery',
                'easyauthnet-authorizenet-blocks-common',
                'easyauthnet_googlepay_sdk',
            ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );

        $this->localize_blocks_params( 'easyauthnet-authorizenet-blocks-googlepay' );

        return [ 'easyauthnet-authorizenet-blocks-googlepay' ];
    }

    public function get_payment_method_data() {
        $main_settings = get_option( 'woocommerce_easyauthnet_authorizenet_settings', [] );
        $env           = isset( $main_settings['environment'] ) ? (string) $main_settings['environment'] : 'sandbox';

        return [
            'title'            => $this->gateway->title,
            'description'      => $this->gateway->description,
            'icons'            => [],
            'ariaLabel'        => __( 'Authorize.Net Google Pay payment method', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            'supports'         => [ 'features' => $this->gateway->supports ],
            'environment'      => ( 'live' === $env ) ? 'live' : 'sandbox',
            'gatewayMerchantId'=> $this->gateway->googlepay_gateway_id,
            'googleMerchantId' => isset( $this->gateway->google_merchant_id ) ? (string) $this->gateway->google_merchant_id : '',
            'merchantName'     => $this->gateway->googlepay_merchant_name,
            'currency'         => get_woocommerce_currency(),
            'countryCode'      => substr( get_option( 'woocommerce_default_country', 'US' ), 0, 2 ),
            'nonce'            => wp_create_nonce( 'easyauthnet_authorizenet_googlepay_nonce' ),
            'i18n'             => [
                'failed'    => __( 'Google Pay tokenization failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'not_ready' => __( 'Google Pay is not available on this device/browser.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            ],
        ];
    }
}

/**
 * Google Pay Express button for the block-based Cart and Checkout.
 *
 * Registers a dedicated express payment method so the Google Pay button appears
 * in the Blocks "Express Checkout" area (mirroring the classic checkout express
 * button). It reuses the gateway's existing express AJAX endpoints
 * (easyauthnet_gpay_express_quote / easyauthnet_gpay_express_pay), which create
 * the order server-side and redirect to the order-received page.
 */
final class EASYAUTHNET_AuthorizeNet_GooglePay_Express_Block_Support extends EASYAUTHNET_Abstract_AuthorizeNet_Block_Support {
    protected $name = 'easyauthnet_authorizenet_googlepay_express';

    protected function build_gateway() {
        return $this->gateway_from_registry( 'easyauthnet_authorizenet_googlepay', 'EASYAUTHNET_AuthorizeNet_GooglePay_Gateway' );
    }

    /**
     * Active only when Google Pay is available and at least one express
     * placement is enabled in the gateway settings.
     *
     * @return bool
     */
    public function is_active() {
        if ( ! $this->gateway || ! $this->gateway->is_available() ) {
            return false;
        }

        $locations = isset( $this->gateway->express_locations ) ? (array) $this->gateway->express_locations : [];

        return ! empty( $locations );
    }

    public function get_payment_method_script_handles() {
        $this->register_googlepay_sdk();

        wp_register_script(
            'easyauthnet-authorizenet-blocks-googlepay-express',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/blocks/authorizenet-googlepay-express.js',
            [
                'wp-element',
                'wp-html-entities',
                'wp-data',
                'wc-settings',
                'wc-blocks-registry',
                'easyauthnet_googlepay_sdk',
            ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );

        return [ 'easyauthnet-authorizenet-blocks-googlepay-express' ];
    }

    public function get_payment_method_data() {
        $gateway = $this->gateway;
        $env     = $this->get_environment();

        $main_settings = $this->get_main_settings();
        $debug         = ( isset( $main_settings['debug'] ) && 'yes' === $main_settings['debug'] )
            || ( isset( $gateway->debug ) && 'yes' === $gateway->debug )
            || ( defined( 'WP_DEBUG' ) && WP_DEBUG );

        $country = ( function_exists( 'WC' ) && WC()->countries )
            ? WC()->countries->get_base_country()
            : substr( (string) get_option( 'woocommerce_default_country', 'US' ), 0, 2 );

        $needs_shipping = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->needs_shipping() : false;

        return [
            'title'             => $gateway->title,
            'description'       => $gateway->description,
            'environment'       => ( 'live' === $env ) ? 'PRODUCTION' : 'TEST',
            'merchantName'      => $gateway->googlepay_merchant_name,
            'gatewayMerchantId' => $gateway->googlepay_gateway_id,
            'googleMerchantId'  => isset( $gateway->google_merchant_id ) ? (string) $gateway->google_merchant_id : '',
            'currency'          => get_woocommerce_currency(),
            'countryCode'       => $country,
            'ajax_url'          => admin_url( 'admin-ajax.php' ),
            'nonce'             => wp_create_nonce( 'easyauthnet_gpay_express' ),
            'debug'             => $debug ? 1 : 0,
            'needs_shipping'    => $needs_shipping ? 1 : 0,
            'total'             => ( function_exists( 'WC' ) && WC()->cart ) ? wc_format_decimal( WC()->cart->total, 2 ) : '0.00',
            'locations'         => array_values( (array) $gateway->express_locations ),
            'button'            => [
                'label'  => $gateway->express_button_label,
                'color'  => $gateway->express_button_color,
                'shape'  => $gateway->express_button_shape,
                'width'  => $gateway->express_button_width,
                'height' => (int) $gateway->express_button_height_opt,
            ],
            'supports'          => [ 'features' => $gateway->supports ],
            'i18n'              => [
                'failed'      => __( 'Google Pay Express could not be started. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'not_ready'   => __( 'Google Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'no_shipping' => __( 'No shipping methods are available for this address.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'processing'  => __( 'Processing your order…', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            ],
        ];
    }
}

final class EASYAUTHNET_AuthorizeNet_ApplePay_Block_Support extends EASYAUTHNET_Abstract_AuthorizeNet_Block_Support {
    protected $name = 'easyauthnet_authorizenet_applepay';

    protected function build_gateway() {
        return $this->gateway_from_registry( 'easyauthnet_authorizenet_applepay', 'EASYAUTHNET_AuthorizeNet_ApplePay_Gateway' );
    }

    public function get_payment_method_script_handles() {
        $this->register_blocks_common_script();

        wp_register_script(
            'easyauthnet-authorizenet-blocks-applepay',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/blocks/authorizenet-applepay.js',
            [
                'jquery',
                'easyauthnet-authorizenet-blocks-common',
            ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );

        $this->localize_blocks_params( 'easyauthnet-authorizenet-blocks-applepay' );

        return [ 'easyauthnet-authorizenet-blocks-applepay' ];
    }

    public function get_payment_method_data() {
        $gateway = $this->gateway;
        $main_settings = $this->get_main_settings();
        $debug         = ( isset( $main_settings['debug'] ) && 'yes' === $main_settings['debug'] )
            || ( isset( $gateway->debug ) && 'yes' === $gateway->debug )
            || ( defined( 'WP_DEBUG' ) && WP_DEBUG );

        return [
            'title'             => $gateway->title,
            'description'       => $gateway->description,
            'icons'             => [],
            'ariaLabel'         => __( 'Authorize.Net Apple Pay payment method', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            'supports'          => [ 'features' => $gateway->supports ],
            'merchantName'      => $gateway->applepay_merchant_name,
            'currency'          => get_woocommerce_currency(),
            'countryCode'       => ( function_exists( 'WC' ) && WC()->countries )
                ? WC()->countries->get_base_country()
                : substr( (string) get_option( 'woocommerce_default_country', 'US' ), 0, 2 ),
            'supportedNetworks' => $gateway->get_supported_networks(),
            'ajax_url'          => admin_url( 'admin-ajax.php' ),
            // Merchant validation endpoint nonce (shared with express endpoints).
            'ajax_nonce'        => wp_create_nonce( 'easyauthnet_applepay_express' ),
            // Checkout submission nonce (read by validate_fields()).
            'nonce'             => wp_create_nonce( 'easyauthnet_authorizenet_applepay_nonce' ),
            'total'             => ( function_exists( 'WC' ) && WC()->cart ) ? wc_format_decimal( WC()->cart->total, 2 ) : '0.00',
            'debug'             => $debug ? 1 : 0,
            'i18n'              => [
                'failed'     => __( 'Apple Pay failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'not_ready'  => __( 'Apple Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'tap_first'  => __( 'Please tap the Apple Pay button to authorize the payment first.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'authorized' => __( '✓ Apple Pay authorized. Place your order to complete the payment.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            ],
        ];
    }
}

/**
 * Apple Pay Express button for the block-based Cart and Checkout.
 *
 * Mirrors the Google Pay express block: registers a dedicated express payment
 * method that reuses the gateway's express AJAX endpoints
 * (easyauthnet_applepay_express_quote / easyauthnet_applepay_express_pay plus
 * easyauthnet_applepay_validate), which create the order server-side and
 * redirect to the order-received page.
 */
final class EASYAUTHNET_AuthorizeNet_ApplePay_Express_Block_Support extends EASYAUTHNET_Abstract_AuthorizeNet_Block_Support {
    protected $name = 'easyauthnet_authorizenet_applepay_express';

    protected function build_gateway() {
        return $this->gateway_from_registry( 'easyauthnet_authorizenet_applepay', 'EASYAUTHNET_AuthorizeNet_ApplePay_Gateway' );
    }

    /**
     * Active only when Apple Pay is available and at least one express
     * placement is enabled in the gateway settings.
     *
     * @return bool
     */
    public function is_active() {
        if ( ! $this->gateway || ! $this->gateway->is_available() ) {
            return false;
        }

        $locations = isset( $this->gateway->express_locations ) ? (array) $this->gateway->express_locations : [];

        return ! empty( $locations );
    }

    public function get_payment_method_script_handles() {
        wp_register_script(
            'easyauthnet-authorizenet-blocks-applepay-express',
            EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL . 'assets/js/blocks/authorizenet-applepay-express.js',
            [
                'wp-element',
                'wp-html-entities',
                'wp-data',
                'wc-settings',
                'wc-blocks-registry',
            ],
            EASYAUTHNET_AUTHORIZENET_VERSION,
            true
        );

        return [ 'easyauthnet-authorizenet-blocks-applepay-express' ];
    }

    public function get_payment_method_data() {
        $gateway = $this->gateway;

        $main_settings = $this->get_main_settings();
        $debug         = ( isset( $main_settings['debug'] ) && 'yes' === $main_settings['debug'] )
            || ( isset( $gateway->debug ) && 'yes' === $gateway->debug )
            || ( defined( 'WP_DEBUG' ) && WP_DEBUG );

        $country = ( function_exists( 'WC' ) && WC()->countries )
            ? WC()->countries->get_base_country()
            : substr( (string) get_option( 'woocommerce_default_country', 'US' ), 0, 2 );

        $needs_shipping = ( function_exists( 'WC' ) && WC()->cart ) ? WC()->cart->needs_shipping() : false;

        return [
            'title'             => $gateway->title,
            'description'       => $gateway->description,
            'merchantName'      => $gateway->applepay_merchant_name,
            'currency'          => get_woocommerce_currency(),
            'countryCode'       => $country,
            'supportedNetworks' => $gateway->get_supported_networks(),
            'ajax_url'          => admin_url( 'admin-ajax.php' ),
            'nonce'             => wp_create_nonce( 'easyauthnet_applepay_express' ),
            'debug'             => $debug ? 1 : 0,
            'needs_shipping'    => $needs_shipping ? 1 : 0,
            'total'             => ( function_exists( 'WC' ) && WC()->cart ) ? wc_format_decimal( WC()->cart->total, 2 ) : '0.00',
            'locations'         => array_values( (array) $gateway->express_locations ),
            'button'            => [
                'label'  => $gateway->express_button_label,
                'color'  => $gateway->express_button_color,
                'shape'  => $gateway->express_button_shape,
                'width'  => $gateway->express_button_width,
                'height' => (int) $gateway->express_button_height_opt,
            ],
            'supports'          => [ 'features' => $gateway->supports ],
            'i18n'              => [
                'failed'      => __( 'Apple Pay Express could not be started. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'not_ready'   => __( 'Apple Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'no_shipping' => __( 'No shipping methods are available for this address.', 'payment-gateway-for-authorize-net-for-woocommerce' ),
                'processing'  => __( 'Processing your order…', 'payment-gateway-for-authorize-net-for-woocommerce' ),
            ],
        ];
    }
}

add_action( 'woocommerce_blocks_payment_method_type_registration', function ( $registry ) {
    if ( ! class_exists( 'Automattic\\WooCommerce\\Blocks\\Payments\\Integrations\\AbstractPaymentMethodType' ) ) {
        return;
    }

    $registry->register( new EASYAUTHNET_AuthorizeNet_Card_Block_Support() );
    $registry->register( new EASYAUTHNET_AuthorizeNet_Echeck_Block_Support() );
    $registry->register( new EASYAUTHNET_AuthorizeNet_GooglePay_Block_Support() );
    $registry->register( new EASYAUTHNET_AuthorizeNet_GooglePay_Express_Block_Support() );
    $registry->register( new EASYAUTHNET_AuthorizeNet_ApplePay_Block_Support() );
    $registry->register( new EASYAUTHNET_AuthorizeNet_ApplePay_Express_Block_Support() );
} );
