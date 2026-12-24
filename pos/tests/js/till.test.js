// The counts and stock words the product list shows (REDESIGN.md section 7.1).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { till } from '../../resources/js/till/app.js';

const product = (id, stock) => ({
    id, name: `P${id}`, category_id: 1, stock_on_hand: stock, low_stock_threshold: 5, promo_ids: [],
    units: [{ id: id * 10, name: 'pcs', factor: 1, sell_price: 1000 }, { id: id * 10 + 1, name: 'dus', factor: 24, sell_price: 20000 }],
});

const loaded = () => {
    const t = till();
    t.text = { stock_low: 'sisa :count', stock_out: 'Habis', lines_gone: 'gone: :items.' };
    t.load({ products: [product(1, 1000), product(2, 3)], promos: [], tax: { enabled: false }, discount_limit_bp: 10000, user: { role: 'kasir' }, generated_at: new Date().toISOString() });
    return t;
};

test('the count on a unit button is that unit; the count on a tile is the product', () => {
    const t = loaded();
    for (const unit of [10, 10, 11]) t.addUnit(unit);
    assert.deepEqual([t.unitQty(10), t.unitQty(11), t.unitQty(20)], [2, 1, 0]);
    assert.deepEqual([t.productQty(1), t.productQty(2)], [3, 0]);
});

test('stock reads as a quantity, "sisa" when low and "Habis" when gone', () => {
    const t = loaded();
    assert.deepEqual([1000, 5, 0].map((n) => t.stockText(product(1, n))), ['1.000 pcs', 'sisa 5', 'Habis']);
    assert.deepEqual([1000, 5, 0].map((n) => t.stockLevel(product(1, n))), ['ok', 'low', 'out']);
});

// The list reads the counts for every product, so they are stored when the cart changes, never priced per read.
const counts = (t) => [t.unitQty(10), t.unitQty(11), t.unitQty(20), t.productQty(1), t.productQty(2)];

test('reading a count does not price the cart', () => {
    const t = loaded();
    for (const unit of [10, 11, 20]) t.addUnit(unit);
    Object.defineProperty(t, 'lines', { get: () => assert.fail('a count priced the cart') });
    assert.deepEqual(counts(t), [1, 1, 1, 2, 1]);
});

test('the counts follow add, step, remove, undo, load() without a unit, and complete()', () => {
    const t = loaded();
    for (const unit of [10, 11, 20]) t.addUnit(unit);
    const lineOf = (unit) => t.lines.find((l) => l.unit.id === unit);

    t.step(lineOf(10), 1);
    assert.deepEqual(counts(t), [2, 1, 1, 3, 1]);
    t.step(lineOf(20), -1);
    assert.deepEqual(counts(t), [2, 1, 0, 3, 0]);
    t.toast.undo();
    assert.deepEqual(counts(t), [2, 1, 1, 3, 1]);

    const [p1, p2] = t.catalog.products;
    t.load({ ...t.catalog, products: [{ ...p1, units: [p1.units[0]] }, p2] });
    assert.deepEqual(counts(t), [2, 0, 1, 2, 1]);

    t.method = 'tunai';
    t.paid = 100000;
    t.complete(t.prepare(), { number: 'OFF-1', offline: true });
    assert.deepEqual(counts(t), [0, 0, 0, 0, 0]);
});

// "Kosongkan keranjang", its Undo, the way out of a cart over its stock, and the discount editor (REDESIGN.md section 7.1).
const DAY = 86400000;
const promo = (ids, value = 1000) => ({ id: 7, name: 'Promo', type: 'percent', value, starts_at: new Date(Date.now() - DAY).toISOString(), ends_at: new Date(Date.now() + DAY).toISOString(), product_ids: ids });
const shop = (overrides = {}) => {
    const t = till();
    t.text = {
        emptied: 'emptied', removed: 'removed', stock: 'stock :name', locked: 'locked', stock_adjusted: 'left :items', not_sold: 'not sold :items', discount_dropped: 'dropped',
        discount_limit: 'max :percent', discount_max: ':percent (:amount)', invalid_number: 'number', promo: 'promo', lines_gone: 'gone: :items.',
    };
    const grosir = product(3, 100);
    grosir.units[0].tiers = [{ min_qty: 10, unit_price: 900 }];
    const products = [product(1, 100), product(2, 50), grosir];
    t.load({ products, promos: [], tax: { enabled: false, rate_bp: 0 }, discount_limit_bp: 10000, user: { role: 'kasir' }, generated_at: new Date().toISOString(), ...overrides });
    return t;
};
const put = (t, unit, n) => { for (let i = 0; i < n; i++) assert.equal(t.addUnit(unit), null); };
const discount = (t, target, type, text) => {
    t.openDiscount(target, null);
    Object.assign(t, { discType: type, discText: text });
    t.applyDiscount();
    assert.equal(t.discError, '');
};
const lineOf = (t, unit) => t.lines.find((l) => l.unit.id === unit);
const cartOf = (t) => t.lines.map((l) => [l.unit.id, l.quantity, l.manual_discount, l.price_source]);
const stock = (t, left, extra = {}) => t.load({ ...t.catalog, ...extra, products: t.catalog.products.map((p) => ({ ...p, stock_on_hand: left[p.id] ?? p.stock_on_hand })) });

test('emptying and undoing brings back quantities, units, promo and grosir lines and every discount', () => {
    const t = shop();
    t.load({ ...t.catalog, promos: [promo([2])], products: t.catalog.products.map((p) => (p.id === 2 ? { ...p, promo_ids: [7] } : p)) });
    put(t, 10, 3);
    put(t, 11, 1);
    put(t, 20, 2);
    put(t, 30, 10);
    discount(t, 10, 'nominal', '500');
    discount(t, 30, 'percent', '12,5');
    discount(t, 'tx', 'nominal', '1.000');
    const before = [cartOf(t), t.txDiscount, t.totals, counts(t)];
    assert.deepEqual(before[0].map((l) => l[3]), ['normal', 'normal', 'promo', 'tier']);
    Object.assign(t, { view: 'cart', saleKey: 'k' });

    t.emptyCart();
    assert.deepEqual([t.lines, t.txDiscount, t.saleKey, t.view, t.toast.text], [[], null, null, 'sell', 'emptied']);
    assert.deepEqual(counts(t), [0, 0, 0, 0, 0]);
    t.toast.undo();
    assert.deepEqual([cartOf(t), t.txDiscount, t.totals, counts(t)], before);
    assert.equal(t.toast, null);
});

