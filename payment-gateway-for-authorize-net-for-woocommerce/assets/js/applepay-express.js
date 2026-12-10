(function ($) {
  "use strict";

  var cfg = window.easyauthnet_applepay_express;
  if (!cfg) return;

  // Total shown when the sheet opens. The ApplePaySession must be constructed
  // synchronously inside the click gesture, so the total is cached up front
  // and refreshed whenever WooCommerce re-renders totals.
  var CACHED_TOTAL = String(cfg.total || "0.00");
  var SELECTED_SHIPPING_ID = "";

  function log() {
    if (!cfg.debug) return;
    var args = Array.prototype.slice.call(arguments);
    args.unshift("[EasyAuthNet][ApplePayExpress]");
    // eslint-disable-next-line no-console
    console.log.apply(console, args);
  }

  // Store token as base64 (matches checkout handler behavior).
  function b64utf8(str) {
    return btoa(unescape(encodeURIComponent(String(str || ""))));
  }

  function applePayCapable() {
    try {
      return !!(window.ApplePaySession && ApplePaySession.canMakePayments());
    } catch (e) {
      return false;
    }
  }

  function applePayVersion() {
    return 3;
  }

  function normalizeTotal(total) {
    var n = Number(total);
    if (isNaN(n) || n < 0) n = 0;
    return n.toFixed(2);
  }

  // Full-screen processing overlay bridging the gap between the Apple Pay
  // sheet closing and the redirect to the order-received page (order creation +
  // charge), so the page doesn't look frozen. Reuses the shared overlay styles.
  function showLoadingOverlay() {
    if (document.getElementById("easyauthnet-applepay-overlay")) return;

    var overlay = document.createElement("div");
    overlay.id = "easyauthnet-applepay-overlay";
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
    var overlay = document.getElementById("easyauthnet-applepay-overlay");
    if (overlay && overlay.parentNode) {
      overlay.parentNode.removeChild(overlay);
    }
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

  function quote(shippingContact, shippingOptionId) {
    return post("easyauthnet_applepay_express_quote", {
      shippingContact: shippingContact ? JSON.stringify(shippingContact) : "",
      shipping_option_id: shippingOptionId || "",
    });
  }

  function refreshTotal() {
    quote(null, "")
      .then(function (q) {
        CACHED_TOTAL = normalizeTotal(q.total);
        log("Total refreshed:", CACHED_TOTAL);
      })
      .catch(function () {
        log("Total refresh failed; keeping", CACHED_TOTAL);
      });
  }

  function validateMerchant(validationURL) {
    return post("easyauthnet_applepay_validate", { validation_url: validationURL }).then(function (data) {
      if (!data || !data.merchant_session) throw new Error("Merchant validation failed");
      return data.merchant_session;
    });
  }

  function toAppleShippingMethods(options) {
    return (options || []).map(function (o) {
      return {
        label: o.label,
        detail: o.detail || "",
        amount: normalizeTotal(o.amount),
        identifier: o.id,
      };
    });
  }

  function sheetTotal(amount) {
    return {
      label: cfg.merchantName || document.title,
      amount: normalizeTotal(amount),
    };
  }

  function buildPaymentRequest() {
    var req = {
      countryCode: cfg.countryCode || "US",
      currencyCode: cfg.currency || "USD",
      supportedNetworks: cfg.supportedNetworks || ["visa", "masterCard", "amex", "discover"],
      merchantCapabilities: ["supports3DS"],
      total: sheetTotal(CACHED_TOTAL),
      // Billing address is always requested so the order (and the
      // Authorize.Net billTo) gets a real address even when the cart does not
      // require shipping (virtual products, or no shipping methods).
      requiredBillingContactFields: ["postalAddress", "name"],
      requiredShippingContactFields: cfg.needs_shipping
        ? ["postalAddress", "name", "email", "phone"]
        : ["name", "email"],
    };

    if (cfg.needs_shipping) {
      req.shippingType = "shipping";
    }

    return req;
  }

  function startExpress() {
    if (!applePayCapable()) {
      alert(cfg.i18n && cfg.i18n.not_ready ? cfg.i18n.not_ready : "Apple Pay is not available.");
      return;
    }

    SELECTED_SHIPPING_ID = "";

    var session;
    try {
      session = new ApplePaySession(applePayVersion(), buildPaymentRequest());
    } catch (e) {
      log("Session construction failed", e);
      alert(cfg.i18n && cfg.i18n.failed ? cfg.i18n.failed : "Apple Pay Express failed");
      return;
    }

    session.onvalidatemerchant = function (event) {
      validateMerchant(event.validationURL)
        .then(function (merchantSession) {
          session.completeMerchantValidation(merchantSession);
        })
        .catch(function (err) {
          log("Merchant validation error", err);
          try {
            session.abort();
          } catch (e) {}
          alert(err && err.message ? err.message : (cfg.i18n && cfg.i18n.failed) || "Apple Pay Express failed");
        });
    };

    if (cfg.needs_shipping) {
      session.onshippingcontactselected = function (event) {
        quote(event.shippingContact, "")
          .then(function (q) {
            var options = Array.isArray(q.shipping_options) ? q.shipping_options : [];

            if (!options.length && q.shipping_required) {
              session.completeShippingContactSelection({
                newTotal: sheetTotal(q.total),
                newShippingMethods: [],
                errors: [
                  new ApplePayError(
                    "shippingContactInvalid",
                    "postalAddress",
                    cfg.i18n && cfg.i18n.no_shipping
                      ? cfg.i18n.no_shipping
                      : "No shipping methods are available for this address."
                  ),
                ],
              });
              return;
            }

            SELECTED_SHIPPING_ID = String(q.default_shipping_option_id || (options[0] && options[0].id) || "");
            CACHED_TOTAL = normalizeTotal(q.total);

            session.completeShippingContactSelection({
              newTotal: sheetTotal(q.total),
              newShippingMethods: toAppleShippingMethods(options),
            });
          })
          .catch(function (err) {
            log("Quote error", err);
            session.completeShippingContactSelection({
              newTotal: sheetTotal(CACHED_TOTAL),
              newShippingMethods: [],
              errors: [
                new ApplePayError(
                  "shippingContactInvalid",
                  "postalAddress",
                  err && err.message ? err.message : "Unable to calculate shipping"
                ),
              ],
            });
          });
      };

      session.onshippingmethodselected = function (event) {
        var id = event.shippingMethod && event.shippingMethod.identifier ? event.shippingMethod.identifier : "";
        SELECTED_SHIPPING_ID = String(id || "");

        quote(null, SELECTED_SHIPPING_ID)
          .then(function (q) {
            CACHED_TOTAL = normalizeTotal(q.total);
            session.completeShippingMethodSelection({
              newTotal: sheetTotal(q.total),
            });
          })
          .catch(function (err) {
            log("Method quote error", err);
            session.completeShippingMethodSelection({
              newTotal: sheetTotal(CACHED_TOTAL),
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
        alert(cfg.i18n && cfg.i18n.failed ? cfg.i18n.failed : "Apple Pay Express failed");
        return;
      }

      var shippingContact = payment.shippingContact || null;
      var billingContact = payment.billingContact || null;

      var payload = {
        token: b64utf8(JSON.stringify(paymentData)),
        email: shippingContact && shippingContact.emailAddress ? shippingContact.emailAddress : "",
        shippingContact: shippingContact ? JSON.stringify(shippingContact) : "",
        billingContact: billingContact ? JSON.stringify(billingContact) : "",
      };

      if (cfg.needs_shipping) {
        payload.shipping_option_id = SELECTED_SHIPPING_ID;
      }

      post("easyauthnet_applepay_express_pay", payload)
        .then(function (r) {
          session.completePayment(ApplePaySession.STATUS_SUCCESS);
          // The sheet closes and we're about to land on order-received.
          showLoadingOverlay();
          window.location.href = r.redirect;
        })
        .catch(function (err) {
          hideLoadingOverlay();
          try {
            session.completePayment(ApplePaySession.STATUS_FAILURE);
          } catch (e) {}
          log("Express pay error", err);
          alert(err && err.message ? err.message : (cfg.i18n && cfg.i18n.failed) || "Apple Pay Express failed");
        });
    };

    session.oncancel = function () {
      log("Sheet cancelled");
      hideLoadingOverlay();
    };

    session.begin();
  }

  /* -------------------------------------------------------------------------
   *  Button rendering
   * ---------------------------------------------------------------------- */

  function getBtnCfg() {
    return cfg && cfg.button ? cfg.button : {};
  }

  // Maps the admin label to CSS -apple-pay-button-type values.
  function mapButtonType(label) {
    label = String(label || "").toLowerCase();
    switch (label) {
      case "plain":
        return "plain";
      case "buy":
        return "buy";
      case "checkout":
        return "check-out";
      case "donate":
        return "donate";
      case "book":
        return "book";
      case "order":
        return "order";
      case "subscribe":
        return "subscribe";
      case "pay":
      default:
        return "pay";
    }
  }

  function mapButtonColor(color) {
    color = String(color || "").toLowerCase();
    return color === "white" || color === "white-outline" ? color : "black";
  }

  function createButton() {
    var b = getBtnCfg();
    var btn = document.createElement("button");
    btn.type = "button";
    btn.className = "easyauthnet-apple-pay-button";
    btn.setAttribute("aria-label", "Apple Pay");

    // Native Apple Pay button styling (Safari only, which is the only place
    // this code runs). Inline so it works even if the stylesheet is stale.
    btn.style.cssText =
      "-webkit-appearance: -apple-pay-button;" +
      "-apple-pay-button-type: " + mapButtonType(b.label) + ";" +
      "-apple-pay-button-style: " + mapButtonColor(b.color) + ";" +
      "display: block; box-sizing: border-box; border: 0; margin: 0; padding: 0; cursor: pointer;";

    var h = parseInt(b.height, 10);
    if (!(h > 0)) h = 48;
    btn.style.height = h + "px";
    btn.style.minHeight = h + "px";

    if (String(b.width || "").toLowerCase() === "auto") {
      btn.style.minWidth = "200px";
    } else {
      btn.style.width = "100%";
    }

    var shape = String(b.shape || "rect").toLowerCase();
    btn.style.borderRadius = shape === "pill" ? "9999px" : "4px";
    btn.style.overflow = "hidden";

    btn.addEventListener("click", function (e) {
      e.preventDefault();
      startExpress();
    });

    return btn;
  }

  function mountButton() {
    if (!applePayCapable()) {
      log("Apple Pay not capable on this device/browser");
      return;
    }

    var $wraps = $(".easyauthnet-applepay-express-wrap");
    if (!$wraps.length) return;

    // When Google Pay printed the shared Express Checkout fieldset on the
    // checkout page, our wrap was rendered as a bare placeholder - move it
    // inside the shared gateways container so both buttons share one area.
    var $shared = $(".easyauthnet_express_checkout_gateways").first();
    $wraps.each(function () {
      var $w = $(this);
      if ($w.hasClass("checkout") && $shared.length && !$.contains($shared[0], this)) {
        var holder = document.createElement("div");
        holder.className = "express_payment_method_applepay";
        $shared.append(holder);
        $(holder).append($w);
      }
    });

    $wraps.each(function () {
      var $w = $(this);
      $w.empty().append(createButton());
      $w.show();
    });

    // Reveal the wrappers that are hidden until capability is confirmed.
    $(".easyauthnet-applepay-express-container, .easyauthnet-applepay-express-separator").show();
  }

  $(function () {
    mountButton();
    refreshTotal();

    // Keep the cached sheet total in sync with cart/checkout re-renders.
    $(document.body).on("updated_cart_totals updated_checkout", function () {
      refreshTotal();
    });
  });
})(jQuery);
