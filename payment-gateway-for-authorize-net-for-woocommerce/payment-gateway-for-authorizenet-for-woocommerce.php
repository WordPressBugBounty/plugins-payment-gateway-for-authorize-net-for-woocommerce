<?php

/**
 * Plugin Name: Payment Gateway for Authorize.net for WooCommerce
 * Plugin URI: https://wordpress.org/plugins/payment-gateway-for-authorize-net-for-woocommerce/
 * Description: Accept secure credit card payments with Authorize.Net. Supports Subscriptions, Accept.js, Refunds, Saved Cards, and Checkout Blocks.
 * Author: easypayment
 * Author URI: https://profiles.wordpress.org/easypayment/
 * Version: 1.0.34
 * Requires at least: 5.6
 * Tested up to: 7.2
 * Requires PHP: 7.4
 * Text Domain: payment-gateway-for-authorize-net-for-woocommerce
 * Domain Path: /languages/
 * WC requires at least: 6.0
 * WC tested up to: 11.3.1
 * Requires Plugins: woocommerce
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */
if (!defined('ABSPATH'))
    exit;

if (!defined('EASYAUTHNET_AUTHORIZENET_VERSION')) {
    define('EASYAUTHNET_AUTHORIZENET_VERSION', '1.0.34');
}
define('EASYAUTHNET_AUTHORIZENET_PLUGIN_FILE', __FILE__);
define('EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH', plugin_dir_path(__FILE__));
define('EASYAUTHNET_AUTHORIZENET_PLUGIN_ASSET_URL', plugin_dir_url(__FILE__));
if (!defined('EASYAUTHNET_AUTHORIZENET_PLUGIN_DIR')) {
    define('EASYAUTHNET_AUTHORIZENET_PLUGIN_DIR', dirname(__FILE__));
}
if (!defined('EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID')) {
    define('EASYAUTHNET_AUTHORIZENET_CUSTOMER_PROFILE_ID', '_easyauthnet_authorizenet_customer_profile_id');
}
if (!defined('EASYAUTHNET_AUTHORIZENET_BASENAME')) {
    define('EASYAUTHNET_AUTHORIZENET_BASENAME', plugin_basename(__FILE__));
}
require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'payment-gateway-for-authorizenet-for-woocommerce-admin.php';
add_action('plugins_loaded', 'easyauthnet_authorizenet_init');
add_filter('woocommerce_payment_gateways', 'easyauthnet_woocommerce_payment_gateways', 10, 1);
add_filter('plugin_action_links_' . plugin_basename(__FILE__), 'easyauthnet_authorizenet_plugin_action_links');
add_filter('plugin_row_meta', 'easyauthnet_authorizenet_plugin_meta_links', 10, 2);
add_action('rest_api_init', function () {
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-webhook-handler.php';
    register_rest_route('easyauthnet-authorizenet/v1', '/webhook', [
        'methods' => 'POST',
        'callback' => ['EASYAUTHNET_AuthorizeNet_Webhook_Handler', 'handle'],
        // Webhook must be publicly accessible – Authorize.Net does not send authenticated requests.
        'permission_callback' => '__return_true', // Public access
    ]);
});

add_action('admin_init', 'easyauthnet_authorizenet_maybe_run_upgrade');

/**
 * One-time housekeeping after the plugin is updated.
 *
 * Today it re-syncs the Authorize.Net webhook subscription. 1.0.23 added the
 * fraud-review events, and those only reach Authorize.Net when the gateway
 * settings are saved - a store that never re-saves them would keep the old
 * event list and never be told that a held payment was approved or declined.
 */
function easyauthnet_authorizenet_maybe_run_upgrade() {
    $option = 'easyauthnet_authorizenet_installed_version';

    if (get_option($option) === EASYAUTHNET_AUTHORIZENET_VERSION) {
        return;
    }

    // Nothing is stamped while WooCommerce is inactive: the gateway is not
    // running, and the sync should happen on the first admin page load where
    // it is, rather than being recorded as done and skipped forever.
    if (!class_exists('EASYAUTHNET_AuthorizeNet_API_Handler')) {
        return;
    }

    // Stamped before the work, not after: one attempt per version, so a store
    // whose credentials or connection are down does not retry this on every
    // admin page load. Saving the gateway settings runs the same sync.
    update_option($option, EASYAUTHNET_AUTHORIZENET_VERSION);

    try {
        // Adds the missing event types to the webhook the store already has.
        // It never registers a new one, so an update cannot leave a store with
        // two webhooks delivering everything twice.
        EASYAUTHNET_AuthorizeNet_API_Handler::sync_webhook_event_types();
    } catch (Throwable $e) {
        // Housekeeping must never break wp-admin.
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning(
                    'Webhook re-sync after update failed: ' . $e->getMessage(),
                    ['source' => 'easyauthnet-authorizenet']
            );
        }
    }
}

function easyauthnet_activate_authorized_for_woocommerce() {
    set_transient('easyauthnet_authorized_for_woocommerce_redirect', true, 30);
}

register_activation_hook(__FILE__, 'easyauthnet_activate_authorized_for_woocommerce');