test('undo keeps what was added after the cart was emptied', () => {
    const t = shop();
    put(t, 10, 3);
    discount(t, 'tx', 'percent', '10');
    t.emptyCart();
    const { undo } = t.toast;
    put(t, 10, 1);
    put(t, 20, 2);
    undo();
    assert.deepEqual(t.lines.map((l) => [l.unit.id, l.quantity]), [[10, 4], [20, 2]]);
    assert.deepEqual(t.txDiscount, { type: 'percent', value: 1000 });
});

test('undo says which lines came back smaller or not at all, and which discount no longer applies', () => {
    const t = shop();
    put(t, 10, 5);
    put(t, 20, 2);
    put(t, 31, 1);
    discount(t, 20, 'percent', '50');
    t.emptyCart();
    const { undo } = t.toast;
    stock(t, { 1: 2 }, { discount_limit_bp: 1000 });
    t.load({ ...t.catalog, products: t.catalog.products.map((p) => (p.id === 3 ? { ...p, units: [p.units[0]] } : p)) });
    undo();
    assert.deepEqual(t.lines.map((l) => [l.unit.id, l.quantity, l.manual_discount]), [[10, 2, null], [20, 2, null]]);
    assert.deepEqual([t.toast.kind, t.toast.text], ['warning', 'not sold P3 (1 dus) left P1 2 pcs dropped']);
});

test('emptying and its undo are refused while a sale is being sent; paying ends the undo', () => {
    const t = shop();
    put(t, 10, 2);
    t.busy = true;
    t.emptyCart();
    assert.deepEqual([t.lines.length, t.toast.text], [1, 'locked']);
    t.busy = false;
    t.emptyCart();
    const { undo } = t.toast;
    t.busy = true;
    undo();
    assert.deepEqual([t.lines, t.toast.text], [[], 'locked']);
    t.busy = false;
    put(t, 10, 1);
    t.emptyCart();
    put(t, 10, 1);
    t.pay();
    assert.equal(t.toast, null);
});

test('one line over its stock: minus brings it to what is available and says so; adding stays refused', () => {
    const t = shop();
    put(t, 10, 5);
    put(t, 20, 2);
    discount(t, 20, 'percent', '10');
    discount(t, 'tx', 'nominal', '100');
    stock(t, { 1: 2 });
    assert.equal(lineOf(t, 10).quantity, 5); // a reload never reduces by itself
    assert.equal(t.addUnit(20), 'stock');
    t.step(lineOf(t, 20), 1);
    assert.equal(lineOf(t, 20).quantity, 2);

    t.step(lineOf(t, 10), -1);
    assert.deepEqual(cartOf(t).map((l) => l.slice(0, 3)), [[10, 2, null], [20, 2, { type: 'percent', value: 1000 }]]);
    assert.deepEqual(t.txDiscount, { type: 'nominal', value: 100 });
    assert.deepEqual([t.toast.kind, t.toast.text], ['warning', 'left P1 2 pcs']);
    assert.equal(t.addUnit(20), null);
});

test('two lines over their stock: a minus and a removal both get out', () => {
    for (const removed of [false, true]) {
        const t = shop();
        put(t, 10, removed ? 1 : 5);
        put(t, 20, 4);
        put(t, 30, 1);
        stock(t, { 1: removed ? 0 : 3, 2: 1 });
        t.step(lineOf(t, 10), -1);
        assert.deepEqual(t.lines.map((l) => [l.unit.id, l.quantity]), removed ? [[20, 1], [30, 1]] : [[10, 3], [20, 1], [30, 1]]);
        assert.equal(t.toast.text, removed ? 'removed · left P2 1 pcs' : 'left P1 3 pcs, P2 1 pcs');
        assert.equal(t.toast.kind, 'warning');
    }
});

test('stock zero: a minus takes the line out, says so and leaves the empty cart view', () => {
    const t = shop();
    put(t, 10, 3);
    discount(t, 'tx', 'percent', '10');
    t.view = 'cart';
    stock(t, { 1: 0 });
    t.step(lineOf(t, 10), -1);
    assert.deepEqual([t.lines, t.txDiscount, t.view, t.toast.text], [[], null, 'sell', 'left P1 0 pcs']);
});

test('a product in two units over its stock gives up pieces before a whole dus, in the same order', () => {
    const t = shop();
    put(t, 10, 8);
    put(t, 11, 1);
    stock(t, { 1: 26 });
    t.step(lineOf(t, 10), -1);
    assert.deepEqual(t.lines.map((l) => [l.unit.id, l.quantity]), [[10, 2], [11, 1]]);
    assert.equal(t.toast.text, 'left P1 2 pcs');
});

test('undoing the removal of the last line brings its discount and the transaction discount back', () => {
    const t = shop();
    put(t, 10, 1);
    discount(t, 10, 'percent', '10');
    discount(t, 'tx', 'nominal', '100');
    const before = [cartOf(t), t.txDiscount];
    t.step(lineOf(t, 10), -1);
    assert.deepEqual([t.lines, t.txDiscount], [[], null]);
    t.toast.undo();
    assert.deepEqual([cartOf(t), t.txDiscount], before);
});

const draft = (t, type, text) => {
    Object.assign(t, { discType: type, discText: text });
    return t.discountPreview;
};

test('the price the discount editor shows is the one the cart charges after Apply', () => {
    const t = shop({ tax: { enabled: true, rate_bp: 1100 } });
    put(t, 10, 3);
    put(t, 30, 11); // grosir: 11 × 900
    for (const [type, text] of [['nominal', '1.234'], ['percent', '12,5']]) {
        t.openDiscount(30, lineOf(t, 30).manual_discount);
        assert.equal(t.discBase, 9900);
        const shown = draft(t, type, text);
        assert.notEqual(shown, lineOf(t, 30).line_value - lineOf(t, 30).item_discount); // a draft leaves the cart alone
        t.applyDiscount();
        assert.equal(shown, lineOf(t, 30).line_value - lineOf(t, 30).item_discount);
    }
    t.openDiscount('tx', null);
    assert.equal(t.discBase, t.totals.net_total);
    const shown = draft(t, 'percent', '7,5');
    t.applyDiscount();
    assert.equal(shown, t.totals.grand_total);
    t.openDiscount('tx', t.txDiscount);
    const without = draft(t, 'percent', '');
    t.applyDiscount(true);
    assert.equal(without, t.totals.grand_total);
});

