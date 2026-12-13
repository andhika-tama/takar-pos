import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createDetector, resolveScan } from '../../resources/js/scan/detector.js';
import { createSound } from '../../resources/js/scan/sound.js';
import { productPicker } from '../../resources/js/productPicker.js';
import { till as createTill } from '../../resources/js/till/app.js';

// A document that only knows keydown, and a field that takes a character at its caret unless keydown was cancelled.
// `maxlength` and `format` model fields that refuse or rewrite what is typed.
function keyboard({ value = '', caret = value.length, maxlength = Infinity, format = (v) => v } = {}) {
    const listeners = new Map();
    const doc = { addEventListener: (_, fn, capture) => listeners.set(fn, capture), removeEventListener: (_, fn, capture) => listeners.get(fn) === capture && listeners.delete(fn) };
    const inputs = [];
    const field = {
        tagName: 'INPUT', value, selectionStart: caret, selectionEnd: caret,
        setSelectionRange(a, b) { this.selectionStart = a; this.selectionEnd = b; },
        dispatchEvent: (e) => inputs.push(e.type),
    };
    const submitted = [];
    const reached = []; // Enter keydowns that got as far as the field's own (bubble phase) handler
    let now = 1000;
    const press = (key, gap) => {
        now += gap;
        const event = { key, timeStamp: now, target: field, defaultPrevented: false, stopped: false, preventDefault() { this.defaultPrevented = true; }, stopPropagation() { this.stopped = true; } };
        listeners.forEach((_, fn) => fn(event));
        if (key === 'Enter' && !event.stopped) reached.push(field.value);
        if (event.defaultPrevented) return;
        if (key === 'Enter') submitted.push(field.value);
        else if (field.value.length < maxlength) {
            field.value = format(field.value.slice(0, field.selectionStart) + key + field.value.slice(field.selectionEnd));
            field.selectionStart = field.selectionEnd = field.selectionStart + 1;
        }
    };
    const send = (text, gap, wait = 500, enter = true) => {
        [...text].forEach((c, i) => press(c, i === 0 ? wait : gap));
        if (enter) press('Enter', gap);
    };
    return { doc, field, send, press, submitted, reached, inputs, listeners };
}