add_filter('woocommerce_order_actions', function ($actions) {
    // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotPrefixed -- This is WC global variable.
    global $theorder;
    if ($theorder instanceof WC_Order) {
        $order = $theorder;
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This is a read-only check on admin screen; nonce verification happens on action trigger.
    } elseif (isset($_REQUEST['post'])) {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Safe usage in filter context.
        $order_id = absint($_REQUEST['post']);
        $order = wc_get_order($order_id);
    } else {
        return $actions;
    }
    // A transaction still held for review by Authorize.Net's fraud filters
    // cannot be captured: it has to be approved in the Merchant Interface first,
    // and offering the action here would only produce an API error.
    $held_for_review = $order && $order->get_meta('_easyauthnet_authorize_net_held_for_review') === 'yes';
    if (!$held_for_review && $order && $order->get_payment_method() === 'easyauthnet_authorizenet' && $order->get_status() === 'on-hold' && $order->get_meta('_easyauthnet_authorize_net_auth_transaction_id')) {
        $actions['easyauthnet_capture_authorized_payment'] = __('Capture Authorized Payment', 'payment-gateway-for-authorize-net-for-woocommerce');
    }
    return $actions;
}, 20);

// Init after WooCommerce is loaded
function easyauthnet_authorizenet_init() {
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }
    if (!class_exists('WC_Payment_Gateway_CC')) {
        return;
    }
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-easyauthnet-subscription-helper.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-echeck-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-googlepay-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-applepay-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-api-handler.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-webhook-status.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-preorders-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-funnelkit-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-funnelkit-upsell-authorizenet.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-checkoutwc-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-w3tc-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-recaptcha-controller.php';
}

function easyauthnet_woocommerce_payment_gateways($gateways) {
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-easyauthnet-subscription-helper.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-echeck-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-googlepay-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-api-handler.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-webhook-status.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-preorders-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-funnelkit-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-funnelkit-upsell-authorizenet.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-checkoutwc-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-w3tc-compat.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-easy-payment-authorizenet-applepay-gateway.php';
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/class-recaptcha-controller.php';
    $gateways[] = 'EASYAUTHNET_AuthorizeNet_Gateway';
    $gateways[] = 'EASYAUTHNET_AuthorizeNet_ECheck_Gateway';
    $gateways[] = 'EASYAUTHNET_AuthorizeNet_GooglePay_Gateway';
    $gateways[] = 'EASYAUTHNET_AuthorizeNet_ApplePay_Gateway';
    return $gateways;
}

/**
 * Serve the Apple Pay domain-association file.
 *
 * Apple verifies store domains by fetching
 * /.well-known/apple-developer-merchantid-domain-association (newer accounts
 * download the file with a .txt suffix, and Apple fetches whichever path the
 * verification flow used, so both are answered). Registered from the main
 * plugin file because this must work on a plain front-end request where the
 * WooCommerce gateway registry has not been built.
 */
function easyauthnet_applepay_serve_domain_association() {
    // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Path compared against fixed strings only.
    $request_uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';
    if ('' === $request_uri) {
        return;
    }

    $path = (string) wp_parse_url($request_uri, PHP_URL_PATH);
    $path = untrailingslashit($path);

    $targets = [
        '/.well-known/apple-developer-merchantid-domain-association',
        '/.well-known/apple-developer-merchantid-domain-association.txt',
    ];

    // Support subdirectory installs: compare against the path's tail.
    $matched = false;
    foreach ($targets as $target) {
        if (substr($path, -strlen($target)) === $target) {
            $matched = true;
            break;
        }
    }

    if (!$matched) {
        return;
    }

    $settings = get_option('woocommerce_easyauthnet_authorizenet_applepay_settings', []);
    $content = isset($settings['domain_association']) ? trim((string) $settings['domain_association']) : '';

    if ('' === $content) {
        // Nothing configured: let WordPress handle the request (a physical
        // file or another plugin may serve it).
        return;
    }

    nocache_headers();
    header('Content-Type: text/plain; charset=utf-8');
    echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Verbatim verification file for Apple; plain text output.
    exit;
}
add_action('parse_request', 'easyauthnet_applepay_serve_domain_association', 0);

/**
 *
 * @param string $active_section Current WC section (gateway id).
 * @param string $active_subtab  Optional subtab for base gateway.
 */