test('the editor shows no price for what cannot be applied, and the limit to a Kasir only', () => {
    const t = shop({ discount_limit_bp: 1000 });
    put(t, 10, 3);
    t.openDiscount(10, null);
    assert.equal(t.discountLimit, '10% (Rp300)');
    assert.deepEqual([draft(t, 'nominal', '300'), draft(t, 'nominal', '301'), draft(t, 'percent', '11'), draft(t, 'percent', 'x')], [2700, null, null, null]);

    const o = shop({ discount_limit_bp: 1000, user: { role: 'owner' } });
    put(o, 10, 3);
    o.openDiscount(10, null);
    assert.equal(o.discountLimit, null);
    assert.deepEqual([draft(o, 'nominal', '3000'), draft(o, 'nominal', '3001')], [0, null]);
});

test('closing the editor drops the draft; it closes when its line goes or gets a promo', () => {
    const t = shop();
    put(t, 10, 1);
    put(t, 20, 1);
    t.openDiscount(10, null);
    Object.assign(t, { discText: '5', discError: 'x' });
    t.closeDiscount();
    assert.deepEqual([t.editing, t.discText, t.discError], [null, '', '']);

    t.openDiscount(10, null);
    stock(t, { 2: 40 });
    assert.equal(t.editing, 10); // an ordinary reload leaves it open
    t.load({ ...t.catalog, promos: [promo([1])], products: t.catalog.products.map((p) => (p.id === 1 ? { ...p, promo_ids: [7] } : p)) });
    assert.equal(t.editing, null);

    t.openDiscount(20, null);
    t.load({ ...t.catalog, products: t.catalog.products.filter((p) => p.id !== 2) });
    assert.equal(t.editing, null);
});

// The camera's "Urungkan" on the last scan, and the finished sale's one-line summary (KasirScan, KasirSelesai).
const scanning = () => {
    const t = shop();
    t.text = { ...t.text, scan_added: ':name :unit', maybe_recorded: 'recorded', scan_locked: 'scan locked' };
    t.catalog.products[0].units[1].barcode = 'DUS';
    t.cameraOn = true;
    return t;
};

test('a camera scan can be undone: exactly one of that unit, once', () => {
    const t = scanning();
    put(t, 11, 1);
    put(t, 20, 2);
    t.scan('DUS');
    assert.deepEqual([t.lastScan.name, t.lastScan.unit.name, t.toast], ['P1', 'dus', null]);
    t.undoScan();
    assert.deepEqual([t.unitQty(11), t.unitQty(20), t.lastScan], [1, 2, null]);
    t.undoScan();
    assert.equal(t.unitQty(11), 1);
});

test('the scan undo goes away once the cart changed otherwise or the camera closed, and is refused while locked', () => {
    const t = scanning();
    t.scan('DUS');
    put(t, 20, 1);
    assert.equal(t.lastScan, null);

    t.scan('DUS');
    t.busy = true;
    t.undoScan();
    assert.deepEqual([t.unitQty(11), t.toast.text], [2, 'locked']);
    t.busy = false;

    t.closeCamera();
    assert.equal(t.lastScan, null);
});

test('without the camera a scan says so in the toast and offers no undo', () => {
    const t = scanning();
    t.cameraOn = false;
    t.scan('DUS');
    assert.deepEqual([t.lastScan, t.toast.text], [null, 'P1 dus']);
});

test('the finished sale reads as method, items, total and the shop clock', () => {
    const t = shop();
    t.text = { cash: 'Tunai', qris: 'QRIS', items_count: ':count barang' };
    t.catalog.shop = { time_zone: 'Asia/Jakarta' };
    assert.equal(t.doneSummary, '');
    t.done = { method: 'tunai', receipt: { sold_at: '2026-12-23T07:32:00Z', grand_total: 47500, items: [{ quantity: 2 }, { quantity: 3 }] } };
    assert.equal(t.doneSummary, 'Tunai · 5 barang · Rp47.500 · 14.32');
});

// "Penjualan di HP ini" and the till menu (KasirPerangkat, KasirMenu).
test('"Kirim sekarang" needs a connection and a running loop, and not a lost session', () => {
    let woken = 0;
    const t = till({ loop: { wake: () => woken++ } });
    t.online = true;
    assert.equal(t.canSend, true);
    t.sendNow();
    t.online = false;
    assert.equal(t.canSend, false);
    t.sendNow();
    t.online = true;
    t.syncState = 'signin';
    t.sendNow();
    assert.deepEqual([woken, t.canSend], [1, false]);
    const none = till();
    none.online = true;
    assert.equal(none.canSend, false);
});

test('"Perbarui" says whether it worked, and does not fetch while a sale is in flight', async (context) => {
    const t = shop();
    const snapshot = { ...t.catalog };
    let fetched = 0;
    context.mock.method(globalThis, 'fetch', async () => { fetched++; return { ok: true, json: async () => snapshot }; });
    await t.refreshData();
    assert.equal(t.refreshResult, 'ok');
    globalThis.fetch.mock.mockImplementation(async () => { throw new TypeError('offline'); });
    await t.refreshData();
    assert.equal(t.refreshResult, 'failed');
    t.busy = true;
    await t.refreshData();
    assert.deepEqual([t.refreshResult, fetched, t.refreshing], ['locked', 1, false]);
});

test('the age of the product data, and a waiting sale in one line', () => {
    const t = shop();
    t.text = { data_now: 'now', data_minutes: ':count min', data_hours: ':count h', data_at: 'at :time', items_count: ':count barang', cash: 'Tunai', qris: 'QRIS' };
    t.catalog.shop = { time_zone: 'Asia/Jakarta' };
    const ago = (minutes) => { t.catalog.generated_at = new Date(Date.now() - minutes * 60000).toISOString(); return t.dataAge; };
    assert.deepEqual([ago(0), ago(10), ago(150)], ['now', '10 min', '2 h']);
    assert.match(ago(3000), /^at /);
    const sale = { created_at: '2026-12-23T07:32:00Z', body: { payment: { method: 'qris' } }, receipt: { items: [{ quantity: 1 }, { quantity: 2 }] } };
    assert.match(t.saleMeta(sale), /^3 barang · QRIS · .*14\.32$/);
});

// A catalog reload that takes a product off sale says which lines left the cart; "Perbarui" never claims more than it did.
const reloading = () => {
    const t = shop();
    t.text = { ...t.text, lines_gone: 'gone: :items.', total_changed: 'total :amount', maybe_recorded: 'recorded', not_sent: 'not sent', kept_in_cart: '' };
    t.online = true;
    return t;
};
const without = (t, ...ids) => ({ ...t.catalog, products: t.catalog.products.filter((p) => !ids.includes(p.id)) });

