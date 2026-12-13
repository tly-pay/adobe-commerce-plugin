/**
 * The local payment page, where the Luma checkout continues when it could not open the Widget on the
 * checkout page: resolves the fragment token to the order's Payment, opens it in the Widget at once,
 * continues to the order success page after a paid close, shows what to do instead for a Payment
 * that cannot be continued (partially paid, expired, cancelled or held for review), keeps Continue
 * payment after any other close, and hands over to the Hosted Checkout page when the Widget cannot load or open in time.
 * Loaded by a script tag after the Widget loader, which it requests through Luma's RequireJS.
 */
(function () {
    'use strict';

    function start(root, widget) {
        var config = JSON.parse(root.getAttribute('data-tlypay-launch'));
        var message = root.querySelector('[data-tlypay-message]');
        var status = root.querySelector('[data-tlypay-status]');
        var resume = root.querySelector('[data-tlypay-continue]');
        var resumeButton = resume.querySelector('button');
        var retry = root.querySelector('[data-tlypay-retry]');
        var leave = root.querySelector('[data-tlypay-leave]');
        var token = new URLSearchParams(window.location.hash.slice(1)).get('token');
        var payment = null;
        window.history.replaceState(null, '', window.location.pathname + window.location.search);

        function fail() {
            resume.hidden = true;
            message.className = 'message error';
            status.textContent = config.failure;
            retry.hidden = false;
            leave.hidden = false;
        }

        function open() {
            resumeButton.disabled = true;
            widget.open(config, payment.payment_id, function () {
                status.textContent = config.opened;
            }).then(function (outcome) {
                if (widget.paid(config, outcome.paymentStatus)) {
                    window.location.replace(config.successUrl);
                    return;
                }
                var closed = widget.closedNotice(config, outcome.paymentStatus);
                if (closed) {
                    message.className = 'message warning';
                    status.textContent = closed;
                    leave.hidden = false;
                    return;
                }
                status.textContent = config.closed;
                resumeButton.disabled = false;
                resume.hidden = false;
                leave.hidden = false;
            }, function () {
                window.location.replace(payment.hosted_url);
            });
        }

        resumeButton.addEventListener('click', function () {
            if (payment) {
                open();
            }
        });

        if (!token || !/^[0-9a-f]{64}$/.test(token)) {
            fail();
            return;
        }
        widget.load(config).catch(function () {
            // Preload only; opening retries and falls back to Hosted Checkout.
        });
        fetch(config.lookupUrl, {
            method: 'POST',
            credentials: 'same-origin',
            cache: 'no-store',
            redirect: 'error',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: new URLSearchParams({ form_key: config.formKey, token: token }).toString()
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Payment lookup failed');
            }
            return response.json();
        }).then(function (data) {
            if (!data || !/^c[0-9a-z]{20}o$/.test(data.payment_id) || typeof data.hosted_url !== 'string') {
                throw new Error('Invalid Payment');
            }
            payment = data;
            open();
        }).catch(fail);
    }

    function boot() {
        var root = document.querySelector('[data-tlypay-launch]');
        if (!root) {
            return;
        }
        window.require(['TlyPay_Payment/js/widget'], function (widget) { start(root, widget); });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
}());
