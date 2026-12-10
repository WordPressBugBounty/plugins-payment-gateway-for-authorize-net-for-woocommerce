<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Webhook health check shown on the Connection settings tab.
 *
 * Merchants had no way to tell whether Authorize.Net webhooks actually reach
 * the store: a moved domain, a disabled (inactive) webhook, a wrong Signature
 * Key or a firewall blocking /wp-json/ all fail silently, and the first sign is
 * orders that never leave "on hold". This class checks every link in that chain,
 * sends a real test notification through Authorize.Net, and repairs the
 * subscription in one click.
 */
class EASYAUTHNET_AuthorizeNet_Webhook_Status extends EASYAUTHNET_AuthorizeNet_API_Handler {

    const OPTION_LAST_RECEIVED = 'easyauthnet_anet_webhook_last_received';
    const OPTION_LAST_REJECTED = 'easyauthnet_anet_webhook_last_rejected';
    const NONCE_ACTION = 'easyauthnet_webhook_status';

    public static function register_hooks(): void {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        add_action('wp_ajax_easyauthnet_webhook_status', [__CLASS__, 'ajax']);
    }

    /* ------------------------------------------------------------------
     * Records written by the webhook handler
     * ------------------------------------------------------------------ */

    public static function record_received(string $event_type, string $notification_id, string $environment): void {
        update_option(self::OPTION_LAST_RECEIVED, [
            'time'            => time(),
            'event_type'      => $event_type,
            'notification_id' => $notification_id,
            'environment'     => $environment,
        ], false);
    }

    public static function record_rejected(string $reason, string $environment): void {
        update_option(self::OPTION_LAST_REJECTED, [
            'time'        => time(),
            'reason'      => $reason,
            'environment' => $environment,
        ], false);
    }

    /* ------------------------------------------------------------------
     * Authorize.Net REST helpers
     * ------------------------------------------------------------------ */

    public static function get_webhook_url(): string {
        return home_url('/wp-json/easyauthnet-authorizenet/v1/webhook');
    }

    protected static function reset_settings(): void {
        // Settings are cached statically; re-read them so a check right after a
        // save (or an environment switch) uses the current credentials.
        self::$api_login_id = null;
        self::init_settings();
    }

    protected static function is_sandbox(): bool {
        return self::$environment === 'sandbox';
    }

    protected static function option_key(): string {
        return self::is_sandbox() ? 'easyauthnet_anet_webhook_id_sandbox' : 'easyauthnet_anet_webhook_id_live';
    }

    /**
     * @return array{code:int, body:mixed, error:string}
     */
    protected static function rest(string $method, string $path, $body = null): array {
        $base = self::is_sandbox() ? 'https://apitest.authorize.net/rest/v1' : 'https://api.authorize.net/rest/v1';
        $args = [
            'method'  => $method,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => 'Basic ' . base64_encode(self::$api_login_id . ':' . self::$transaction_key),
                'User-Agent'    => 'WooCommerce-Easy-Payment-AuthorizeNet/' . EASYAUTHNET_AUTHORIZENET_VERSION,
            ],
            'timeout' => 20,
        ];
        if ($body !== null) {
            $args['body'] = wp_json_encode($body);
        }
        $response = wp_remote_request($base . $path, $args);
        if (is_wp_error($response)) {
            return ['code' => 0, 'body' => null, 'error' => $response->get_error_message()];
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $parsed = json_decode(wp_remote_retrieve_body($response), true);
        $error = '';
        if ($code < 200 || $code >= 300) {
            $error = is_array($parsed) && !empty($parsed['message']) ? (string) $parsed['message'] : '';
            if ($error === '' && is_array($parsed) && !empty($parsed['error']['message'])) {
                $error = (string) $parsed['error']['message'];
            }
            if ($error === '') {
                /* translators: %d: HTTP status code */
                $error = sprintf(__('Authorize.Net returned HTTP %d.', 'payment-gateway-for-authorize-net-for-woocommerce'), $code);
            }
        }
        return ['code' => $code, 'body' => $parsed, 'error' => $error];
    }

    protected static function normalize_url(string $url): string {
        return untrailingslashit(strtolower(preg_replace('#^https?://(www\.)?#i', '', trim($url))));
    }