test('a reload names the one or two lines that left the cart, and does not time out', (context) => {
    context.mock.timers.enable({ apis: ['setTimeout'] });
    const t = reloading();
    put(t, 10, 2);
    put(t, 21, 1);
    put(t, 30, 1);
    t.load(without(t, 1));
    assert.deepEqual([t.toast.kind, t.toast.text], ['warning', 'gone: P1 (2 pcs).']);
    context.mock.timers.tick(10000);
    assert.equal(t.toast.text, 'gone: P1 (2 pcs).');

    const two = reloading();
    put(two, 10, 1);
    put(two, 21, 1);
    put(two, 30, 1);
    two.load(without(two, 1, 2));
    assert.equal(two.toast.text, 'gone: P1 (1 pcs), P2 (1 dus).');
    assert.equal(two.lines.length, 1);
});

test('all lines gone leaves the cart and payment views; none gone says nothing', () => {
    const t = reloading();
    put(t, 10, 1);
    t.view = 'pay';
    t.load({ ...t.catalog });
    assert.deepEqual([t.toast, t.view], [null, 'pay']);
    t.load(without(t, 1));
    assert.deepEqual([t.toast.text, t.view, t.lines.length], ['gone: P1 (1 pcs).', 'sell', 0]);
});

test('on the QRIS screen the line that left and the new total are both said', () => {
    const t = reloading();
    put(t, 10, 1);
    put(t, 20, 1);
    t.view = 'pay';
    t.showQris();
    t.load(without(t, 1));
    assert.equal(t.toast.text, 'gone: P1 (1 pcs). total Rp1.000');
});

/** A sale sent and never answered, with nowhere to store it: unsettled. */
const unsettle = async (t) => {
    t.method = 'tunai';
    t.paid = 100000;
    await t.finish();
    assert.equal(t.unsettled, true);
};

test('a held catalog says what left when release() applies it, and nothing for the lines complete() sold', async (context) => {
    let answer = async () => { throw new TypeError('lost'); };
    context.mock.method(globalThis, 'fetch', () => answer());
    const t = reloading();
    put(t, 10, 1);
    put(t, 20, 1);
    await unsettle(t);
    t.load(without(t, 1));
    assert.equal(t.lines.length, 2);
    t.release();
    assert.deepEqual([t.toast.text, t.lines.length], ['gone: P1 (1 pcs).', 1]);

    const sold = reloading();
    put(sold, 10, 1);
    await unsettle(sold);
    sold.load(without(sold, 1));
    answer = async () => ({ ok: true, status: 201, json: async () => ({ number: 'TRX-1' }) });
    await sold.finish();
    assert.deepEqual([sold.view, !!sold.toast?.text.startsWith('gone'), sold.catalog.products.length], ['done', false, 2]);
});

test('"Perbarui" does not claim success for a catalog it had to hold back, or for lines it dropped', async (context) => {
    const t = reloading();
    put(t, 10, 1);
    let release;
    const snapshot = new Promise((resolve) => (release = resolve));
    context.mock.method(globalThis, 'fetch', (url, options) => (options.method === 'POST' ? Promise.reject(new TypeError('lost')) : snapshot));
    const refreshing = t.refreshData();
    await unsettle(t);
    release({ ok: true, json: async () => without(t, 1) });
    await refreshing;
    assert.deepEqual([t.refreshResult, t.lines.length], ['unsettled', 1]);

    const g = reloading();
    put(g, 10, 1);
    globalThis.fetch.mock.mockImplementation(async () => ({ ok: true, json: async () => without(g, 1) }));
    await g.refreshData();
    assert.equal(g.refreshResult, 'gone');
});

test('"Perbarui" gives up after 20 s, and names a session that ended', async (context) => {
    const asked = [];
    context.mock.method(AbortSignal, 'timeout', (ms) => (asked.push(ms), new AbortController().signal));
    let response;
    let sent;
    context.mock.method(globalThis, 'fetch', async (url, options) => ((sent = options), response));
    for (const [status, type] of [[401, 'basic'], [419, 'basic'], [0, 'opaqueredirect']]) {
        const t = reloading();
        response = { ok: false, status, type };
        await t.refreshData();
        assert.deepEqual([t.refreshResult, t.syncState], ['signin', 'signin']);
    }
    assert.deepEqual([asked.at(-1), sent.redirect, !!sent.signal], [20000, 'manual', true]);
});

// The warning about goods that left the cart stays until the Kasir has dealt with it.
const WARNING = 'gone: P1 (1 pcs).';
const dropped = () => {
    const t = reloading();
    t.text = { ...t.text, scan_added: ':name :unit', more: '+:count more', total_changed: 'total :amount' };
    t.catalog.products[1].units[0].barcode = 'P2';
    put(t, 10, 1);
    put(t, 20, 1);
    t.load(without(t, 1));
    return t;
};

test('the line-left warning outlives a scan, an undo, paying, a sheet and 10 s', (context) => {
    context.mock.timers.enable({ apis: ['setTimeout'] });
    const t = dropped();
    t.scan('P2');
    assert.equal(t.toast.text, `${WARNING} P2 pcs`);
    context.mock.timers.tick(10000);
    assert.deepEqual([t.toast.text, t.toast.kind], [WARNING, 'warning']);

    t.cameraOn = true;
    t.scan('P2'); // the camera shows the scan itself, not the toast
    assert.equal(t.toast.text, WARNING);
    t.cameraOn = false;

    t.step(t.lines[0], -3); // the last line goes: that is the Kasir emptying the cart, so start over
    assert.equal(t.toast.text, 'removed');

    const u = dropped();
    put(u, 30, 1);
    u.step(u.lines.find((l) => l.unit.id === 30), -1);
    u.toast.undo(); // putBack() clears the toast of an ordinary undo
    assert.equal(u.toast.text, WARNING);
    u.pay();
    assert.equal(u.toast.text, WARNING);
    u.openDiscount('tx', null);
    u.closeDiscount();
    context.mock.timers.tick(10000);
    assert.equal(u.toast.text, WARNING);
});

test('"Tutup" ends the warning, and so do emptying the cart and finishing the sale', async (context) => {
    context.mock.timers.enable({ apis: ['setTimeout'] });
    const closed = dropped();
    closed.dismissToast();
    assert.equal(closed.toast, null);
    closed.scan('P2');
    assert.equal(closed.toast.text, 'P2 pcs');

    const emptied = dropped();
    emptied.emptyCart();
    assert.equal(emptied.toast.text, 'emptied');

    context.mock.method(globalThis, 'fetch', async () => ({ ok: true, status: 201, json: async () => ({ number: 'TRX-1' }) }));
    const sold = dropped();
    sold.method = 'tunai';
    sold.paid = 100000;
    await sold.finish();
    assert.deepEqual([sold.view, sold.toast], ['done', null]);
    sold.newSale();
    sold.addUnit(20);
    sold.scan('P2');
    assert.equal(sold.toast.text, 'P2 pcs');
});