function easyauthnet_authorizenet_render_settings_tabs($active_section, $active_subtab = '') {
    // Keep the current WC tab ("payments" on newer WC, "checkout" on older WC).
    // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen routing.
    $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : 'payments';
    if (!in_array($tab, array('payments', 'checkout'), true)) {
        $tab = 'payments';
    }

    $base = admin_url('admin.php?page=wc-settings&tab=' . $tab);
    $tabs = array(
        array(
            'label' => __('Authorize.Net Connection', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'url' => add_query_arg(array('section' => 'easyauthnet_authorizenet', 'subtab' => 'connection'), $base),
            'active' => ('easyauthnet_authorizenet' === $active_section && 'credit_card' !== $active_subtab),
        ),
        array(
            'label' => __('Credit Card', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'url' => add_query_arg(array('section' => 'easyauthnet_authorizenet', 'subtab' => 'credit_card'), $base),
            'active' => ('easyauthnet_authorizenet' === $active_section && 'credit_card' === $active_subtab),
        ),
        array(
            'label' => __('eCheck (ACH)', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'url' => add_query_arg(array('section' => 'easyauthnet_authorizenet_echeck'), $base),
            'active' => ('easyauthnet_authorizenet_echeck' === $active_section),
        ),
        array(
            'label' => __('Google Pay', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'url' => add_query_arg(array('section' => 'easyauthnet_authorizenet_googlepay'), $base),
            'active' => ('easyauthnet_authorizenet_googlepay' === $active_section),
        ),
        array(
            'label' => __('Apple Pay', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'url' => add_query_arg(array('section' => 'easyauthnet_authorizenet_applepay'), $base),
            'active' => ('easyauthnet_authorizenet_applepay' === $active_section),
        ),
        array(
            'label' => __('Support', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'url' => 'https://wordpress.org/support/plugin/payment-gateway-for-authorize-net-for-woocommerce/',
            'active' => false,
            'target' => '_blank',
        ),
    );

    echo '<h2 class="nav-tab-wrapper wc-nav-tab-wrapper">';
    foreach ($tabs as $t) {
        $classes = 'nav-tab' . (!empty($t['active']) ? ' nav-tab-active' : '');
        $target_attr = !empty($t['target']) ? ' target="' . esc_attr($t['target']) . '" rel="noopener noreferrer"' : '';
        $support_style = !empty($t['target']) ? ' style="color:#2271b1; text-decoration: underline;font-weight: 504;"' : '';

        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Attribute fragments are safely escaped above.
        echo '<a' . $support_style . ' class="' . esc_attr($classes) . '" href="' . esc_url($t['url']) . '"' . $target_attr . '>' . esc_html($t['label']) . '</a>';
    }
    echo '</h2>';
}

add_action('admin_init', 'easyauthnet_authorized_for_woocommerce_redirect_to_settings');

function easyauthnet_authorized_for_woocommerce_redirect_to_settings() {
    if (get_transient('easyauthnet_authorized_for_woocommerce_redirect')) {
        delete_transient('easyauthnet_authorized_for_woocommerce_redirect');
        if (is_admin() && current_user_can('manage_options')) {
            wp_safe_redirect(admin_url('admin.php?page=wc-settings&tab=checkout&section=easyauthnet_authorizenet'));
            exit;
        }
    }
}

function easyauthnet_authorizenet_plugin_action_links($actions) {
    $custom_links = array(
        'settings' => sprintf(
                '<a href="%s">%s</a>',
                admin_url('admin.php?page=wc-settings&tab=checkout&section=easyauthnet_authorizenet'),
                __('Settings', 'payment-gateway-for-authorize-net-for-woocommerce')
        ),
    );
    return array_merge($custom_links, $actions);
}

/**
 * Add plugin meta links under the plugin description.
 */
function easyauthnet_authorizenet_plugin_meta_links($meta, $file) {
    if (plugin_basename(__FILE__) === $file) {
        $meta[] = '<a href="https://wordpress.org/support/plugin/payment-gateway-for-authorize-net-for-woocommerce/">' . __('Community Support', 'payment-gateway-for-authorize-net-for-woocommerce') . '</a>';
        $meta[] = '<a href="https://wordpress.org/support/plugin/payment-gateway-for-authorize-net-for-woocommerce/reviews/#new-post" target="_blank" rel="noopener noreferrer">' . __('Rate this Plugin', 'payment-gateway-for-authorize-net-for-woocommerce') . '</a>';
    }
    return $meta;
}

add_action('before_woocommerce_init', function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('cart_checkout_blocks', __FILE__, true);
    }
});

add_action('woocommerce_blocks_loaded', function () {
    if (!class_exists('Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType')) {
        return;
    }
    // The block-support file registers all payment method types itself via
    // woocommerce_blocks_payment_method_type_registration.
    require_once EASYAUTHNET_AUTHORIZENET_PLUGIN_PATH . 'includes/compatibility/class-block-support.php';
});

/**
 * Per-method currency support.
 *
 * Authorize.Net processes a single currency per merchant account, so each
 * payment method defaults to a safe value: the store's base currency for the
 * credit card method, and USD for Google Pay, Apple Pay and eCheck (ACH). Only currencies
 * that Authorize.Net actually supports are accepted at checkout
 * (see EASYAUTHNET_AuthorizeNet_API_Handler::get_supported_currencies()).
 *
 * Merchants who operate a separate Authorize.Net account per currency can widen
 * the list for a given method using these filters:
 *   - easyauthnet_authorizenet_cc_allowed_currencies
 *   - easyauthnet_authorizenet_googlepay_allowed_currencies
 *   - easyauthnet_authorizenet_applepay_allowed_currencies
 *   - easyauthnet_authorizenet_echeck_allowed_currencies
 *   - easyauthnet_authorizenet_supported_currencies (global Authorize.Net set)
 */
