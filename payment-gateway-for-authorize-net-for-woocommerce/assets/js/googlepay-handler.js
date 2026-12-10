(function ($) {
  "use strict";

  var params = null;
  var IN_FLIGHT = false;

  function dbg() {
    if (!params || !params.debug) return;
    var args = Array.prototype.slice.call(arguments);
    args.unshift("[EasyAuthNet][GPay]");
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

  function getSelectedMethod() {
    return $('input[name="payment_method"]:checked').val() || "";
  }

  function isGooglePaySelected() {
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

  function buildPaymentsClient() {
    return new google.payments.api.PaymentsClient({
      environment: params.environment === "live" ? "PRODUCTION" : "TEST"
    });
  }

  function buildIsReadyToPayRequest() {
    return {
      apiVersion: 2,
      apiVersionMinor: 0,
      allowedPaymentMethods: [{
        type: "CARD",
        parameters: {
          allowedAuthMethods: ["PAN_ONLY", "CRYPTOGRAM_3DS"],
          allowedCardNetworks: ["AMEX", "DISCOVER", "JCB", "MASTERCARD", "VISA"]
        }
      }]
    };
  }

  function normalizeTotal(total) {
    var n = Number(total);
    if (isNaN(n) || n < 0) n = 0;
    return n.toFixed(2);
  }

  function buildPaymentDataRequest(total) {
    var req = {
      apiVersion: 2,
      apiVersionMinor: 0,
      allowedPaymentMethods: [{
        type: "CARD",
        parameters: {
          allowedAuthMethods: ["PAN_ONLY", "CRYPTOGRAM_3DS"],
          allowedCardNetworks: ["AMEX", "DISCOVER", "JCB", "MASTERCARD", "VISA"]
        },
        tokenizationSpecification: {
          type: "PAYMENT_GATEWAY",
          parameters: {
            gateway: "authorizenet",
            gatewayMerchantId: params.gatewayMerchantId
          }
        }
      }],
      merchantInfo: {
        merchantName: params.merchantName || ""
      },
      transactionInfo: {
        totalPriceStatus: "FINAL",
        // ✅ IMPORTANT: use the passed total (not params.total)
        totalPrice: normalizeTotal(total),
        currencyCode: params.currency || "USD",
        countryCode: params.countryCode || "US"
      }
    };

    if (params.googleMerchantId) {
      req.merchantInfo.merchantId = params.googleMerchantId;
    }

    return req;
  }

  function startGooglePay() {
    var $token = getTokenField();

    // token already present
    if ($token.val()) return Promise.resolve(true);

    var client = buildPaymentsClient();

    return client.isReadyToPay(buildIsReadyToPayRequest())
      .then(function (resp) {
        if (!resp || !resp.result) throw new Error("Google Pay not ready");

        // Use PHP-provided total (params.total) here.
        // If you later add AJAX total refresh, replace params.total with returned value.
        var total = Number(params.total || 0);

        dbg("Opening GPay with total=", total);

        return client.loadPaymentData(buildPaymentDataRequest(total));
      })
      .then(function (paymentData) {
        // Avoid optional chaining for compatibility
        var token =
          paymentData &&
          paymentData.paymentMethodData &&
          paymentData.paymentMethodData.tokenizationData &&
          paymentData.paymentMethodData.tokenizationData.token;

        if (!token) throw new Error("Google Pay token missing");

        // ✅ Authorize.Net expects opaqueData.dataValue to be base64-encoded
        var tokenB64 = base64EncodeUtf8(token);

        // Store base64 token for PHP
        $token.val(tokenB64);

        dbg("Token stored (raw len / b64 len) =", String(token).length, String(tokenB64).length);
        dbg("Token b64 prefix =", String(tokenB64).substring(0, 12));

        return true;
      });
  }

  function showError(err) {
    unblockCheckout();
    IN_FLIGHT = false;
    alert((err && err.message) ? err.message : "Google Pay failed");
  }

  $(function () {
    if (!window.easyauthnet_googlepay_params) return;
    params = window.easyauthnet_googlepay_params;

    dbg("Init", params);

    // Clear token on checkout refresh (but not while paying)
    $(document.body).on("updated_checkout", function () {
      if (IN_FLIGHT) return;
      getTokenField().val("");
    });

    // Intercept Place Order click
    $(document).on("click", "#place_order", function (e) {
      if (!isGooglePaySelected()) return true;

      var $token = getTokenField();
      if ($token.val()) return true;

      e.preventDefault();
      e.stopImmediatePropagation();

      if (IN_FLIGHT) return false;
      IN_FLIGHT = true;

      blockCheckout();

      startGooglePay()
        .then(function () {
          IN_FLIGHT = false;
          unblockCheckout();
          $("form.checkout").trigger("submit");
        })
        .catch(showError);

      return false;
    });

    // Safety net for Woo submit flow
    $("form.checkout").on("checkout_place_order_" + params.gateway_id, function () {
      var $token = getTokenField();
      return !!$token.val();
    });
  });

})(jQuery);