test('the warning names three goods and counts the rest', () => {
    const t = reloading();
    t.text.more = '+:count more';
    const extra = [4, 5].map((id) => product(id, 9));
    t.load({ ...t.catalog, products: [...t.catalog.products, ...extra] });
    for (const unit of [10, 20, 30, 40, 50]) put(t, unit, 1);
    t.load(without(t, 1, 2, 3, 4, 5));
    assert.equal(t.toast.text, 'gone: P1 (1 pcs), P2 (1 pcs), P3 (1 pcs), +2 more.');
});

test('a good answer to "Perbarui" ends the "Masuk lagi" state and wakes the sync', async (context) => {
    let resumed = 0;
    const t = till({ loop: { resume: () => resumed++ } });
    t.text = {};
    t.load({ ...shop().catalog });
    context.mock.method(globalThis, 'fetch', async () => ({ ok: true, json: async () => ({ ...t.catalog }) }));
    t.syncState = 'signin';
    await t.refreshData();
    assert.deepEqual([t.refreshResult, t.syncState, resumed], ['ok', 'idle', 1]);
    await t.refreshData();
    assert.equal(resumed, 1);
});

// KasirGelap: the head script of the till owns the colours (window.takarTheme); the till only flips and keeps the choice.
test('"Tampilan gelap" flips the theme and keeps the choice, also when storage refuses', () => {
    const applied = [];
    const kept = [];
    const storage = Object.getOwnPropertyDescriptor(globalThis, 'localStorage');
    globalThis.takarTheme = (dark) => applied.push(dark);
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: { setItem: (k, v) => kept.push([k, v]) } });
    const t = till();
    assert.equal(t.dark, false);
    t.toggleDark();
    t.toggleDark();
    assert.deepEqual([applied, kept, t.dark], [[true, false], [['takar-theme', 'dark'], ['takar-theme', 'light']], false]);
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, get: () => { throw new Error('blocked'); } });
    t.toggleDark();
    assert.deepEqual([t.dark, applied.at(-1)], [true, true]);
    delete globalThis.takarTheme;
    delete globalThis.localStorage;
    if (storage) Object.defineProperty(globalThis, 'localStorage', storage);
});

// Gerbang Fase 5.
test('a stock refusal names the product that is over its stock, not the one tapped', () => {
    const t = shop();
    put(t, 10, 3);
    put(t, 20, 1);
    stock(t, { 1: 2 });
    assert.equal(t.addUnit(30), 'stock');
    assert.equal(t.toast.text, 'stock P1');
    t.toast = null;
    t.step(lineOf(t, 20), 1);
    assert.equal(t.toast.text, 'stock P1');
    t.openDiscount('tx', null);
    Object.assign(t, { discType: 'percent', discText: '10' });
    t.applyDiscount();
    assert.equal(t.discError, 'stock P1');

    const normal = shop();
    stock(normal, { 2: 1 });
    put(normal, 20, 1);
    assert.equal(normal.addUnit(20), 'stock');
    assert.equal(normal.toast.text, 'stock P2');
});

test('an unsettled sale is not left through Beranda, Tutup kasir or Keluar until release()', async (context) => {
    context.mock.method(globalThis, 'fetch', async () => { throw new TypeError('lost'); });
    const t = reloading();
    put(t, 10, 1);
    await unsettle(t);
    let prevented = 0;
    const event = { preventDefault: () => prevented++ };
    for (const [i, link] of ['owner', 'closing', 'signout'].entries()) {
        t.toast = null;
        t.needsConnection(event, link);
        assert.deepEqual([prevented, t.toast?.text], [i + 1, 'recorded'], link);
    }
    t.release();
    for (const link of ['owner', 'closing', 'signout']) t.needsConnection(event, link);
    assert.equal(prevented, 3);
});

test('release() says the goods are still in the cart', async (context) => {
    context.mock.method(globalThis, 'fetch', async () => { throw new TypeError('lost'); });
    const t = reloading();
    t.text.kept_in_cart = 'still in the cart';
    put(t, 10, 1);
    await unsettle(t);
    t.release();
    assert.deepEqual([t.toast.text, t.toast.kind, t.lines.length], ['still in the cart', 'warning', 1]);
});

test('the camera does not open over the payment', () => {
    const t = scanning();
    t.cameraOn = false;
    put(t, 10, 1);
    t.pay();
    t.openCamera();
    assert.deepEqual([t.cameraOn, t.toast.text], [false, 'scan locked']);
});

test('"Transaksi baru" ignores a tap in the first 500 ms after the sale', () => {
    let now = 1000;
    const t = till({ tick: () => now });
    t.text = {};
    t.load({ ...shop().catalog });
    put(t, 10, 1);
    Object.assign(t, { method: 'tunai', paid: 100000 });
    t.complete(t.prepare(), { number: 'TRX-1' });
    now += 499;
    t.nextSale();
    assert.equal(t.view, 'done');
    now += 1;
    t.nextSale();
    assert.deepEqual([t.view, t.done], ['sell', null]);
});

test('a link away is refused while the sale is being sent, and every refusal closes the till menu first', () => {
    let hidden = 0;
    globalThis.document = { getElementById: (id) => (id === 'till-menu' ? { hidePopover: () => hidden++ } : null) };
    try {
        const t = reloading();
        t.text.needs_connection = 'offline';
        let prevented = 0;
        const event = { preventDefault: () => prevented++ };
        t.needsConnection(event, 'closing');
        assert.deepEqual([prevented, hidden], [0, 0]);
        t.busy = true;
        for (const link of ['owner', 'closing', 'signout']) t.needsConnection(event, link);
        assert.deepEqual([prevented, hidden, t.toast.text], [3, 3, 'locked']);
        t.busy = false;
        t.online = false;
        t.needsConnection(event, 'signout');
        assert.deepEqual([prevented, hidden, t.toast.text], [4, 4, 'offline']);
    } finally {
        delete globalThis.document;
    }
});

// Phase 6: the small leftovers of the till.
const starts = (ms, ids = [1]) => ({ ...promo(ids), starts_at: new Date(Date.now() + ms).toISOString() });

test('the list prices are drawn again when a promo starts or ends, never for an ordinary tap', (context) => {
    context.mock.timers.enable({ apis: ['Date'], now: Date.now() });
    const t = shop({ promos: [starts(5000)], products: [{ ...product(1, 100), promo_ids: [7] }, product(2, 50)] });
    const drawn = t.priceRev;
    put(t, 10, 3);
    assert.equal(t.priceRev, drawn);
    assert.equal(t.unitPrice(t.catalog.products[0]).price, 1000);

    context.mock.timers.tick(6000);
    put(t, 20, 1); // the cart now charges the promo price; the list must say the same
    assert.deepEqual([lineOf(t, 10).price_source, t.priceRev > drawn], ['promo', true]);
    const promoted = t.priceRev;
    put(t, 20, 3);
    assert.equal(t.priceRev, promoted);

    context.mock.timers.tick(2 * DAY);
    put(t, 20, 1);
    assert.deepEqual([lineOf(t, 10).price_source, t.priceRev > promoted], ['normal', true]);
});

