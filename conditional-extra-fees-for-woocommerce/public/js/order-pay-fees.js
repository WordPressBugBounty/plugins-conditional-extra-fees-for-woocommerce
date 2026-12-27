(function ($) {
    'use strict';
    jQuery(function ($) {
        const orderPayReferrer = $('input[name="_wp_http_referer"]').val();
        let referrerArr = '';

        if (orderPayReferrer != undefined) {
            referrerArr = orderPayReferrer.split('/');
        }

        $('form#order_review')
            .off('change.pisolCefwOrderPay')
            .on('change.pisolCefwOrderPay', 'input[name="payment_method"]', updateFees);

        /** This section make sure the payment method is same as saved in object on page reload, without this woocommerce 
         * will select the first payment method in the list and that will cause the fees to be removed from the order.
         */
        // NEW: reselect the gateway saved on the order before the first update.
        const $saved = $('#order_review input[name="payment_method"]').filter(function () {
            return this.value === pisol_checkout_order_id.payment_method;
        });

        if ($saved.length) {
            $saved.prop('checked', true).trigger('click'); // also opens its payment box
        }
        /** End of user selected payment method auto applied */

        if ($('input[name="payment_method"]:checked').length) {
            updateFees();
        }

        function updateFees() {
            if ($("#order_review").hasClass('pi-processing')) return;

            const order_id = (pisol_checkout_order_id.order_id) ? pisol_checkout_order_id.order_id : referrerArr[3];

            $('#place_order').prop('disabled', true);

            $("#order_review").addClass('pi-processing');

            var paymentMethod = $('input[name="payment_method"]:checked').val();

            // Get Payment Title and strip out all html tags.
            var paymentMethodTitle = $(`label[for="payment_method_${paymentMethod}"]`).text().replace(/[\t\n]+/g, '').trim();

            const data = {
                payment_method: paymentMethod,
                payment_method_title: paymentMethodTitle,
                order_id: order_id,
                order_key: pisol_checkout_order_id.order_key,
                security: pisol_checkout_order_id.update_payment_method_nonce,
            };

            // We need to set the payment method blank because when second time when it comes here on changing the payment method it should take that changed value and not the payment method present in the order.
            pisol_checkout_order_id.payment_method = '';

            $.post('?wc-ajax=update_fees', data, (response) => {
                $('#place_order').prop('disabled', false);
                $("#order_review").removeClass('pi-processing');
                if (response && response.fragments) {
                    var shop_table = $(response.fragments).find('table.shop_table');
                    $('#order_review .shop_table').replaceWith(shop_table);

                    /**
                     * this is removed as it broke payment method like stripe as they cant add there iframe after ajax load of content, so now we are loading only table by ajax and payment method are same
                     */
                    //$('#order_review').html(response.fragments);

                    $(`input[name="payment_method"][value=${paymentMethod}]`).prop('checked', true);
                    $(`.payment_method_${paymentMethod}`).css('display', 'block');
                    $(`div.payment_box:not(".payment_method_${paymentMethod}")`).filter(':visible').slideUp(0);
                    $(document.body).trigger('updated_checkout');
                }
            }).always(() => {
                $("#order_review").removeClass('pi-processing');
            });
        }
    });
})(jQuery);
