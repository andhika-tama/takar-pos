import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createDetector, resolveScan } from '../../resources/js/scan/detector.js';
import { createSound } from '../../resources/js/scan/sound.js';
import { till as createTill } from '../../resources/js/till/app.js';

// A document that only knows keydown, and a field that takes a character unless keydown was cancelled.
function keyboard() {
    const listeners = new Set();
    const doc = { addEventListener: (_, fn) => listeners.add(fn), removeEventListener: (_, fn) => listeners.delete(fn) };
    const field = { tagName: 'INPUT', value: '' };
    const submitted = [];
    let now = 1000;
    const press = (key, gap) => {
        now += gap;
        const event = { key, timeStamp: now, target: field, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
        listeners.forEach((fn) => fn(event));
        if (event.defaultPrevented) return;
        if (key === 'Enter') submitted.push(field.value);
        else field.value += key;
    };
    const send = (text, gap, wait = 500) => {
        [...text].forEach((c, i) => press(c, i === 0 ? wait : gap));
        press('Enter', gap);
    };
    return { doc, field, send, press, submitted, listeners };
}

test('200 simulated bursts give 200 scans and leave nothing in a focused input', () => {
    const k = keyboard();
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    for (let i = 0; i < 200; i++) {
        k.field.value = i % 2 ? 'ind' : ''; // typed text before the scan survives
        const code = String(8990000000000 + i);
        k.send(code, 10 + (i % 30)); // gaps of 10..39 ms
        assert.equal(k.field.value, i % 2 ? 'ind' : '');
    }
    assert.equal(scans.length, 200);
    assert.equal(scans[7], '8990000000007');
    assert.deepEqual(k.submitted, []); // the scanner's Enter never submits a form
});

test('typing slower than the gap is not a scan and reaches the input untouched', () => {
    const k = keyboard();
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    k.send('indomie', 120);
    assert.deepEqual(scans, []);
    assert.equal(k.field.value, 'indomie');
    assert.deepEqual(k.submitted, ['indomie']);
});

test('a fast burst shorter than minLength is not a scan', () => {
    const k = keyboard();
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    k.send('123', 10);
    assert.deepEqual(scans, []);
    assert.equal(k.field.value, '123');
});

test('stop() removes the listener', () => {
    const k = keyboard();
    const scans = [];
    const d = createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    d.stop();
    assert.equal(k.listeners.size, 0);
    k.send('8991234567', 10);
    assert.deepEqual(scans, []);
});

const catalog = {
    products: [{
        id: 1, name: 'Indomie Goreng', stock_on_hand: 30,
        units: [{ id: 11, name: 'pcs', factor: 1, barcode: '8991' }, { id: 12, name: 'dus', factor: 24, barcode: '8992' }],
    }, { id: 2, name: 'Teh', stock_on_hand: 0, units: [{ id: 21, name: 'pcs', factor: 1, barcode: '8993' }] }],
    inactive_barcodes: ['8994'],
};

test('a dus barcode resolves to the dus unit', () => {
    const { product, unit } = resolveScan('8992', catalog);
    assert.equal(product.id, 1);
    assert.equal(unit.name, 'dus');
});

test('unknown, inactive and out-of-stock are distinct errors', () => {
    assert.deepEqual(resolveScan('0000', catalog), { error: 'unknown' });
    assert.deepEqual(resolveScan('8994', catalog), { error: 'inactive' });
    assert.deepEqual(resolveScan('8993', catalog), { error: 'out_of_stock' });
    assert.deepEqual(resolveScan('8992', catalog, { 1: 7 }), { error: 'out_of_stock' }); // 30 - 7 < 24
    assert.deepEqual(resolveScan('8992', catalog, { 1: 6 }).unit.id, 12);
});

// The till component without the DOM.
function till() {
    const t = createTill();
    t.text = new Proxy({}, { get: (_, key) => String(key) });
    t.say = (text, kind) => (t.toast = { text, kind });
    t.sound = { success: () => (t.beeps.push('ok')), error: () => t.beeps.push('error') };
    t.beeps = [];
    t.load({
        categories: [], promos: [], tax: { enabled: false, rate_bp: 0 }, discount_limit_bp: 10000,
        user: { id: 1, name: 'Rina', role: 'kasir' }, shop: {}, generated_at: new Date().toISOString(),
        products: [{ ...catalog.products[0], stock_on_hand: 100, category_id: 1, low_stock_threshold: 5, promo_ids: [] }].map((p) => ({ ...p, units: p.units.map((u) => ({ ...u, sell_price: 1000 })) })),
        inactive_barcodes: ['8994'],
    });
    return t;
}

test('a dus scan adds one dus, again raises it to 2, with a beep and a message', () => {
    const t = till();
    t.scan('8992');
    t.scan('8992');
    assert.deepEqual(t.lines.map((l) => [l.unit.name, l.quantity]), [['dus', 2]]);
    assert.deepEqual(t.beeps, ['ok', 'ok']);
    assert.equal(t.toast.kind, 'success');
});

test('failed scans leave the cart unchanged, with an error beep and the reason', () => {
    const t = till();
    t.scan('0000');
    assert.equal(t.toast.kind, 'danger');
    t.scan('8994');
    assert.equal(t.toast.text, 'scan_inactive');
    for (let i = 0; i < 5; i++) t.scan('8992'); // 4 dus = 96 of 100; the fifth is out of stock
    assert.equal(t.toast.text, 'scan_out_of_stock');
    assert.deepEqual(t.lines.map((l) => l.quantity), [4]);
    assert.deepEqual(t.beeps, ['error', 'error', 'ok', 'ok', 'ok', 'ok', 'error']);
});

test('scans are ignored with a message while a dialog is open or the cart is locked', () => {
    const t = till();
    t.scan('8991', true);
    assert.equal(t.toast.text, 'scan_dialog');
    for (const lock of [{ busy: true }, { pending: {} }, { view: 'done' }, { view: 'pay' }]) {
        const u = Object.assign(till(), lock);
        u.scan('8991');
        assert.equal(u.toast.text, 'scan_locked');
        assert.deepEqual(u.lines, []);
        assert.deepEqual(u.beeps, ['error']);
    }
    assert.deepEqual(t.lines, []);
});

test('muted sound plays nothing; unmuted beeps; no AudioContext is silent', () => {
    const played = [];
    class FakeAudio {
        currentTime = 0;
        destination = {};
        createOscillator() { const o = { frequency: {}, connect() {}, start: () => played.push(o.frequency.value), stop() {} }; return o; }
        createGain() { return { gain: {}, connect() {} }; }
    }
    const store = new Map();
    const storage = { getItem: (k) => store.get(k) ?? null, setItem: (k, v) => store.set(k, v) };
    const sound = createSound({ storage, AudioContext: FakeAudio });
    sound.success();
    sound.error();
    assert.deepEqual(played, [1800, 400, 400]);
    sound.setMuted(true);
    sound.success();
    assert.equal(played.length, 3);
    assert.equal(createSound({ storage, AudioContext: FakeAudio }).muted, true); // remembered on this device
    assert.doesNotThrow(() => createSound({ storage, AudioContext: undefined }).error());
});
