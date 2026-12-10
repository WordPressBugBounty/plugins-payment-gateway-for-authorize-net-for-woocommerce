// Wait for jQuery, wp.i18n and our localized params rather than throwing when a
// caching/optimization plugin runs this file early (see acceptjs-handler.js).
(function (init) {
    let attempts = 0;
    (function boot() {
        if (window.jQuery && typeof window.easyauthnet_authorizenet_echeck_params !== 'undefined') {
            init(window.jQuery);
            return;
        }
        if (++attempts < 600) {
            setTimeout(boot, 100);
        }
    })();
})(function ($) {
    const __ = (text, domain) => (window.wp && window.wp.i18n ? window.wp.i18n.__(text, domain) : text);

    class EPAcceptJsEcheckHandler {
        constructor(gatewayId, params) {
            this.gatewayId = gatewayId;
            this.params = params;
            this.debug = !!params.debug;
            this.tokenGenerated = false;
            this.pendingResolve = null;
            this.pendingReject = null;

            this.attachEventListeners();
            this.log('eCheck handler initialized');
        }

        log(message, data = null) {
            if (this.debug) {
                // eslint-disable-next-line no-console
                console.log(`[AuthorizeNet][eCheck] ${message}`, data || '');
            }
        }

        error(message, data = null) {
            if (this.debug) {
                // eslint-disable-next-line no-console
                console.error(`[AuthorizeNet][eCheck] ${message}`, data || '');
            }
        }

        isSelected() {
            return $(`#payment_method_${this.gatewayId}`).is(':checked');
        }

        collectBankData() {
            return {
                nameOnAccount: $('#easyauthnet_echeck_name').val().trim(),
                routingNumber: $('#easyauthnet_echeck_routing').val().replace(/\s+/g, ''),
                accountNumber: $('#easyauthnet_echeck_account').val().replace(/\s+/g, ''),
                accountType: $('#easyauthnet_echeck_type').val(),
                echeckType: 'WEB'
            };
        }

        validateBankFields(data) {
            if (!data.nameOnAccount || !data.routingNumber || !data.accountNumber || !data.accountType) {
                this.showError(__('Please fill in all bank details.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                return false;
            }

            // Basic length validation (not exhaustive)
            if (data.routingNumber.length < 6) {
                this.showError(__('Please enter a valid routing number.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                return false;
            }
            if (data.accountNumber.length < 4) {
                this.showError(__('Please enter a valid account number.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                return false;
            }

            return true;
        }

        addHiddenField(form, name, value) {
            form.find(`input[name="${name}"]`).remove();
            $('<input>').attr({ type: 'hidden', name, id: name, value }).appendTo(form);
        }

        showError(msg) {
            const $form = $('form.checkout, .woocommerce-notices-wrapper, .woocommerce, .wc-block-components-notices').first();
            if (!$form.length) {
                return;
            }

            $form.find('.woocommerce-error').remove();
            $form.prepend(`<ul class="woocommerce-error"><li>${msg}</li></ul>`);
            $('html, body').animate({ scrollTop: $form.offset().top - 100 }, 500);
        }

        sendToAcceptJs(bankData, form, resolve, reject) {
            this.pendingResolve = resolve;
            this.pendingReject = reject;

            try {
                if (typeof Accept === 'undefined') {
                    throw new Error('Accept.js library not loaded');
                }

                this.log('Dispatching bank data to Authorize.Net');
                form.addClass('easyauthnet-authorizenet-submitting');

                Accept.dispatchData(
                    {
                        authData: {
                            clientKey: this.params.client_key,
                            apiLoginID: this.params.login_id
                        },
                        bankData: {
                            nameOnAccount: bankData.nameOnAccount,
                            routingNumber: bankData.routingNumber,
                            accountNumber: bankData.accountNumber,
                            accountType: bankData.accountType,
                            echeckType: bankData.echeckType
                        }
                    },
                    (response) => {
                        this.handleResponse(response, form);
                    }
                );
            } catch (err) {
                form.removeClass('easyauthnet-authorizenet-submitting');
                this.error('Accept.js error', err);
                this.showError(__('Bank payment could not be started. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                if (reject) {
                    reject(err);
                }
            }
        }

        handleResponse(response, form) {
            this.log('Received response from Authorize.Net', response);

            if (response?.messages?.resultCode === 'Error') {
                const message = response?.messages?.message?.[0]?.text || __('Payment tokenization failed.', 'payment-gateway-for-authorize-net-for-woocommerce');
                this.showError(message);
                form.removeClass('easyauthnet-authorizenet-submitting');
                if (this.pendingReject) {
                    this.pendingReject(new Error(message));
                }
                return;
            }

            const token = response?.opaqueData?.dataValue || '';
            const descriptor = response?.opaqueData?.dataDescriptor || '';
            if (!token) {
                const message = __('Payment tokenization failed.', 'payment-gateway-for-authorize-net-for-woocommerce');
                this.showError(message);
                form.removeClass('easyauthnet-authorizenet-submitting');
                if (this.pendingReject) {
                    this.pendingReject(new Error(message));
                }
                return;
            }

            this.addHiddenField(form, 'easyauthnet_authorizenet_echeck_token', token);
            if (descriptor) {
                this.addHiddenField(form, 'easyauthnet_authorizenet_echeck_descriptor', descriptor);
            }
            form.removeClass('easyauthnet-authorizenet-submitting');

            if (this.pendingResolve) {
                this.pendingResolve({ token, descriptor });
            }
        }

        attachEventListeners() {
            // Classic checkout
            $('form.checkout, form#order_review').on(`checkout_place_order_${this.gatewayId}`, (e) => {
                const form = $(e.currentTarget);

                if (!this.isSelected()) {
                    return true;
                }

                // Accept.js tokens are single-use: let through the submit this token
                // was made for, then require a fresh one for any retry.
                if (this.tokenGenerated) {
                    this.tokenGenerated = false;
                    return true;
                }

                e.preventDefault();
                $('.woocommerce-error').remove();

                const data = this.collectBankData();
                if (!this.validateBankFields(data)) {
                    return false;
                }

                this.sendToAcceptJs(data, form, () => {
                    this.tokenGenerated = true;
                    form.trigger('submit');
                }, (err) => {
                    this.error('Accept.js error (classic)', err);
                });

                return false;
            });

            // Pay for Order page (e.g. admin-created draft orders paid from My Account).
            // This page submits form#order_review as a normal full-page POST and does NOT
            // load WooCommerce's checkout.js, so the `checkout_place_order_*` event above
            // never fires. Intercept the native submit so the bank account is tokenized
            // before the order is placed. The presence of <form id="order_review"> is the
            // reliable signal here; we do not gate on is_order_pay because it is absent on
            // block-checkout stores (where params come from the Blocks integration).
            const payForOrderForm = $('form#order_review');
            if (payForOrderForm.length) {
                payForOrderForm.on('submit', (e) => {
                    if (!this.isSelected()) {
                        return true;
                    }

                    if (this.tokenGenerated) {
                        this.tokenGenerated = false;
                        return true;
                    }

                    e.preventDefault();
                    $('.woocommerce-error').remove();

                    const data = this.collectBankData();
                    if (!this.validateBankFields(data)) {
                        return false;
                    }

                    this.sendToAcceptJs(data, payForOrderForm, () => {
                        this.tokenGenerated = true;
                        payForOrderForm.trigger('submit');
                    }, (err) => {
                        this.error('Accept.js error (pay for order)', err);
                    });

                    return false;
                });
            }

            // If customer changes gateway, or checkout fails (e.g. a decline), reset
            // the token flag so the next attempt tokenizes again.
            $(document.body).on('change', 'input[name="payment_method"]', () => {
                this.tokenGenerated = false;
                $('form.checkout, form#order_review').find('input[name="easyauthnet_authorizenet_echeck_token"]').remove();
            });
            $(document.body).on('checkout_error', () => {
                this.tokenGenerated = false;
                $('form.checkout, form#order_review').find('input[name="easyauthnet_authorizenet_echeck_token"]').remove();
            });
        }
    }

    // The Checkout block integration (blocks/authorizenet-echeck.js) creates its own
    // instance, so the class has to be reachable outside this closure.
    window.EPAcceptJsEcheckHandler = EPAcceptJsEcheckHandler;

    $(function () {
        if (typeof easyauthnet_authorizenet_echeck_params === 'undefined') {
            return;
        }
        new EPAcceptJsEcheckHandler('easyauthnet_authorizenet_echeck', easyauthnet_authorizenet_echeck_params);
    });
});
