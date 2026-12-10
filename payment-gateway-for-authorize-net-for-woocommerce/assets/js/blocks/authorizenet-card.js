(function () {
  'use strict';

  const common = window.EasyAuthNetAuthorizeNetBlocksCommon;
  if (!common) return;

  const { createElement, useEffect, useRef, useState } = wp.element;
  const { __ } = wp.i18n;

  function cardContent(settings) {
    return ({ eventRegistration, emitResponse }) => {
      const { onPaymentProcessing } = eventRegistration;
      const [isProcessing, setIsProcessing] = useState(false);

      const unsubRef = useRef(null);
      const mountedRef = useRef(false);

      // Track mounted state so we don't setState after unmount.
      useEffect(() => {
        mountedRef.current = true;
        return () => {
          mountedRef.current = false;
        };
      }, []);

      // Subscribe only once. WC Blocks can pass new eventRegistration objects on re-renders.
      useEffect(() => {
        if (unsubRef.current) return;

        jQuery(document.body).trigger('wc-credit-card-form-init');

        unsubRef.current = onPaymentProcessing(async () => {
          if (mountedRef.current) setIsProcessing(true);
          const form = jQuery('form.wc-block-checkout__form');
          try {
            if (typeof window.EPAcceptJsHandler !== 'function') {
              throw new Error(__('Card payment could not be started. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            const handler = new window.EPAcceptJsHandler('easyauthnet_authorizenet', window.easyauthnet_authorizenet_params || {});

            const recaptchaToken = window.easyauthnetGetRecaptchaToken
              ? await window.easyauthnetGetRecaptchaToken()
              : '';

            const savedToken = jQuery('input[name="wc-easyauthnet_authorizenet-payment-token"]:checked').val();
            if (savedToken && savedToken !== 'new') {
              return {
                type: emitResponse.responseTypes.SUCCESS,
                meta: {
                  paymentMethodData: {
                    easyauthnet_authorizenet_use_saved_token: savedToken,
                    'wc-easyauthnet_authorizenet-new-payment-method': false,
                    easyauthnet_recaptcha_token: recaptchaToken,
                  },
                },
              };
            }

            if (!handler.validateCardFields()) {
              throw new Error(__('Please check your card details and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            const cardData = handler.collectCardData();
            const { token = '', last4 = '', expiry = '', cardType = 'unknown' } = await new Promise((resolve, reject) =>
              handler.sendToAcceptJs(cardData, form, resolve, reject)
            );

            return {
              type: emitResponse.responseTypes.SUCCESS,
              meta: {
                paymentMethodData: {
                  easyauthnet_authorizenet_token: token,
                  easyauthnet_authorizenet_card_last4: last4,
                  easyauthnet_authorizenet_card_expiry: expiry,
                  easyauthnet_authorizenet_card_type: cardType,
                  'wc-easyauthnet_authorizenet-new-payment-method': false,
                  easyauthnet_recaptcha_token: recaptchaToken,
                },
              },
            };
          } catch (error) {
            return {
              type: emitResponse.responseTypes.ERROR,
              message:
                error.message || __('Payment processing failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            };
          } finally {
            if (mountedRef.current) setIsProcessing(false);
            form.removeClass('easyauthnet-authorizenet-submitting');
          }
        });

        return () => {
          if (unsubRef.current) {
            try {
              unsubRef.current();
            } catch (e) {
              // ignore
            }
            unsubRef.current = null;
          }
        };
      }, []);

      return createElement(
        'div',
        {
          id: 'wc-easyauthnet_authorizenet-form',
          className: `wc-credit-card-form wc-payment-form ${isProcessing ? 'processing' : ''}`,
        },
        createElement(
          'div',
          { className: 'easyauthnet_authorizenet-field full-width' },
          createElement('label', { htmlFor: 'easyauthnet_authorizenet-card-number' }, __('Card number', 'payment-gateway-for-authorize-net-for-woocommerce')),
          createElement('input', {
            id: 'easyauthnet_authorizenet-card-number',
            className: 'input-text wc-credit-card-form-card-number unknown',
            type: 'tel',
            inputMode: 'numeric',
            autoComplete: 'cc-number',
            placeholder: '•••• •••• •••• ••••',
            disabled: isProcessing,
          })
        ),
        createElement(
          'div',
          { className: 'easyauthnet_authorizenet-field half-width' },
          createElement('label', { htmlFor: 'easyauthnet_authorizenet-card-expiry' }, __('Expiration date', 'payment-gateway-for-authorize-net-for-woocommerce')),
          createElement('input', {
            id: 'easyauthnet_authorizenet-card-expiry',
            className: 'input-text wc-credit-card-form-card-expiry',
            type: 'tel',
            inputMode: 'numeric',
            autoComplete: 'cc-exp',
            placeholder: 'MM / YY',
            disabled: isProcessing,
          })
        ),
        createElement(
          'div',
          { className: 'easyauthnet_authorizenet-field half-width' },
          createElement('label', { htmlFor: 'easyauthnet_authorizenet-card-cvc' }, __('Security code', 'payment-gateway-for-authorize-net-for-woocommerce')),
          createElement('input', {
            id: 'easyauthnet_authorizenet-card-cvc',
            className: 'input-text wc-credit-card-form-card-cvc',
            type: 'tel',
            inputMode: 'numeric',
            autoComplete: 'off',
            maxLength: 4,
            placeholder: 'CVV',
            disabled: isProcessing,
          })
        )
      );
    };
  }

  function cardSupports(settings) {
    return settings.supports || {};
  }

  common.registerIfConfigured('easyauthnet_authorizenet', 'easyauthnet_authorizenet_data', {
    content: (settings) => cardContent(settings),
    supports: cardSupports,
  });
})();
