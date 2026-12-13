/**
 * Luma checkout renderer of crypto payment.
 *
 * In embedded mode the Widget is preloaded when checkout opens; after Magento places the order the
 * renderer reads the order's Payment and opens it on this page. A paid close continues to the
 * order success page; a Payment that cannot be continued (partially paid, expired, cancelled or
 * held for review) shows what to do instead, without Continue payment; any other close keeps the
 * page with Continue payment for the same Payment, and a Widget that cannot load or open in time
 * hands over to the Hosted Checkout page of that Payment. Hosted mode continues to the start route, which redirects to the Hosted Checkout page.
 */
define([
    'jquery',
    'ko',
    'mage/translate',
    'Magento_Checkout/js/view/payment/default',
    'Magento_Checkout/js/model/full-screen-loader',
    'TlyPay_Payment/js/widget'
], function ($, ko, $t, PaymentRenderer, fullScreenLoader, widget) {
    'use strict';

    var settings = (window.checkoutConfig && window.checkoutConfig.payment
        && window.checkoutConfig.payment.tly_pay) || null;

    return PaymentRenderer.extend({
        redirectAfterPlaceOrder: false,
        defaults: {
            template: 'TlyPay_Payment/payment/tly-pay'
        },
        payment: null,

        initialize: function () {
            this._super();
            this.notice = ko.observable('');
            this.resumable = ko.observable(false);
            this.stopped = ko.observable(false);
            if (this.embedded()) {
                widget.load(settings).catch(function () {
                    // Preload only; placing the order retries and falls back to Hosted Checkout.
                });
            }
            return this;
        },

        embedded: function () {
            return !!settings && settings.mode === 'embedded';
        },

        getTitle: function () {
            return settings ? settings.title : this._super();
        },

        getIcons: function () {
            return settings && Array.isArray(settings.icons) ? settings.icons : [];
        },

        getDescription: function () {
            return settings ? settings.description : '';
        },

        getHint: function () {
            return settings ? settings.hint : '';
        },

        afterPlaceOrder: function () {
            if (!this.embedded()) {
                window.location.replace(settings ? settings.startUrl : '/');
                return;
            }
            var self = this;
            fullScreenLoader.startLoader();
            $.ajax({
                url: settings.currentUrl,
                type: 'POST',
                dataType: 'json',
                data: { form_key: settings.formKey }
            }).then(function (data) {
                if (!data || !/^c[0-9a-z]{20}o$/.test(data.payment_id) || typeof data.hosted_url !== 'string') {
                    throw new Error('Invalid Payment');
                }
                self.payment = data;
                self.openPayment();
            }).fail(function () {
                window.location.replace(settings.startUrl);
            });
        },

        openPayment: function () {
            var self = this;
            var payment = this.payment;
            this.resumable(false);
            widget.open(settings, payment.payment_id, function () {
                fullScreenLoader.stopLoader();
            }).then(function (outcome) {
                if (widget.paid(settings, outcome.paymentStatus)) {
                    window.location.replace(settings.successUrl);
                    return;
                }
                var closed = widget.closedNotice(settings, outcome.paymentStatus);
                if (closed) {
                    self.notice(closed);
                    self.stopped(true);
                    return;
                }
                self.notice($t('Payment window closed. Your order is saved; continue paying when you are ready.'));
                self.resumable(true);
            }, function () {
                window.location.replace(payment.hosted_url);
            });
        },

        resumePayment: function () {
            if (this.payment) {
                fullScreenLoader.startLoader();
                this.openPayment();
            }
        }
    });
});
