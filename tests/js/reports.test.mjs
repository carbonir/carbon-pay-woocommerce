import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const reports = require('../../assets/js/reports.js');

test('Persian digits and grouping', () => {
    assert.equal(reports.faDigits('2026'), '۲۰۲۶');
    assert.equal(reports.faNumber(21396000), '۲۱٬۳۹۶٬۰۰۰');
    assert.equal(reports.faNumber(-1234.6), '-۱٬۲۳۵');
    assert.equal(reports.faNumber(undefined), '۰');
});

test('compact axis labels', () => {
    assert.equal(reports.faCompact(950), '۹۵۰');
    assert.equal(reports.faCompact(1500), '۱٫۵ هزار');
    assert.equal(reports.faCompact(21396000), '۲۱٫۴ میلیون');
    assert.equal(reports.faCompact(3e9), '۳ میلیارد');
});

test('nice scale rounds up and keeps whole counts', () => {
    assert.deepEqual(reports.niceScale(87, 4), { max: 100, ticks: [0, 25, 50, 75, 100] });
    assert.deepEqual(reports.niceScale(3, 4), { max: 3, ticks: [0, 1, 2, 3] });
    assert.deepEqual(reports.niceScale(0, 4), { max: 4, ticks: [0, 1, 2, 3, 4] });
    const big = reports.niceScale(21396000, 4);
    assert.ok(big.max >= 21396000 && big.max <= 30000000);
    assert.equal(big.ticks[0], 0);
});

test('label indexes are spread and always include the last day', () => {
    assert.deepEqual(reports.labelIndexes(5, 8), [0, 1, 2, 3, 4]);
    const idx = reports.labelIndexes(30, 7);
    assert.ok(idx.length <= 7);
    assert.equal(idx[idx.length - 1], 29);
});

test('days are shown in the Persian calendar', () => {
    const label = reports.formatDay('2026-11-01');
    assert.match(label, /آبان/);
    assert.match(label, /۱۰/);
});

test('donut arcs and shares', () => {
    assert.deepEqual(reports.shares([1, 3]), [0.25, 0.75]);
    assert.deepEqual(reports.shares([0, 0]), [0, 0]);
    assert.equal(reports.arcPath(85, 85, 80, 54, 0, Math.PI / 2), 'M 85 5 A 80 80 0 0 1 165 85 L 139 85 A 54 54 0 0 0 85 31 Z');
    // A full circle is drawn as an almost-closed arc, never a zero-length one.
    assert.match(reports.arcPath(85, 85, 80, 54, 0, Math.PI * 2), / 1 1 /);
});

function fakeRow(id) {
    const result = { className: '', textContent: '' };
    const state = { innerHTML: '' };
    let button = { disabled: false, setAttribute() {}, removeAttribute() {}, parentNode: { removeChild() { button = null; } } };
    return {
        result, state,
        get button() { return button; },
        getAttribute: (name) => (name === 'data-cp-order' ? String(id) : null),
        querySelector: (sel) => ({ '.cp-table__result': result, '[data-cp-state]': state, '[data-cp-reconcile]': button })[sel],
    };
}

function fakeReport() {
    return { getAttribute: (name) => ({ 'data-nonce': 'n1', 'data-ajax': '/wp-admin/admin-ajax.php' })[name] };
}

test('reconcile posts the order ids and shows each result', async () => {
    const rows = [fakeRow(11), fakeRow(12)];
    const button = { disabled: false, setAttribute() {}, removeAttribute() {} };
    const sent = [];
    const win = {
        URLSearchParams,
        fetch: (url, init) => {
            sent.push({ url, body: init.body.toString() });
            return Promise.resolve({ json: () => Promise.resolve({ success: true, data: { results: [
                { id: 11, result: 'paid', message: 'پرداخت شد' },
                { id: 12, result: 'unpaid', message: 'پرداختی نیست' },
            ] } }) });
        },
    };

    await reports.reconcile(win, fakeReport(), rows, [button]);

    assert.equal(sent[0].url, '/wp-admin/admin-ajax.php');
    assert.equal(sent[0].body, 'action=carbon_pay_reconcile&_ajax_nonce=n1&orders%5B%5D=11&orders%5B%5D=12');
    assert.equal(rows[0].result.className, 'cp-table__result is-paid');
    assert.match(rows[0].state.innerHTML, /پرداخت شد/);
    assert.equal(rows[0].button, null, 'the check button is removed once paid');
    assert.equal(rows[1].result.textContent, 'پرداختی نیست');
    assert.equal(rows[1].state.innerHTML, '');
    assert.equal(button.disabled, false);
});

test('reconcile shows the server message on failure', async () => {
    const row = fakeRow(5);
    const win = {
        URLSearchParams,
        fetch: () => Promise.resolve({ json: () => Promise.resolve({ success: false, data: { message: 'کد پذیرنده تنظیم نشده است.' } }) }),
    };
    await reports.reconcile(win, fakeReport(), [row], []);
    assert.equal(row.result.className, 'cp-table__result is-error');
    assert.equal(row.result.textContent, 'کد پذیرنده تنظیم نشده است.');
});

test('reconcile survives a network failure', async () => {
    const row = fakeRow(5);
    const win = { URLSearchParams, fetch: () => Promise.reject(new Error('offline')) };
    await reports.reconcile(win, fakeReport(), [row], []);
    assert.equal(row.result.textContent, 'ارتباط با سرور برقرار نشد.');
});
