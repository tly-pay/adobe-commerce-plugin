/**
 * Checkout appearance panel on Sales > TLY Pay > Settings.
 *
 * Every control is a real form field that saves without this script. The script keeps the panel
 * live before anything is saved: the preview, the note about chosen coins the store does not
 * accept, the summary and helper lines of the text settings, and the Save button, which is
 * enabled only while the controls differ from the saved state.
 *
 * The frame loads the storefront preview page of the Website (the payment method row in the
 * storefront theme) with the title, the checked marks and the coin names switch, debounced. That
 * page is only read when it is on the origin of this Admin page. Until the frame shows it, or when
 * it cannot, the plain row (title, icons and coin names) stays visible instead of an empty frame,
 * labelled as the default storefront look.
 */
(function () {
    'use strict';

    var DEBOUNCE_MS = 300;
    var TIMEOUT_MS = 10000;
    var MAX_HEIGHT = 480;
    var MARKER_ID = 'tlypay-mg-preview';

    var script = document.currentScript;
    var config = null;
    try {
        config = JSON.parse(script && script.getAttribute('data-tlypay-appearance'));
    } catch (error) {
        config = null;
    }

    function byId(name) {
        return document.getElementById('tlypay-mg-' + name);
    }

    var form = byId('appearance-form');
    var frame = byId('preview-frame');
    var fallback = byId('preview-fallback');
    if (!config || !config.text || !form || !frame || !fallback) {
        return;
    }
    var text = config.text;
    // The tiles are grouped by store acceptance; data-order is the order checkout shows the icons in.
    var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="checkout_icons[]"]'))
        .sort(function (a, b) {
            return Number(a.dataset.order) - Number(b.dataset.order);
        });
    var title = byId('appearance-title');
    var names = byId('appearance-names');
    var save = byId('appearance-save');
    var hint = byId('preview-hint');
    var debounce;
    var deadline;
    var requested;

    function checked() {
        return boxes.filter(function (box) {
            return box.checked;
        });
    }

    function labels(items) {
        return items.map(function (box) {
            return box.dataset.label;
        });
    }

    // An empty title means the default one, which the field shows as its placeholder.
    function effectiveTitle(value) {
        return value.trim() || title.placeholder;
    }

    function set(element, value) {
        if (element) {
            element.textContent = value;
        }
    }

    function show(element, visible) {
        if (element) {
            element.hidden = !visible;
        }
    }

    function fill(pattern, value) {
        return String(pattern).split('%1').join(value);
    }

    // Joins a list the way the server does, with the joiners of this locale.
    function list(items) {
        if (items.length < 3) {
            return items.join(text.betweenOnlyTwo);
        }
        return items.slice(0, -1).join(text.between) + text.betweenLastTwo + items[items.length - 1];
    }

    // The sentence under the title: the icons shown, or the coins the store accepts without any.
    function coinNames() {
        var shown = checked();
        var named = shown.length ? shown : boxes.filter(function (box) {
            return box.dataset.accepted === '1';
        });
        return fill(text.coinNames, list(labels(named)));
    }

    function showFallback() {
        frame.hidden = true;
        fallback.hidden = false;
        set(hint, text.defaultLook);
    }

    function renderFallback() {
        if (title) {
            set(byId('preview-title'), effectiveTitle(title.value));
        }
        var icons = byId('preview-icons');
        if (icons) {
            icons.replaceChildren.apply(icons, checked().map(function (box) {
                var image = document.createElement('img');
                image.src = box.dataset.src;
                image.alt = box.dataset.label;
                image.width = 24;
                image.height = 24;
                return image;
            }));
        }
        set(byId('preview-names'), coinNames());
        show(byId('preview-names'), !!names && names.checked);
    }

    // One note at most: chosen coins the store does not accept, or no icon at all.
    function renderNotes() {
        var shown = checked();
        var off = labels(shown.filter(function (box) {
            return box.dataset.accepted !== '1';
        }));
        var warnText = byId('appearance-warn-text');
        if (warnText && off.length) {
            var parts = String(off.length === 1 ? text.noteOne : text.noteMany).split('%1');
            var coins = document.createElement('b');
            coins.textContent = list(off);
            warnText.replaceChildren(parts[0], coins, parts.slice(1).join('%1'));
        }
        show(byId('appearance-warn'), off.length > 0);
        show(byId('appearance-none'), shown.length === 0);
    }

    // The summary of the collapsed text settings, the title counter and the switch helper line.
    function renderText() {
        if (title) {
            var shownTitle = effectiveTitle(title.value);
            set(byId('appearance-values-title'), shownTitle);
            set(byId('appearance-title-count'), title.value.length + '/' + title.maxLength);
            show(byId('appearance-title-reset'), shownTitle !== title.placeholder);
        }
        if (names) {
            set(byId('appearance-values-names'), names.checked ? text.namesShown : text.namesHidden);
        }
        set(byId('appearance-names-example'), fill(text.adds, coinNames()));
    }

    // Save is offered only while the controls differ from the saved state the page was rendered with.
    function renderDirty() {
        var dirty = boxes.some(function (box) {
            return box.checked !== box.defaultChecked;
        }) || (!!title && effectiveTitle(title.value) !== effectiveTitle(title.defaultValue))
            || (!!names && names.checked !== names.defaultChecked);
        if (save) {
            save.disabled = !dirty;
        }
        set(byId('appearance-status'), dirty ? text.unsaved : '');
    }

    function render() {
        renderFallback();
        renderNotes();
        renderText();
        renderDirty();
    }

    // The preview page carries the row marker; an error answer, a refused frame or another origin
    // does not, or cannot be read, and keeps the fallback.
    function loaded() {
        window.clearTimeout(deadline);
        var marker = null;
        try {
            marker = frame.contentDocument ? frame.contentDocument.getElementById(MARKER_ID) : null;
        } catch (error) {
            marker = null;
        }
        if (!marker) {
            showFallback();
            return;
        }
        // Show the frame before measuring: a hidden frame has no layout, so its row measures 0.
        frame.hidden = false;
        fallback.hidden = true;
        set(hint, text.siteTheme);
        // The style height includes the frame's own border, which the row must not lose to a scrollbar.
        var border = Math.max(0, (frame.offsetHeight || 0) - (frame.clientHeight || 0));
        frame.style.height = Math.min(Math.ceil(marker.getBoundingClientRect().bottom) + border, MAX_HEIGHT) + 'px';
    }

    // The preview URL with the unsaved controls, or null when the storefront is on another origin
    // than this page: such a frame could not be read, so it is never requested.
    function previewUrl() {
        var url;
        try {
            url = new URL(config.previewUrl);
        } catch (error) {
            return null;
        }
        if (url.origin !== window.location.origin) {
            return null;
        }
        url.searchParams.set('marks', checked().map(function (box) {
            return box.value;
        }).join(','));
        if (names) {
            url.searchParams.set('names', names.checked ? '1' : '0');
        }
        if (title) {
            url.searchParams.set('title', title.value);
        }
        return url.toString();
    }

    function load() {
        var url = previewUrl();
        // A change that was undone, or a field left without a change, needs no reload.
        if (url === null || url === requested) {
            return;
        }
        requested = url;
        window.clearTimeout(deadline);
        deadline = window.setTimeout(showFallback, TIMEOUT_MS);
        frame.src = requested;
    }

    // Checking a tile, typing in the title and the switch update the panel at once and reload the frame after a pause.
    function changed(event) {
        if (boxes.indexOf(event.target) < 0 && event.target !== title && event.target !== names) {
            return;
        }
        render();
        window.clearTimeout(debounce);
        debounce = window.setTimeout(load, DEBOUNCE_MS);
    }

    frame.addEventListener('load', loaded);
    form.addEventListener('change', changed);
    form.addEventListener('input', changed);

    var reset = byId('appearance-title-reset');
    if (reset && title) {
        reset.addEventListener('click', function () {
            title.value = title.placeholder;
            changed({ target: title });
            title.focus();
        });
    }

    // Sync submits its own form and reloads the page; until then the button shows it is working.
    var syncForm = byId('appearance-sync-form');
    var sync = byId('appearance-sync');
    var syncLabel = byId('appearance-sync-label');
    if (syncForm && sync && syncLabel) {
        var idle = syncLabel.textContent;
        var busy = function (on) {
            sync.disabled = on;
            sync.classList.toggle('is-busy', on);
            syncLabel.textContent = on ? text.syncing : idle;
        };
        syncForm.addEventListener('submit', function () {
            busy(true);
        });
        // A page restored from the back/forward cache is no longer submitting.
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                busy(false);
            }
        });
    }

    render();
    load();
}());
