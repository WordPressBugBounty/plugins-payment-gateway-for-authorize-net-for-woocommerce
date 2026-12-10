(function ($) {
  "use strict";

  var cfg = window.easyauthnet_gpay_express;
  if (!cfg) return;

  function log() {
    if (!cfg.debug) return;
    var args = Array.prototype.slice.call(arguments);
    args.unshift("[EasyAuthNet][GPayExpress]");
    // eslint-disable-next-line no-console
    console.log.apply(console, args);
  }

  // Store token as base64 (matches checkout handler behavior).
  function b64utf8(str) {
    return btoa(unescape(encodeURIComponent(String(str || ""))));
  }

  // Full-screen processing overlay bridging the gap between the Google Pay
  // sheet closing and the redirect to the order-received page (order creation +
  // charge), so the page doesn't look frozen.
  function showLoadingOverlay() {
    if (document.getElementById("easyauthnet-gpay-overlay")) return;

    var overlay = document.createElement("div");
    overlay.id = "easyauthnet-gpay-overlay";
    overlay.className = "easyauthnet-gpay-overlay";
    // Inline fallbacks so it dims/blocks even if the stylesheet is stale.
    overlay.style.position = "fixed";
    overlay.style.top = "0";
    overlay.style.left = "0";
    overlay.style.right = "0";
    overlay.style.bottom = "0";
    overlay.style.display = "flex";
    overlay.style.flexDirection = "column";
    overlay.style.alignItems = "center";
    overlay.style.justifyContent = "center";
    overlay.style.gap = "14px";
    overlay.style.background = "rgba(255, 255, 255, 0.7)";
    overlay.style.zIndex = "999999";

    var spinner = document.createElement("div");
    spinner.className = "easyauthnet-gpay-overlay__spinner";

    var text = document.createElement("div");
    text.className = "easyauthnet-gpay-overlay__text";
    text.textContent = cfg.i18n && cfg.i18n.processing ? cfg.i18n.processing : "Processing your order…";

    overlay.appendChild(spinner);
    overlay.appendChild(text);
    document.body.appendChild(overlay);
  }

  function hideLoadingOverlay() {
    var overlay = document.getElementById("easyauthnet-gpay-overlay");
    if (overlay && overlay.parentNode) {
      overlay.parentNode.removeChild(overlay);
    }
  }

  function getBillingName(paymentData) {
    try {
      var info = paymentData && paymentData.paymentMethodData && paymentData.paymentMethodData.info;
      var ba = info && info.billingAddress;
      return ba && ba.name ? String(ba.name) : "";
    } catch (e) {
      return "";
    }
  }

  function getShippingName(paymentData) {
    try {
      var sa = paymentData && paymentData.shippingAddress;
      return sa && sa.name ? String(sa.name) : "";
    } catch (e) {
      return "";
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

  // Only attach paymentDataCallbacks when the request will include
  // callbackIntents (i.e. when shipping is required). Registering the callback
  // without callbackIntents makes Google Pay throw inside loadPaymentData.
  function paymentsClient(withCallbacks) {
    var options = { environment: cfg.environment };

    if (withCallbacks) {
      options.paymentDataCallbacks = {
        onPaymentDataChanged: onPaymentDataChanged,
      };
    }

    return new google.payments.api.PaymentsClient(options);
  }

  function allowedPaymentMethods() {
    return [
      {
        type: "CARD",
        parameters: {
          allowedAuthMethods: ["PAN_ONLY", "CRYPTOGRAM_3DS"],
          allowedCardNetworks: ["AMEX", "DISCOVER", "JCB", "MASTERCARD", "VISA"],
          // Always request the buyer's billing address so the order (and the
          // Authorize.Net billTo) gets a real address even when the cart does
          // not require shipping (virtual products, or no shipping methods).
          billingAddressRequired: true,
          billingAddressParameters: { format: "FULL" },
        },
        tokenizationSpecification: {
          type: "PAYMENT_GATEWAY",
          parameters: {
            gateway: "authorizenet",
            gatewayMerchantId: cfg.gatewayMerchantId,
          },
        },
      },
    ];
  }

  function baseRequest() {
    var req = {
      apiVersion: 2,
      apiVersionMinor: 0,
      allowedPaymentMethods: allowedPaymentMethods(),
      merchantInfo: { merchantName: cfg.merchantName || "" },
    };

    // Google Pay requires merchantId in PRODUCTION environment.
    if (cfg.googleMerchantId) {
      req.merchantInfo.merchantId = String(cfg.googleMerchantId);
    }

    return req;
  }

  function getBtnCfg() {
    return cfg && cfg.button ? cfg.button : {};
  }

  function mapButtonColor(color) {
    color = String(color || "").toLowerCase();
    return color === "black" || color === "white" ? color : "black";
  }

  function mapButtonSizeMode(width) {
    width = String(width || "").toLowerCase();
    return width === "auto" ? "static" : "fill";
  }

  function mapButtonType(label) {
    label = String(label || "").toLowerCase();

    // Your dropdown includes "plain". Google Pay doesn't have a "plain" type in v2,
    // so fallback to "pay" (safe default).
    if (label === "plain") return "pay";

    // Allowed: buy, checkout, donate, book, order, pay, subscribe
    switch (label) {
      case "buy":
      case "checkout":
      case "donate":
      case "book":
      case "order":
      case "pay":
      case "subscribe":
        return label;
      default:
        return "pay";
    }
  }

  function applyButtonStyle(btn) {
    var b = getBtnCfg();

    var h = parseInt(b.height, 10);
    if (h > 0) {
      btn.style.height = h + "px";
      btn.style.minHeight = h + "px";
    }

    var shape = String(b.shape || "rect").toLowerCase();
    if (shape === "pill") {
      btn.style.borderRadius = "9999px";
      btn.style.overflow = "hidden";
    } else {
      btn.style.borderRadius = "4px";
      btn.style.overflow = "hidden";
    }
  }

  function syncGpayWidthWithCheckout() {
    var b = getBtnCfg();
    if (String(b.width || "").toLowerCase() === "auto") return;

    var checkoutEl = document.querySelector(".wc-proceed-to-checkout");
    var gpayWrap = document.querySelector(".easyauthnet-gpay-express-wrap");
    if (!checkoutEl || !gpayWrap) return;

    var width = checkoutEl.getBoundingClientRect().width;
    if (width && width > 0) {
      gpayWrap.style.maxWidth = width + "px";
      gpayWrap.style.marginLeft = "auto";
      gpayWrap.style.marginRight = "auto";
    }
  }

  function buildRequest(total, shippingOptions, defaultShippingId) {
    var req = baseRequest();
    req.transactionInfo = {
      totalPriceStatus: "FINAL",
      totalPrice: String(total || "0.00"),
      currencyCode: cfg.currency || "USD",
      countryCode: cfg.countryCode || "US",
    };

    // Ask Google Pay to return the buyer's email so we can populate
    // billing_email on the order (used for receipts, shipping updates, etc.).
    req.emailRequired = true;

    if (cfg.needs_shipping) {
      req.shippingAddressRequired = true;

      var hasOptions = Array.isArray(shippingOptions) && shippingOptions.length > 0;

      if (hasOptions) {
        req.shippingOptionRequired = true;
        req.callbackIntents = ["SHIPPING_ADDRESS", "SHIPPING_OPTION"];
        req.shippingOptionParameters = {
          defaultSelectedOptionId: String(defaultShippingId || ""),
          shippingOptions: shippingOptions.map(function (o) {
            return {
              id: o.id,
              label: o.label,
              description: o.description || "",
            };
          }),
        };
      } else {
        // No rates yet (no address selected, or no shipping zones configured).
        // Don't send shippingOptionParameters with an empty array — that triggers
        // OR_BIBED_06 in Google Pay. We re-quote in onPaymentDataChanged once
        // the shopper picks an address.
        req.callbackIntents = ["SHIPPING_ADDRESS"];
      }
    }

    return req;
  }

  function post(action, dataObj) {
    var data = $.extend({ action: action, nonce: cfg.nonce }, dataObj || {});
    return $.ajax({
      url: cfg.ajax_url,
      method: "POST",
      data: data,
      dataType: "json",
    }).then(function (resp) {
      if (!resp || !resp.success) {
        var msg = resp && resp.data && resp.data.message ? resp.data.message : "Request failed";
        throw new Error(msg);
      }
      return resp.data;
    });
  }

  function quote(shippingAddress, shippingOptionId) {
    return post("easyauthnet_gpay_express_quote", {
      shippingAddress: shippingAddress ? JSON.stringify(shippingAddress) : "",
      shipping_option_id: shippingOptionId || "",
    });
  }

  function onPaymentDataChanged(intermediatePaymentData) {
    if (!cfg.needs_shipping) return {};

    var addr = intermediatePaymentData.shippingAddress || null;
    var optId =
      intermediatePaymentData.shippingOptionData && intermediatePaymentData.shippingOptionData.id
        ? intermediatePaymentData.shippingOptionData.id
        : "";

    return quote(addr, optId)
      .then(function (q) {
        var options = Array.isArray(q.shipping_options) ? q.shipping_options : [];

        if (!options.length) {
          // Only block when shipping is genuinely required (methods exist but
          // none serve this address). When the store has no shipping methods
          // configured at all, proceed without shipping — matching WooCommerce.
          if (q.shipping_required) {
            return {
              error: {
                reason: "SHIPPING_ADDRESS_UNSERVICEABLE",
                message:
                  cfg.i18n && cfg.i18n.no_shipping
                    ? cfg.i18n.no_shipping
                    : "No shipping methods are available for this address.",
                intent: "SHIPPING_ADDRESS",
              },
            };
          }

          return {
            newTransactionInfo: {
              totalPriceStatus: "FINAL",
              totalPrice: String(q.total),
              currencyCode: String(q.currency || cfg.currency || "USD"),
              countryCode: cfg.countryCode || "US",
            },
          };
        }

        return {
          newTransactionInfo: {
            totalPriceStatus: "FINAL",
            totalPrice: String(q.total),
            currencyCode: String(q.currency || cfg.currency || "USD"),
            countryCode: cfg.countryCode || "US",
          },
          newShippingOptionParameters: {
            defaultSelectedOptionId: String(q.default_shipping_option_id || ""),
            shippingOptions: options.map(function (o) {
              return {
                id: o.id,
                label: o.label,
                description: o.description || "",
              };
            }),
          },
        };
      })
      .catch(function (e) {
        return {
          error: {
            reason: "SHIPPING_ADDRESS_UNSERVICEABLE",
            message: e && e.message ? e.message : "Unable to calculate shipping",
            intent: "SHIPPING_ADDRESS",
          },
        };
      });
  }

  function startExpress() {
    var client = paymentsClient(cfg.needs_shipping);

    return quote(null, "")
      .then(function (q) {
        var req = buildRequest(q.total, q.shipping_options || [], q.default_shipping_option_id || "");
        return client.loadPaymentData(req);
      })
      .then(function (paymentData) {
        var token =
          paymentData &&
          paymentData.paymentMethodData &&
          paymentData.paymentMethodData.tokenizationData
            ? paymentData.paymentMethodData.tokenizationData.token
            : "";

        if (!token) throw new Error("Google Pay token missing");

        // Sheet has closed and we're about to create + charge the order.
        showLoadingOverlay();

        var shipName = getShippingName(paymentData);
        var billName = getBillingName(paymentData);
        var billAddr = getBillingAddress(paymentData);

        var payload = {
          token: b64utf8(token),
          email: paymentData.email || "",
          // Send raw "First Last" strings; PHP parses them.
          shippingName: shipName || billName || "",
          billingName: billName || "",
          billingAddress: billAddr ? JSON.stringify(billAddr) : "",
        };

        if (cfg.needs_shipping) {
          payload.shippingAddress = paymentData.shippingAddress ? JSON.stringify(paymentData.shippingAddress) : "";
          payload.shipping_option_id =
            paymentData.shippingOptionData && paymentData.shippingOptionData.id ? paymentData.shippingOptionData.id : "";
        }

        return post("easyauthnet_gpay_express_pay", payload);
      })
      .then(function (r) {
        window.location.href = r.redirect;
      })
      .catch(function (err) {
        // Failed or cancelled — drop the processing overlay so the page is usable.
        hideLoadingOverlay();
        log("Express error", err);
        alert(
          err && err.message
            ? err.message
            : cfg.i18n && cfg.i18n.failed
            ? cfg.i18n.failed
            : "Google Pay Express failed"
        );
      });
  }

  function mountButton() {
    var $wraps = $(".easyauthnet-gpay-express-wrap");
    if (!$wraps.length) return;

    // isReadyToPay / createButton don't use the data callback.
    var client = paymentsClient(false);

    return client
      .isReadyToPay({
        apiVersion: 2,
        apiVersionMinor: 0,
        allowedPaymentMethods: [
          {
            type: "CARD",
            parameters: {
              allowedAuthMethods: ["PAN_ONLY", "CRYPTOGRAM_3DS"],
              allowedCardNetworks: ["AMEX", "DISCOVER", "JCB", "MASTERCARD", "VISA"],
            },
          },
        ],
      })
      .then(function (r) {
        if (!r || !r.result) return;

        var b = getBtnCfg();

        $wraps.each(function () {
          var $w = $(this);

          var btn = client.createButton({
            buttonType: mapButtonType(b.label),
            buttonColor: mapButtonColor(b.color),
            buttonSizeMode: mapButtonSizeMode(b.width),
            onClick: startExpress,
          });

          $w.empty().append(btn);

          try {
            applyButtonStyle(btn);
          } catch (e) {}
        });

        setTimeout(syncGpayWidthWithCheckout, 0);
      })
      .catch(function (e) {
        log("isReadyToPay failed", e);
      });
  }

  $(function () {
    mountButton();
  });
})(jQuery);
