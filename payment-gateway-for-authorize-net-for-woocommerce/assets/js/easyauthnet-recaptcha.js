(function ($) {
    'use strict';

    var params = window.easyauthnet_recaptcha_params || {};
    if (!params.site_key) {
        return;
    }

    /**
     * Fetch a fresh reCAPTCHA v3 token. Exposed globally so the Blocks
     * payment methods can reuse it. Resolves to '' when grecaptcha is
     * unavailable (server-side verification will then reject the payment).
     */
    window.easyauthnetGetRecaptchaToken = function () {
        return new Promise(function (resolve) {
            var settled = false;
            var done = function (token) {
                if (!settled) {
                    settled = true;
                    resolve(token || '');
                }
            };

            // Never hang checkout: if grecaptcha is missing, half-loaded, or
            // slow, resolve empty after 5s and let the server decide.
            setTimeout(function () {
                done('');
            }, 5000);

            if (typeof grecaptcha === 'undefined' || !grecaptcha.execute) {
                done('');
                return;
            }

            try {
                grecaptcha.ready(function () {
                    grecaptcha
                        .execute(params.site_key, { action: params.action })
                        .then(done, function () {
                            done('');
                        });
                });
            } catch (e) {
                done('');
            }
        });
    };

    // Classic checkout integration. Tokens are single-use and short-lived, so
    // one is fetched per submit attempt and cleared after any checkout error.
    $(function () {
        var $forms = $('form.checkout');
        if (!$forms.length) {
            return;
        }

        var tokenReady = false;

        function selectedGateway() {
            return $('input[name="payment_method"]:checked').val() || '';
        }

        function isOurGateway() {
            return (params.gateways || []).indexOf(selectedGateway()) !== -1;
        }

        function setToken(form, value) {
            form.find('input[name="' + params.field + '"]').remove();
            $('<input>')
                .attr({ type: 'hidden', name: params.field, value: value })
                .appendTo(form);
        }

        function clearToken() {
            tokenReady = false;
            $('input[name="' + params.field + '"]').remove();
        }

        $forms.on('checkout_place_order', function (e) {
            var form = $(e.currentTarget);

            if (!isOurGateway() || tokenReady) {
                return true;
            }

            window.easyauthnetGetRecaptchaToken().then(function (token) {
                setToken(form, token);
                tokenReady = true;
                form.trigger('submit');
            });

            return false;
        });

        // A failed checkout consumed the token server-side; fetch a new one
        // on the next attempt.
        $(document.body).on('checkout_error', clearToken);
        $(document.body).on('updated_checkout payment_method_selected', function () {
            if (!isOurGateway()) {
                clearToken();
            }
        });
    });
})(jQuery);
