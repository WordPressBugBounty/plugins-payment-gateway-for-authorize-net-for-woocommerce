(function () {
  'use strict';

  var registry = (window.wc && wc.wcBlocksRegistry) || {};
  var registerExpressPaymentMethod = registry.registerExpressPaymentMethod;
  var wcSettings = (window.wc && wc.wcSettings) || {};
  var getSetting = wcSettings.getSetting;

  if (typeof registerExpressPaymentMethod !== 'function' || typeof getSetting !== 'function') {
    return;
  }

  var settings = getSetting('easyauthnet_authorizenet_applepay_express_data', null);
  if (!settings) {
    return;
  }

  var createElement = wp.element.createElement;
  var useEffect = wp.element.useEffect;
  var useRef = wp.element.useRef;
  var decodeEntities = wp.htmlEntities.decodeEntities;

  // Tracks whether the active cart requires shipping. Refreshed just before
  // the Apple Pay sheet opens so the contact callbacks read a fresh value.
  var needsShipping = !!settings.needs_shipping;
  var SELECTED_SHIPPING_ID = '';

  function log() {
    if (!settings.debug) {
      return;
    }
    var args = Array.prototype.slice.call(arguments);
    args.unshift('[EasyAuthNet][ApplePayExpressBlocks]');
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

  /* ---------------------------------------------------------------------------
   *  Context / location gating (mirrors the Google Pay express block)
   * ------------------------------------------------------------------------ */

  function currentContext() {
    if (document.querySelector('.wp-block-woocommerce-checkout')) {
      return 'checkout';
    }
    if (document.querySelector('.wp-block-woocommerce-cart')) {
      return 'cart';
    }
    if (document.body && document.body.classList) {
      if (document.body.classList.contains('woocommerce-checkout')) {
        return 'checkout';
      }
      if (document.body.classList.contains('woocommerce-cart')) {
        return 'cart';
      }
    }
    return '';
  }

  function locationEnabled() {
    var locs = Array.isArray(settings.locations) ? settings.locations : [];
    if (!locs.length) {
      return false;
    }
    var ctx = currentContext();
    if (ctx === 'checkout') {
      return locs.indexOf('checkout_top') !== -1;
    }
    if (ctx === 'cart') {
      return locs.indexOf('cart') !== -1;
    }
    // Unknown context: show if any location is enabled.
    return true;
  }

  function cartNeedsShipping() {
    try {
      if (window.wp && wp.data && typeof wp.data.select === 'function') {
        var store = wp.data.select('wc/store/cart');
        if (store && typeof store.getCartData === 'function') {
          var data = store.getCartData();
          if (data && typeof data.needsShipping !== 'undefined') {
            return !!data.needsShipping;
          }
        }
      }
    } catch (e) {}
    return !!settings.needs_shipping;
  }

  // Reads the current cart total (major units) synchronously from the Blocks
  // cart store, so the ApplePaySession can be constructed directly in the
  // click gesture with an accurate amount. Falls back to the localized total.
  function getCartTotalMajor() {
    try {
      if (window.wp && wp.data && typeof wp.data.select === 'function') {
        var store = wp.data.select('wc/store/cart');
        if (store && typeof store.getCartData === 'function') {
          var totals = store.getCartData().totals;
          if (totals) {
            var minor = Number(totals.total_price);
            var unit = totals.currency_minor_unit;
            var divisor = typeof unit === 'number' && unit >= 0 ? Math.pow(10, unit) : 100;
            if (Number.isFinite(minor)) {
              return (minor / divisor).toFixed(2);
            }
          }
        }
      }
    } catch (e) {}

    if (settings.total) {
      return String(settings.total);
    }
    return '0.00';
  }

  /* ---------------------------------------------------------------------------
   *  AJAX (reuses the classic express quote/pay/validate endpoints)
   * ------------------------------------------------------------------------ */

  function post(action, dataObj) {
    var body = new URLSearchParams();
    body.append('action', action);
    body.append('nonce', settings.nonce);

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

  function quote(shippingContact, shippingOptionId) {
    return post('easyauthnet_applepay_express_quote', {
      shippingContact: shippingContact ? JSON.stringify(shippingContact) : '',
      shipping_option_id: shippingOptionId || '',
    });
  }

  function validateMerchant(validationURL) {
    return post('easyauthnet_applepay_validate', { validation_url: validationURL }).then(function (data) {
      if (!data || !data.merchant_session) throw new Error('Merchant validation failed');
      return data.merchant_session;
    });
  }

  function toAppleShippingMethods(options) {
    return (options || []).map(function (o) {
      return {
        label: o.label,
        detail: o.detail || '',
        amount: normalizeTotal(o.amount),
        identifier: o.id,
      };
    });
  }

  function sheetTotal(amount) {
    return {
      label: settings.merchantName || document.title,
      amount: normalizeTotal(amount),
    };
  }

  function surfaceError(props, msg) {
    if (props && typeof props.setExpressPaymentError === 'function') {
      props.setExpressPaymentError(msg);
      return;
    }
    window.alert(msg);
  }

  // Full-screen processing overlay (shared styles with the Google Pay one).
  function showLoadingOverlay() {
    if (document.getElementById('easyauthnet-applepay-overlay')) {
      return;
    }

    var overlay = document.createElement('div');
    overlay.id = 'easyauthnet-applepay-overlay';
    overlay.className = 'easyauthnet-gpay-overlay';
    overlay.style.position = 'fixed';
    overlay.style.top = '0';
    overlay.style.left = '0';
    overlay.style.right = '0';
    overlay.style.bottom = '0';
    overlay.style.display = 'flex';
    overlay.style.flexDirection = 'column';
    overlay.style.alignItems = 'center';
    overlay.style.justifyContent = 'center';
    overlay.style.gap = '14px';
    overlay.style.background = 'rgba(255, 255, 255, 0.7)';
    overlay.style.zIndex = '999999';

    var spinner = document.createElement('div');
    spinner.className = 'easyauthnet-gpay-overlay__spinner';

    var text = document.createElement('div');
    text.className = 'easyauthnet-gpay-overlay__text';
    text.textContent =
      settings.i18n && settings.i18n.processing ? settings.i18n.processing : 'Processing your order…';

    overlay.appendChild(spinner);
    overlay.appendChild(text);
    document.body.appendChild(overlay);
  }

  function hideLoadingOverlay() {
    var overlay = document.getElementById('easyauthnet-applepay-overlay');
    if (overlay && overlay.parentNode) {
      overlay.parentNode.removeChild(overlay);
    }
  }

  /* ---------------------------------------------------------------------------
   *  Sheet flow
   * ------------------------------------------------------------------------ */

  function buildPaymentRequest() {
    var req = {
      countryCode: settings.countryCode || 'US',
      currencyCode: settings.currency || 'USD',
      supportedNetworks: settings.supportedNetworks || ['visa', 'masterCard', 'amex', 'discover'],
      merchantCapabilities: ['supports3DS'],
      total: sheetTotal(getCartTotalMajor()),
      requiredBillingContactFields: ['postalAddress', 'name'],
      requiredShippingContactFields: needsShipping
        ? ['postalAddress', 'name', 'email', 'phone']
        : ['name', 'email'],
    };

    if (needsShipping) {
      req.shippingType = 'shipping';
    }

    return req;
  }

  function runExpress(props) {
    SELECTED_SHIPPING_ID = '';

    // The ApplePaySession must be constructed synchronously inside the click
    // gesture — all server work happens in the session callbacks.
    var session;
    try {
      session = new ApplePaySession(3, buildPaymentRequest());
    } catch (e) {
      log('Session construction failed', e);
      surfaceError(props, (settings.i18n && settings.i18n.failed) || 'Apple Pay Express failed');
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
          surfaceError(
            props,
            err && err.message ? err.message : (settings.i18n && settings.i18n.failed) || 'Apple Pay Express failed'
          );
        });
    };

    if (needsShipping) {
      session.onshippingcontactselected = function (event) {
        quote(event.shippingContact, '')
          .then(function (q) {
            var options = Array.isArray(q.shipping_options) ? q.shipping_options : [];

            if (!options.length && q.shipping_required) {
              session.completeShippingContactSelection({
                newTotal: sheetTotal(q.total),
                newShippingMethods: [],
                errors: [
                  new ApplePayError(
                    'shippingContactInvalid',
                    'postalAddress',
                    (settings.i18n && settings.i18n.no_shipping) ||
                      'No shipping methods are available for this address.'
                  ),
                ],
              });
              return;
            }

            SELECTED_SHIPPING_ID = String(q.default_shipping_option_id || (options[0] && options[0].id) || '');

            session.completeShippingContactSelection({
              newTotal: sheetTotal(q.total),
              newShippingMethods: toAppleShippingMethods(options),
            });
          })
          .catch(function (err) {
            log('Quote error', err);
            session.completeShippingContactSelection({
              newTotal: sheetTotal(getCartTotalMajor()),
              newShippingMethods: [],
              errors: [
                new ApplePayError(
                  'shippingContactInvalid',
                  'postalAddress',
                  err && err.message ? err.message : 'Unable to calculate shipping'
                ),
              ],
            });
          });
      };

      session.onshippingmethodselected = function (event) {
        var id = event.shippingMethod && event.shippingMethod.identifier ? event.shippingMethod.identifier : '';
        SELECTED_SHIPPING_ID = String(id || '');

        quote(null, SELECTED_SHIPPING_ID)
          .then(function (q) {
            session.completeShippingMethodSelection({
              newTotal: sheetTotal(q.total),
            });
          })
          .catch(function (err) {
            log('Method quote error', err);
            session.completeShippingMethodSelection({
              newTotal: sheetTotal(getCartTotalMajor()),
            });
          });
      };
    }

    session.onpaymentauthorized = function (event) {
      var payment = event.payment || {};
      var paymentData = payment.token ? payment.token.paymentData : null;

      if (!paymentData) {
        try {
          session.completePayment(ApplePaySession.STATUS_FAILURE);
        } catch (e) {}
        surfaceError(props, (settings.i18n && settings.i18n.failed) || 'Apple Pay Express failed');
        return;
      }

      var shippingContact = payment.shippingContact || null;
      var billingContact = payment.billingContact || null;

      var payload = {
        token: b64utf8(JSON.stringify(paymentData)),
        email: shippingContact && shippingContact.emailAddress ? shippingContact.emailAddress : '',
        shippingContact: shippingContact ? JSON.stringify(shippingContact) : '',
        billingContact: billingContact ? JSON.stringify(billingContact) : '',
      };

      if (needsShipping) {
        payload.shipping_option_id = SELECTED_SHIPPING_ID;
      }

      post('easyauthnet_applepay_express_pay', payload)
        .then(function (r) {
          session.completePayment(ApplePaySession.STATUS_SUCCESS);
          showLoadingOverlay();
          window.location.href = r.redirect;
        })
        .catch(function (err) {
          hideLoadingOverlay();
          try {
            session.completePayment(ApplePaySession.STATUS_FAILURE);
          } catch (e) {}
          log('Express pay error', err);
          surfaceError(
            props,
            err && err.message ? err.message : (settings.i18n && settings.i18n.failed) || 'Apple Pay Express failed'
          );
        });
    };

    session.oncancel = function () {
      log('Sheet cancelled');
      hideLoadingOverlay();
    };

    session.begin();
  }

  function handleClick(props) {
    // Refresh shipping requirement from the live Blocks cart.
    needsShipping = cartNeedsShipping();

    // Self-contained like the Google Pay express button: opens the sheet and,
    // on success, creates the order server-side and redirects. Deliberately
    // does NOT call props.onClick() (see the Google Pay express block).
    runExpress(props);
  }

  /* ---------------------------------------------------------------------------
   *  React components
   * ------------------------------------------------------------------------ */

  function buttonCss() {
    var b = settings.button || {};
    var label = String(b.label || 'pay').toLowerCase();
    var type;
    switch (label) {
      case 'plain':
        type = 'plain';
        break;
      case 'buy':
      case 'donate':
      case 'book':
      case 'order':
      case 'subscribe':
        type = label;
        break;
      case 'checkout':
        type = 'check-out';
        break;
      default:
        type = 'pay';
    }

    var color = String(b.color || 'black').toLowerCase();
    if (color !== 'white' && color !== 'white-outline') {
      color = 'black';
    }

    var h = parseInt(b.height, 10);
    if (!(h > 0)) h = 48;

    var css =
      '-webkit-appearance: -apple-pay-button;' +
      '-apple-pay-button-type: ' + type + ';' +
      '-apple-pay-button-style: ' + color + ';' +
      'display: block; box-sizing: border-box; border: 0; margin: 0; padding: 0; cursor: pointer;' +
      'height: ' + h + 'px; min-height: ' + h + 'px;' +
      (String(b.width || '').toLowerCase() === 'auto' ? 'min-width: 200px;' : 'width: 100%;') +
      'border-radius: ' + (String(b.shape || 'rect').toLowerCase() === 'pill' ? '9999px' : '4px') + ';' +
      'overflow: hidden;';

    return css;
  }

  function ExpressButton(props) {
    var ref = useRef(null);

    useEffect(function () {
      var node = ref.current;
      if (!node) {
        return;
      }
      if (!applePayCapable()) {
        return;
      }

      var btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'easyauthnet-apple-pay-button';
      btn.setAttribute('aria-label', 'Apple Pay');
      btn.style.cssText = buttonCss();
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        handleClick(props);
      });

      node.innerHTML = '';
      node.appendChild(btn);
    }, []);

    var height = parseInt((settings.button && settings.button.height) || 48, 10) || 48;

    return createElement('div', {
      className: 'easyauthnet-applepay-express-block-wrap',
      ref: ref,
      style: { minHeight: height + 'px', width: '100%' },
    });
  }

  // Static preview shown inside the block editor (no ApplePaySession calls).
  function ExpressButtonEdit() {
    return createElement(
      'div',
      {
        className: 'easyauthnet-applepay-express-block-wrap easyauthnet-applepay-express-block-preview',
        style: {
          minHeight: '48px',
          width: '100%',
          display: 'flex',
          alignItems: 'center',
          justifyContent: 'center',
          background: '#000',
          color: '#fff',
          borderRadius: '4px',
          fontWeight: 500,
        },
      },
      decodeEntities(settings.title || 'Apple Pay')
    );
  }

  function canMakePayment() {
    if (!locationEnabled()) {
      return false;
    }
    return applePayCapable();
  }

  registerExpressPaymentMethod({
    name: 'easyauthnet_authorizenet_applepay_express',
    title: decodeEntities(settings.title || 'Apple Pay'),
    description: decodeEntities(settings.description || ''),
    gatewayId: 'easyauthnet_authorizenet_applepay',
    paymentMethodId: 'easyauthnet_authorizenet_applepay',
    content: createElement(ExpressButton, null),
    edit: createElement(ExpressButtonEdit, null),
    canMakePayment: canMakePayment,
    supports: {
      features: (settings.supports && settings.supports.features) || ['products'],
    },
  });
})();
