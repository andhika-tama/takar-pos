import { test, beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { IDBFactory } from 'fake-indexeddb';
import { openTillDb } from '../../resources/js/till/db.js';
import { createOutbox } from '../../resources/js/till/outbox.js';
import { submitSale, startSyncLoop, guardUnsent, receiptNumber, staleHours } from '../../resources/js/till/sync.js';
import { till as createTill } from '../../resources/js/till/app.js';

let outbox;
const realFetch = globalThis.fetch;
beforeEach(async () => { outbox = createOutbox(await openTillDb(new IDBFactory())); });
afterEach(() => { globalThis.fetch = realFetch; });

const KEY = '0f8e3c1a-1111-4222-8333-444455556666';
const sale = (key) => ({ key, body: { checkout_key: key }, products: [{ product_id: 1, base_quantity: 1 }] });

// A fake fetch: answers in order (an Error is a network failure, a function decides from the body); records what was sent.
// An answer is {status, body} (JSON), {status, html} (a page, e.g. the login page or a captive portal) or {redirect: true}:
// what fetch gives for a 302 with redirect: 'manual' (an opaqueredirect, status 0).
const SYNCED = { status: 'created', sale_id: 9, number: 'TRX-000009', receipt_url: '/sales/9/receipt' };
function server(...answers) {
    const sent = [];
    const fetch = async (url, init) => {
        const body = JSON.parse(init.body);
        sent.push({ url, body, csrf: init.headers['X-CSRF-TOKEN'], redirect: init.redirect });
        await new Promise((r) => setTimeout(r, 1)); // a real request yields: lets a second loop race this one
        let a = answers.length > 1 ? answers.shift() : answers[0];
        if (typeof a === 'function') a = a(body);
        if (a instanceof Error) throw a;
        if (a.redirect) return { ok: false, status: 0, type: 'opaqueredirect', json: async () => { throw new SyntaxError('empty'); } };
        const json = a.html !== undefined ? async () => { throw new SyntaxError('Unexpected token <'); } : async () => a.body ?? (a.status < 300 ? SYNCED : {});
        return { ok: a.status >= 200 && a.status < 300, status: a.status, type: 'basic', json };
    };
    return { fetch, sent };
}

// The Web Locks API as a mutex shared by everyone holding this object (two tabs on one device).
const sharedLocks = () => {
    let tail = Promise.resolve();
    return { request: (name, fn) => { const run = tail.then(() => fn()); tail = run.catch(() => {}); return run; } };
};

const loopWith = (fetch, extra = {}) => {
    const waits = [];
    const loop = startSyncLoop({ fetch, outbox, url: '/api/sync/sales', csrf: () => 'token', locks: sharedLocks(), sleep: async (ms) => waits.push(ms), ...extra });
    return { loop, waits };
};

test('a network failure on checkout queues the sale under the same key and body', async () => {
    const { fetch, sent } = server(new Error('offline'));
    const result = await submitSale(sale(KEY), { fetch, outbox, url: '/pos/checkout', csrf: 'token', online: true });
    assert.deepEqual(result, { status: 'queued', signin: false });
    assert.equal(sent.length, 1);
    const queued = await outbox.oldest();
    assert.equal(queued.key, KEY);
    assert.deepEqual(queued.body, { checkout_key: KEY });
});

test('5xx, 401 and 419 on checkout queue too; 401 and 419 also ask to sign in again', async () => {
    for (const [status, signin] of [[503, false], [401, true], [419, true]]) {
        const { fetch } = server({ status });
        const key = `${status}`;
        assert.deepEqual(await submitSale(sale(key), { fetch, outbox, url: '/pos/checkout', csrf: 't', online: true }), { status: 'queued', signin });
    }
    assert.deepEqual(await outbox.counts(), { unsent: 3, rejected: 0 });
});

test('2xx is an online sale and 422 a refusal: neither is queued', async () => {
    let { fetch, sent } = server({ status: 201, body: { number: 'TRX-000009' } });
    assert.deepEqual(await submitSale(sale('a'), { fetch, outbox, url: '/pos/checkout', csrf: 't', online: true }), { status: 'sent', answer: { number: 'TRX-000009' } });
    assert.equal(sent[0].redirect, 'manual'); // a redirect is seen, never followed to a 200 page
    ({ fetch } = server({ status: 422, body: { reason: 'stock' } }));
    assert.deepEqual(await submitSale(sale('b'), { fetch, outbox, url: '/pos/checkout', csrf: 't', online: true }), { status: 'refused', answer: { reason: 'stock' } });
    assert.equal(await outbox.oldest(), null);
});

test('offline the sale is queued without a request', async () => {
    const { fetch, sent } = server({ status: 201 });
    assert.equal((await submitSale(sale(KEY), { fetch, outbox, url: '/pos/checkout', csrf: 't', online: false })).status, 'queued');
    assert.equal(sent.length, 0);
    assert.equal((await outbox.oldest()).key, KEY);
});

test('a sale that cannot be stored is reported as failed, never as done', async () => {
    const { fetch } = server(new Error('offline'));
    const broken = { add: async () => { throw new Error('quota'); } };
    assert.deepEqual(await submitSale(sale(KEY), { fetch, outbox: broken, url: '/pos/checkout', csrf: 't', online: true }), { status: 'failed' });
});

test('a redirect on checkout (a deactivated or signed-out Kasir) queues the sale and asks to sign in again', async () => {
    const { fetch } = server({ redirect: true });
    assert.deepEqual(await submitSale(sale(KEY), { fetch, outbox, url: '/pos/checkout', csrf: 't', online: true }), { status: 'queued', signin: true });
    assert.equal((await outbox.oldest()).key, KEY);
});

test('a 2xx that is not the app answer (a login or captive-portal page, or JSON without a number) queues the sale like a lost answer', async () => {
    for (const [key, answer] of [['html', { status: 200, html: '<!doctype html><title>Masuk</title>' }], ['nonumber', { status: 200, body: {} }]]) {
        const { fetch } = server(answer);
        assert.deepEqual(await submitSale(sale(key), { fetch, outbox, url: '/pos/checkout', csrf: 't', online: true }), { status: 'queued', signin: false });
    }
    assert.deepEqual((await outbox.unsent()).map((r) => r.key), ['html', 'nonumber']);
});

test('the loop: a redirect pauses for sign-in and keeps every sale (OFF-12: never deleted unrecorded)', async () => {
    for (const k of ['a', 'b']) await outbox.add(sale(k));
    const { fetch, sent } = server({ redirect: true });
    const { loop, waits } = loopWith(fetch);
    await loop.wake();
    assert.deepEqual([loop.state, sent.length, sent[0].redirect, waits], ['signin', 1, 'manual', []]);
    assert.deepEqual(await outbox.counts(), { unsent: 2, rejected: 0 });
});

test('the loop: a 2xx that is not the sync answer is retried with backoff, never removed', async () => {
    await outbox.add(sale('a'));
    const page = { status: 200, html: '<!doctype html>' };
    const { fetch, sent } = server(page, { status: 200, body: { status: 'created' } }, { status: 200, body: { number: 'TRX-1' } }, { status: 201 });
    const { loop, waits } = loopWith(fetch);
    await loop.wake();
    assert.deepEqual(waits, [2000, 4000, 8000]);
    assert.equal(sent.length, 4);
    assert.equal(await outbox.oldest(), null); // removed only after the real answer
});

test('the loop: a 422 that is not the sync answer is retried, not marked rejected', async () => {
    await outbox.add(sale('a'));
    const { fetch } = server({ status: 422, html: '<!doctype html>' }, { status: 201 });
    const { loop, waits } = loopWith(fetch);
    await loop.wake();
    assert.deepEqual(waits, [2000]);
    assert.deepEqual(await outbox.counts(), { unsent: 0, rejected: 0 });
});

test('the loop sends oldest first, one at a time; 201 and 200 remove the sale', async () => {
    for (const k of ['a', 'b', 'c']) await outbox.add(sale(k));
    const { fetch, sent } = server({ status: 201 }, { status: 200 }, { status: 201 });
    const { loop } = loopWith(fetch);
    await loop.wake();
    assert.deepEqual(sent.map((s) => s.body.checkout_key), ['a', 'b', 'c']);
    assert.deepEqual([sent[0].url, sent[0].csrf], ['/api/sync/sales', 'token']);
    assert.deepEqual(await outbox.counts(), { unsent: 0, rejected: 0 });
    assert.equal(loop.state, 'idle');
});

test('422 marks the sale rejected with its reason and the loop goes on', async () => {
    await outbox.add(sale('a'));
    await outbox.add(sale('b'));
    const { fetch } = server({ status: 422, body: { status: 'rejected', reason_code: 'price_mismatch', message: 'x' } }, { status: 201 });
    await loopWith(fetch).loop.wake();
    assert.deepEqual((await outbox.rejected()).map((r) => [r.key, r.reason]), [['a', 'price_mismatch']]);
    assert.deepEqual(await outbox.counts(), { unsent: 0, rejected: 1 });
});

test('5xx and network errors retry the same sale with backoff 2 s doubling to 60 s, reset after a success', async () => {
    await outbox.add(sale('a'));
    await outbox.add(sale('b'));
    const fail = { status: 503 };
    const { fetch, sent } = server(fail, new Error('net'), fail, fail, fail, fail, fail, { status: 201 }, fail, { status: 201 });
    const { loop, waits } = loopWith(fetch);
    await loop.wake();
    assert.deepEqual(waits, [2000, 4000, 8000, 16000, 32000, 60000, 60000, 2000]);
    assert.deepEqual(sent.map((s) => s.body.checkout_key), ['a', 'a', 'a', 'a', 'a', 'a', 'a', 'a', 'b', 'b']);
    assert.equal(await outbox.oldest(), null);
});

test('Review Focus 1: two loops (two tabs) sharing one outbox send each sale once', async () => {
    for (const k of ['a', 'b', 'c', 'd']) await outbox.add(sale(k));
    const { fetch, sent } = server({ status: 201 });
    const locks = sharedLocks();
    const opts = { fetch, outbox, url: '/api/sync/sales', csrf: () => 't', locks, sleep: async () => {} };
    const one = startSyncLoop(opts);
    const two = startSyncLoop(opts);
    await Promise.all([one.wake(), two.wake(), one.wake()]);
    assert.deepEqual(sent.map((s) => s.body.checkout_key), ['a', 'b', 'c', 'd']);
});

test('Review Focus 2: 419 pauses the loop for sign-in, keeps every sale, and resume sends them', async () => {
    for (const k of ['a', 'b']) await outbox.add(sale(k));
    let status = 419;
    const { fetch, sent } = server(() => ({ status }));
    const states = [];
    const { loop, waits } = loopWith(fetch, { onChange: (s) => states.push(s) });
    await loop.wake();
    assert.equal(loop.state, 'signin');
    assert.equal(states.at(-1), 'signin');
    assert.equal(sent.length, 1);
    assert.deepEqual(waits, []); // no retrying while signed out
    assert.deepEqual(await outbox.counts(), { unsent: 2, rejected: 0 });

    await loop.wake(); // a new sale or the online event does not resume it
    assert.equal(sent.length, 1);

    status = 201; // signed in again
    await loop.resume();
    assert.deepEqual(sent.map((s) => s.body.checkout_key), ['a', 'a', 'b']);
    assert.deepEqual([loop.state, await outbox.oldest()], ['idle', null]);
});

test('a 5xx head sale counts consecutive failures and resets on success', async () => {
    await outbox.add(sale('a'));
    const { fetch } = server({ status: 500 }, { status: 500 }, { status: 500 }, { status: 201 });
    const seen = [];
    const { loop } = loopWith(fetch, { onChange: (s, failures) => seen.push([s, failures]) });
    await loop.wake();
    assert.deepEqual(seen.filter(([s]) => s === 'retrying'), [['retrying', 1], ['retrying', 2], ['retrying', 3]]);
    assert.deepEqual(seen.at(-1), ['idle', 0]);
});

test('401 pauses like 419; signin() from a checkout pauses too', async () => {
    await outbox.add(sale('a'));
    const { fetch, sent } = server({ status: 401 });
    const { loop } = loopWith(fetch);
    await loop.wake();
    assert.equal(loop.state, 'signin');
    assert.equal((await outbox.oldest()).key, 'a');

    const other = loopWith(server({ status: 201 }).fetch).loop;
    await other.wake();
    other.signin();
    await outbox.add(sale('b'));
    await other.wake();
    assert.equal(other.state, 'signin');
    assert.equal(sent.length, 1);
});

test('after the queue drains the loop says so, so the till refreshes its data', async () => {
    await outbox.add(sale('a'));
    let drained = 0;
    await loopWith(server({ status: 201 }).fetch, { onDrained: () => drained++ }).loop.wake();
    assert.equal(drained, 1);
});

test('a queued sale gets the receipt number OFF- and the first 8 hex of its key, upper case', () => {
    assert.equal(receiptNumber('0f8e3c1a-1111-4222-8333-444455556666'), 'OFF-0F8E3C1A');
});

test('the data is stale once it is more than 24 hours old', () => {
    const now = Date.parse('2026-12-19T12:00:00Z');
    assert.equal(staleHours('2026-12-18T12:00:00Z', now), null);
    assert.equal(staleHours('2026-12-18T11:59:59Z', now), 24);
    assert.equal(staleHours('2026-12-18T10:00:00Z', now), 26);
});

// A form and its submit event, as the capture-phase listener in resources/js/app.js sees them.
function form(message) {
    const note = { hidden: true, lastElementChild: { textContent: '' } };
    const f = {
        dataset: message ? { unsentGuard: message } : {},
        submitted: [],
        querySelector: () => note,
        requestSubmit(submitter) { this.submitted.push(submitter); },
        note,
    };
    const event = { target: f, submitter: 'button', prevented: false, stopped: false, preventDefault() { this.prevented = true; }, stopPropagation() { this.stopped = true; } };
    return { f, event };
}

test('sign-out and tutup kasir are refused while sales are unsent', async () => {
    for (const message of ['Keluar tidak bisa: :count transaksi belum terkirim.', 'Tutup kasir belum bisa: :count transaksi belum terkirim.']) {
        const { f, event } = form(message);
        await guardUnsent(event, async () => ({ unsent: 3, rejected: 0 }));
        assert.deepEqual([event.prevented, event.stopped, f.submitted.length], [true, true, 0]);
        assert.equal(f.note.hidden, false);
        assert.equal(f.note.lastElementChild.textContent, message.replace(':count', '3'));
    }
});

test('with nothing unsent (or no IndexedDB) the form is submitted again, once, past the guard', async () => {
    for (const counts of [async () => ({ unsent: 0, rejected: 2 }), async () => { throw new Error('no idb'); }]) {
        const { f, event } = form('x :count');
        await guardUnsent(event, counts);
        assert.equal(event.prevented, true); // decided after the outbox answers
        assert.deepEqual(f.submitted, ['button']);
        assert.equal(f.note.hidden, true);
        // the re-submit passes straight through to Livewire or the browser
        const again = { target: f, preventDefault() { assert.fail('blocked twice'); }, stopPropagation() {} };
        await guardUnsent(again, async () => assert.fail('asked twice'));
        assert.equal(f.dataset.unsentPass, undefined);
    }
});

test('forms without the guard attribute are left alone', async () => {
    const { event } = form(null);
    await guardUnsent(event, async () => assert.fail('not asked'));
    assert.equal(event.prevented, false);
});

// The till: the Alpine component without the DOM, as in cart.test.js.
const catalog = (overrides = {}) => ({
    categories: [], promos: [], tax: { enabled: false, rate_bp: 0 }, discount_limit_bp: 10000,
    products: [{ id: 1, name: 'Indomie Goreng', category_id: 1, stock_on_hand: 30, low_stock_threshold: 5, promo_ids: [],
        units: [{ id: 11, name: 'pcs', factor: 1, sell_price: 3500, barcode: '8991' }, { id: 12, name: 'dus', factor: 24, sell_price: 80000, barcode: null }] }],
    user: { id: 4, name: 'Rina', role: 'kasir' }, shop: { business_name: 'Toko', address: '', time_zone: 'Asia/Jakarta' },
    generated_at: new Date().toISOString(), ...overrides,
});

function tillWith(answer) {
    const loop = { woken: 0, paused: 0, wake() { this.woken++; return Promise.resolve(); }, signin() { this.paused++; } };
    const t = createTill({ outbox, loop, deviceId: '9b1d0c2e-0000-4000-8000-000000000001' });
    t.text = new Proxy({}, { get: (_, key) => String(key) });
    t.urls = { checkout: '/pos/checkout', csrf: 'token' };
    t.online = true;
    t.say = (text, kind) => (t.toast = { text, kind });
    t.load(catalog());
    const { fetch, sent } = server(answer);
    globalThis.fetch = fetch;
    t.addUnit(11);
    t.addUnit(12);
    t.pay();
    t.paid = 100000;
    return { t, loop, sent };
}

test('the till: a lost answer completes the sale locally from the outbox, with an OFF- number', async () => {
    const { t, loop, sent } = tillWith(new Error('offline'));
    await t.finish();
    const queued = await outbox.oldest();
    assert.equal(queued.key, sent[0].body.checkout_key);
    assert.deepEqual(queued.body, sent[0].body);
    assert.deepEqual(queued.products, [{ product_id: 1, base_quantity: 1 }, { product_id: 1, base_quantity: 24 }]);
    assert.deepEqual([t.view, t.done.number, t.done.offline], ['done', receiptNumber(queued.key), true]);
    assert.equal(t.done.receipt.number, t.done.number);
    assert.equal(t.catalog.products[0].stock_on_hand, 30); // queued: held back as unsent, off stock only once sent (M4-12)
    assert.deepEqual([t.busy, t.lines.length, loop.woken, loop.paused], [false, 0, 1, 0]);
});

test('the till: the sync body has exactly the allowed keys, one body for both routes', async () => {
    const { t, sent } = tillWith(new Error('offline'));
    const before = Date.now();
    await t.finish();
    const body = (await outbox.oldest()).body;
    assert.deepEqual(Object.keys(body).sort(), ['cashier_id', 'checkout_key', 'client_total', 'device_id', 'lines', 'payment', 'sold_at', 'transaction_discount']);
    for (const line of body.lines) assert.deepEqual(Object.keys(line).sort(), ['manual_discount', 'product_unit_id', 'promo_id', 'quantity', 'unit_price']);
    assert.deepEqual(body.lines.map((l) => l.unit_price), [3500, 80000]);
    assert.deepEqual([body.device_id, body.cashier_id, body.payment], ['9b1d0c2e-0000-4000-8000-000000000001', 4, { method: 'tunai', paid: 100000 }]);
    assert.ok(Date.parse(body.sold_at) >= before - 1000 && Date.parse(body.sold_at) <= Date.now());
    assert.deepEqual(sent[0].body, body);
});

test('the till: offline it queues without a request; 401 or 419 also pauses the loop', async () => {
    let { t, loop, sent } = tillWith({ status: 201 });
    t.online = false;
    await t.finish();
    assert.deepEqual([sent.length, t.done.offline], [0, true]);

    for (const status of [401, 419]) {
        ({ t, loop } = tillWith({ status }));
        await t.finish();
        assert.deepEqual([t.view, t.done.offline, loop.paused], ['done', true, 1]);
    }
});

test('the till: an online sale is not queued; an answer that never came says it may be recorded, not fix discount', async () => {
    let { t } = tillWith({ status: 201, body: { sale_id: 9, number: 'TRX-000009', receipt_url: '/sales/9/receipt' } });
    await t.finish();
    assert.deepEqual([t.done.number, t.done.offline ?? false, await outbox.oldest()], ['TRX-000009', false, null]);

    ({ t } = tillWith(new Error('offline')));
    outbox.add = async () => { throw new Error('quota'); };
    await t.finish();
    assert.deepEqual([t.view, t.toast.text, t.lines.length], ['pay', 'maybe_recorded', 2]);
});

test('the till: the status shows unsent and rejected counts, sign-in, stale data and offline', () => {
    const { t } = tillWith({ status: 201 });
    const status = () => [t.status.kind, t.status.text];
    assert.deepEqual(status(), ['online', 'online']);
    t.counts = { unsent: 3, rejected: 0 };
    assert.deepEqual(status(), ['neutral', 'status_sending']);
    t.online = false;
    assert.deepEqual(status(), ['warning', 'offline · status_unsent']);
    t.load(catalog({ generated_at: new Date(Date.now() - 26 * 3600000).toISOString() }));
    assert.deepEqual(status(), ['warning', 'status_stale · status_unsent']);
    assert.equal(t.staleHours, 26);
    t.counts = { unsent: 3, rejected: 1 };
    assert.deepEqual(status(), ['danger', 'status_rejected · status_unsent']);
    t.syncState = 'signin';
    assert.deepEqual(status(), ['danger', 'status_signin · status_unsent']);
});

test('the till: a sync that failed 3 times in a row shows a warning, fewer keeps "sending"', () => {
    const { t } = tillWith({ status: 201 });
    t.counts = { unsent: 2, rejected: 0 };
    t.syncState = 'retrying';
    t.syncFailures = 1;
    assert.deepEqual([t.status.kind, t.status.text], ['neutral', 'status_sending']);
    t.syncFailures = 2;
    assert.deepEqual([t.status.kind, t.status.text], ['neutral', 'status_sending']); // boundary
    t.syncFailures = 3;
    assert.deepEqual([t.status.kind, t.status.text], ['warning', 'status_retrying']);
    t.syncState = 'sending'; // an attempt in flight must not flip the warning back
    assert.deepEqual([t.status.kind, t.status.text], ['warning', 'status_retrying']);
    t.syncState = 'idle';
    assert.equal(t.status.kind, 'neutral');
});

test('resume() clears the failure count from before the sign-in', async () => {
    await outbox.add(sale('a'));
    let status = 500;
    const { fetch } = server(() => ({ status }));
    const seen = [];
    let n = 0;
    const { loop } = loopWith(fetch, {
        onChange: (s, f) => seen.push([s, f]),
        sleep: async () => { if (++n === 2) status = 419; }, // two 5xx answers, then the session is gone
    });
    await loop.wake();
    assert.deepEqual(loop.state, 'signin');
    status = 201;
    seen.length = 0;
    await loop.resume();
    assert.deepEqual(seen[0], ['idle', 0]);
});

test('resume reports the reset failure count', async () => {
    await outbox.add(sale('a'));
    const { fetch } = server(() => ({ status: 500 }));
    const seen = [];
    let n = 0;
    let release;
    const { loop } = loopWith(fetch, {
        onChange: (s, f) => seen.push([s, f]),
        sleep: () => (++n < 3 ? Promise.resolve() : new Promise((resolve) => (release = resolve))), // 3 failures, then wait
    });
    loop.wake();
    while (!seen.some(([, f]) => f === 3)) await new Promise((r) => setTimeout(r, 0));
    seen.length = 0;
    loop.resume(); // still 'retrying': nothing else tells the till the count is 0
    assert.deepEqual(seen[0], ['retrying', 0]);
});
