// Caching/optimization plugins (e.g. W3 Total Cache with non-blocking JS embedding)
// can run this file before jQuery, wp.i18n or our localized params exist. Throwing
// at that point leaves the card form unbound, so checkout posts without a token and
// fails with "Missing or invalid card token". Wait for the dependencies instead.
(function (init) {
    let attempts = 0;
    (function boot() {
        if (window.jQuery && typeof window.easyauthnet_authorizenet_params !== 'undefined') {
            init(window.jQuery);
            return;
        }
        if (++attempts < 600) {
            setTimeout(boot, 100);
        }
    })();
})(function ($) {
    const __ = (text, domain) => (window.wp && window.wp.i18n ? window.wp.i18n.__(text, domain) : text);
    class EPAcceptJsHandler {
        constructor(gatewayId, params) {
            this.gatewayId = gatewayId;
            this.params = params;
            this.debug = params.debug;
            this.tokenGenerated = false;
            this.pendingResolve = null;
            this.pendingReject = null;

            this.cardTypes = {
                visa: /^4/,
                mastercard: /^5[1-5]/,
                amex: /^3[47]/,
                discover: /^6(?:011|5)/,
                diners: /^3(?:0[0-5]|68|69)/,
                jcb: /^(?:2131|1800|35\d{3})/
            };

            this.log('Handler initialized');
            this.attachEventListeners();
        }

        log(message, data = null) {
            if (this.debug) {
                console.log(`[AuthorizeNet] ${message}`, data || '');
        }
        }

        error(message, data = null) {
            if (this.debug) {
                console.error(`[AuthorizeNet] ${message}`, data || '');
        }
        }

        isSelected() {
            return $(`#payment_method_${this.gatewayId}`).is(':checked');
        }

        isUsingSavedToken() {
            const selected = $(`input[name="wc-${this.gatewayId}-payment-token"]:checked`);
            return selected.length && selected.val() !== 'new';
        }

        collectCardData() {
            const expiry = $('.wc-credit-card-form-card-expiry').val().split('/');
            const cardNumber = $('.wc-credit-card-form-card-number').val().replace(/\s+/g, '');

            return {
                cardNumber: cardNumber,
                month: expiry[0]?.trim() || '',
                year: expiry[1]?.trim() || '',
                cardCode: $('.wc-credit-card-form-card-cvc').val(),
                cardType: this.detectCardType(cardNumber),
                last4: cardNumber.slice(-4)
            };
        }

        detectCardType(cardNumber) {
            for (const [type, pattern] of Object.entries(this.cardTypes)) {
                if (pattern.test(cardNumber)) {
                    return type;
                }
            }
            return 'unknown';
        }

        sendToAcceptJs(cardData, form, resolve, reject) {
            this.pendingResolve = resolve;
            this.pendingReject = reject;

            try {
                if (typeof Accept === 'undefined') {
                    throw new Error('Accept.js library not loaded');
                }

                this.log('Dispatching card data to Authorize.Net');
                form.addClass('easyauthnet-authorizenet-submitting');

                Accept.dispatchData(
                        {
                            authData: {
                                clientKey: this.params.client_key,
                                apiLoginID: this.params.login_id
                            },
                            cardData: {
                                cardNumber: cardData.cardNumber,
                                month: cardData.month,
                                year: cardData.year,
                                cardCode: cardData.cardCode
                            }
                        },
                        (response) => {
                    this.handleResponse(response, form, cardData);
                }
                );
            } catch (error) {
                form.removeClass('easyauthnet-authorizenet-submitting');
                this.error('Accept.js error:', error);
                this.showError(__('Card payment could not be started. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                if (reject) {
                    reject(error);
                }
            }
        }

        handleResponse(response, form, cardData) {
            this.log('Received response from Authorize.Net:', response);

            if (response.messages.resultCode === 'Error') {
                const message = response.messages.message[0].text;
                this.showError(message);
                form.removeClass('easyauthnet-authorizenet-submitting');
                if (this.pendingReject) {
                    this.pendingReject(new Error(message));
                }
                return;
            }

            const token = response.opaqueData.dataValue;
            const last4 = cardData.last4;
            const expiry = `${cardData.month}/${cardData.year.slice(-2)}`;
            const cardType = cardData.cardType;

            this.log('Tokenization successful', {
                token: token.substring(0, 10) + '...',
                last4,
                expiry,
                cardType
            });

            this.addHiddenField(form, 'easyauthnet_authorizenet_token', token);
            this.addHiddenField(form, 'easyauthnet_authorizenet_card_last4', last4);
            this.addHiddenField(form, 'easyauthnet_authorizenet_card_expiry', expiry);
            this.addHiddenField(form, 'easyauthnet_authorizenet_card_type', cardType);

            form.removeClass('easyauthnet-authorizenet-submitting');

            if (this.pendingResolve) {
                this.pendingResolve({
                    token,
                    last4,
                    expiry,
                    cardType: cardType || 'unknown'
                });
            }
        }

        addHiddenField(form, name, value) {
            form.find(`input[name="${name}"]`).remove();

            $('<input>')
                    .attr({
                        type: 'hidden',
                        name,
                        id: name,
                        value
                    })
                    .appendTo(form);

            this.log(`Added hidden field ${name}`);
        }

        showError(msg) {
            const $form = $('form.checkout, .woocommerce-notices-wrapper, .woocommerce, .wc-block-components-notices').first();
            if (!$form.length)
                return;

            $form.find('.woocommerce-error').remove();
            $form.prepend(`<ul class="woocommerce-error"><li>${msg}</li></ul>`);

            $('html, body').animate({scrollTop: $form.offset().top - 100}, 500);
        }

        validateCardFields() {
            const num = $('.wc-credit-card-form-card-number').val().trim();
            const exp = $('.wc-credit-card-form-card-expiry').val().trim();
            const cvc = $('.wc-credit-card-form-card-cvc').val().trim();

            if (!num || !exp || !cvc) {
                this.showError(__('Please fill in all card details.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                return false;
            }

            const parts = exp.split('/');
            if (parts.length !== 2 || parts[0].length < 2 || parts[1].length < 2) {
                this.showError(__('Enter a valid expiration date (MM/YY).', 'payment-gateway-for-authorize-net-for-woocommerce'));
                return false;
            }

            const cardType = this.detectCardType(num);
            const requiredCvc = cardType === 'amex' ? 4 : 3;
            if (cvc.length !== requiredCvc) {
                this.showError(__('Enter a valid security code.', 'payment-gateway-for-authorize-net-for-woocommerce'));
                return false;
            }

            return true;
        }

        attachEventListeners() {
            this.ensureSavePaymentMethodEnabled();

            $(document.body).on('updated_checkout payment_method_selected', () => {
                this.ensureSavePaymentMethodEnabled();
            });

            // Checkout failed (e.g. card declined): drop the spent token so the next
            // attempt tokenizes the card again.
            $(document.body).on('checkout_error', () => {
                this.tokenGenerated = false;
                $('form.checkout, form#order_review').find('input[name="easyauthnet_authorizenet_token"]').remove();
            });

            // Classic Checkout
            $('form.checkout, form#order_review').on(`checkout_place_order_${this.gatewayId}`, (e) => {
                const form = $(e.currentTarget);

                if (!this.isSelected() || this.isUsingSavedToken()) {
                    return true;
                }

                // An Accept.js token can be used for one charge only. Let through the
                // submit the token was just made for, then require a fresh one, so a
                // retry after a decline never resends the spent token (E00114).
                if (this.tokenGenerated) {
                    this.tokenGenerated = false;
                    return true;
                }

                e.preventDefault();
                form.addClass('easyauthnet-authorizenet-submitting');
                $('.woocommerce-error').remove();

                if (!this.validateCardFields()) {
                    form.removeClass('easyauthnet-authorizenet-submitting');
                    return false;
                }

                const cardData = this.collectCardData();

                this.sendToAcceptJs(cardData, form, () => {
                    this.tokenGenerated = true;
                    form.removeClass('easyauthnet-authorizenet-submitting');
                    form.trigger('submit');
                }, (error) => {
                    form.removeClass('easyauthnet-authorizenet-submitting');
                    this.error('Accept.js error (classic):', error);
                });

                return false;
            });

            // Checkout Blocks
            $(document.body).on('submit_easyauthnet_authorizenet_form', (e, { resolve, reject }) => {
                const form = $('form.wc-block-checkout__form');
                if (!form.length) {
                    this.error('Checkout form not found');
                    if (reject)
                        reject(new Error('Checkout form not found'));
                    return;
                }

                if (this.tokenGenerated || this.isUsingSavedToken()) {
                    if (resolve)
                        resolve();
                    return;
                }

                form.addClass('easyauthnet-authorizenet-submitting');
                $('.woocommerce-error').remove();

                if (!this.validateCardFields()) {
                    form.removeClass('easyauthnet-authorizenet-submitting');
                    if (reject)
                        reject(new Error('Invalid card details'));
                    return;
                }

                this.sendToAcceptJs(this.collectCardData(), form, resolve, reject);
            });

            // Pay for Order page (e.g. admin-created draft orders paid from My Account).
            // This page submits form#order_review as a normal full-page POST and does NOT
            // load WooCommerce's checkout.js, so the `checkout_place_order_*` event above
            // never fires. Without intercepting the native submit we never tokenize the
            // card, and the server rejects the order with "Missing or invalid card token".
            //
            // The presence of a <form id="order_review"> element is itself the reliable
            // signal for this page: on classic checkout #order_review is a <div> (not a
            // form), and on block checkout the form uses .wc-block-checkout__form. We do
            // NOT gate on the is_order_pay param because it is only localized on the
            // classic enqueue path; on block-checkout stores the params come from the
            // Blocks integration, where the flag is absent and the handler would never bind.
            const payForOrderForm = $('form#order_review');
            if (payForOrderForm.length) {
                this.log('Detected Pay for Order page. Binding submit listener.');

                payForOrderForm.on('submit', (e) => {
                    if (!this.isSelected() || this.isUsingSavedToken()) {
                        return true;
                    }

                    if (this.tokenGenerated) {
                        this.log('Token already generated. Allowing submit.');
                        this.tokenGenerated = false;
                        return true;
                    }

                    e.preventDefault();
                    payForOrderForm.addClass('easyauthnet-authorizenet-submitting');
                    $('.woocommerce-error').remove();

                    if (!this.validateCardFields()) {
                        payForOrderForm.removeClass('easyauthnet-authorizenet-submitting');
                        return false;
                    }

                    const cardData = this.collectCardData();

                    this.sendToAcceptJs(cardData, payForOrderForm, () => {
                        this.tokenGenerated = true;
                        payForOrderForm.removeClass('easyauthnet-authorizenet-submitting');
                        payForOrderForm.trigger('submit');
                    }, (error) => {
                        payForOrderForm.removeClass('easyauthnet-authorizenet-submitting');
                        this.error('Accept.js error (pay for order):', error);
                    });

                    return false;
                });
            }

            // Add Payment Method (My Account)
            const addPaymentForm = $('form#add_payment_method');
            if (addPaymentForm.length) {
                this.log('Detected Add Payment Method page. Binding submit listener.');

                addPaymentForm.on('submit', (e) => {
                    if (!this.isSelected()) {
                        this.log('Payment method not selected. Skipping Accept.js.');
                        return true;
                    }

                    if (this.tokenGenerated) {
                        this.log('Token already generated. Allowing submit.');
                        this.tokenGenerated = false;
                        return true;
                    }

                    e.preventDefault();
                    $('.woocommerce-error').remove();

                    if (!this.validateCardFields()) {
                        return false;
                    }

                    const cardData = this.collectCardData();

                    this.sendToAcceptJs(cardData, addPaymentForm, () => {
                        this.tokenGenerated = true;
                        addPaymentForm.trigger('submit');
                    }, (error) => {
                        this.error('Accept.js error (add payment method):', error);
                        addPaymentForm.removeClass('easyauthnet-authorizenet-submitting');
                    });

                    return false;
                });
            }
        }

        ensureSavePaymentMethodEnabled() {
            if (!this.params?.force_save_payment_method) {
                return;
            }

            const checkbox = $(`#wc-${this.gatewayId}-new-payment-method`);
            if (!checkbox.length) {
                return;
            }

            checkbox.prop('checked', true);
            checkbox.prop('disabled', false);
            checkbox.trigger('change');
        }
    }

    // The Checkout block integration (blocks/authorizenet-card.js) creates its own
    // instance, so the class has to be reachable outside this closure.
    window.EPAcceptJsHandler = EPAcceptJsHandler;

    // Initialize on DOM ready
    $(function () {
        if (typeof easyauthnet_authorizenet_params !== 'undefined') {
            new EPAcceptJsHandler('easyauthnet_authorizenet', easyauthnet_authorizenet_params);
        }
    });
});
