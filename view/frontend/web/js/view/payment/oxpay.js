define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, rendererList) {
    'use strict';

    rendererList.push({
        type: 'oxpay',
        component: 'OxLabs_OxPay/js/view/payment/method-renderer/oxpay-method'
    });

    return Component.extend({});
});