const lowered = (t, bp) => t.load({ ...t.catalog, discount_limit_bp: bp });

test('a lowered discount limit does not trap the cart: minus, removal and "Hapus diskon" get out and say what was dropped', () => {
    const over = () => {
        const t = shop();
        put(t, 10, 3);
        put(t, 20, 2);
        discount(t, 10, 'percent', '50');
        discount(t, 'tx', 'percent', '40');
        lowered(t, 1000);
        assert.equal(lineOf(t, 10).manual_discount.value, 5000); // a reload never changes the cart by itself
        return t;
    };
    const minus = over();
    minus.step(lineOf(minus, 20), -1);
    assert.deepEqual([cartOf(minus).map((l) => l.slice(0, 3)), minus.txDiscount], [[[10, 3, null], [20, 1, null]], null]);
    assert.deepEqual([minus.toast.kind, minus.toast.text], ['warning', 'dropped']);

    const removed = over();
    removed.step(lineOf(removed, 20), -2);
    assert.deepEqual([removed.lines.map((l) => l.unit.id), removed.toast.text], [[10], 'removed · dropped']);

    for (const [target, left] of [[10, [null, null]], ['tx', [null, null]]]) {
        const t = over();
        t.openDiscount(target, null);
        t.applyDiscount(true);
        assert.deepEqual([t.editing, t.discError, lineOf(t, 10).manual_discount, t.txDiscount], [null, '', ...left]);
        assert.deepEqual([t.toast.text, lineOf(t, 10).quantity, lineOf(t, 20).quantity], ['dropped', 3, 2]);
    }
});

test('a decrease that itself breaks the limit stays refused, also beside a discount above a lowered limit', () => {
    const t = shop({ discount_limit_bp: 1000 });
    put(t, 10, 3);
    discount(t, 10, 'nominal', '300');
    t.step(lineOf(t, 10), -1);
    assert.deepEqual([lineOf(t, 10).quantity, lineOf(t, 10).manual_discount.value, t.toast.text], [3, 300, 'max 10%']);

    const both = shop({ discount_limit_bp: 2000 });
    put(both, 10, 3);
    put(both, 20, 1);
    discount(both, 10, 'nominal', '300');
    discount(both, 20, 'percent', '20');
    lowered(both, 1000);
    both.step(lineOf(both, 10), -1);
    assert.deepEqual([cartOf(both).map((l) => l[1]), both.toast.text], [[3, 1], 'max 10%']);
    assert.equal(lineOf(both, 20).manual_discount.value, 2000); // nothing was dropped for a refused tap
});

test('"Urungkan" puts a removed line back where it was, before what was added since', () => {
    const t = shop();
    for (const unit of [10, 20, 30]) put(t, unit, 1);
    t.step(lineOf(t, 20), -1);
    const { undo } = t.toast;
    put(t, 31, 1);
    undo();
    assert.deepEqual(t.lines.map((l) => l.unit.id), [10, 20, 30, 31]);
    assert.equal(t.toast, null);
});

test('a discount set before "Urungkan" wins over the old one, and that is said', () => {
    const newer = (t) => { t.text.discount_newer = 'newer'; return t; };
    const tx = newer(shop());
    put(tx, 10, 2);
    discount(tx, 'tx', 'percent', '10');
    tx.emptyCart();
    const { undo } = tx.toast;
    put(tx, 20, 1);
    discount(tx, 'tx', 'percent', '5');
    undo();
    assert.deepEqual([tx.txDiscount.value, tx.toast?.text, tx.toast?.kind], [500, 'newer', 'warning']);

    const line = newer(shop());
    put(line, 10, 1);
    discount(line, 10, 'percent', '10');
    line.step(lineOf(line, 10), -1);
    const again = line.toast.undo;
    put(line, 10, 1);
    discount(line, 10, 'nominal', '50');
    again();
    assert.deepEqual([lineOf(line, 10).quantity, lineOf(line, 10).manual_discount.value, line.toast?.text], [2, 50, 'newer']);

    const equal = newer(shop());
    put(equal, 10, 1);
    discount(equal, 10, 'percent', '10');
    equal.step(lineOf(equal, 10), -1);
    const third = equal.toast.undo;
    put(equal, 10, 1);
    discount(equal, 10, 'percent', '10');
    third();
    assert.equal(equal.toast, null); // the same discount: nothing to say
});

test('the goods warning keeps the "Urungkan" of the message it joins, for that message\'s time', (context) => {
    context.mock.timers.enable({ apis: ['setTimeout'] });
    const t = reloading();
    put(t, 10, 1);
    put(t, 20, 1);
    put(t, 30, 1);
    t.step(lineOf(t, 30), -1);
    t.load(without(t, 1));
    assert.deepEqual([t.toast.text, t.toast.kind], ['gone: P1 (1 pcs). removed', 'warning']);
    t.load(without(t, 2)); // a second reload names both goods, and the message once
    assert.equal(t.toast.text, 'gone: P1 (1 pcs), P2 (1 pcs). removed');
    t.toast.undo();
    assert.deepEqual([t.lines.map((l) => l.unit.id), t.toast.text], [[30], 'gone: P1 (1 pcs), P2 (1 pcs).']);

    const late = reloading();
    put(late, 10, 1);
    put(late, 30, 1);
    late.step(lineOf(late, 30), -1);
    late.load(without(late, 1));
    context.mock.timers.tick(5000);
    assert.deepEqual([late.toast.text, late.toast.undo], ['gone: P1 (1 pcs).', null]);
});

test('undoing the removal of a product that is no longer sold says so, not that its stock is short', () => {
    const t = shop();
    put(t, 10, 2);
    t.emptyCart();
    const { undo } = t.toast;
    t.load(without(t, 1));
    undo();
    assert.deepEqual([t.lines, t.toast.text], [[], 'not sold P1 (2 pcs)']);
});

