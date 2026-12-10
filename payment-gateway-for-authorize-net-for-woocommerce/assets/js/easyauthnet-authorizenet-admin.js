class EPAuthorizeNetAdmin {
    setupEnvironmentSwitching() {
        const $envSelector = jQuery('#woocommerce_easyauthnet_authorizenet_environment');

        const sandboxFields = [
            '#woocommerce_easyauthnet_authorizenet_sandbox_api_login_id',
            '#woocommerce_easyauthnet_authorizenet_sandbox_transaction_key',
            '#woocommerce_easyauthnet_authorizenet_sandbox_signature_key'
        ].map(sel => jQuery(sel).closest('tr'));

        const liveFields = [
            '#woocommerce_easyauthnet_authorizenet_live_api_login_id',
            '#woocommerce_easyauthnet_authorizenet_live_transaction_key',
            '#woocommerce_easyauthnet_authorizenet_live_signature_key'
        ].map(sel => jQuery(sel).closest('tr'));

        const toggleFields = () => {
            const val = ($envSelector.val() || '').toLowerCase();
            const isSandbox = (val === 'sandbox' || val === 'test');
            (isSandbox ? sandboxFields : liveFields).forEach($row => $row.show());
            (isSandbox ? liveFields : sandboxFields).forEach($row => $row.hide());
        };

        $envSelector.on('change', toggleFields);
        toggleFields(); // initial
    }

    setupCollapsibles() {
        const headerSel  = 'h3.easyauthnet-authorizenet-collapsible-section';
        const storageKey = 'easyauthnet_last_opened_section';
        const updateSections = () => {
            const $headers = jQuery(headerSel);
            const isSingle = $headers.length === 1;
            $headers.each((_, el) => {
                const $el = jQuery(el);
                $el.removeClass('active');
                $el.nextUntil(headerSel).hide();
            });
            const lastId = localStorage.getItem(storageKey);
            if (lastId) {
                const $last = jQuery(`#${lastId}`);
                if ($last.length) {
                    $last.addClass('active').nextUntil(headerSel).show();
                    return;
                }
            }
            if (isSingle) {
                return;
            }
            const $first = $headers.first();
            if ($first.length) {
                $first.addClass('active').nextUntil(headerSel).show();
                if ($first.attr('id')) {
                    localStorage.setItem(storageKey, $first.attr('id'));
                }
            }
        };

        jQuery(headerSel).on('click', function () {
            const $this = jQuery(this);
            const isActive = $this.hasClass('active');
            jQuery(`${headerSel}.active`).removeClass('active').nextUntil(headerSel).hide();
            if (!isActive) {
                $this.addClass('active').nextUntil(headerSel).show();
                if ($this.attr('id')) {
                    localStorage.setItem(storageKey, $this.attr('id'));
                }
            } else {
                localStorage.removeItem(storageKey);
            }
        });

        updateSections();
    }

    setupCopyAndRegister() {
        jQuery(document).on('click', '.easyauthnet-register-btn', function () {
            const url = jQuery(this).data('url');
            if (url) window.open(url, '_blank');
        });

        jQuery(document).on('click', '.easyauthnet-copy-link', function () {
            const $btn = jQuery(this);
            const link = $btn.data('link');
            if (!link) return;

            navigator.clipboard.writeText(link).then(() => {
                $btn.text('Copied!').prop('disabled', true);
                setTimeout(() => {
                    $btn.text('Copy Link').prop('disabled', false);
                }, 1500);
            });
        });
    }

    setupWebhookStatus() {
        const $panel = jQuery('.easyauthnet-webhook-panel');
        if (!$panel.length || typeof window.easyauthnetWebhook === 'undefined') {
            return;
        }
        const cfg = window.easyauthnetWebhook;
        const $results = $panel.find('.easyauthnet-webhook-results');
        const $message = $panel.find('.easyauthnet-webhook-message');
        const $buttons = $panel.find('[data-webhook-action]');
        const $spinner = $panel.find('.spinner');

        const busy = (on) => {
            $buttons.prop('disabled', on);
            $spinner.toggleClass('is-active', on);
        };
        const say = (text, state) => {
            $message.empty();
            if (text) {
                jQuery('<div class="notice inline"><p></p></div>')
                    .addClass('notice-' + (state || 'info'))
                    .find('p').text(text).end()
                    .appendTo($message);
            }
        };
        const request = (task, extra) => jQuery.post(cfg.ajaxUrl, Object.assign({
            action: 'easyauthnet_webhook_status',
            nonce: cfg.nonce,
            task: task
        }, extra || {}));
        const fail = () => {
            busy(false);
            say(cfg.i18n.error, 'error');
        };

        const check = () => {
            busy(true);
            $results.html('<p>' + cfg.i18n.checking + '</p>');
            return request('check').done((res) => {
                if (res && res.success) {
                    $results.html(res.data.html);
                }
            }).fail(fail).always(() => busy(false));
        };

        const poll = (since, deadline) => {
            request('poll', {since: since}).done((res) => {
                const data = res && res.success ? res.data : {};
                if (data.state === 'received') {
                    busy(false);
                    say(data.message, 'success');
                    check();
                } else if (data.state === 'rejected') {
                    busy(false);
                    say(data.message, 'error');
                    check();
                } else if (Date.now() < deadline) {
                    setTimeout(() => poll(since, deadline), 3000);
                } else {
                    busy(false);
                    say(cfg.i18n.timeout, 'warning');
                }
            }).fail(fail);
        };

        $buttons.on('click', function () {
            const task = jQuery(this).data('webhook-action');
            say('');
            if (task === 'check') {
                check();
                return;
            }
            busy(true);
            if (task === 'repair') {
                $results.html('<p>' + cfg.i18n.repairing + '</p>');
                request('repair').done((res) => {
                    if (res && res.success) {
                        say(res.data.message, res.data.ok ? 'success' : 'error');
                        $results.html(res.data.html);
                    }
                }).fail(fail).always(() => busy(false));
                return;
            }
            request('test').done((res) => {
                if (!res || !res.success || !res.data.ok) {
                    busy(false);
                    say(res && res.data ? res.data.message : cfg.i18n.error, 'error');
                    return;
                }
                say(res.data.message, 'info');
                poll(res.data.started, Date.now() + 60000);
            }).fail(fail);
        });

        // Run the check the first time the section is opened (or now, if it is open).
        const $header = $panel.closest('table').prevAll('h3.easyauthnet-authorizenet-collapsible-section').first();
        let checked = false;
        const maybeCheck = () => {
            if (!checked && $panel.is(':visible')) {
                checked = true;
                check();
            }
        };
        $header.on('click', () => setTimeout(maybeCheck, 0));
        maybeCheck();
    }

    hideEmptyTables() {
        document.querySelectorAll('table.form-table').forEach((table) => {
            if (table.querySelectorAll('tr').length === 0) {
                table.style.display = 'none';
            }
        });
    }
}

jQuery(document).ready(function () {
    const admin = new EPAuthorizeNetAdmin();
    admin.setupEnvironmentSwitching();
    admin.setupCollapsibles();
    admin.setupCopyAndRegister();
    admin.setupWebhookStatus();
});

document.addEventListener('DOMContentLoaded', function () {
    const admin = new EPAuthorizeNetAdmin();
    admin.hideEmptyTables();
});
