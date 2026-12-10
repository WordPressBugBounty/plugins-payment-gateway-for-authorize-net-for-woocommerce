var $ = jQuery;

(function ($) {
    'use strict';

    $(document).ready(function () {
        const $deactivationModal = $(".easyauthnet-deactivation-Modal");
        if ($deactivationModal.length) {
            new AuthorizeNetModal($deactivationModal);
        }

        // Handle deactivation without reason
        $("#easyauthnet-deactivation-no-reason").on("click", function (e) {
            e.preventDefault();

            $('.easyauthnet-deactivation-Modal').block({
                message: null,
                overlayCSS: { background: '#fff', opacity: 0.6 }
            });

            const $link = $(this);
            const url = $link.attr("href");

            const data = {
                action: 'easy_authorizenet_send_deactivation',
                nonce: (window.authorizenet_feedback_form_ajax_data && authorizenet_feedback_form_ajax_data.nonce) ? authorizenet_feedback_form_ajax_data.nonce : '',
                reason: 'reason-other',
                reason_details: 'other'
            };

            $.post(ajaxurl, data).always(function () {
                window.location.replace(url);
            });
        });

        // Handle deactivation with reason (Mixpanel tracking)
        $("#easyauthnet-mixpanel-send-deactivation").on("click", function (e) {
            e.preventDefault();

            $('.easyauthnet-deactivation-Modal').block({
                message: null,
                overlayCSS: { background: '#fff', opacity: 0.6 }
            });

            const $button  = $('#easyauthnet-mixpanel-send-deactivation');
            const selected = $("input[name='reason']:checked");
            const reason   = selected.val();
            const reasonDetails = selected
                .siblings('.easyauthnet-deactivation-Modal-fieldHidden')
                .find('textarea')
                .val();

            if (!reason) {
                alert("Please select a reason before deactivating.");
                return;
            }

            $button.prop('disabled', true).css({
                cursor: 'not-allowed',
                opacity: '0.6'
            });

            const data = {
                action: 'easy_authorizenet_send_deactivation',
                nonce: (window.authorizenet_feedback_form_ajax_data && authorizenet_feedback_form_ajax_data.nonce) ? authorizenet_feedback_form_ajax_data.nonce : '',
                reason: reason,
                reason_details: reasonDetails || ''
            };

            $.post(ajaxurl, data).always(function () {
                window.location.replace($button.attr("href"));
            });
        });
    });

    class AuthorizeNetModal {
        constructor($elem) {
            this.$elem         = $elem;
            this.$overlay      = $('.easyauthnet-deactivation-Modal-overlay', $elem);

            this.$radio        = $('input[name=reason]', $elem);
            this.$closer       = $('.easyauthnet-deactivation-Modal-close, .easyauthnet-deactivation-Modal-cancel', $elem);
            this.$returnBtn    = $('.easyauthnet-deactivation-Modal-return', $elem);
            this.$opener       = $('.plugins [data-slug="payment-gateway-for-authorize-net-for-woocommerce"] .deactivate');

            this.$question     = $('.easyauthnet-deactivation-Modal-question', $elem);
            this.$button       = $('.button-primary', $elem);
            this.$title        = $('.easyauthnet-deactivation-Modal-header h2', $elem);
            this.$textFields   = $('input[type=text], textarea', $elem);
            this.$hiddenReason = $('#deactivation-reason', $elem);
            this.$hiddenDetails= $('#deactivation-details', $elem);

            this.titleText     = this.$title.text();

            this.bindEvents();
        }

        bindEvents() {
            this.$opener.on("click", (e) => {
                e.preventDefault();
                this.open();
            });

            this.$closer.on("click", (e) => {
                e.preventDefault();
                this.close();
            });

            this.$elem.on("keyup", (event) => {
                if (event.keyCode === 27) { // ESC
                    this.close();
                }
            });

            this.$returnBtn.on("click", (e) => {
                e.preventDefault();
                this.returnToQuestion();
            });

            this.$radio.on("change", (e) => {
                this.change($(e.currentTarget));
            });

            this.$textFields.on("keyup", (e) => {
                const value = $(e.currentTarget).val();
                this.$hiddenDetails.val(value);

                if (value !== '') {
                    this.$button.removeClass('deactivation-isDisabled').removeAttr("disabled");
                } else {
                    this.$button.addClass('deactivation-isDisabled').attr("disabled", true);
                }
            });
        }

        change($elem) {
            this.$hiddenReason.val($elem.val());
            this.$hiddenDetails.val('');
            this.$textFields.val('');

            $('.easyauthnet-deactivation-Modal-fieldHidden', this.$elem)
                .removeClass('deactivation-isOpen');
            $('.easyauthnet-deactivation-Modal-hidden', this.$elem)
                .removeClass('deactivation-isOpen');

            const $field = $elem.siblings('.easyauthnet-deactivation-Modal-fieldHidden');
            if ($field.length) {
                $field.addClass('deactivation-isOpen');
                $field.find('textarea').focus();
                this.$button.addClass('deactivation-isDisabled').attr("disabled", true);
            } else {
                this.$button.removeClass('deactivation-isDisabled').removeAttr("disabled");
            }
        }

        returnToQuestion() {
            $('.easyauthnet-deactivation-Modal-fieldHidden, .easyauthnet-deactivation-Modal-hidden', this.$elem)
                .removeClass('deactivation-isOpen');

            this.$question.addClass('deactivation-isOpen');
            this.$returnBtn.removeClass('deactivation-isOpen');
            this.$title.text(this.titleText);

            this.$hiddenReason.val('');
            this.$hiddenDetails.val('');
            this.$radio.prop('checked', false);

            this.$button.addClass('deactivation-isDisabled').attr("disabled", true);
        }

        open() {
            this.$elem.show();
            $('.easyauthnet-deactivation-Modal-overlay').show();
            localStorage.setItem('deactivation-hash', '');
        }

        close() {
            this.returnToQuestion();
            this.$elem.hide();
            $('.easyauthnet-deactivation-Modal-overlay').hide();
        }
    }

})(jQuery);