test('a retried sale that the held catalog already counts comes off the stock once', async (context) => {
    const t = reloading();
    put(t, 10, 4);
    const after = { ...t.catalog, products: t.catalog.products.map((p) => (p.id === 1 ? { ...p, stock_on_hand: 96 } : p)) };
    const fetched = [];
    let lost = true;
    context.mock.method(globalThis, 'fetch', async (url, options) => {
        fetched.push(options.method ?? 'GET');
        if (options.method !== 'POST') return { ok: true, json: async () => structuredClone(after) };
        if (lost) throw new TypeError('lost');
        return { ok: true, status: 201, json: async () => ({ number: 'TRX-1' }) };
    });
    await unsettle(t);
    assert.equal(await t.reload(true), 'held');
    lost = false;
    await t.finish();
    await new Promise((resolve) => setTimeout(resolve));
    assert.equal(t.catalog.products[0].stock_on_hand, 96);
    assert.deepEqual([t.view, t.done.number], ['done', 'TRX-1']);

    fetched.length = 0; // an ordinary sale fetches nothing extra
    t.newSale();
    put(t, 10, 1);
    t.paid = 100000;
    await t.finish();
    assert.deepEqual([fetched, t.catalog.products[0].stock_on_hand], [['POST'], 95]);
});

test('a 419 is asked once more with the token of the session the browser holds now', async (context) => {
    globalThis.document = { cookie: 'a=b; XSRF-TOKEN=new%3D%3D; c=d' };
    try {
        const sent = [];
        let accept = true;
        context.mock.method(globalThis, 'fetch', async (url, options) => {
            sent.push([options.headers['X-CSRF-TOKEN'], options.headers['X-XSRF-TOKEN'], options.body]);
            if (!options.headers['X-XSRF-TOKEN'] || !accept) return { ok: false, status: 419 };
            return { ok: true, status: 201, json: async () => ({ number: 'TRX-1' }) };
        });
        const t = reloading();
        t.urls = { csrf: 'old' };
        put(t, 10, 1);
        Object.assign(t, { method: 'tunai', paid: 100000 });
        await t.finish();
        assert.equal(t.done?.number, 'TRX-1');
        assert.deepEqual(sent.map((s) => s.slice(0, 2)), [['old', undefined], [undefined, 'new==']]);
        assert.equal(sent[0][2], sent[1][2]); // the same sale under the same key

        accept = false; // the session is really gone: asked twice, not for ever
        sent.length = 0;
        t.newSale();
        put(t, 10, 1);
        t.paid = 100000;
        await t.finish();
        assert.deepEqual([sent.length, t.syncState, t.view === 'done'], [2, 'signin', false]);
    } finally {
        delete globalThis.document;
    }
});

test('Back has a step for the cart view on phones only; from 640 px the cart is beside the products', () => {
    const t = shop();
    const depths = () => ['sell', 'cart', 'pay', 'done'].map((view) => { t.view = view; return t.depth; });
    assert.deepEqual(depths(), [0, 1, 2, 1]);
    t.wide = true;
    assert.deepEqual(depths(), [0, 0, 1, 1]);
    Object.assign(t, { view: 'pay', keypad: true });
    assert.equal(t.depth, 2);
    Object.assign(t, { view: 'cart', keypad: false, cameraOn: true }); // the camera is a step of its own, over any view
    assert.equal(t.depth, 1);
});

test('while paying the warning names one good in short and counts the rest; a message is still said with it', () => {
    const t = reloading();
    t.text.more = '+:count more';
    t.catalog.products[0].name = 'Minyak Goreng Kemasan Pouch 2 Liter';
    for (const unit of [10, 20, 30]) put(t, unit, 1);
    t.load(without(t, 1, 2));
    assert.equal(t.toastText, 'gone: Minyak Goreng Kemasan…, P2 (1 pcs).');
    t.view = 'pay';
    assert.equal(t.toastText, 'not sold Minyak Goreng Kemasan…, +1 more');
    t.say('hello');
    assert.equal(t.toastText, 'not sold Minyak Goreng Kemasan…, +1 more hello');
    assert.deepEqual(t.gone, ['Minyak Goreng Kemasan Pouch 2 Liter (1 pcs)', 'P2 (1 pcs)']); // the whole list keeps every name
    t.dismissToast();
    assert.equal(t.toastText, undefined);
});

// The final review of the till: stock that a late snapshot must not put back, and what may end or replace a message.
const settle = () => new Promise((resolve) => setTimeout(resolve));
/** fetch as the server: checkouts are recorded, and each snapshot waits until the test answers it. */
const serving = (context) => {
    const asked = [];
    context.mock.method(globalThis, 'fetch', (url, options) => (options.method === 'POST'
        ? Promise.resolve({ ok: true, status: 201, json: async () => ({ number: 'TRX-1' }) })
        : new Promise((resolve) => asked.push((snapshot) => resolve({ ok: true, status: 200, json: async () => structuredClone(snapshot) })))));
    return asked;
};
const left = (t, stock, ms = 0) => ({ ...t.catalog, generated_at: new Date(Date.now() + ms).toISOString(), products: t.catalog.products.map((p) => (p.id === 1 ? { ...p, stock_on_hand: stock } : p)) });
const cash = async (t, unit, n) => {
    put(t, unit, n);
    Object.assign(t, { method: 'tunai', paid: 100000 });
    await t.finish();
    assert.equal(t.view, 'done');
    t.newSale();
};

test('a snapshot asked for before a finished sale does not put its goods back on the shelf', async (context) => {
    const t = reloading();
    const asked = serving(context);
    const old = left(t, 100);
    const reloaded = t.reload(true);
    await cash(t, 10, 60);
    assert.equal(t.catalog.products[0].stock_on_hand, 40);
    asked[0](old);
    await settle();
    assert.deepEqual([t.catalog.products[0].stock_on_hand, asked.length], [40, 2]); // asked again
    asked[1](left(t, 39));
    assert.equal(await reloaded, 'ok');
    assert.equal(t.catalog.products[0].stock_on_hand, 39);
    await settle();
    assert.equal(asked.length, 2);
});

test('a snapshot overtaken by a sale every time is given up, not asked for without end', async (context) => {
    const t = reloading();
    const asked = serving(context);
    const old = left(t, 100);
    const reloaded = t.reload(true);
    for (let i = 0; i < 3; i++) {
        await cash(t, 10, 1);
        asked[i](old);
        await settle();
    }
    assert.equal(await reloaded, 'failed');
    assert.deepEqual([asked.length, t.catalog.products[0].stock_on_hand], [3, 97]);
});

test('of two snapshots the later one stays, whichever answer comes last', async (context) => {
    const t = reloading();
    const asked = serving(context);
    const [first, second] = [t.reload(true), t.reload(true)];
    asked[1](left(t, 40, 2000));
    await second;
    asked[0](left(t, 100, 1000));
    await first;
    assert.deepEqual([t.catalog.products[0].stock_on_hand, asked.length], [40, 2]);

    // The shop's server clock was set back: with nothing loaded since it was asked, the answer is the newest there is.
    const later = t.reload(true);
    asked[2](left(t, 30, -DAY));
    await later;
    assert.equal(t.catalog.products[0].stock_on_hand, 30);
});