test('200 simulated bursts give 200 scans and leave nothing in a focused input', () => {
    const k = keyboard();
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    for (let i = 0; i < 200; i++) {
        k.field.value = i % 2 ? 'ind' : ''; // typed text before the scan survives
        k.field.selectionStart = k.field.selectionEnd = k.field.value.length;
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

test('fast typing that stops without Enter keeps every character, even four or more', () => {
    const k = keyboard();
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    k.send('abcdef', 30, 500, false); // a fast typist, or a held key (auto-repeat), then a pause
    assert.equal(k.field.value, 'abcdef');
    k.send('x', 30);
    assert.deepEqual(scans, []);
});

test('a scan is taken back out of a maxlength field', () => {
    const k = keyboard({ maxlength: 3 });
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    k.send('8991234567', 10);
    assert.deepEqual(scans, ['8991234567']);
    assert.equal(k.field.value, '');
});

test('a scan is taken back out of a field that reformats what is typed', () => {
    const k = keyboard({ value: '12', format: (v) => v.replace(/\D/g, '').replace(/(\d{3})(?=\d)/g, '$1.') });
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    k.send('8991234567', 10);
    assert.equal(scans.length, 1);
    assert.equal(k.field.value, '12');
    assert.deepEqual([k.field.selectionStart, k.field.selectionEnd], [2, 2]);
    assert.ok(k.inputs.includes('input')); // the model hears the field go back
});

test('a scan with the caret in the middle of existing text restores text and caret', () => {
    const k = keyboard({ value: 'indomie', caret: 3 });
    createDetector({ onScan: () => {}, doc: k.doc });
    k.send('8991234567', 10);
    assert.equal(k.field.value, 'indomie');
    assert.deepEqual([k.field.selectionStart, k.field.selectionEnd], [3, 3]);
});

test('a burst with one slow gap is not a scan and loses nothing', () => {
    const k = keyboard();
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    k.press('8', 500); k.press('9', 10); k.press('9', 10); k.press('1', 10);
    k.press('2', 80); k.press('3', 10); k.press('4', 10); // the hiccup splits it; the rest is under minLength
    k.press('Enter', 10);
    assert.deepEqual(scans, []);
    assert.equal(k.field.value, '8991234');
    assert.deepEqual(k.submitted, ['8991234']);
});

test('the detector listens in the capture phase and a scan Enter never reaches the field', () => {
    const k = keyboard();
    createDetector({ onScan: () => {}, doc: k.doc });
    assert.deepEqual([...k.listeners.values()], [true]);
    k.send('8991234567', 10);
    assert.deepEqual(k.reached, []);
    k.send('ab', 200); // a person's Enter still gets through
    assert.deepEqual(k.reached, ['ab']);
    assert.deepEqual(k.submitted, ['ab']);
});

test('stop() removes the listener', () => {
    const k = keyboard();
    const scans = [];
    const d = createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    d.stop();
    assert.equal(k.listeners.size, 0); // the capture-phase listener is the one removed
    k.send('8991234567', 10);
    assert.deepEqual(scans, []);
});

test('a field without selection support (type=number) still gets its value back and the scan is not lost', () => {
    const k = keyboard({ value: '5' });
    k.field.setSelectionRange = () => { throw new DOMException('not supported', 'InvalidStateError'); };
    const scans = [];
    createDetector({ onScan: (code) => scans.push(code), doc: k.doc });
    k.send('8991234567', 10);
    assert.deepEqual(scans, ['8991234567']);
    assert.equal(k.field.value, '5');
    assert.ok(k.inputs.includes('input'));
});

// The Owner screens' picker (CAT-6) on the same fake keyboard; `scan` is the field's data-scan marker.
function picker(scan) {
    const k = keyboard({ value: 'ab' });
    k.field.dataset = scan ? { scan } : {};
    k.doc.activeElement = k.field;
    const calls = [];
    const p = productPicker(k.doc);
    p.$wire = { scanned: (code) => calls.push(code) };
    p.init();
    return { k, p, calls };
}

test('picker: a scan in the product form barcode field fills that field and is not searched', () => {
    const { k, calls } = picker('fill');
    k.send('8991234567', 10);
    assert.equal(k.field.value, '8991234567');
    assert.equal(k.inputs.at(-1), 'input'); // wire:model hears the new value
    assert.deepEqual(calls, []);
    assert.deepEqual(k.submitted, []);
});

test('picker: a scan in the search field puts the code there and the server resolves it', () => {
    const { k, calls } = picker('search');
    k.send('8991234567', 10);
    assert.equal(k.field.value, '8991234567');
    assert.deepEqual(calls, ['8991234567']);
});

test('picker: a scan with no marked field focused goes to the server and leaves the field as it was', () => {
    const { k, calls } = picker(null);
    k.send('8991234567', 10);
    assert.equal(k.field.value, 'ab');
    assert.deepEqual(calls, ['8991234567']);
});

test('picker: destroy stops the detector', () => {
    const { k, p, calls } = picker(null);
    p.destroy();
    assert.equal(k.listeners.size, 0);
    k.send('8991234567', 10);
    assert.deepEqual(calls, []);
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
    for (const lock of [{ busy: true }, { pending: {} }, { view: 'pay' }]) {
        const u = Object.assign(till(), lock);
        u.scan('8991');
        assert.equal(u.toast.text, 'scan_locked');
        assert.deepEqual(u.lines, []);
        assert.deepEqual(u.beeps, ['error']);
    }
    assert.deepEqual(t.lines, []);
});

test('a scan from the finished-sale view starts the next sale', () => {
    const t = till();
    Object.assign(t, { view: 'done', done: { number: 'TRX-1' } });
    t.scan('8991');
    assert.equal(t.view, 'sell');
    assert.equal(t.done, null);
    assert.deepEqual(t.lines.map((l) => l.unit.name), ['pcs']);
});

test('a scan while the give-up sheet is open is ignored (the till passes what is open)', () => {
    const t = till();
    t.scan('8991', true); // dialogOpen: init() sets it from 'dialog[open], :popover-open'
    assert.deepEqual(t.lines, []);
    assert.equal(t.toast.text, 'scan_dialog');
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
