jQuery(function ($) {
    $('.easyauthnet-action-button').on('click', function (e) {
        $('.easyauthnet-review-notice').fadeOut();
        e.preventDefault();

        const action = $(this).data('action');
        const reviewUrl = (typeof easyauthnetAjax !== 'undefined' && easyauthnetAjax.review_url)
                ? easyauthnetAjax.review_url
                : 'https://wordpress.org/support/plugin/payment-gateway-for-authorize-net-for-woocommerce/reviews/#new-post';

        if (action === 'reviewed') {
            window.open(reviewUrl, '_blank');
        }

        $.post(easyauthnetAjax.ajax_url, {
            action: 'easyauthnet_handle_review_action',
            review_action: action,
            nonce: easyauthnetAjax.nonce
        }, function (response) {
            if (!(response && response.success)) {
                console.error(response && response.data ? response.data : 'Unknown error');
            }
        });
    });
});