test('of two snapshots held back during a sale the later one is kept', async (context) => {
    const t = reloading();
    const asked = serving(context);
    put(t, 20, 1);
    const [first, second] = [t.reload(true), t.reload(true)];
    let answer;
    const post = new Promise((resolve) => (answer = resolve));
    const { fetch } = globalThis;
    globalThis.fetch = (url, options) => (options.method === 'POST' ? post : fetch(url, options));
    Object.assign(t, { method: 'tunai', paid: 100000 });
    const finished = t.finish();
    await settle();
    asked[1](left(t, 40, 2000));
    assert.equal(await second, 'held');
    asked[0](left(t, 100, 1000));
    await first;
    answer({ ok: true, status: 201, json: async () => ({ number: 'TRX-1' }) });
    await finished;
    globalThis.fetch = fetch;
    assert.equal(t.catalog.products[0].stock_on_hand, 40);
});

test('goods that left the cart are said together with the server\'s refusal', async (context) => {
    const t = reloading();
    put(t, 10, 1);
    put(t, 20, 1);
    context.mock.method(globalThis, 'fetch', async (url, options) => (options.method === 'POST'
        ? { ok: false, status: 422, json: async () => ({ reason: 'unit', message: 'refused' }) }
        : { ok: true, status: 200, json: async () => without(t, 1) }));
    Object.assign(t, { method: 'tunai', paid: 100000 });
    await t.finish();
    assert.deepEqual([t.toast.text, t.toast.kind], ['gone: P1 (1 pcs). refused', 'danger']);
});

test('a sale refused because another user signed in: the cart stays, and the next try is a new sale of that user', async (context) => {
    const t = shop({ user: { id: 1, name: 'Rina', role: 'kasir' } });
    t.urls = { checkout: '/pos/checkout', snapshot: '/api/pos/snapshot' };
    put(t, 10, 2);
    const sent = [];
    context.mock.method(globalThis, 'fetch', async (url, options) => {
        if (options.method !== 'POST') return { ok: true, status: 200, json: async () => ({ ...t.catalog, user: { id: 2, name: 'Siti', role: 'kasir' } }) };
        sent.push(JSON.parse(options.body));
        return { ok: false, status: 422, json: async () => ({ reason: 'cashier', message: 'now Siti' }) };
    });
    Object.assign(t, { method: 'tunai', paid: 100000 });
    await t.finish();
    assert.deepEqual([t.unitQty(10), t.unsettled, t.toast.text, t.catalog.user.name], [2, false, 'now Siti', 'Siti']);
    await t.finish();
    assert.deepEqual(sent.map((b) => b.cashier_id), [1, 2]);
    assert.notEqual(sent[0].checkout_key, sent[1].checkout_key);
});

test('a quiet reload that is answered again ends "Masuk lagi" too, and a page that is no snapshot does not', async (context) => {
    let resumed = 0;
    const t = till({ loop: { resume: () => resumed++ } });
    t.text = {};
    t.load({ ...shop().catalog });
    t.syncState = 'signin';
    context.mock.method(globalThis, 'fetch', async () => ({ ok: true, status: 200, json: async () => JSON.parse('<html>') }));
    assert.equal(await t.reload(true), 'failed');
    assert.deepEqual([t.syncState, resumed], ['signin', 0]);
    globalThis.fetch.mock.mockImplementation(async () => ({ ok: true, status: 200, json: async () => ({ ...t.catalog }) }));
    assert.equal(await t.reload(true), 'ok');
    assert.deepEqual([t.syncState, resumed], ['idle', 1]);
});

test('OFF-5: offline a line above the known stock is refused, not queued; a sale already under way is still retried', async (context) => {
    context.mock.method(globalThis, 'fetch', async () => { throw new TypeError('lost'); });
    const queued = [];
    const outbox = { add: async (sale) => void queued.push(sale), counts: async () => ({ unsent: queued.length, rejected: 0 }), unsent: async () => queued, rejected: async () => [], unsentQtyByProduct: async () => new Map() };
    const t = till({ outbox });
    t.text = { ...reloading().text };
    t.load({ ...shop().catalog });
    put(t, 10, 5);
    put(t, 20, 1);
    stock(t, { 1: 4 });
    t.online = false;
    Object.assign(t, { method: 'tunai', paid: 100000, view: 'pay' });
    await t.finish();
    assert.deepEqual([queued.length, t.view, t.toast.text, t.toast.kind], [0, 'pay', 'stock P1', 'danger']);
    t.step(lineOf(t, 10), -1);
    await t.finish();
    assert.deepEqual([queued.length, t.view], [1, 'done']);

    const open = reloading(); // sent once without an answer: the server may have it, so offline changes nothing
    put(open, 10, 5);
    await unsettle(open);
    open.catalog.products[0].stock_on_hand = 4;
    open.online = false;
    await open.finish();
    assert.deepEqual([open.unsettled, open.toast.text], [true, 'recorded']);
});

test('a product tap in the first 500 ms after "Transaksi baru" is the second of a double tap; a scan is taken', () => {
    let now = 1000;
    const t = till({ tick: () => now });
    t.text = { scan_added: '' };
    t.load({ ...shop().catalog });
    t.catalog.products[0].units[0].barcode = 'P1';
    t.view = 'done';
    t.nextSale();
    now += 499;
    t.addUnit(10);
    assert.equal(t.lines.length, 0);
    t.scan('P1');
    assert.equal(t.unitQty(10), 1);
    now += 1;
    t.addUnit(10);
    assert.equal(t.unitQty(10), 2);
});

test('PROMO-7: the discount limit follows who the till\'s data now belongs to', () => {
    const as = (t, role) => t.load({ ...t.catalog, user: { role } });
    const half = (t) => {
        t.openDiscount(10, null);
        Object.assign(t, { discType: 'percent', discText: '50' });
        t.applyDiscount();
        return t.discError;
    };
    const owner = shop({ discount_limit_bp: 1000, user: { role: 'owner' } });
    put(owner, 10, 2);
    assert.equal(half(owner), '');
    as(owner, 'kasir');
    assert.equal(half(owner), 'max 10%');

    const kasir = shop({ discount_limit_bp: 1000 });
    put(kasir, 10, 2);
    assert.equal(half(kasir), 'max 10%');
    as(kasir, 'owner');
    assert.equal(half(kasir), '');
});
