define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, rendererList) {
    'use strict';

    rendererList.push({
        type: 'tly_pay',
        component: 'TlyPay_Payment/js/view/payment/method-renderer/tly-pay'
    });
    return Component.extend({});
});
