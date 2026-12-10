(function () {
  'use strict';

  var registry = (window.wc && wc.wcBlocksRegistry) || {};
  var registerPaymentMethod = registry.registerPaymentMethod;
  var wcSettings = (window.wc && wc.wcSettings) || {};
  var getSetting = wcSettings.getSetting;

  if (typeof registerPaymentMethod !== 'function' || typeof getSetting !== 'function') {
    return;
  }

  var settings = getSetting('easyauthnet_authorizenet_applepay_data', null);
  if (!settings || !settings.title) {
    return;
  }

  var createElement = wp.element.createElement;
  var useState = wp.element.useState;
  var decodeEntities = wp.htmlEntities.decodeEntities;
  var __ = wp.i18n.__;
  var common = window.EasyAuthNetAuthorizeNetBlocksCommon || null;

  // The authorized token lives at module level so it survives React
  // re-renders between the Apple Pay sheet closing and Place Order.
  var AUTHORIZED_TOKEN = '';

  function log() {
    if (!settings.debug) return;
    var args = Array.prototype.slice.call(arguments);
    args.unshift('[EasyAuthNet][ApplePayBlocks]');
    // eslint-disable-next-line no-console
    if (window.console && console.log) {
      console.log.apply(console, args);
    }
  }

  function b64utf8(str) {
    return btoa(unescape(encodeURIComponent(String(str || ''))));
  }

  function applePayCapable() {
    try {
      return !!(window.ApplePaySession && ApplePaySession.canMakePayments());
    } catch (e) {
      return false;
    }
  }

  function normalizeTotal(total) {
    var n = Number(total);
    if (isNaN(n) || n < 0) n = 0;
    return n.toFixed(2);
  }

  function getTotalMajor() {
    if (common && typeof common.getCheckoutTotalMajor === 'function') {
      var t = common.getCheckoutTotalMajor();
      if (t > 0) return t;
    }
    return Number(settings.total || 0);
  }

  function post(action, dataObj) {
    var body = new URLSearchParams();
    body.append('action', action);
    body.append('nonce', settings.ajax_nonce);

    var data = dataObj || {};
    Object.keys(data).forEach(function (key) {
      body.append(key, data[key]);
    });

    return fetch(settings.ajax_url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
      body: body.toString(),
    })
      .then(function (response) {
        return response.json();
      })
      .then(function (resp) {
        if (!resp || !resp.success) {
          var msg = resp && resp.data && resp.data.message ? resp.data.message : 'Request failed';
          throw new Error(msg);
        }
        return resp.data;
      });
  }

  function validateMerchant(validationURL) {
    return post('easyauthnet_applepay_validate', { validation_url: validationURL }).then(function (data) {
      if (!data || !data.merchant_session) throw new Error('Merchant validation failed');
      return data.merchant_session;
    });
  }

  /**
   * Opens the Apple Pay sheet to authorize the checkout total and stores the
   * resulting token. Must run synchronously inside the tap on the Apple Pay
   * button — Safari refuses to construct an ApplePaySession anywhere else,
   * which is why Blocks cannot open the sheet from onPaymentProcessing the
   * way Google Pay does.
   */
  function authorize(onDone, onError) {
    var request = {
      countryCode: settings.countryCode || 'US',
      currencyCode: settings.currency || 'USD',
      supportedNetworks: settings.supportedNetworks || ['visa', 'masterCard', 'amex', 'discover'],
      merchantCapabilities: ['supports3DS'],
      total: {
        label: settings.merchantName || document.title,
        amount: normalizeTotal(getTotalMajor()),
      },
    };

    var session;
    try {
      session = new ApplePaySession(3, request);
    } catch (e) {
      onError(e);
      return;
    }

    session.onvalidatemerchant = function (event) {
      validateMerchant(event.validationURL)
        .then(function (merchantSession) {
          session.completeMerchantValidation(merchantSession);
        })
        .catch(function (err) {
          log('Merchant validation error', err);
          try {
            session.abort();
          } catch (e) {}
          onError(err);
        });
    };

    session.onpaymentauthorized = function (event) {
      try {
        var paymentData = event.payment && event.payment.token ? event.payment.token.paymentData : null;
        if (!paymentData) throw new Error('Apple Pay token missing');

        AUTHORIZED_TOKEN = b64utf8(JSON.stringify(paymentData));
        session.completePayment(ApplePaySession.STATUS_SUCCESS);
        onDone();
      } catch (err) {
        try {
          session.completePayment(ApplePaySession.STATUS_FAILURE);
        } catch (e) {}
        onError(err);
      }
    };

    session.oncancel = function () {
      log('Sheet cancelled');
    };

    session.begin();
  }

  function applePayContent(settings) {
    return function (props) {
      var eventRegistration = props.eventRegistration;
      var emitResponse = props.emitResponse;
      var onPaymentProcessing = eventRegistration.onPaymentProcessing;

      var authState = useState(!!AUTHORIZED_TOKEN);
      var authorized = authState[0];
      var setAuthorized = authState[1];
      var errState = useState('');
      var errorMsg = errState[0];
      var setErrorMsg = errState[1];

      wp.element.useEffect(function () {
        var unsubscribe = onPaymentProcessing(function () {
          if (!AUTHORIZED_TOKEN) {
            return {
              type: emitResponse.responseTypes.ERROR,
              message:
                (settings.i18n && settings.i18n.tap_first) ||
                __('Please tap the Apple Pay button to authorize the payment first.', 'payment-gateway-for-authorize-net-for-woocommerce'),
            };
          }

          var token = AUTHORIZED_TOKEN;
          // Single use: a failed order must re-authorize (Apple tokens are
          // one-time cryptograms, a reuse is declined anyway).
          AUTHORIZED_TOKEN = '';

          return {
            type: emitResponse.responseTypes.SUCCESS,
            meta: {
              paymentMethodData: {
                easyauthnet_authorizenet_applepay_token: token,
                easyauthnet_authorizenet_applepay_nonce: settings.nonce || '',
              },
            },
          };
        });

        return function () {
          try {
            unsubscribe();
          } catch (e) {}
        };
      }, []);

      function onTap(e) {
        e.preventDefault();
        setErrorMsg('');
        authorize(
          function () {
            setAuthorized(true);
          },
          function (err) {
            setAuthorized(false);
            setErrorMsg(
              err && err.message
                ? err.message
                : (settings.i18n && settings.i18n.failed) ||
                    __('Apple Pay failed. Please try again.', 'payment-gateway-for-authorize-net-for-woocommerce')
            );
          }
        );
      }

      var children = [];

      children.push(
        createElement(
          'p',
          { key: 'desc' },
          decodeEntities(settings.description || '') ||
            __('Tap the Apple Pay button to authorize, then place your order.', 'payment-gateway-for-authorize-net-for-woocommerce')
        )
      );

      if (!applePayCapable()) {
        children.push(
          createElement(
            'p',
            { key: 'na', style: { color: '#cc1818' } },
            (settings.i18n && settings.i18n.not_ready) ||
              __('Apple Pay is not available on this device or browser.', 'payment-gateway-for-authorize-net-for-woocommerce')
          )
        );
      } else if (authorized) {
        children.push(
          createElement(
            'p',
            { key: 'ok', style: { fontWeight: 600 } },
            (settings.i18n && settings.i18n.authorized) ||
              __('✓ Apple Pay authorized. Place your order to complete the payment.', 'payment-gateway-for-authorize-net-for-woocommerce')
          )
        );
      } else {
        children.push(
          createElement('button', {
            key: 'btn',
            type: 'button',
            className: 'easyauthnet-apple-pay-button',
            'aria-label': 'Apple Pay',
            onClick: onTap,
            // The -apple-pay-button-* properties are not settable through the
            // React style object, so the native button styling goes in via
            // cssText on mount.
            ref: function (node) {
              if (!node) return;
              node.style.cssText =
                '-webkit-appearance: -apple-pay-button;' +
                '-apple-pay-button-type: pay;' +
                '-apple-pay-button-style: black;' +
                'display: block; box-sizing: border-box; border: 0; margin: 0; padding: 0;' +
                'cursor: pointer; width: 100%; height: 48px; min-height: 48px;' +
                'border-radius: 4px; overflow: hidden;';
            },
          })
        );
      }

      if (errorMsg) {
        children.push(createElement('p', { key: 'err', style: { color: '#cc1818' } }, errorMsg));
      }

      return createElement('div', { className: 'wc-payment-form easyauthnet-applepay-blocks' }, children);
    };
  }

  var label = createElement(
    'span',
    { style: { display: 'inline-flex', alignItems: 'center' } },
    decodeEntities(settings.title || 'Apple Pay')
  );

  registerPaymentMethod({
    name: 'easyauthnet_authorizenet_applepay',
    label: label,
    ariaLabel: settings.ariaLabel || decodeEntities(settings.title || 'Apple Pay'),
    // Only offered where Apple Pay can actually run (Safari on Apple devices).
    canMakePayment: function () {
      return applePayCapable();
    },
    content: createElement(applePayContent(settings)),
    edit: createElement('div', null, decodeEntities(settings.title || 'Apple Pay')),
    supports: {
      features: (settings.supports && settings.supports.features) || ['products'],
    },
    paymentMethodId: 'easyauthnet_authorizenet_applepay',
  });
})();
