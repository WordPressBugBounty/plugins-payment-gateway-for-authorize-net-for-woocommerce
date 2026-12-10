(function () {
  'use strict';

  const common = window.EasyAuthNetAuthorizeNetBlocksCommon;
  if (!common) return;

  const { createElement, useEffect, useRef, useState } = wp.element;
  const { __ } = wp.i18n;

  function echeckContent(settings) {
    return ({ eventRegistration, emitResponse }) => {
      const { onPaymentProcessing } = eventRegistration;
      const [isProcessing, setIsProcessing] = useState(false);

      const unsubRef = useRef(null);
      const mountedRef = useRef(false);

      useEffect(() => {
        mountedRef.current = true;
        return () => {
          mountedRef.current = false;
        };
      }, []);

      useEffect(() => {
        if (unsubRef.current) return;

        unsubRef.current = onPaymentProcessing(async () => {
          if (mountedRef.current) setIsProcessing(true);
          const form = jQuery('form.wc-block-checkout__form');
          try {
            if (typeof window.EPAcceptJsEcheckHandler !== 'function') {
              throw new Error(__('Bank payment could not be started. Please refresh the page and try again.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            const handler = new window.EPAcceptJsEcheckHandler(
              'easyauthnet_authorizenet_echeck',
              window.easyauthnet_authorizenet_params || {}
            );

            const data = handler.collectBankData();
            if (!handler.validateBankFields(data)) {
              throw new Error(__('Please fill in all bank details.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            const { token = '', descriptor = '' } = await new Promise((resolve, reject) =>
              handler.sendToAcceptJs(data, form, resolve, reject)
            );
            if (!token) {
              throw new Error(__('Payment tokenization failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            const recaptchaToken = window.easyauthnetGetRecaptchaToken
              ? await window.easyauthnetGetRecaptchaToken()
              : '';

            return {
              type: emitResponse.responseTypes.SUCCESS,
              meta: {
                paymentMethodData: {
                  easyauthnet_authorizenet_echeck_token: token,
                  // Forward the descriptor Accept.js returned, as the classic form does;
                  // without it the server assumes INAPP.CHECK and Authorize.Net answers
                  // Error 153 (Unable to decrypt data) for a PAYMENT-descriptor token.
                  easyauthnet_authorizenet_echeck_descriptor: descriptor,
                  easyauthnet_authorizenet_echeck_nonce: settings.nonce || '',
                  easyauthnet_recaptcha_token: recaptchaToken,
                },
              },
            };
          } catch (error) {
            return {
              type: emitResponse.responseTypes.ERROR,
              message:
                error.message ||
                __('Payment processing failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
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
    id: 'wc-easyauthnet_authorizenet_echeck-echeck-form', // ✅ match Classic fieldset id
    className: `wc-payment-form ${isProcessing ? 'processing' : ''}`,
  },

  createElement(
    'p',
    { className: 'form-row form-row-wide' },
    createElement('label', { htmlFor: 'easyauthnet_echeck_name' }, __('Name on Account', 'payment-gateway-for-authorize-net-for-woocommerce')),
    createElement('input', { id: 'easyauthnet_echeck_name', type: 'text', className: 'input-text', disabled: isProcessing })
  ),

  // ✅ make these match Classic classes
  createElement(
    'p',
    { className: 'form-row form-row-first' },
    createElement('label', { htmlFor: 'easyauthnet_echeck_routing' }, __('Routing Number', 'payment-gateway-for-authorize-net-for-woocommerce')),
    createElement('input', { id: 'easyauthnet_echeck_routing', type: 'tel', className: 'input-text', inputMode: 'numeric', disabled: isProcessing, placeholder: '9 digits' })
  ),
  createElement(
    'p',
    { className: 'form-row form-row-last' },
    createElement('label', { htmlFor: 'easyauthnet_echeck_account' }, __('Account Number', 'payment-gateway-for-authorize-net-for-woocommerce')),
    createElement('input', { id: 'easyauthnet_echeck_account', type: 'tel', className: 'input-text', inputMode: 'numeric', disabled: isProcessing })
  ),

  createElement(
    'p',
    { className: 'form-row form-row-wide' },
    createElement('label', { htmlFor: 'easyauthnet_echeck_type' }, __('Account Type', 'payment-gateway-for-authorize-net-for-woocommerce')),
    createElement(
      'select',
      { id: 'easyauthnet_echeck_type', className: 'select', disabled: isProcessing },
      createElement('option', { value: 'checking' }, __('Checking', 'payment-gateway-for-authorize-net-for-woocommerce')),
      createElement('option', { value: 'savings' }, __('Savings', 'payment-gateway-for-authorize-net-for-woocommerce')),
      createElement('option', { value: 'businessChecking' }, __('Business checking', 'payment-gateway-for-authorize-net-for-woocommerce'))
    )
  )
);



    };
  }

  function supports(settings) {
    return settings.supports || {};
  }

  common.registerIfConfigured('easyauthnet_authorizenet_echeck', 'easyauthnet_authorizenet_echeck_data', {
    content: (settings) => echeckContent(settings),
    supports,
  });
})();
