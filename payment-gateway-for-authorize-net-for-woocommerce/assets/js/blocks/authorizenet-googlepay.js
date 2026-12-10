(function () {
  'use strict';

  const common = window.EasyAuthNetAuthorizeNetBlocksCommon;
  if (!common) return;

  const { createElement, useEffect, useRef, useState } = wp.element;
  const { __ } = wp.i18n;

  function googlePayContent(settings) {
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
          try {
            if (!settings.gatewayMerchantId) {
              throw new Error(
                __('Google Pay is not configured. Please contact the store owner.', 'payment-gateway-for-authorize-net-for-woocommerce')
              );
            }
            if (!window.google || !google.payments || !google.payments.api) {
              throw new Error(
                (settings.i18n && settings.i18n.failed) ||
                  __('Google Pay unavailable.', 'payment-gateway-for-authorize-net-for-woocommerce')
              );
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
              throw new Error(
                (settings.i18n && settings.i18n.not_ready) ||
                  __('Google Pay not available.', 'payment-gateway-for-authorize-net-for-woocommerce')
              );
            }

            const totalRaw = common.getCheckoutTotalMajor();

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
                totalPrice: Number(totalRaw || 0).toFixed(2),
                currencyCode: settings.currency || 'USD',
                countryCode: settings.countryCode || 'US',
              },
            });

            const token = paymentData?.paymentMethodData?.tokenizationData?.token || '';
            if (!token) {
              throw new Error(
                (settings.i18n && settings.i18n.failed) ||
                  __('Google Pay token missing.', 'payment-gateway-for-authorize-net-for-woocommerce')
              );
            }

            return {
              type: emitResponse.responseTypes.SUCCESS,
              meta: {
                paymentMethodData: {
                  easyauthnet_authorizenet_googlepay_token: common.base64EncodeUnicode(token),
                  easyauthnet_authorizenet_googlepay_nonce: settings.nonce || '',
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
        { className: `wc-payment-form ${isProcessing ? 'processing' : ''}` },
        createElement(
          'p',
          null,
          common.descriptionOrFallback(
            settings.description,
            __('You will be prompted to approve the payment in Google Pay.', 'payment-gateway-for-authorize-net-for-woocommerce')
          )
        )
      );
    };
  }

  function supports(settings) {
    return settings.supports || {};
  }

  common.registerIfConfigured('easyauthnet_authorizenet_googlepay', 'easyauthnet_authorizenet_googlepay_data', {
    content: (settings) => googlePayContent(settings),
    supports,
  });
})();
