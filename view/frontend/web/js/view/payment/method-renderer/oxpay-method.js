define([
    'Magento_Checkout/js/view/payment/default',
    'mage/url'
], function (Component, url) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'OxLabs_OxPay/payment/oxpay',
            redirectAfterPlaceOrder: false
        },

        getCode: function () {
            return 'oxpay';
        },

        afterPlaceOrder: function () {
            window.location.replace(url.build('oxpay/payment/redirect'));
        }
    });
});
