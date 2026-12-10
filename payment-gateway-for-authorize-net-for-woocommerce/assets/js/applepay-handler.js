(function ($) {
  "use strict";

  var params = null;
  var IN_FLIGHT = false;
  // Total shown in the Apple Pay sheet. Seeded from PHP and refreshed on
  // updated_checkout, because the ApplePaySession must be constructed
  // synchronously inside the click gesture - no time for an AJAX round-trip.
  var CACHED_TOTAL = "0.00";

  function dbg() {
    if (!params || !params.debug) return;
    var args = Array.prototype.slice.call(arguments);
    args.unshift("[EasyAuthNet][ApplePay]");
    console.log.apply(console, args);
  }

  // UTF-8 safe base64 encode
  function base64EncodeUtf8(str) {
    str = String(str || "");
    try {
      return btoa(unescape(encodeURIComponent(str)));
    } catch (e) {
      // If btoa fails, we want to surface it rather than silently sending a bad token
      throw new Error("Base64 encoding failed");
    }
  }

  function applePayCapable() {
    try {
      return !!(window.ApplePaySession && ApplePaySession.canMakePayments());
    } catch (e) {
      return false;
    }
  }

  function applePayVersion() {
    var v = 3;
    try {
      while (v < 14 && ApplePaySession.supportsVersion(v + 1)) v++;
    } catch (e) {}
    return Math.min(v, 3);
  }

  function getSelectedMethod() {
    return $('input[name="payment_method"]:checked').val() || "";
  }

  function isApplePaySelected() {
    return params && getSelectedMethod() === params.gateway_id;
  }

  function getTokenField() {
    return $("#" + params.token_field);
  }

  function blockCheckout() {
    $("#place_order").prop("disabled", true);
  }

  function unblockCheckout() {
    $("#place_order").prop("disabled", false);
  }

  function normalizeTotal(total) {
    var n = Number(total);
    if (isNaN(n) || n < 0) n = 0;
    return n.toFixed(2);
  }

  // The gateway only renders for capable browsers client-side; the server
  // cannot know, so hide the radio option everywhere Apple Pay can't run.
  function toggleMethodVisibility() {
    var $li = $(".payment_method_" + params.gateway_id).closest("li");
    if (!$li.length) {
      $li = $("li.payment_method_" + params.gateway_id);
    }
    if (!applePayCapable()) {
      $li.hide();
      // If it was the selected method, fall back to the first visible one.
      if (isApplePaySelected()) {
        $('input[name="payment_method"]:visible').first().prop("checked", true).trigger("change");
      }
    } else {
      $li.show();
    }
  }

  function refreshTotal() {
    // Order-pay totals are fixed server-side; params.total is already right.
    if (params.is_order_pay) return;

    $.ajax({
      url: params.ajax_url,
      method: "POST",
      dataType: "json",
      data: {
        action: "easyauthnet_applepay_express_quote",
        nonce: params.nonce,
      },
    })
      .done(function (resp) {
        if (resp && resp.success && resp.data && resp.data.total) {
          CACHED_TOTAL = normalizeTotal(resp.data.total);
          dbg("Total refreshed:", CACHED_TOTAL);
        }
      })
      .fail(function () {
        dbg("Total refresh failed; keeping", CACHED_TOTAL);
      });
  }

  function validateMerchant(validationURL) {
    return $.ajax({
      url: params.ajax_url,
      method: "POST",
      dataType: "json",
      data: {
        action: "easyauthnet_applepay_validate",
        nonce: params.nonce,
        validation_url: validationURL,
      },
    }).then(function (resp) {
      if (!resp || !resp.success || !resp.data || !resp.data.merchant_session) {
        var msg = resp && resp.data && resp.data.message ? resp.data.message : "Merchant validation failed";
        throw new Error(msg);
      }
      return resp.data.merchant_session;
    });
  }

  function buildPaymentRequest(total) {
    return {
      countryCode: params.countryCode || "US",
      currencyCode: params.currency || "USD",
      supportedNetworks: params.supportedNetworks || ["visa", "masterCard", "amex", "discover"],
      merchantCapabilities: ["supports3DS"],
      total: {
        label: params.merchantName || document.title,
        amount: normalizeTotal(total),
      },
    };
  }

  // Must be called synchronously inside the click gesture: Safari refuses to
  // construct an ApplePaySession from an async callback.
  function startApplePay(onSuccess, onFail) {
    var $token = getTokenField();

    var session;
    try {
      session = new ApplePaySession(applePayVersion(), buildPaymentRequest(CACHED_TOTAL));
    } catch (e) {
      onFail(e);
      return;
    }

    session.onvalidatemerchant = function (event) {
      validateMerchant(event.validationURL)
        .then(function (merchantSession) {
          session.completeMerchantValidation(merchantSession);
        })
        .catch(function (err) {
          dbg("Merchant validation error", err);
          try {
            session.abort();
          } catch (e) {}
          onFail(err);
        });
    };

    session.onpaymentauthorized = function (event) {
      try {
        var paymentData = event.payment && event.payment.token ? event.payment.token.paymentData : null;
        if (!paymentData) throw new Error("Apple Pay token missing");

        // Authorize.Net expects opaqueData.dataValue to be the base64-encoded
        // paymentData JSON.
        var tokenB64 = base64EncodeUtf8(JSON.stringify(paymentData));
        $token.val(tokenB64);

        dbg("Token stored (b64 len) =", String(tokenB64).length);

        session.completePayment(ApplePaySession.STATUS_SUCCESS);
        onSuccess();
      } catch (err) {
        try {
          session.completePayment(ApplePaySession.STATUS_FAILURE);
        } catch (e) {}
        onFail(err);
      }
    };

    session.oncancel = function () {
      dbg("Sheet cancelled");
      unblockCheckout();
      IN_FLIGHT = false;
    };

    session.begin();
  }

  function showError(err) {
    unblockCheckout();
    IN_FLIGHT = false;
    alert(err && err.message ? err.message : (params.i18n && params.i18n.failed) || "Apple Pay failed");
  }

  $(function () {
    if (!window.easyauthnet_applepay_params) return;
    params = window.easyauthnet_applepay_params;
    CACHED_TOTAL = normalizeTotal(params.total);

    dbg("Init", params);

    toggleMethodVisibility();
    refreshTotal();

    // Clear token on checkout refresh (but not while paying), re-gate the
    // option (the payment list is re-rendered) and refresh the sheet total.
    $(document.body).on("updated_checkout", function () {
      toggleMethodVisibility();
      if (IN_FLIGHT) return;
      getTokenField().val("");
      refreshTotal();
    });

    // Intercept Place Order click
    $(document).on("click", "#place_order", function (e) {
      if (!isApplePaySelected()) return true;

      var $token = getTokenField();
      if ($token.val()) return true;

      e.preventDefault();
      e.stopImmediatePropagation();

      if (IN_FLIGHT) return false;
      IN_FLIGHT = true;

      if (!applePayCapable()) {
        showError(new Error((params.i18n && params.i18n.not_ready) || "Apple Pay is not available."));
        return false;
      }

      blockCheckout();

      startApplePay(
        function () {
          IN_FLIGHT = false;
          unblockCheckout();
          // form.checkout on the normal checkout; form#order_review on the
          // customer-payment (order-pay) page.
          var $form = $("form.checkout");
          if (!$form.length) {
            $form = $("form#order_review");
          }
          $form.trigger("submit");
        },
        showError
      );

      return false;
    });

    // Safety net for Woo submit flow
    $("form.checkout").on("checkout_place_order_" + params.gateway_id, function () {
      var $token = getTokenField();
      return !!$token.val();
    });
  });
})(jQuery);