    /** Webhooks on the account that point at this site. */
    protected static function find_webhooks_for_site(array $webhooks): array {
        $target = self::normalize_url(self::get_webhook_url());
        return array_values(array_filter($webhooks, function ($w) use ($target) {
            return is_array($w) && isset($w['url']) && self::normalize_url((string) $w['url']) === $target;
        }));
    }

    protected static function is_public_host(): bool {
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        if ($host === '' || $host === 'localhost') {
            return false;
        }
        foreach (['.localhost', '.local', '.test', '.invalid', '.example'] as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return false;
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        }
        return true;
    }

    /* ------------------------------------------------------------------
     * Diagnostics
     * ------------------------------------------------------------------ */

    /**
     * Run every check and return a list of
     * ['state' => ok|warning|error|info, 'label' => ..., 'detail' => ...].
     */
    public static function get_checks(): array {
        self::reset_settings();
        $checks = [];
        $env_label = self::is_sandbox() ? __('Sandbox', 'payment-gateway-for-authorize-net-for-woocommerce') : __('Live', 'payment-gateway-for-authorize-net-for-woocommerce');

        if (!self::$api_login_id || !self::$transaction_key) {
            $checks[] = [
                'state'  => 'error',
                'label'  => __('API credentials', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: %s: Sandbox or Live */
                'detail' => sprintf(__('Enter and save your %s API Login ID and Transaction Key first.', 'payment-gateway-for-authorize-net-for-woocommerce'), $env_label),
            ];
            return $checks;
        }

        // 1. Signature Key.
        $checks[] = self::$signature_key
            ? ['state' => 'ok', 'label' => __('Signature Key', 'payment-gateway-for-authorize-net-for-woocommerce'), 'detail' => __('Set. Used to verify that notifications really come from Authorize.Net.', 'payment-gateway-for-authorize-net-for-woocommerce')]
            : ['state' => 'error', 'label' => __('Signature Key', 'payment-gateway-for-authorize-net-for-woocommerce'), 'detail' => __('Missing. Every notification is rejected without it. Generate one in the Merchant Interface under Account → Settings → API Credentials & Keys, paste it above and save.', 'payment-gateway-for-authorize-net-for-woocommerce')];

        // 2. Site reachable from the internet.
        if (!self::is_public_host()) {
            $checks[] = [
                'state'  => 'warning',
                'label'  => __('Public URL', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'detail' => __('This site runs on a local or private address, so Authorize.Net cannot deliver notifications to it.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ];
        }

        // 3. Registration on Authorize.Net.
        $list = self::rest('GET', '/webhooks');
        if ($list['error'] !== '') {
            $checks[] = [
                'state'  => 'error',
                'label'  => __('Authorize.Net connection', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: %s: error message */
                'detail' => sprintf(__('Could not read your webhooks: %s', 'payment-gateway-for-authorize-net-for-woocommerce'), $list['error']),
            ];
            return array_merge($checks, self::get_delivery_checks(null));
        }

        $all = is_array($list['body']) ? $list['body'] : [];
        $stored_id = (string) get_option(self::option_key(), '');
        $mine = self::find_webhooks_for_site($all);
        $webhook = null;
        foreach ($all as $w) {
            if (is_array($w) && $stored_id !== '' && isset($w['webhookId']) && (string) $w['webhookId'] === $stored_id) {
                $webhook = $w;
                break;
            }
        }
        if (!$webhook && $mine) {
            $webhook = $mine[0];
        }

        if (!$webhook) {
            $checks[] = [
                'state'  => 'error',
                'label'  => __('Webhook registered', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: %s: Sandbox or Live */
                'detail' => sprintf(__('No webhook for this site exists in your %s Authorize.Net account. Click "Repair webhook" to create it.', 'payment-gateway-for-authorize-net-for-woocommerce'), $env_label),
            ];
            return array_merge($checks, self::get_delivery_checks(null));
        }

        $webhook_id = (string) $webhook['webhookId'];
        $checks[] = [
            'state'  => ($webhook_id === $stored_id) ? 'ok' : 'warning',
            'label'  => __('Webhook registered', 'payment-gateway-for-authorize-net-for-woocommerce'),
            'detail' => ($webhook_id === $stored_id)
                /* translators: %s: webhook ID */
                ? sprintf(__('Webhook %s exists in your Authorize.Net account.', 'payment-gateway-for-authorize-net-for-woocommerce'), $webhook_id)
                /* translators: %s: webhook ID */
                : sprintf(__('Webhook %s points to this site but the plugin is not linked to it. Click "Repair webhook".', 'payment-gateway-for-authorize-net-for-woocommerce'), $webhook_id),
        ];

        if (count($mine) > 1) {
            $checks[] = [
                'state'  => 'warning',
                'label'  => __('Duplicate webhooks', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: %d: number of webhooks */
                'detail' => sprintf(__('%d webhooks point to this site, so each notification arrives more than once. Delete the extras in the Merchant Interface under Account → Settings → Webhooks.', 'payment-gateway-for-authorize-net-for-woocommerce'), count($mine)),
            ];
        }

        // 4. Active.
        $status = strtolower((string) ($webhook['status'] ?? ''));
        $checks[] = $status === 'active'
            ? ['state' => 'ok', 'label' => __('Webhook status', 'payment-gateway-for-authorize-net-for-woocommerce'), 'detail' => __('Active.', 'payment-gateway-for-authorize-net-for-woocommerce')]
            : ['state' => 'error', 'label' => __('Webhook status', 'payment-gateway-for-authorize-net-for-woocommerce'), 'detail' => __('Inactive. Authorize.Net stops sending notifications to a webhook after repeated failed deliveries. Fix the cause below, then click "Repair webhook" to reactivate it.', 'payment-gateway-for-authorize-net-for-woocommerce')];

        // 5. URL matches this site.
        $remote_url = (string) ($webhook['url'] ?? '');
        if ($remote_url !== self::get_webhook_url()) {
            $checks[] = [
                'state'  => self::normalize_url($remote_url) === self::normalize_url(self::get_webhook_url()) ? 'warning' : 'error',
                'label'  => __('Webhook URL', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: 1: URL registered at Authorize.Net, 2: expected URL */
                'detail' => sprintf(__('Registered as %1$s but this site expects %2$s (the site address may have changed). Click "Repair webhook".', 'payment-gateway-for-authorize-net-for-woocommerce'), $remote_url, self::get_webhook_url()),
            ];
        } else {
            $checks[] = ['state' => 'ok', 'label' => __('Webhook URL', 'payment-gateway-for-authorize-net-for-woocommerce'), 'detail' => $remote_url];
        }

        // 6. Event types.
        $current = isset($webhook['eventTypes']) && is_array($webhook['eventTypes']) ? $webhook['eventTypes'] : [];
        $missing_core = array_values(array_diff(self::get_core_webhook_event_types(), $current));
        $missing_fraud = array_values(array_diff(self::get_fraud_webhook_event_types(), $current));
        if ($missing_core) {
            $checks[] = [
                'state'  => 'error',
                'label'  => __('Event types', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: %s: list of event types */
                'detail' => sprintf(__('Missing: %s. Click "Repair webhook".', 'payment-gateway-for-authorize-net-for-woocommerce'), implode(', ', $missing_core)),
            ];
        } elseif ($missing_fraud) {
            $checks[] = [
                'state'  => 'warning',
                'label'  => __('Event types', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: %s: list of event types */
                'detail' => sprintf(__('Fraud review events are not subscribed (%s), so orders held for review will not update on their own. This needs the Advanced Fraud Detection Suite on your account; click "Repair webhook" to try adding them.', 'payment-gateway-for-authorize-net-for-woocommerce'), implode(', ', $missing_fraud)),
            ];
        } else {
            $checks[] = ['state' => 'ok', 'label' => __('Event types', 'payment-gateway-for-authorize-net-for-woocommerce'), 'detail' => __('All events the plugin handles are subscribed.', 'payment-gateway-for-authorize-net-for-woocommerce')];
        }

        return array_merge($checks, self::get_delivery_checks($webhook_id));
    }

    /** What actually arrived here, and what Authorize.Net says it delivered. */
    protected static function get_delivery_checks(?string $webhook_id): array {
        $checks = [];
        $env = self::$environment;

        $rejected = get_option(self::OPTION_LAST_REJECTED);
        $received = get_option(self::OPTION_LAST_RECEIVED);
        $rejected = (is_array($rejected) && ($rejected['environment'] ?? '') === $env) ? $rejected : null;
        $received = (is_array($received) && ($received['environment'] ?? '') === $env) ? $received : null;

        if ($received) {
            $checks[] = [
                'state'  => 'ok',
                'label'  => __('Last notification received', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: 1: time ago, 2: event type */
                'detail' => sprintf(__('%1$s ago (%2$s), signature verified.', 'payment-gateway-for-authorize-net-for-woocommerce'), human_time_diff((int) $received['time']), $received['event_type'] !== '' ? $received['event_type'] : '-'),
            ];
        } else {
            $checks[] = [
                'state'  => 'info',
                'label'  => __('Last notification received', 'payment-gateway-for-authorize-net-for-woocommerce'),
                'detail' => __('None recorded yet. Click "Send test notification" to check delivery end to end.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            ];
        }

        if ($rejected && (!$received || (int) $rejected['time'] > (int) $received['time'])) {
            $checks[] = [
                'state'  => 'error',
                'label'  => __('Last rejected notification', 'payment-gateway-for-authorize-net-for-woocommerce'),
                /* translators: 1: time ago, 2: reason */
                'detail' => sprintf(__('%1$s ago: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'), human_time_diff((int) $rejected['time']), $rejected['reason']),
            ];
        }

        if ($webhook_id) {
            $history = self::rest('GET', '/notifications?offset=0&limit=100');
            if ($history['error'] === '' && is_array($history['body'])) {
                $items = $history['body']['_embedded']['notifications'] ?? [];
                $failed = 0;
                $pending = 0;
                $delivered = 0;
                foreach ((array) $items as $n) {
                    if (!is_array($n) || (string) ($n['webhookId'] ?? '') !== $webhook_id) {
                        continue;
                    }
                    $s = strtolower((string) ($n['deliveryStatus'] ?? ''));
                    if ($s === 'failed') {
                        $failed++;
                    } elseif ($s === 'retrypending') {
                        $pending++;
                    } elseif ($s === 'delivered') {
                        $delivered++;
                    }
                }
                if ($failed || $pending) {
                    $checks[] = [
                        'state'  => 'error',
                        'label'  => __('Recent deliveries', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        /* translators: 1: failed count, 2: retry pending count, 3: delivered count */
                        'detail' => sprintf(__('Authorize.Net reports %1$d failed and %2$d retrying (%3$d delivered) among its recent notifications. Something is blocking requests to /wp-json/ — check security plugins, firewalls (e.g. Cloudflare, Wordfence), maintenance mode or basic auth.', 'payment-gateway-for-authorize-net-for-woocommerce'), $failed, $pending, $delivered),
                    ];
                } elseif ($delivered) {
                    $checks[] = [
                        'state'  => 'ok',
                        'label'  => __('Recent deliveries', 'payment-gateway-for-authorize-net-for-woocommerce'),
                        /* translators: %d: delivered count */
                        'detail' => sprintf(__('Authorize.Net reports %d recent notifications delivered, none failed.', 'payment-gateway-for-authorize-net-for-woocommerce'), $delivered),
                    ];
                }
            }
        }

        return $checks;
    }

    /* ------------------------------------------------------------------
     * Actions
     * ------------------------------------------------------------------ */

    /**
     * Create the webhook if missing, or reactivate it, point it at this site and
     * add any missing event types. Never removes event types a store added.
     *
     * @return array{success:bool, message:string}
     */
    public static function repair(): array {
        self::reset_settings();
        if (!self::$api_login_id || !self::$transaction_key) {
            return ['success' => false, 'message' => __('Enter and save your API credentials first.', 'payment-gateway-for-authorize-net-for-woocommerce')];
        }

        $list = self::rest('GET', '/webhooks');
        if ($list['error'] !== '') {
            return ['success' => false, 'message' => $list['error']];
        }
        $all = is_array($list['body']) ? $list['body'] : [];
        $stored_id = (string) get_option(self::option_key(), '');

        $webhook = null;
        foreach ($all as $w) {
            if (is_array($w) && $stored_id !== '' && (string) ($w['webhookId'] ?? '') === $stored_id) {
                $webhook = $w;
                break;
            }
        }
        if (!$webhook) {
            $mine = self::find_webhooks_for_site($all);
            $webhook = $mine ? $mine[0] : null;
        }

        if (!$webhook) {
            delete_option(self::option_key());
            self::register_webhook();
            $new_id = (string) get_option(self::option_key(), '');
            return $new_id !== ''
                /* translators: %s: webhook ID */
                ? ['success' => true, 'message' => sprintf(__('Webhook %s created.', 'payment-gateway-for-authorize-net-for-woocommerce'), $new_id)]
                : ['success' => false, 'message' => __('Authorize.Net did not create the webhook. Enable Debug Mode and check WooCommerce → Status → Logs for the reason.', 'payment-gateway-for-authorize-net-for-woocommerce')];
        }

        $webhook_id = (string) $webhook['webhookId'];
        $current = isset($webhook['eventTypes']) && is_array($webhook['eventTypes']) ? $webhook['eventTypes'] : [];

        $put = function (array $required) use ($webhook_id, $current) {
            return self::rest('PUT', '/webhooks/' . rawurlencode($webhook_id), [
                'url'        => self::get_webhook_url(),
                'eventTypes' => array_values(array_unique(array_merge($current, $required))),
                'status'     => 'active',
            ]);
        };

        $result = $put(self::get_required_webhook_event_types());
        $note = '';
        if ($result['error'] !== '') {
            // Fraud events need the Advanced Fraud Detection Suite; never let them
            // block the reactivation of captures, voids and refunds.
            $result = $put(self::get_core_webhook_event_types());
            $note = ' ' . __('Fraud review events could not be added (the account may not have the Advanced Fraud Detection Suite).', 'payment-gateway-for-authorize-net-for-woocommerce');
        }
        if ($result['error'] !== '') {
            self::log(__METHOD__, 'Webhook repair failed', ['webhook_id' => $webhook_id, 'error' => $result['error']]);
            return ['success' => false, 'message' => $result['error']];
        }

        update_option(self::option_key(), $webhook_id);
        self::log(__METHOD__, 'Webhook repaired', ['webhook_id' => $webhook_id]);
        /* translators: %s: webhook ID */
        return ['success' => true, 'message' => sprintf(__('Webhook %s is active, points to this site and has the required events.', 'payment-gateway-for-authorize-net-for-woocommerce'), $webhook_id) . $note];
    }

    /**
     * Ask Authorize.Net to send a test notification to the webhook.
     *
     * @return array{success:bool, message:string, started?:int}
     */
    public static function send_test(): array {
        self::reset_settings();
        if (!self::$api_login_id || !self::$transaction_key) {
            return ['success' => false, 'message' => __('Enter and save your API credentials first.', 'payment-gateway-for-authorize-net-for-woocommerce')];
        }
        $webhook_id = (string) get_option(self::option_key(), '');
        if ($webhook_id === '') {
            return ['success' => false, 'message' => __('No webhook is registered yet. Click "Repair webhook" first.', 'payment-gateway-for-authorize-net-for-woocommerce')];
        }
        $started = time();
        $result = self::rest('POST', '/webhooks/' . rawurlencode($webhook_id) . '/pings');
        if ($result['error'] !== '') {
            // Authorize.Net delivers the test while the request is open and
            // fails it when the site does not answer 200. If it got here but was
            // refused, the handler recorded why - that is the useful answer.
            $seen = self::poll($started);
            if ($seen['state'] === 'rejected') {
                return ['success' => false, 'message' => $seen['message']];
            }
            if ($result['code'] >= 400 && $result['code'] < 500) {
                return ['success' => false, 'message' => sprintf(
                    /* translators: 1: webhook URL, 2: Authorize.Net error message */
                    __('Authorize.Net could not deliver the test notification to %1$s. Check that the site is publicly reachable and that nothing (security plugin, firewall, CDN, maintenance mode, password protection) blocks POST requests to that URL. If the webhook is inactive, click "Repair webhook" first. Authorize.Net said: %2$s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                    self::get_webhook_url(),
                    $result['error']
                )];
            }
            return ['success' => false, 'message' => sprintf(
                /* translators: %s: error message */
                __('Authorize.Net could not send the test: %s', 'payment-gateway-for-authorize-net-for-woocommerce'),
                $result['error']
            )];
        }
        return ['success' => true, 'started' => $started, 'message' => __('Test sent. Waiting for it to arrive…', 'payment-gateway-for-authorize-net-for-woocommerce')];
    }

    /** Did a notification arrive (or get rejected) since $since? */
    public static function poll(int $since): array {
        self::reset_settings();
        $env = self::$environment;
        $received = get_option(self::OPTION_LAST_RECEIVED);
        if (is_array($received) && ($received['environment'] ?? '') === $env && (int) $received['time'] >= $since) {
            return ['state' => 'received', 'message' => __('Test notification received and its signature verified. Webhooks are working.', 'payment-gateway-for-authorize-net-for-woocommerce')];
        }
        $rejected = get_option(self::OPTION_LAST_REJECTED);
        if (is_array($rejected) && ($rejected['environment'] ?? '') === $env && (int) $rejected['time'] >= $since) {
            /* translators: %s: reason */
            return ['state' => 'rejected', 'message' => sprintf(__('The test reached this site but was rejected: %s', 'payment-gateway-for-authorize-net-for-woocommerce'), $rejected['reason'])];
        }
        return ['state' => 'waiting'];
    }

    /* ------------------------------------------------------------------
     * Admin UI
     * ------------------------------------------------------------------ */

    public static function render_checks_html(array $checks): string {
        $icons = ['ok' => 'yes-alt', 'warning' => 'warning', 'error' => 'dismiss', 'info' => 'info'];
        $html = '<ul class="easyauthnet-webhook-checks">';
        foreach ($checks as $c) {
            $state = isset($icons[$c['state']]) ? $c['state'] : 'info';
            $html .= '<li class="is-' . esc_attr($state) . '"><span class="dashicons dashicons-' . esc_attr($icons[$state]) . '"></span>'
                . '<strong>' . esc_html($c['label']) . '</strong> '
                . '<span class="easyauthnet-webhook-detail">' . esc_html($c['detail']) . '</span></li>';
        }
        return $html . '</ul>';
    }

    public static function render_panel(): string {
        ob_start();
        ?>
        <div class="easyauthnet-webhook-panel">
            <p class="description">
                <?php esc_html_e('Authorize.Net sends notifications to this URL when a payment is captured, voided, refunded or reviewed for fraud, so orders stay in sync with the Merchant Interface.', 'payment-gateway-for-authorize-net-for-woocommerce'); ?>
            </p>
            <p><code class="easyauthnet-webhook-url"><?php echo esc_html(self::get_webhook_url()); ?></code></p>
            <div class="easyauthnet-webhook-results" aria-live="polite">
                <p class="easyauthnet-webhook-placeholder"><?php esc_html_e('Click "Check webhook" to see whether notifications reach this store.', 'payment-gateway-for-authorize-net-for-woocommerce'); ?></p>
            </div>
            <div class="easyauthnet-webhook-message" aria-live="polite"></div>
            <p class="easyauthnet-webhook-actions">
                <button type="button" class="button button-secondary" data-webhook-action="check"><?php esc_html_e('Check webhook', 'payment-gateway-for-authorize-net-for-woocommerce'); ?></button>
                <button type="button" class="button button-secondary" data-webhook-action="test"><?php esc_html_e('Send test notification', 'payment-gateway-for-authorize-net-for-woocommerce'); ?></button>
                <button type="button" class="button button-secondary" data-webhook-action="repair"><?php esc_html_e('Repair webhook', 'payment-gateway-for-authorize-net-for-woocommerce'); ?></button>
                <span class="spinner"></span>
            </p>
            <p class="description"><?php esc_html_e('Checks use the saved settings – save your changes first.', 'payment-gateway-for-authorize-net-for-woocommerce'); ?></p>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public static function ajax(): void {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error(['message' => __('You are not allowed to do this.', 'payment-gateway-for-authorize-net-for-woocommerce')], 403);
        }
        $task = isset($_POST['task']) ? sanitize_key(wp_unslash($_POST['task'])) : 'check';

        switch ($task) {
            case 'repair':
                $r = self::repair();
                wp_send_json_success([
                    'ok'      => $r['success'],
                    'message' => $r['message'],
                    'html'    => self::render_checks_html(self::get_checks()),
                ]);
                break;
            case 'test':
                $r = self::send_test();
                wp_send_json_success(['ok' => $r['success'], 'message' => $r['message'], 'started' => $r['started'] ?? 0]);
                break;
            case 'poll':
                $since = isset($_POST['since']) ? absint(wp_unslash($_POST['since'])) : 0;
                wp_send_json_success(self::poll($since));
                break;
            case 'check':
            default:
                wp_send_json_success(['html' => self::render_checks_html(self::get_checks())]);
        }
    }
}

EASYAUTHNET_AuthorizeNet_Webhook_Status::register_hooks();
