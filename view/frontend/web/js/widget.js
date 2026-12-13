/**
 * Loads the TLY Pay Checkout Widget v1 and opens one Payment, resolving with its close outcome.
 *
 * Luma storefronts define RequireJS globally, so the Widget's UMD bundle registers an anonymous AMD
 * module instead of window.CryptoPay: it is loaded with RequireJS by its absolute release URL, and
 * a failed or timed-out load undefines that module ID so a later attempt can load it again. The
 * module itself is named, so the script tag of the local payment page registers it too.
 */
window.define('TlyPay_Payment/js/widget', [], function () {
    'use strict';

    var widget = null;
    var pending = null;
    var openSeq = 0;

    function valid(candidate) {
        return !!candidate && candidate.contractVersion === 1
            && typeof candidate.open === 'function' && typeof candidate.close === 'function';
    }

    function viaRequire(config) {
        var id = config.widgetScript;
        return new Promise(function (resolve, reject) {
            var done = false;
            var timer = window.setTimeout(function () { finish(new Error('Widget timeout')); }, config.timeoutMs);
            function release() {
                try {
                    window.requirejs.undef(id);
                } catch (error) {
                    Array.prototype.forEach.call(document.querySelectorAll('script[data-requiremodule]'), function (node) {
                        if (node.getAttribute('data-requiremodule') === id) {
                            node.remove();
                        }
                    });
                }
            }
            function finish(error, api) {
                if (done) {
                    return;
                }
                done = true;
                window.clearTimeout(timer);
                if (error) {
                    release();
                    reject(error);
                    return;
                }
                resolve(api);
            }
            window.requirejs([id], function (api) {
                if (valid(api)) {
                    finish(null, api);
                } else {
                    finish(new Error('Widget contract is unavailable'));
                }
            }, function (error) {
                finish(error || new Error('Widget load failed'));
            });
        });
    }

    /** Loads the Widget once; a failed attempt can be repeated. */
    function load(config) {
        if (widget) {
            return Promise.resolve(widget);
        }
        if (!pending) {
            pending = viaRequire(config).then(function (api) {
                widget = api;
                pending = null;
                return api;
            }, function (error) {
                pending = null;
                throw error;
            });
        }
        return pending;
    }

    /**
     * Opens one Payment and resolves with the close outcome `{ paymentStatus }`. Rejects when the
     * Widget cannot load or open within the deadline; a stale open closes only its own overlay.
     */
    function open(config, paymentId, onMounted) {
        var seq = ++openSeq;
        return new Promise(function (resolve, reject) {
            var expired = false;
            var closed = false;
            var timer = window.setTimeout(function () {
                expired = true;
                if (seq === openSeq && widget) {
                    widget.close();
                }
                reject(new Error('Widget open timeout'));
            }, config.timeoutMs);
            function onClose(outcome) {
                if (closed || expired) {
                    return;
                }
                closed = true;
                resolve({ paymentStatus: outcome && typeof outcome.paymentStatus === 'string' ? outcome.paymentStatus : null });
            }
            load(config).then(function (api) {
                return api.open({ paymentId: paymentId, onClose: onClose });
            }).then(function () {
                if (expired) {
                    if (seq === openSeq && widget) {
                        widget.close();
                    }
                    return;
                }
                window.clearTimeout(timer);
                if (typeof onMounted === 'function') {
                    onMounted();
                }
            }, function (error) {
                window.clearTimeout(timer);
                if (!expired) {
                    reject(error);
                }
            });
        });
    }

    function paid(config, paymentStatus) {
        return Array.isArray(config.paidStatuses) && config.paidStatuses.indexOf(paymentStatus) !== -1;
    }

    /** The guidance for a Payment that cannot be continued (partial, expired, cancelled, review), else ''. */
    function closedNotice(config, paymentStatus) {
        var notices = config.closedNotices || {};
        return typeof paymentStatus === 'string' && Object.prototype.hasOwnProperty.call(notices, paymentStatus)
            ? String(notices[paymentStatus]) : '';
    }

    return { load: load, open: open, paid: paid, closedNotice: closedNotice };
});
