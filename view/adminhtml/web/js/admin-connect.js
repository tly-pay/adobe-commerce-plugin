/**
 * Opens the TLY Pay consent page in a popup and returns the result to this tab.
 *
 * The app window is cross-origin and severs its opener. The connection ends on the TLY Pay
 * Settings page inside the popup, which relays the result through BroadcastChannel and
 * localStorage to the tab that opened it and closes. The same Cross-Origin-Opener-Policy hides
 * the popup state (`popup.closed` turns true while it is still open), so this tab only waits for
 * the relayed result. When the popup is blocked the form submits and the same steps continue in
 * this tab. Each popup carries a random tab nonce that its result echoes, so a result reaches only
 * the tab that opened that popup, never another Admin tab.
 */
(function () {
    'use strict';

    var script = document.currentScript;
    var config = null;
    try {
        config = JSON.parse(script && script.getAttribute('data-tlypay-connect'));
    } catch (error) {
        config = null;
    }
    if (!config || typeof config.connectUrl !== 'string') {
        return;
    }

    function resultUrl(result, retry) {
        var url = new URL(config.settingsUrl, window.location.href);
        url.searchParams.set('tly_result', result);
        url.searchParams.set('tly_retry', retry || '');
        return url.href;
    }

    var attempt = '';

    function handle(message) {
        if (!message || !attempt || message.attempt !== attempt
            || message.type !== 'tlypay-mg-connect-result' || typeof message.result !== 'string') {
            return;
        }
        attempt = '';
        window.location.assign(resultUrl(message.result, typeof message.retry === 'string' ? message.retry : ''));
    }

    function broadcast(message) {
        try {
            new window.BroadcastChannel(config.channel).postMessage(message);
        } catch (error) {
            // Relay through storage below.
        }
        try {
            window.localStorage.setItem(config.storageKey, JSON.stringify({
                type: message.type, result: message.result, retry: message.retry, attempt: message.attempt,
                at: Date.now()
            }));
        } catch (error) {
            // Storage may be unavailable; the page still shows the result.
        }
    }

    // The popup lands on the Settings page itself: report back and close. The app's
    // Cross-Origin-Opener-Policy clears the window name on the way back, so the result URL marks the
    // popup. A return the Admin no longer expected (an expired request) does not know its window
    // (`unknown`): it reports and closes the same way, and a tab that cannot close goes on to the
    // same result without the mark.
    var params = new URLSearchParams(window.location.search);
    var popupMark = params.get('tly_popup');
    if ((popupMark === '1' || popupMark === 'unknown') && params.has('tly_result')) {
        broadcast({
            type: 'tlypay-mg-connect-result',
            result: params.get('tly_result') || '',
            retry: params.get('tly_retry') || '',
            attempt: params.get('tly_attempt') || ''
        });
        try {
            window.close();
        } catch (error) {
            // The page keeps showing the result when closing is refused.
        }
        if (popupMark === 'unknown') {
            window.setTimeout(function () {
                var url = new URL(window.location.href);
                url.searchParams.delete('tly_popup');
                window.location.replace(url.href);
            }, 400);
        }
        return;
    }

    if ('BroadcastChannel' in window) {
        new window.BroadcastChannel(config.channel).onmessage = function (event) {
            handle(event.data);
        };
    }
    window.addEventListener('storage', function (event) {
        if (event.key !== config.storageKey || !event.newValue) {
            return;
        }
        try {
            handle(JSON.parse(event.newValue));
        } catch (error) {
            // Ignore foreign storage values.
        }
    });

    function bind() {
        var form = document.getElementById('tlypay-mg-connect-form');
        var links = document.querySelectorAll('.tlypay-mg-connect-link');
        var status = document.getElementById('tlypay-mg-connect-status');

        function openPopup(event) {
            attempt = '';
            // Without a nonce the result could not be told apart: continue in this tab instead.
            if (!window.crypto || !window.crypto.getRandomValues) {
                return;
            }
            var nonce = Array.prototype.map.call(window.crypto.getRandomValues(new Uint8Array(8)), function (byte) {
                return ('0' + byte.toString(16)).slice(-2);
            }).join('');
            var url = new URL(config.connectUrl, window.location.href);
            url.searchParams.set('attempt', nonce);
            var popup = window.open(url.href, config.windowName + '-' + nonce, config.features);
            if (!popup) {
                return;
            }
            attempt = nonce;
            event.preventDefault();
            if (status) {
                status.hidden = false;
            }
            popup.focus();
        }

        if (form) {
            form.addEventListener('submit', openPopup);
        }
        Array.prototype.forEach.call(links, function (link) {
            link.addEventListener('click', openPopup);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
    } else {
        bind();
    }
}());
