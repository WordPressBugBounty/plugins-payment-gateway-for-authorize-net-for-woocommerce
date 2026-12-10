(function () {
  const { createElement, useEffect, useState } = wp.element;
  const { getSetting } = wc.wcSettings;
  const { registerPaymentMethod } = wc.wcBlocksRegistry;
  const { decodeEntities } = wp.htmlEntities;
  const { __ } = wp.i18n;

  function base64EncodeUnicode(str) {
    try {
      return btoa(unescape(encodeURIComponent(str)));
    } catch (e) {
      try {
        return btoa(str);
      } catch (err) {
        return '';
      }
    }
  }

  
function getCheckoutTotalMajor() {
  // Returns the checkout total in major currency units (e.g., 10.99).
  let totals = null;

  try {
    if (window.wc && wc.wcBlocksData && wc.wcBlocksData.checkout && typeof wc.wcBlocksData.checkout.getCheckoutTotals === 'function') {
      totals = wc.wcBlocksData.checkout.getCheckoutTotals();
    }
  } catch (e) {}

  // Fallback: Woo Blocks data store.
  if (!totals) {
    try {
      if (window.wp && wp.data && typeof wp.data.select === 'function') {
        const cartStore = wp.data.select('wc/store/cart');
        if (cartStore) {
          if (typeof cartStore.getCartTotals === 'function') {
            totals = cartStore.getCartTotals();
          } else if (typeof cartStore.getCartData === 'function') {
            const cartData = cartStore.getCartData();
            totals = cartData && cartData.totals ? cartData.totals : null;
          }
        }
      }
    } catch (e) {}
  }

  const minor = totals && (totals.total_price ?? totals.totalPrice ?? totals.total);
  const minorNum = Number(minor);
  return Number.isFinite(minorNum) ? (minorNum / 100) : 0;
}

function registerIfConfigured(gatewayId, settingKey, config) {
    const settings = getSetting(settingKey, {});
    if (!settings || !settings.title) return;

    const title = decodeEntities(settings.title || '');
    const description = decodeEntities(settings.description || '');
    const icons = settings.icons || [];

    const label = createElement(
      'span',
      { style: { display: 'inline-flex', alignItems: 'center' } },
      title,
      icons.length
        ? createElement(
            'span',
            { style: { display: 'flex', gap: '4px', marginLeft: '8px' } },
            icons.map((icon, i) =>
              createElement('img', {
                key: `icon-${gatewayId}-${i}`,
                src: icon.src,
                alt: icon.alt || '',
                style: { display: 'inline-block', verticalAlign: 'middle', height: '24px' },
              })
            )
          )
        : null
    );

    registerPaymentMethod({
      name: gatewayId,
      label,
      ariaLabel: settings.ariaLabel || title,
      canMakePayment: () => true,
      content: config.content(settings),
      edit: config.content(settings),
      supports: config.supports(settings),
      paymentMethodId: gatewayId,
    });
  }

  // -----------------------------
  // Card (Accept.js)
  // -----------------------------
  function cardContent(settings) {
    return ({ eventRegistration, emitResponse }) => {
      const { onPaymentProcessing } = eventRegistration;
      const [isProcessing, setIsProcessing] = useState(false);

      useEffect(() => {
        jQuery(document.body).trigger('wc-credit-card-form-init');

        const unsubscribe = onPaymentProcessing(async () => {
          setIsProcessing(true);
          const form = jQuery('form.wc-block-checkout__form');
          const handler = new EPAcceptJsHandler('easyauthnet_authorizenet', window.easyauthnet_authorizenet_params || {});

          try {
            const savedToken = jQuery('input[name="wc-easyauthnet_authorizenet-payment-token"]:checked').val();
            if (savedToken && savedToken !== 'new') {
              return {
                type: emitResponse.responseTypes.SUCCESS,
                meta: {
                  paymentMethodData: {
                    easyauthnet_authorizenet_use_saved_token: savedToken,
                    'wc-easyauthnet_authorizenet-new-payment-method': false,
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
                },
              },
            };
          } catch (error) {
            return {
              type: emitResponse.responseTypes.ERROR,
              message: error.message || __('Payment processing failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            };
          } finally {
            setIsProcessing(false);
            form.removeClass('easyauthnet-authorizenet-submitting');
          }
        });

        return () => unsubscribe();
      }, [onPaymentProcessing, emitResponse.responseTypes]);

      return createElement(
        'div',
        { id: 'wc-easyauthnet_authorizenet-form', className: `wc-credit-card-form wc-payment-form ${isProcessing ? 'processing' : ''}` },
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

  // -----------------------------
  // eCheck (Accept.js bankData)
  // -----------------------------
  function echeckContent(settings) {
    return ({ eventRegistration, emitResponse }) => {
      const { onPaymentProcessing } = eventRegistration;
      const [isProcessing, setIsProcessing] = useState(false);

      useEffect(() => {
        const unsubscribe = onPaymentProcessing(async () => {
          setIsProcessing(true);
          const form = jQuery('form.wc-block-checkout__form');
          const handler = new EPAcceptJsEcheckHandler('easyauthnet_authorizenet_echeck', window.easyauthnet_authorizenet_params || {});

          try {
            const data = handler.collectBankData();
            if (!handler.validateBankFields(data)) {
              throw new Error(__('Please fill in all bank details.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            const { token = '' } = await new Promise((resolve, reject) => handler.sendToAcceptJs(data, form, resolve, reject));
            if (!token) {
              throw new Error(__('Payment tokenization failed.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            return {
              type: emitResponse.responseTypes.SUCCESS,
              meta: {
                paymentMethodData: {
                  easyauthnet_authorizenet_echeck_token: token,
                  easyauthnet_authorizenet_echeck_nonce: settings.nonce || '',
                },
              },
            };
          } catch (error) {
            return {
              type: emitResponse.responseTypes.ERROR,
              message: error.message || __('Payment processing failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            };
          } finally {
            setIsProcessing(false);
            form.removeClass('easyauthnet-authorizenet-submitting');
          }
        });

        return () => unsubscribe();
      }, [onPaymentProcessing, emitResponse.responseTypes]);

      return createElement(
        'div',
        { className: `wc-payment-form ${isProcessing ? 'processing' : ''}` },
        createElement(
          'p',
          { className: 'form-row form-row-wide' },
          createElement('label', { htmlFor: 'easyauthnet_echeck_name' }, __('Name on account', 'payment-gateway-for-authorize-net-for-woocommerce')),
          createElement('input', { id: 'easyauthnet_echeck_name', type: 'text', disabled: isProcessing })
        ),
        createElement(
          'p',
          { className: 'form-row form-row-wide' },
          createElement('label', { htmlFor: 'easyauthnet_echeck_routing' }, __('Routing number', 'payment-gateway-for-authorize-net-for-woocommerce')),
          createElement('input', { id: 'easyauthnet_echeck_routing', type: 'tel', inputMode: 'numeric', disabled: isProcessing })
        ),
        createElement(
          'p',
          { className: 'form-row form-row-wide' },
          createElement('label', { htmlFor: 'easyauthnet_echeck_account' }, __('Account number', 'payment-gateway-for-authorize-net-for-woocommerce')),
          createElement('input', { id: 'easyauthnet_echeck_account', type: 'tel', inputMode: 'numeric', disabled: isProcessing })
        ),
        createElement(
          'p',
          { className: 'form-row form-row-wide' },
          createElement('label', { htmlFor: 'easyauthnet_echeck_type' }, __('Account type', 'payment-gateway-for-authorize-net-for-woocommerce')),
          createElement(
            'select',
            { id: 'easyauthnet_echeck_type', disabled: isProcessing },
            createElement('option', { value: 'checking' }, __('Checking', 'payment-gateway-for-authorize-net-for-woocommerce')),
            createElement('option', { value: 'savings' }, __('Savings', 'payment-gateway-for-authorize-net-for-woocommerce')),
            createElement('option', { value: 'businessChecking' }, __('Business checking', 'payment-gateway-for-authorize-net-for-woocommerce'))
          )
        )
      );
    };
  }

  function echeckSupports(settings) {
    return settings.supports || {};
  }

  // -----------------------------
  // Google Pay
  // -----------------------------
  function googlePayContent(settings) {
    return ({ eventRegistration, emitResponse }) => {
      const { onPaymentProcessing } = eventRegistration;
      const [isProcessing, setIsProcessing] = useState(false);

      useEffect(() => {
        const unsubscribe = onPaymentProcessing(async () => {
          setIsProcessing(true);
          try {
            if (!settings.gatewayMerchantId) {
              throw new Error(__('Google Pay is not configured. Please contact the store owner.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }
            if (!window.google || !google.payments || !google.payments.api) {
              throw new Error((settings.i18n && settings.i18n.failed) || __('Google Pay unavailable.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            const client = new google.payments.api.PaymentsClient({
              environment: settings.environment === 'live' ? 'PRODUCTION' : 'TEST',
            });

            const readyResp = await client.isReadyToPay({
              apiVersion: 2,
              apiVersionMinor: 0,
              allowedPaymentMethods: [
                {
                  type: 'CARD',
                  parameters: {
                    allowedAuthMethods: ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
                    allowedCardNetworks: ['AMEX', 'DISCOVER', 'JCB', 'MASTERCARD', 'VISA'],
                  },
                },
              ],
            });

            if (!readyResp || !readyResp.result) {
              throw new Error((settings.i18n && settings.i18n.not_ready) || __('Google Pay not available.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            // Total is calculated server-side too; here it is only for the wallet sheet.
            const totalRaw = getCheckoutTotalMajor();

            const paymentData = await client.loadPaymentData({
              apiVersion: 2,
              apiVersionMinor: 0,
              allowedPaymentMethods: [
                {
                  type: 'CARD',
                  parameters: {
                    allowedAuthMethods: ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
                    allowedCardNetworks: ['AMEX', 'DISCOVER', 'JCB', 'MASTERCARD', 'VISA'],
                  },
                  tokenizationSpecification: {
                    type: 'PAYMENT_GATEWAY',
                    parameters: {
                      gateway: 'authorizenet',
                      gatewayMerchantId: settings.gatewayMerchantId,
                    },
                  },
                },
              ],
              merchantInfo: (function () {
                var mi = { merchantName: settings.merchantName || '' };
                if (settings.googleMerchantId) {
                  mi.merchantId = String(settings.googleMerchantId);
                }
                return mi;
              })(),
              transactionInfo: {
                totalPriceStatus: 'FINAL',
                totalPrice: (Number(totalRaw || 0)).toFixed(2),
                currencyCode: settings.currency || 'USD',
                countryCode: settings.countryCode || 'US',
              },
            });

            const token = paymentData?.paymentMethodData?.tokenizationData?.token || '';
            if (!token) {
              throw new Error((settings.i18n && settings.i18n.failed) || __('Google Pay token missing.', 'payment-gateway-for-authorize-net-for-woocommerce'));
            }

            return {
              type: emitResponse.responseTypes.SUCCESS,
              meta: {
                paymentMethodData: {
                  easyauthnet_authorizenet_googlepay_token: base64EncodeUnicode(token),
                  easyauthnet_authorizenet_googlepay_nonce: settings.nonce || '',
                },
              },
            };
          } catch (error) {
            return {
              type: emitResponse.responseTypes.ERROR,
              message: error.message || __('Payment processing failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            };
          } finally {
            setIsProcessing(false);
          }
        });

        return () => unsubscribe();
      }, [onPaymentProcessing, emitResponse.responseTypes]);

      return createElement(
        'div',
        { className: `wc-payment-form ${isProcessing ? 'processing' : ''}` },
        createElement('p', null, descriptionOrFallback(settings.description, __('You will be prompted to approve the payment in Google Pay.', 'payment-gateway-for-authorize-net-for-woocommerce')))
      );
    };
  }

  function walletSupports(settings) {
    return settings.supports || {};
  }

  function descriptionOrFallback(desc, fallback) {
    const d = (desc || '').toString().trim();
    return d ? decodeEntities(d) : fallback;
  }

  // Register all gateways if present.
  registerIfConfigured('easyauthnet_authorizenet', 'easyauthnet_authorizenet_data', {
    content: cardContent,
    supports: cardSupports,
  });

  registerIfConfigured('easyauthnet_authorizenet_echeck', 'easyauthnet_authorizenet_echeck_data', {
    content: echeckContent,
    supports: echeckSupports,
  });

  registerIfConfigured('easyauthnet_authorizenet_googlepay', 'easyauthnet_authorizenet_googlepay_data', {
    content: googlePayContent,
    supports: walletSupports,
  });
})();
