(function () {
  'use strict';

  var registry = (window.wc && wc.wcBlocksRegistry) || {};
  var registerExpressPaymentMethod = registry.registerExpressPaymentMethod;
  var wcSettings = (window.wc && wc.wcSettings) || {};
  var getSetting = wcSettings.getSetting;

  if (typeof registerExpressPaymentMethod !== 'function' || typeof getSetting !== 'function') {
    return;
  }

  var settings = getSetting('easyauthnet_authorizenet_googlepay_express_data', null);
  if (!settings || !settings.gatewayMerchantId) {
    return;
  }

  var createElement = wp.element.createElement;
  var useEffect = wp.element.useEffect;
  var useRef = wp.element.useRef;
  var decodeEntities = wp.htmlEntities.decodeEntities;

  // Tracks whether the active cart requires shipping. Set just before the
  // Google Pay sheet opens so onPaymentDataChanged can read a fresh value.
  var needsShipping = !!settings.needs_shipping;

  function log() {
    if (!settings.debug) {
      return;
    }
    var args = Array.prototype.slice.call(arguments);
    args.unshift('[EasyAuthNet][GPayExpressBlocks]');
    // eslint-disable-next-line no-console
    if (window.console && console.log) {
      console.log.apply(console, args);
    }
  }

  // Store token as base64 (matches the classic/blocks checkout handlers).
  function b64utf8(str) {
    return btoa(unescape(encodeURIComponent(String(str || ''))));
  }

  function getBillingName(paymentData) {
    try {
      var info = paymentData && paymentData.paymentMethodData && paymentData.paymentMethodData.info;
      var ba = info && info.billingAddress;
      return ba && ba.name ? String(ba.name) : '';
    } catch (e) {
      return '';
    }
  }

  function getShippingName(paymentData) {
    try {
      var sa = paymentData && paymentData.shippingAddress;
      return sa && sa.name ? String(sa.name) : '';
    } catch (e) {
      return '';
    }
  }

  // Full billing address returned by Google Pay (requires billingAddressRequired).
  function getBillingAddress(paymentData) {
    try {
      var info = paymentData && paymentData.paymentMethodData && paymentData.paymentMethodData.info;
      return info && info.billingAddress ? info.billingAddress : null;
    } catch (e) {
      return null;
    }
  }

  // Card payment method used for tokenization (includes gateway parameters).
  function allowedPaymentMethods() {
    return [
      {
        type: 'CARD',
        parameters: {
          allowedAuthMethods: ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
          allowedCardNetworks: ['AMEX', 'DISCOVER', 'JCB', 'MASTERCARD', 'VISA'],
          // Always request the buyer's billing address so the order (and the
          // Authorize.Net billTo) gets a real address even when the cart does
          // not require shipping (virtual products, or no shipping methods).
          billingAddressRequired: true,
          billingAddressParameters: { format: 'FULL' },
        },
        tokenizationSpecification: {
          type: 'PAYMENT_GATEWAY',
          parameters: {
            gateway: 'authorizenet',
            gatewayMerchantId: settings.gatewayMerchantId,
          },
        },
      },
    ];
  }

  // Lightweight method definition used for isReadyToPay (no tokenization).
  function baseAllowedPaymentMethods() {
    return [
      {
        type: 'CARD',
        parameters: {
          allowedAuthMethods: ['PAN_ONLY', 'CRYPTOGRAM_3DS'],
          allowedCardNetworks: ['AMEX', 'DISCOVER', 'JCB', 'MASTERCARD', 'VISA'],
        },
      },
    ];
  }

  function baseRequest() {
    var req = {
      apiVersion: 2,
      apiVersionMinor: 0,
      allowedPaymentMethods: allowedPaymentMethods(),
      merchantInfo: { merchantName: settings.merchantName || '' },
    };

    // Google Pay requires merchantId in the PRODUCTION environment.
    if (settings.googleMerchantId) {
      req.merchantInfo.merchantId = String(settings.googleMerchantId);
    }

    return req;
  }

  function getBtnCfg() {
    return settings && settings.button ? settings.button : {};
  }

  function mapButtonColor(color) {
    color = String(color || '').toLowerCase();
    return color === 'black' || color === 'white' ? color : 'black';
  }

  function mapButtonSizeMode(width) {
    width = String(width || '').toLowerCase();
    return width === 'auto' ? 'static' : 'fill';
  }

  function mapButtonType(label) {
    label = String(label || '').toLowerCase();

    // The admin dropdown includes "plain"; Google Pay v2 has no "plain" type,
    // so fall back to the safe "pay" default.
    switch (label) {
      case 'buy':
      case 'checkout':
      case 'donate':
      case 'book':
      case 'order':
      case 'pay':
      case 'subscribe':
        return label;
      default:
        return 'pay';
    }
  }

  function applyButtonStyle(btn) {
    var b = getBtnCfg();

    var h = parseInt(b.height, 10);
    if (h > 0) {
      btn.style.height = h + 'px';
      btn.style.minHeight = h + 'px';
    }

    var shape = String(b.shape || 'rect').toLowerCase();
    btn.style.borderRadius = shape === 'pill' ? '9999px' : '4px';
    btn.style.overflow = 'hidden';
  }

  /* ---------------------------------------------------------------------------
   *  Context / location gating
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

  // Reads the current cart total (major units, e.g. "10.99") synchronously from
  // the Blocks cart store. Used so loadPaymentData() can be called directly in
  // the click gesture without an async round-trip (which gets the popup blocked
  // -> OR_BIBED_15 / redirect fallback). Falls back to the localized total.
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
   *  AJAX (reuses the classic express quote/pay endpoints)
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

  function quote(shippingAddress, shippingOptionId) {
    return post('easyauthnet_gpay_express_quote', {
      shippingAddress: shippingAddress ? JSON.stringify(shippingAddress) : '',
      shipping_option_id: shippingOptionId || '',
    });
  }

  function onPaymentDataChanged(intermediatePaymentData) {
    if (!needsShipping) {
      return Promise.resolve({});
    }

    var addr = intermediatePaymentData.shippingAddress || null;
    var optId =
      intermediatePaymentData.shippingOptionData && intermediatePaymentData.shippingOptionData.id
        ? intermediatePaymentData.shippingOptionData.id
        : '';

    return quote(addr, optId)
      .then(function (q) {
        var options = Array.isArray(q.shipping_options) ? q.shipping_options : [];

        if (!options.length) {
          // Only block when shipping is genuinely required (the store has
          // methods, but none serve this address). When no methods are
          // configured at all, proceed without shipping — matching WooCommerce.
          if (q.shipping_required) {
            return {
              error: {
                reason: 'SHIPPING_ADDRESS_UNSERVICEABLE',
                message:
                  settings.i18n && settings.i18n.no_shipping
                    ? settings.i18n.no_shipping
                    : 'No shipping methods are available for this address.',
                intent: 'SHIPPING_ADDRESS',
              },
            };
          }

          return {
            newTransactionInfo: {
              totalPriceStatus: 'FINAL',
              totalPrice: String(q.total),
              currencyCode: String(q.currency || settings.currency || 'USD'),
              countryCode: settings.countryCode || 'US',
            },
          };
        }

        return {
          newTransactionInfo: {
            totalPriceStatus: 'FINAL',
            totalPrice: String(q.total),
            currencyCode: String(q.currency || settings.currency || 'USD'),
            countryCode: settings.countryCode || 'US',
          },
          newShippingOptionParameters: {
            defaultSelectedOptionId: String(q.default_shipping_option_id || ''),
            shippingOptions: options.map(function (o) {
              return {
                id: o.id,
                label: o.label,
                description: o.description || '',
              };
            }),
          },
        };
      })
      .catch(function (e) {
        return {
          error: {
            reason: 'SHIPPING_ADDRESS_UNSERVICEABLE',
            message: e && e.message ? e.message : 'Unable to calculate shipping',
            intent: 'SHIPPING_ADDRESS',
          },
        };
      });
  }

  // Only attach paymentDataCallbacks when the request will include
  // callbackIntents (i.e. when shipping is required). Registering the callback
  // without callbackIntents makes Google Pay throw inside loadPaymentData.
  function makeClient(withCallbacks) {
    var options = { environment: settings.environment };

    if (withCallbacks) {
      options.paymentDataCallbacks = {
        onPaymentDataChanged: onPaymentDataChanged,
      };
    }

    return new google.payments.api.PaymentsClient(options);
  }

  function buildRequest(total, shippingOptions, defaultShippingId) {
    var req = baseRequest();
    req.transactionInfo = {
      totalPriceStatus: 'FINAL',
      totalPrice: String(total || '0.00'),
      currencyCode: settings.currency || 'USD',
      countryCode: settings.countryCode || 'US',
    };

    // Ask Google Pay for the buyer's email to populate billing_email on the order.
    req.emailRequired = true;

    if (needsShipping) {
      req.shippingAddressRequired = true;

      var hasOptions = Array.isArray(shippingOptions) && shippingOptions.length > 0;

      if (hasOptions) {
        req.shippingOptionRequired = true;
        req.callbackIntents = ['SHIPPING_ADDRESS', 'SHIPPING_OPTION'];
        req.shippingOptionParameters = {
          defaultSelectedOptionId: String(defaultShippingId || ''),
          shippingOptions: shippingOptions.map(function (o) {
            return {
              id: o.id,
              label: o.label,
              description: o.description || '',
            };
          }),
        };
      } else {
        // No rates yet — don't send an empty shippingOptions array (triggers
        // OR_BIBED_06). Re-quote in onPaymentDataChanged once an address exists.
        req.callbackIntents = ['SHIPPING_ADDRESS'];
      }
    }

    return req;
  }

  function surfaceError(props, msg) {
    if (props && typeof props.setExpressPaymentError === 'function') {
      props.setExpressPaymentError(msg);
      return;
    }
    window.alert(msg);
  }

  // Full-screen processing overlay bridging the gap between the Google Pay
  // sheet closing and the redirect to the order-received page (order creation +
  // charge), so the page doesn't look frozen.
  function showLoadingOverlay() {
    if (document.getElementById('easyauthnet-gpay-overlay')) {
      return;
    }

    var overlay = document.createElement('div');
    overlay.id = 'easyauthnet-gpay-overlay';
    overlay.className = 'easyauthnet-gpay-overlay';
    // Inline fallbacks so it dims/blocks even if the stylesheet is stale.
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
    var overlay = document.getElementById('easyauthnet-gpay-overlay');
    if (overlay && overlay.parentNode) {
      overlay.parentNode.removeChild(overlay);
    }
  }

  function isCanceled(err) {
    if (!err) {
      return false;
    }
    if (err.statusCode === 'CANCELED') {
      return true;
    }
    return !!(err.message && /cancel/i.test(err.message));
  }

  function runExpress(props) {
    // The callback (and its callbackIntents) are only valid when shipping is
    // required; pass that through so the two stay in sync.
    var client = makeClient(needsShipping);

    // loadPaymentData() must be called directly within the user's click gesture
    // — any preceding async work (e.g. an AJAX quote) can get the Google Pay
    // popup blocked, which falls back to a full-page redirect (OR_BIBED_15).
    // So we build the request synchronously from the live cart total and start
    // with no shipping options; onPaymentDataChanged fills them in (and updates
    // the total) once Google Pay has an address.
    var req = buildRequest(getCartTotalMajor(), [], '');

    return client
      .loadPaymentData(req)
      .then(function (paymentData) {
        var token =
          paymentData &&
          paymentData.paymentMethodData &&
          paymentData.paymentMethodData.tokenizationData
            ? paymentData.paymentMethodData.tokenizationData.token
            : '';

        if (!token) {
          throw new Error('Google Pay token missing');
        }

        // Sheet has closed and we're about to create + charge the order.
        showLoadingOverlay();

        var shipName = getShippingName(paymentData);
        var billName = getBillingName(paymentData);
        var billAddr = getBillingAddress(paymentData);

        var payload = {
          token: b64utf8(token),
          email: paymentData.email || '',
          shippingName: shipName || billName || '',
          billingName: billName || '',
          billingAddress: billAddr ? JSON.stringify(billAddr) : '',
        };

        if (needsShipping) {
          payload.shippingAddress = paymentData.shippingAddress
            ? JSON.stringify(paymentData.shippingAddress)
            : '';
          payload.shipping_option_id =
            paymentData.shippingOptionData && paymentData.shippingOptionData.id
              ? paymentData.shippingOptionData.id
              : '';
        }

        return post('easyauthnet_gpay_express_pay', payload);
      })
      .then(function (r) {
        window.location.href = r.redirect;
      })
      .catch(function (err) {
        // Failed or cancelled — drop the processing overlay so the page is usable.
        hideLoadingOverlay();

        // Shopper dismissed the Google Pay sheet — nothing to do.
        if (isCanceled(err)) {
          return;
        }

        log('Express error', err);
        var msg =
          err && err.message
            ? err.message
            : (settings.i18n && settings.i18n.failed) || 'Google Pay Express failed';
        surfaceError(props, msg);
      });
  }

  function handleClick(props) {
    // Refresh shipping requirement from the live Blocks cart.
    needsShipping = cartNeedsShipping();

    // This button is intentionally self-contained: it opens the Google Pay
    // sheet and, on success, creates the order server-side and redirects (same
    // as the classic express button). We deliberately do NOT call props.onClick()
    // here — doing so hands control to WooCommerce Blocks' express lifecycle,
    // which starts the regular Google Pay block method's payment processing and
    // opens a second Google Pay surface (the main page redirecting to Google Pay).
    runExpress(props);
  }

  /* ---------------------------------------------------------------------------
   *  React components
   * ------------------------------------------------------------------------ */

  function ExpressButton(props) {
    var ref = useRef(null);

    useEffect(function () {
      var node = ref.current;
      if (!node) {
        return;
      }
      if (!window.google || !google.payments || !google.payments.api) {
        log('Google Pay SDK not available');
        return;
      }

      // isReadyToPay / createButton don't use the data callback.
      var client = makeClient(false);

      client
        .isReadyToPay({
          apiVersion: 2,
          apiVersionMinor: 0,
          allowedPaymentMethods: baseAllowedPaymentMethods(),
        })
        .then(function (res) {
          if (!res || !res.result) {
            return;
          }

          var b = getBtnCfg();
          var btn = client.createButton({
            buttonType: mapButtonType(b.label),
            buttonColor: mapButtonColor(b.color),
            buttonSizeMode: mapButtonSizeMode(b.width),
            onClick: function () {
              handleClick(props);
            },
          });

          node.innerHTML = '';
          node.appendChild(btn);

          try {
            applyButtonStyle(btn);
          } catch (e) {}
        })
        .catch(function (e) {
          log('isReadyToPay failed', e);
        });
    }, []);

    var height = parseInt((settings.button && settings.button.height) || 48, 10) || 48;

    return createElement('div', {
      className: 'easyauthnet-gpay-express-block-wrap',
      ref: ref,
      style: { minHeight: height + 'px', width: '100%' },
    });
  }

  // Static preview shown inside the block editor (no SDK calls).
  function ExpressButtonEdit() {
    return createElement(
      'div',
      {
        className: 'easyauthnet-gpay-express-block-wrap easyauthnet-gpay-express-block-preview',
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
      decodeEntities(settings.title || 'Google Pay')
    );
  }

  function canMakePayment() {
    if (!locationEnabled()) {
      return false;
    }
    if (!settings.gatewayMerchantId) {
      return false;
    }
    if (!window.google || !google.payments || !google.payments.api) {
      return false;
    }

    try {
      var client = new google.payments.api.PaymentsClient({ environment: settings.environment });
      return client
        .isReadyToPay({
          apiVersion: 2,
          apiVersionMinor: 0,
          allowedPaymentMethods: baseAllowedPaymentMethods(),
        })
        .then(function (res) {
          return !!(res && res.result);
        })
        .catch(function () {
          return false;
        });
    } catch (e) {
      return false;
    }
  }

  registerExpressPaymentMethod({
    name: 'easyauthnet_authorizenet_googlepay_express',
    title: decodeEntities(settings.title || 'Google Pay'),
    description: decodeEntities(settings.description || ''),
    gatewayId: 'easyauthnet_authorizenet_googlepay',
    paymentMethodId: 'easyauthnet_authorizenet_googlepay',
    content: createElement(ExpressButton, null),
    edit: createElement(ExpressButtonEdit, null),
    canMakePayment: canMakePayment,
    supports: {
      features: (settings.supports && settings.supports.features) || ['products'],
    },
  });
})();
