(function () {
  'use strict';

  const { createElement, isValidElement } = wp.element;
  const { getSetting } = wc.wcSettings;
  const { registerPaymentMethod } = wc.wcBlocksRegistry;
  const { decodeEntities } = wp.htmlEntities;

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
      if (
        window.wc &&
        wc.wcBlocksData &&
        wc.wcBlocksData.checkout &&
        typeof wc.wcBlocksData.checkout.getCheckoutTotals === 'function'
      ) {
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
    return Number.isFinite(minorNum) ? minorNum / 100 : 0;
  }

  function descriptionOrFallback(desc, fallback) {
    const d = (desc || '').toString().trim();
    return d ? decodeEntities(d) : fallback;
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
      content: (function(){
        const Content = config.content(settings, description);
        if (Content === null || typeof Content === 'undefined') return null;
        if (isValidElement(Content)) return Content;
        if (typeof Content === 'function') return createElement(Content);
        return null;
      })(),
      edit: (function(){
        const Content = config.content(settings, description);
        if (Content === null || typeof Content === 'undefined') return null;
        if (isValidElement(Content)) return Content;
        if (typeof Content === 'function') return createElement(Content);
        return null;
      })(),
      supports: config.supports(settings),
      paymentMethodId: gatewayId,
    });
  }

  window.EasyAuthNetAuthorizeNetBlocksCommon = {
    base64EncodeUnicode,
    getCheckoutTotalMajor,
    descriptionOrFallback,
    registerIfConfigured,
  };
})();
