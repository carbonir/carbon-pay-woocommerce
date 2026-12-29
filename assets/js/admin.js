/**
 * Admin: copy buttons in the gateway settings (callback URL, server IP) and the «پرداخت کربن»
 * metabox (payment token), «بررسی اتصال» and «نمایش IP سرور» in the gateway settings
 * (Admin\ConnectionCheck and Admin\ServerIp).
 */
(function (root, factory) {
    var api = factory();
    if (typeof module === 'object' && module.exports) {
        module.exports = api;
    } else if (root.document) {
        api.init(root);
    }
})(typeof self !== 'undefined' ? self : this, function () {
    function initCopy(win) {
        var doc = win.document;
        doc.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('.carbon-pay [data-copy]');
            if (!button) {
                return;
            }
            var live = button.parentNode.querySelector('[aria-live]');
            var glyph = button.querySelector('i');
            var done = function () {
                button.classList.add('is-copied');
                if (glyph) glyph.className = 'ph ph-check';
                if (live) live.textContent = 'کپی شد';
                win.setTimeout(function () {
                    button.classList.remove('is-copied');
                    if (glyph) glyph.className = 'ph ph-copy';
                    if (live) live.textContent = '';
                }, 1600);
            };
            if (win.navigator.clipboard && win.navigator.clipboard.writeText) {
                win.navigator.clipboard.writeText(button.getAttribute('data-copy')).then(done, function () {});
            }
        });
    }

    var CHECK_ICONS = {
        success: 'ph-fill ph-check-circle',
        warning: 'ph-fill ph-warning',
        error: 'ph-fill ph-warning-circle'
    };

    function alertBox(doc, status) {
        var alert = doc.createElement('div');
        alert.className = 'cp-alert cp-alert--' + (CHECK_ICONS[status] ? status : 'warning');
        var icon = doc.createElement('i');
        icon.className = CHECK_ICONS[status] || CHECK_ICONS.warning;
        icon.setAttribute('aria-hidden', 'true');
        var body = doc.createElement('span');
        body.className = 'cp-alert__body';
        alert.appendChild(icon);
        alert.appendChild(body);
        return { alert: alert, body: body };
    }

    function appendText(doc, parent, className, text) {
        var span = doc.createElement('span');
        span.className = className;
        span.textContent = text || '';
        parent.appendChild(span);
    }

    function renderCheck(doc, box, result) {
        var parts = alertBox(doc, result.status);
        appendText(doc, parts.body, 'cp-alert__title', result.title);
        appendText(doc, parts.body, 'cp-alert__text', result.text);
        box.textContent = '';
        box.appendChild(parts.alert);
    }

    function renderServerIp(doc, box, result) {
        if (!result.ip) {
            renderCheck(doc, box, result);
            return;
        }
        var parts = alertBox(doc, result.status);
        appendText(doc, parts.body, 'cp-alert__title', result.title);
        appendText(doc, parts.body, 'cp-alert__text', result.text);

        var copy = doc.createElement('div');
        copy.className = 'cp-copy cp-copy--inline';
        var value = doc.createElement('span');
        value.className = 'cp-copy__value';
        value.textContent = result.ip;
        var button = doc.createElement('button');
        button.setAttribute('type', 'button');
        button.className = 'cp-icon-btn';
        button.setAttribute('data-copy', result.ip);
        button.setAttribute('aria-label', 'کپی IP سرور');
        var icon = doc.createElement('i');
        icon.className = 'ph ph-copy';
        icon.setAttribute('aria-hidden', 'true');
        button.appendChild(icon);
        var live = doc.createElement('span');
        live.className = 'cp-visually-hidden';
        live.setAttribute('aria-live', 'polite');
        copy.appendChild(value);
        copy.appendChild(button);
        copy.appendChild(live);
        parts.body.appendChild(copy);

        box.textContent = '';
        box.appendChild(parts.alert);
    }

    function postAction(win, button, box, url, params, render, failure) {
        button.disabled = true;
        button.classList.add('is-busy');
        box.setAttribute('aria-busy', 'true');
        var done = function (result) {
            render(result);
            button.disabled = false;
            button.classList.remove('is-busy');
            box.removeAttribute('aria-busy');
        };
        var body = new win.URLSearchParams(params);

        win.fetch(url, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) { return response.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error('rejected');
                }
                done(json.data);
            })
            .catch(function () {
                done(failure);
            });
    }

    function initCheck(win) {
        var doc = win.document;
        doc.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('.carbon-pay [data-carbon-check-run]');
            if (!button || button.disabled) {
                return;
            }
            var check = button.closest('[data-carbon-check]');
            var box = check.querySelector('.cp-check__result');
            // The merchant code as typed, so it can be checked before saving.
            var input = doc.getElementById('woocommerce_WC_Carbon_Pay_merchant_code');
            postAction(
                win,
                button,
                box,
                check.getAttribute('data-url'),
                {
                    action: 'carbon_pay_check_connection',
                    _ajax_nonce: check.getAttribute('data-nonce'),
                    merchant_code: input ? input.value : ''
                },
                function (result) { renderCheck(doc, box, result); },
                {
                    status: 'warning',
                    title: 'بررسی انجام نشد',
                    text: 'پاسخی از سایت شما دریافت نشد. صفحه را تازه کنید و دوباره امتحان کنید.'
                }
            );
        });
    }

    function initServerIp(win) {
        var doc = win.document;
        doc.addEventListener('click', function (event) {
            var button = event.target.closest && event.target.closest('.carbon-pay [data-carbon-ip-run]');
            if (!button || button.disabled) {
                return;
            }
            var block = button.closest('[data-carbon-ip]');
            var box = block.querySelector('.cp-check__result');
            postAction(
                win,
                button,
                box,
                block.getAttribute('data-url'),
                {
                    action: 'carbon_pay_check_server_ip',
                    _ajax_nonce: block.getAttribute('data-nonce')
                },
                function (result) { renderServerIp(doc, box, result); },
                {
                    status: 'warning',
                    title: 'دریافت IP انجام نشد',
                    text: 'پاسخی از سایت شما دریافت نشد. صفحه را تازه کنید و دوباره امتحان کنید.'
                }
            );
        });
    }

    return {
        init: function (win) {
            initCopy(win);
            initCheck(win);
            initServerIp(win);
        },
        initCopy: initCopy,
        initCheck: initCheck,
        initServerIp: initServerIp
    };
});
