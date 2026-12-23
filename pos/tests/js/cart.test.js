import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createCart, cashSuggestions, parseDiscount, percentText, unitChoices } from '../../resources/js/till/cart.js';
import { filterProducts } from '../../resources/js/till/search.js';
import { changeClass, till as createTill } from '../../resources/js/till/app.js';

// The catalog shape PosController embeds (App\Support\TillCatalog).
const indomie = () => ({
    id: 1, name: 'Indomie Goreng', category_id: 1, stock_on_hand: 30, low_stock_threshold: 5, promo_ids: [],
    units: [
        { id: 11, name: 'pcs', factor: 1, sell_price: 3500, barcode: '8991' },
        { id: 12, name: 'dus', factor: 24, sell_price: 80000, barcode: null },
    ],
});
const teh = () => ({
    id: 2, name: 'Teh Pucuk', category_id: 2, stock_on_hand: 10, low_stock_threshold: 2, promo_ids: [7],
    units: [{ id: 21, name: 'pcs', factor: 1, sell_price: 5000, barcode: null }],
});
const gajian = { id: 7, name: 'Promo Gajian', type: 'percent', value: 1000, starts_at: '2026-12-13T08:00:00+07:00', ends_at: '2026-12-14T00:00:00+07:00', product_ids: [2] };

const at = (iso) => () => new Date(iso);
const cart = (options = {}) => createCart({ promos: [gajian], taxBp: 0, discountLimitBp: 10000, owner: false, now: at('2026-12-13T10:00:00+07:00'), ...options });

test('tapping a product adds its base unit; again adds one more', () => {
    const c = cart();
    assert.equal(c.add(indomie()), null);
    assert.equal(c.add(indomie()), null);
    assert.deepEqual(c.lines().map((l) => [l.unit.id, l.quantity]), [[11, 2]]);
});

test('a product with more units offers them as buttons; each unit is its own line', () => {
    assert.deepEqual(unitChoices(indomie()).map((u) => u.name), ['pcs', 'dus']);
    assert.deepEqual(unitChoices(teh()), []);

    const c = cart();
    const p = indomie();
    c.add(p, p.units[1]);
    c.add(p);
    assert.deepEqual(c.lines().map((l) => [l.unit.id, l.quantity, l.base_quantity]), [[12, 1, 24], [11, 1, 1]]);
});

test('quantities are whole numbers; 0 removes the line', () => {
    const c = cart();
    c.add(indomie());
    assert.equal(c.setQty(11, 1.5), 'quantity');
    assert.equal(c.setQty(11, -1), 'quantity');
    assert.equal(c.setQty(11, 3), null);
    assert.equal(c.lines()[0].quantity, 3);
    assert.equal(c.setQty(11, 0), null);
    assert.deepEqual(c.lines(), []);
});

test('the base quantity of a product across its units never passes its stock', () => {
    const c = cart();
    const p = indomie(); // 30 pcs
    assert.equal(c.add(p, p.units[1]), null); // 24
    for (let i = 0; i < 6; i++) assert.equal(c.add(p), null); // 30
    assert.equal(c.add(p), 'stock');
    assert.equal(c.add(p, p.units[1]), 'stock');
    assert.equal(c.setQty(11, 7), 'stock');
    assert.deepEqual(c.lines().map((l) => l.quantity), [1, 6]); // a refused change leaves the cart as it was

    const empty = { ...teh(), stock_on_hand: 0 };
    assert.equal(c.add(empty), 'stock');
});

test('a promo in force prices the line and locks its discount; a transaction discount still applies', () => {
    const c = cart();
    c.add(teh());
    c.add(teh());
    const line = c.lines()[0];
    assert.equal(line.promo.id, 7);
    assert.equal(line.item_discount, 1000); // 10% of Rp10.000
    assert.equal(c.setItemDiscount(21, { type: 'percent', value: 500 }), 'promo');
    assert.equal(c.lines()[0].manual_discount, null);

    assert.equal(c.setTxDiscount({ type: 'nominal', value: 900 }), null);
    assert.equal(c.totals().grand_total, 8100);
});

test('the promo is the one in force at the moment of sale, not at page load', () => {
    let now = new Date('2026-12-13T07:00:00+07:00');
    const c = cart({ now: () => now });
    c.add(teh());
    assert.equal(c.lines()[0].promo, null);
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 500 }), null);
    assert.equal(c.totals().grand_total, 4500);

    now = new Date('2026-12-13T08:00:00+07:00'); // starts_at <= now: in force; the manual discount gives way
    assert.equal(c.totals().grand_total, 4500);
    assert.equal(c.lines()[0].promo.id, 7);
    assert.deepEqual(c.toCheckoutRequest('k').lines, [{ product_unit_id: 21, quantity: 1, unit_price: 5000, promo_id: 7, manual_discount: null }]);

    now = new Date('2026-12-14T00:00:00+07:00'); // now < ends_at fails: ended
    assert.equal(c.lines()[0].promo, null);
    assert.equal(c.totals().grand_total, 4500);
});

test('a Kasir cannot give a manual discount above the limit; nominal is measured against what it applies to', () => {
    const c = cart({ discountLimitBp: 1000 });
    const p = indomie();
    c.add(p, p.units[1]); // Rp80.000
    c.add(p); // Rp3.500
    assert.equal(c.setItemDiscount(12, { type: 'percent', value: 1001 }), 'discount_limit');
    assert.equal(c.setItemDiscount(12, { type: 'percent', value: 1000 }), null);
    assert.equal(c.setItemDiscount(11, { type: 'nominal', value: 351 }), 'discount_limit');
    assert.equal(c.setItemDiscount(11, { type: 'nominal', value: 350 }), null);

    // After item discounts: 72.000 + 3.150 = 75.150, so 10% is Rp7.515.
    assert.equal(c.setTxDiscount({ type: 'nominal', value: 7516 }), 'discount_limit');
    assert.equal(c.setTxDiscount({ type: 'nominal', value: 7515 }), null);
    assert.equal(c.setTxDiscount({ type: 'percent', value: 1001 }), 'discount_limit');
});

// TIER-1..TIER-4: a unit with grosir prices from 6 and 12 pcs.
const grosir = (p) => ({ ...p, units: [{ ...p.units[0], tiers: [{ min_qty: 6, unit_price: 3200 }, { min_qty: 12, unit_price: 3000 }] }] });

test('a grosir line is priced at the highest tier its quantity reaches and sent with that unit price', () => {
    const c = cart();
    const p = grosir(indomie());
    c.add(p);
    c.setQty(11, 5);
    assert.deepEqual([c.lines()[0].unit_price, c.lines()[0].price_source, c.lines()[0].line_value], [3500, 'normal', 17500]);
    c.setQty(11, 12);
    assert.deepEqual([c.lines()[0].unit_price, c.lines()[0].price_source, c.lines()[0].line_value], [3000, 'tier', 36000]);
    const { request } = c.checkout('k', { method: 'tunai', paid: 36000 });
    assert.deepEqual([request.lines[0].unit_price, request.client_total], [3000, 36000]);
});

test('a grosir tier that beats the promo shows no promo and takes a manual discount within the limit on the tier price', () => {
    const c = cart({ discountLimitBp: 1000 });
    const p = { ...teh(), units: [{ ...teh().units[0], tiers: [{ min_qty: 6, unit_price: 4000 }] }] };
    c.add(p);
    c.setQty(21, 5); // promo 10%: 22500
    assert.equal(c.lines()[0].price_source, 'promo');
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 100 }), 'promo');
    c.setQty(21, 6); // tier 24000 beats promo 27000
    assert.deepEqual([c.lines()[0].price_source, c.lines()[0].promo], ['tier', null]);
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 2401 }), 'discount_limit'); // 10% of 24000
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 2400 }), null);
    const { request } = c.checkout('k', { method: 'tunai', paid: 21600 });
    assert.deepEqual([request.lines[0].unit_price, request.lines[0].promo_id, request.lines[0].manual_discount.value, request.client_total], [4000, 7, 2400, 21600]);
});

test('a manual discount is dropped when the promo takes the grosir line over, so it cannot block a later quantity', () => {
    const c = cart({ discountLimitBp: 1000 });
    const p = { ...teh(), units: [{ ...teh().units[0], tiers: [{ min_qty: 6, unit_price: 4000 }] }] };
    c.add(p);
    assert.equal(c.setQty(21, 10), null); // tier 40000
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 4000 }), null);
    assert.equal(c.setQty(21, 5), null); // promo 22500 wins; the discount goes (PROMO-5)
    assert.equal(c.lines()[0].price_source, 'promo');
    assert.equal(c.setQty(21, 6), null); // tier again: 4000 would be over 10% of 24000
    assert.deepEqual([c.lines()[0].price_source, c.lines()[0].manual_discount], ['tier', null]);
});

test('the Owner is exempt from the discount limit', () => {
    const c = cart({ discountLimitBp: 0, owner: true });
    c.add(indomie());
    assert.equal(c.setItemDiscount(11, { type: 'percent', value: 5000 }), null);
    assert.equal(c.setTxDiscount({ type: 'percent', value: 10000 }), null);
    assert.equal(c.totals().grand_total, 0);
});

test('a discount bigger than what it applies to is refused, and clearing works', () => {
    const c = cart();
    c.add(indomie());
    assert.equal(c.setItemDiscount(11, { type: 'nominal', value: 3501 }), 'invalid_discount');
    assert.equal(c.setItemDiscount(11, { type: 'nominal', value: 3000 }), null);
    assert.equal(c.setItemDiscount(11, null), null);
    assert.equal(c.lines()[0].manual_discount, null);
    assert.equal(c.setTxDiscount({ type: 'nominal', value: 3501 }), 'invalid_discount');
    assert.equal(c.setTxDiscount(null), null);
});

test('totals add tax after discounts and count the items', () => {
    const c = cart({ taxBp: 1100 });
    c.add(indomie());
    c.add(indomie());
    const t = c.totals();
    assert.equal(t.net_total, 7000);
    assert.equal(t.tax_amount, 770);
    assert.equal(t.grand_total, 7770);
    assert.equal(t.count, 2);
});

test('toCheckoutRequest is exactly the server request shape', () => {
    const c = cart();
    const p = indomie();
    c.add(p);
    c.add(p, p.units[1]);
    c.setItemDiscount(12, { type: 'nominal', value: 5000 });
    c.add(teh());
    c.setTxDiscount({ type: 'percent', value: 500 });

    assert.deepEqual(c.toCheckoutRequest('0f8e3c1a-1111-4222-8333-444455556666', { method: 'tunai', paid: 100000 }), {
        checkout_key: '0f8e3c1a-1111-4222-8333-444455556666',
        lines: [
            { product_unit_id: 11, quantity: 1, unit_price: 3500, promo_id: null, manual_discount: null },
            { product_unit_id: 12, quantity: 1, unit_price: 80000, promo_id: null, manual_discount: { type: 'nominal', value: 5000 } },
            { product_unit_id: 21, quantity: 1, unit_price: 5000, promo_id: 7, manual_discount: null },
        ],
        transaction_discount: { type: 'percent', value: 500 },
        payment: { method: 'tunai', paid: 100000 },
        client_total: c.totals().grand_total,
    });
    // 3.500 + 75.000 + 4.500 = 83.000, less 5% = 78.850
    assert.equal(c.totals().grand_total, 78850);
});

test('clear empties the cart and its transaction discount', () => {
    const c = cart();
    c.add(indomie());
    c.setTxDiscount({ type: 'percent', value: 500 });
    c.clear();
    assert.deepEqual(c.lines(), []);
    assert.equal(c.txDiscount(), null);
});

test('cash suggestions: exact, then the next Rp5.000, Rp50.000, Rp100.000, Rp10.000; at most 4, ascending', () => {
    assert.deepEqual(cashSuggestions(31500), [31500, 35000, 50000, 100000]);
    assert.deepEqual(cashSuggestions(120000), [120000, 125000, 150000, 200000]);
    assert.deepEqual(cashSuggestions(41000), [41000, 45000, 50000, 100000]);
    assert.deepEqual(cashSuggestions(95000), [95000, 100000]); // the next Rp50.000, Rp100.000 and Rp10.000 are all 100.000
});

test('search filters by category and by every word of the name, or by a unit barcode', () => {
    const products = [indomie(), teh()];
    assert.deepEqual(filterProducts(products, { query: '', categoryId: null }).map((p) => p.id), [1, 2]);
    assert.deepEqual(filterProducts(products, { query: '', categoryId: 2 }).map((p) => p.id), [2]);
    assert.deepEqual(filterProducts(products, { query: 'goreng INDO', categoryId: null }).map((p) => p.id), [1]);
    assert.deepEqual(filterProducts(products, { query: 'goreng', categoryId: 2 }), []);
    assert.deepEqual(filterProducts(products, { query: '8991', categoryId: null }).map((p) => p.id), [1]);
});

test('discount text: percent to basis points, nominal with or without dots; anything else is refused', () => {
    assert.deepEqual(parseDiscount('percent', '10'), { type: 'percent', value: 1000 });
    assert.deepEqual(parseDiscount('percent', '12,5'), { type: 'percent', value: 1250 });
    assert.deepEqual(parseDiscount('nominal', '5.000'), { type: 'nominal', value: 5000 });
    assert.equal(parseDiscount('percent', '1,234'), null);
    assert.equal(parseDiscount('nominal', '-5'), null);
    assert.equal(parseDiscount('nominal', ''), null);
    assert.equal(percentText(1000), '10%');
    assert.equal(percentText(1250), '12,5%');
    assert.equal(percentText(1205), '12,05%');
});

test('rebase points the lines at a reloaded catalog and drops units no longer sold', () => {
    const c = cart();
    const p = indomie();
    c.add(p);
    c.add(p, p.units[1]);
    const fresh = indomie();
    fresh.units[0].sell_price = 4000;
    fresh.units.pop();
    c.rebase([fresh], { promos: [] });
    assert.deepEqual(c.lines().map((l) => [l.unit.id, l.unit.sell_price]), [[11, 4000]]);
});

test('a discount stranded by a re-sync is flagged, not thrown, and the cart cannot be sent', () => {
    const c = cart();
    c.add(indomie());
    c.setItemDiscount(11, { type: 'nominal', value: 3000 });
    const fresh = indomie();
    fresh.units[0].sell_price = 2000; // the price dropped below the nominal discount
    c.rebase([fresh], { promos: [] });

    assert.equal(c.lines()[0].discount_invalid, true);
    assert.deepEqual([c.totals().invalid, c.totals().grand_total], [true, 2000]);
    assert.throws(() => c.toCheckoutRequest('k', { method: 'tunai', paid: 2000 }), { message: 'invalid_discount' });
    assert.equal(c.add(teh()), null); // other changes still go through
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 5001 }), 'invalid_discount'); // but none adds a stranded discount
    assert.equal(c.setItemDiscount(11, null), null);
    assert.equal(c.totals().invalid, false);
});

test('a transaction discount stranded when a promo starts is flagged on the transaction', () => {
    let now = new Date('2026-12-13T07:00:00+07:00');
    const c = cart({ now: () => now });
    c.add(teh());
    assert.equal(c.setTxDiscount({ type: 'nominal', value: 4800 }), null);
    now = new Date('2026-12-13T09:00:00+07:00'); // 10% promo: Rp4.500 left, under the Rp4.800 discount
    assert.deepEqual([c.totals().invalid, c.totals().tx_invalid, c.totals().grand_total], [true, true, 4500]);
});

test('stranded discounts never lock the cart: clearing, removing and stepping are allowed, adding one is not', () => {
    const c = cart({ discountLimitBp: 5000 }); // a Kasir with a 50% limit
    const a = indomie();
    const b = teh();
    b.promo_ids = [];
    c.add(a);
    c.add(b);
    assert.equal(c.setItemDiscount(11, { type: 'nominal', value: 1500 }), null);
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 2000 }), null);
    const fresh = [indomie(), teh()];
    fresh[0].units[0].sell_price = 1000; // both prices drop below their nominal discounts
    fresh[1].units[0].sell_price = 1000;
    fresh[1].promo_ids = [];
    c.rebase(fresh, { promos: [] });
    assert.deepEqual(c.lines().map((l) => l.discount_invalid), [true, true]);

    assert.equal(c.setQty(11, 1), null); // a change with stranded discounts passes the limit check (they are not counted)
    assert.equal(c.setItemDiscount(11, null), null); // clearing A while B is stranded
    assert.equal(c.setItemDiscount(21, { type: 'nominal', value: 2001 }), null); // B stays stranded: not a new one
    assert.equal(c.add(fresh[0]), null);
    assert.equal(c.setItemDiscount(11, { type: 'nominal', value: 2001 }), 'invalid_discount'); // a new stranded one
    assert.equal(c.setQty(21, 0), null); // removing the stranded line
    assert.equal(c.totals().invalid, false);
});

// The Alpine component without the DOM: messages come back as their keys, the toast is just recorded.
function till(catalogOverrides = {}, deps = {}) {
    const t = createTill(deps);
    t.text = new Proxy({}, { get: (_, key) => String(key) });
    t.urls = { checkout: '/pos/checkout', till: '/pos', csrf: 'token' };
    t.online = true;
    t.say = (text, kind) => (t.toast = { text, kind });
    t.load({
        categories: [], products: [indomie(), teh()], promos: [], tax: { enabled: false, rate_bp: 0 }, discount_limit_bp: 10000,
        user: { id: 1, name: 'Rina', role: 'kasir' }, shop: { business_name: 'Toko', address: '', time_zone: 'Asia/Jakarta' },
        generated_at: new Date().toISOString(), ...catalogOverrides,
    });
    return t;
}

// fetch answers in the order given; each answer is a status and body, an Error (network failure) or a promise.
function serve(...answers) {
    const sent = [];
    globalThis.fetch = async (url, init) => {
        sent.push(JSON.parse(init.body));
        const answer = await answers.shift();
        if (answer instanceof Error) throw answer;
        return { ok: answer.status >= 200 && answer.status < 300, status: answer.status, type: answer.type, json: async () => answer.body };
    };
    return sent;
}

const created = { status: 201, body: { sale_id: 9, number: 'TRX-000009', receipt_url: '/sales/9/receipt' } };

test('while a checkout is in flight every cart edit is refused, and the done view comes from what was sent', async () => {
    let answer;
    const sent = serve(new Promise((resolve) => (answer = resolve)));
    const t = till();
    t.addUnit(11);
    t.addUnit(11);
    t.pay();
    t.paid = 10000;
    const finishing = t.finish();
    assert.equal(t.busy, true);

    assert.equal(t.addUnit(21), 'locked'); // a tile tap or a scan
    t.step(t.lines[0], 1);
    t.openDiscount(11, null);
    assert.equal(t.editing, null);
    t.back();
    t.press('5');
    assert.deepEqual([t.view, t.paid, t.lines.map((l) => l.quantity)], ['pay', 10000, [2]]);

    answer(created);
    await finishing;
    assert.equal(sent.length, 1);
    assert.equal(t.view, 'done');
    assert.equal(t.done.change, 10000 - sent[0].client_total);
    assert.equal(t.done.receipt.grand_total, sent[0].client_total);
    assert.deepEqual(t.done.receipt.items.map((i) => [i.product_name, i.quantity]), [['Indomie Goreng', 2]]);
    assert.equal(t.catalog.products[0].stock_on_hand, 28);
    assert.deepEqual(t.lines, []);
    assert.equal(t.addUnit(21), null); // unlocked again
});

test('a 422 is a definite refusal: the cart unlocks and the key is released', async () => {
    const sent = serve({ status: 422, body: { reason: 'stock', message: 'Stok habis', cart: null } }, created);
    const t = till();
    t.reload = async () => {};
    t.addUnit(11);
    t.pay();
    t.paid = 5000;

    await t.finish();
    assert.deepEqual([t.busy, t.saleKey, t.toast.text], [false, null, 'Stok habis']);
    assert.equal(t.addUnit(11), null);
    t.pay();
    t.paid = 10000;
    await t.finish();
    assert.notEqual(sent[1].checkout_key, sent[0].checkout_key);
});

test('a refusal other than payment reloads the catalog', async () => {
    for (const [reason, reloads] of [['discount_limit', 1], ['stock', 1], ['inactive', 1], ['payment', 0]]) {
        serve({ status: 422, body: { reason, message: 'x', cart: null } });
        const t = till();
        let reloaded = 0;
        t.reload = async () => reloaded++;
        t.addUnit(11);
        t.pay();
        t.paid = 5000;
        await t.finish();
        assert.equal(reloaded, reloads, reason);
    }
});

test('a stranded discount blocks Selesai with its reason, and nothing is sent or left busy', async () => {
    const sent = serve(created);
    const t = till();
    t.addUnit(11);
    t.openDiscount(11, null);
    t.discType = 'nominal';
    t.discText = '3000';
    t.applyDiscount();
    const fresh = indomie();
    fresh.units[0].sell_price = 2000;
    t.load({ ...t.catalog, products: [fresh, teh()] });
    t.pay();
    t.paid = 5000;

    assert.equal(t.blocked, 'fix_discount');
    await t.finish();
    assert.deepEqual([sent.length, t.busy, t.toast.text], [0, false, 'fix_discount']);
});

test('the change figure steps down from money-xl so it fits beside its label at 360 px', () => {
    assert.equal(changeClass(999999), 'text-money-xl');
    assert.equal(changeClass(1000000), 'text-money-lg');
    assert.equal(changeClass(99999999), 'text-money-lg');
});

// A fake outbox holding queued sales: just what the till reads.
const fakeOutbox = (queued = []) => ({
    add: async (sale) => void queued.push({ ...sale, status: 'unsent' }),
    counts: async () => ({ unsent: queued.length, rejected: 0 }),
    unsent: async () => queued,
    rejected: async () => [],
    unsentQtyByProduct: async () => {
        const qty = new Map();
        for (const r of queued) for (const p of r.products) qty.set(p.product_id, (qty.get(p.product_id) ?? 0) + p.base_quantity);
        return qty;
    },
});

test('an unsent sale holds its stock back from the next sale and is not taken off stock twice', async () => {
    serve(new Error('offline'));
    const t = till({}, { outbox: fakeOutbox() });
    t.online = false;
    for (let i = 0; i < 25; i++) t.addUnit(11);
    assert.equal(t.lines[0].quantity, 25);
    t.pay();
    t.paid = 100000;
    await t.finish();
    assert.equal(t.done.offline, true);
    assert.equal(t.catalog.products[0].stock_on_hand, 30); // queued: not taken off the snapshot figure
    assert.equal(t.addUnit(11), null);
    for (let i = 0; i < 4; i++) assert.equal(t.addUnit(11), null);
    assert.equal(t.addUnit(11), 'stock'); // 30 - 25 unsent = 5 left
    t.takeOffStock([{ product_id: 1, base_quantity: 25 }]); // the sync loop sent it
    assert.equal(t.catalog.products[0].stock_on_hand, 5);
});

test('the sale body carries the snapshot user as cashier', () => {
    const t = till();
    t.addUnit(11);
    t.pay();
    t.paid = 10000;
    assert.equal(t.prepare().body.cashier_id, 1);
});

test('offline, links that need the server are refused with the message; online they go through', () => {
    const t = till();
    let prevented = 0;
    const event = { preventDefault: () => prevented++ };
    t.online = false;
    t.needsConnection(event, 'owner');
    t.needsConnection(event, 'closing');
    assert.deepEqual([prevented, t.toast.text], [2, 'needs_connection']);
    t.needsConnection(event, 'sell');
    t.online = true;
    t.needsConnection(event, 'owner');
    assert.equal(prevented, 2);
});

// How a payment can end (PAY-3, SELL-4; REDESIGN.md section 7.1, KasirQris).
const refusal = { status: 422, body: { reason: 'payment', message: 'x', cart: null } };
const brokenOutbox = () => ({ ...fakeOutbox(), add: async () => { throw new Error('full'); } });
const paying = (method, deps, catalog) => {
    const t = till(catalog, deps);
    t.addUnit(11);
    t.addUnit(11);
    t.pay();
    if (method === 'qris') t.showQris();
    else t.paid = 10000;
    return t;
};
const indomieAt = (t, sellPrice, extra = {}) => {
    const p = indomie();
    p.units[0].sell_price = sellPrice;
    return { ...t.catalog, products: [p, teh()], ...extra };
};

test('QRIS: Uang sudah masuk is not blocked, sends confirmed and the reference, and completes', async () => {
    const sent = serve(created);
    const t = paying('qris');
    t.reference = ' 4821 ';
    assert.equal(t.blocked, null);
    await t.finishQris();
    assert.deepEqual(sent.map((b) => b.payment), [{ method: 'qris', confirmed: true, reference: '4821' }]);
    assert.deepEqual([t.view, t.confirmed, t.busy], ['done', false, false]);
});

test('QRIS: finish() without the confirming tap sends nothing', async () => {
    const sent = serve(created);
    const t = paying('qris');
    await t.finish();
    assert.deepEqual([sent.length, t.view, t.toast.text], [0, 'pay', 'qris_unconfirmed']);
});

test('QRIS: every ending without a sale takes the confirmation back', async () => {
    const endings = {
        refused: () => (serve(refusal), paying('qris')),
        'not sent': () => (serve(new Error('lost')), paying('qris', { outbox: brokenOutbox() })),
        'no device store': () => (serve(new Error('lost')), paying('qris')),
        'invalid discount': () => {
            serve();
            const t = paying('qris');
            assert.equal(t.openDiscount(11, null), undefined);
            Object.assign(t, { discType: 'nominal', discText: '6000' });
            t.applyDiscount();
            t.load(indomieAt(t, 1000));
            assert.equal(t.blocked, 'fix_discount');
            return t;
        },
        'pricing throws': () => {
            serve();
            const t = paying('qris');
            t.prepare = () => { throw new Error('invalid_discount'); };
            return t;
        },
        exception: () => {
            serve();
            const t = paying('qris');
            t.send = async () => { throw new Error('x'); };
            return t;
        },
    };
    for (const [name, start] of Object.entries(endings)) {
        const t = start();
        await t.finishQris();
        assert.deepEqual([t.confirmed, t.busy, t.view, t.done], [false, false, 'pay', null], name);
        assert.ok(t.toast.text, name);
    }
});

test('QRIS: a double tap makes one sale', async () => {
    let answer;
    const sent = serve(new Promise((resolve) => (answer = resolve)), created);
    const t = paying('qris');
    const first = t.finishQris();
    await t.finishQris();
    assert.equal(t.busy, true);
    answer(created);
    await first;
    assert.deepEqual([sent.length, t.view, t.confirmed], [1, 'done', false]);
});

test('QRIS: a sale that goes to the outbox is completed, even when the counts cannot be read', async () => {
    serve(new Error('lost'));
    const queued = [];
    const t = paying('qris', { outbox: { ...fakeOutbox(queued), counts: async () => { throw new Error('x'); } } });
    await t.finishQris();
    assert.deepEqual([queued.length, t.view, t.done.offline, t.confirmed, t.lines.length], [1, 'done', true, false, 0]);
});

test('SELL-4: a reload while the sale is sent, the answer lost, the outbox full: the retry sends the same sale', async () => {
    let lose;
    const sent = serve(new Promise((resolve) => (lose = resolve)), created);
    const t = paying('tunai', { outbox: brokenOutbox() });
    const total = t.totals.grand_total;
    const first = t.finish();
    t.load(indomieAt(t, 9000)); // the 5-minute reload, with a new price
    lose(new Error('lost'));
    await first;
    assert.deepEqual([t.view, t.unsettled, t.totals.grand_total, t.lines[0].line_value], ['pay', true, total, total]);

    t.load(indomieAt(t, 9500)); // and the one after it
    t.back();
    t.pay();
    assert.deepEqual([t.view, t.method, t.paid, t.totals.grand_total], ['pay', 'tunai', 10000, total]);
    await t.finish();
    assert.deepEqual(sent[1], sent[0]);
    assert.deepEqual([t.view, t.done.receipt.grand_total, t.done.change, t.unsettled], ['done', total, 10000 - total, false]);
    assert.deepEqual([t.catalog.products[0].units[0].sell_price, t.catalog.products[0].stock_on_hand], [9500, 28]); // the held catalog, minus this sale
});

test('SELL-4: a promo that starts before the retry changes neither what is shown nor what is sent', async () => {
    const soon = Date.now() + 40;
    const promo = { id: 7, name: 'P', type: 'percent', value: 5000, starts_at: new Date(soon).toISOString(), ends_at: new Date(soon + 1e6).toISOString(), product_ids: [1] };
    const sent = serve(new Error('lost'), created);
    const t = paying('tunai', { outbox: brokenOutbox() }, { products: [{ ...indomie(), promo_ids: [7] }, teh()], promos: [promo] });
    const total = t.totals.grand_total;
    await t.finish();
    await new Promise((resolve) => setTimeout(resolve, 60));
    t.rev++; // the 30-second tick
    assert.equal(t.totals.grand_total, total);
    await t.finish();
    assert.deepEqual(sent[1], sent[0]);
});

test('SELL-4: after a lost answer every cart change is refused with the reason, until the Kasir starts a new sale', async () => {
    const sent = serve(new Error('lost'), created);
    const t = paying('tunai', { outbox: brokenOutbox() });
    await t.finish();
    assert.equal(t.toast.text, 'maybe_recorded');
    t.load(indomieAt(t, 4000));
    const line = t.lines[0];
    const changes = {
        add: () => assert.equal(t.addUnit(21), 'locked'),
        scan: () => t.scan('8991'),
        camera: () => t.openCamera(),
        step: () => t.step(line, 1),
        remove: () => t.step({ ...line, quantity: 1 }, -1),
        discount: () => t.openDiscount(11, null),
        'discount applied': () => Object.assign(t, { editing: 11, discType: 'nominal', discText: '100' }).applyDiscount(),
        empty: () => t.emptyCart(),
        undo: () => t.putBack([line], null),
    };
    for (const view of ['pay', 'cart', 'sell']) for (const [name, change] of Object.entries(changes)) {
        Object.assign(t, { view, toast: null, editing: null });
        change();
        assert.equal(t.toast?.text, 'maybe_recorded', `${name} in ${view}`);
        assert.deepEqual([t.unsettled, t.cameraOn, t.lines.map((l) => [l.unit.id, l.quantity, l.manual_discount]), t.totals.grand_total], [true, false, [[11, 2, null]], 7000], name);
    }
    t.editing = null;

    t.view = 'pay';
    t.release();
    assert.deepEqual([t.unsettled, t.view, t.lines[0].quantity, t.totals.grand_total], [false, 'cart', 2, 8000]); // on the catalog that came meanwhile
    assert.equal(t.addUnit(11), null);
    t.pay();
    assert.equal(t.paid, null);
    t.paid = 20000;
    await t.finish();
    assert.notEqual(sent[1].checkout_key, sent[0].checkout_key);
    assert.equal(sent[1].client_total, 12000);
});

test('release() does nothing while a sale is being sent', async () => {
    let answer;
    const sent = serve(new Promise((resolve) => (answer = resolve)));
    const t = paying('tunai');
    const finishing = t.finish();
    t.release();
    assert.equal(t.view, 'pay');
    answer(created);
    await finishing;
    assert.deepEqual([sent.length, t.view], [1, 'done']);
});

test('offline with failed storage nothing left the device: not saved, and the payment stays free', async () => {
    const sent = serve(created);
    const t = paying('qris', { outbox: brokenOutbox() });
    t.online = false;
    await t.finishQris();
    assert.deepEqual([t.unsettled, t.toast.text, t.view], [false, 'not_sent', 'pay']);
    assert.equal(t.addUnit(11), null);
    assert.equal(sent.length, 0);
});

test('a retry that fails offline still says the first try may be recorded', async () => {
    const sent = serve(new Error('lost'), created);
    const t = paying('tunai', { outbox: brokenOutbox() });
    await t.finish();
    t.online = false;
    await t.finish();
    assert.deepEqual([t.unsettled, t.toast.text, sent.length], [true, 'maybe_recorded', 1]);
    t.online = true;
    await t.finish();
    assert.deepEqual(sent[1], sent[0]);
});

// PAY-3: what is recorded for QRIS is what the customer was shown.
const withPromo = (starts, ends) => ({
    products: [{ ...indomie(), promo_ids: [7] }, teh()],
    promos: [{ id: 7, name: 'P', type: 'percent', value: 1000, starts_at: new Date(Date.now() + starts).toISOString(), ends_at: new Date(Date.now() + ends).toISOString(), product_ids: [1] }],
});
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
let tick = 0; // the till's own clock for the pause after a total warning
const quoted = (deps, catalog) => {
    const t = paying('qris', { tick: () => tick, ...deps }, catalog);
    t.text = new Proxy({}, { get: (_, key) => (key === 'total_changed' ? 'now :amount' : String(key)) });
    return t;
};

for (const [name, promo, before, after] of [['starts', [40, 1e6], 7000, 6300], ['ends', [-1e6, 40], 6300, 7000]]) {
    test(`QRIS: a promo that ${name} while the code is shown: the first tap sends nothing and says the new total`, async () => {
        const sent = serve(created);
        const t = quoted({}, withPromo(...promo));
        assert.equal(t.totals.grand_total, before);
        await wait(60);
        const { rev, priceRev } = t;
        await t.finishQris();
        assert.deepEqual([sent.length, t.view, t.confirmed, t.busy, t.toast.kind], [0, 'pay', false, false, 'warning']);
        assert.equal(t.toast.text.replace(/\s/g, ''), `now${after === 6300 ? 'Rp6.300' : 'Rp7.000'}`);
        assert.ok(t.rev > rev && t.priceRev > priceRev);
        tick += 1000;
        await t.finishQris();
        assert.deepEqual([sent[0].client_total, t.view], [after, 'done']);
    });
}

test('QRIS: a reload that raises a price says so at once, and again on the tap; Tunai stays quiet', async () => {
    const sent = serve(created);
    const t = quoted();
    t.load(indomieAt(t, 3500));
    assert.equal(t.toast, null); // the same total
    t.load(indomieAt(t, 4000));
    assert.equal(t.toast.text, 'now Rp8.000');
    t.toast = null; // nobody was looking
    await t.finishQris();
    assert.deepEqual([sent.length, t.toast.text], [0, 'now Rp8.000']);
    tick += 1000;
    await t.finishQris();
    assert.equal(sent[0].client_total, 8000);

    const cash = paying('tunai');
    cash.load(indomieAt(cash, 4000));
    assert.equal(cash.toast ?? null, null);
});

test('QRIS: tapping QRIS again does not accept a new total silently', () => {
    const t = quoted();
    t.quote = 1;
    t.showQris();
    assert.equal(t.toast.text, 'now Rp7.000');
});

test('QRIS: an unsettled retry keeps its old total and sends it', async () => {
    const sent = serve(new Error('lost'), created);
    const t = quoted({ outbox: brokenOutbox() });
    await t.finishQris();
    t.load(indomieAt(t, 4000));
    assert.deepEqual([t.totals.grand_total, t.toast.text], [7000, 'maybe_recorded']);
    await t.finishQris();
    assert.deepEqual(sent[1], sent[0]);
    assert.deepEqual([sent[1].client_total, t.view], [7000, 'done']);
});

test('SELL-4: a retry the server refuses was never recorded: the cart takes the new prices and a new key', async () => {
    const sent = serve(new Error('lost'), { status: 422, body: { reason: 'price', message: 'x', cart: null } }, created);
    const t = paying('tunai', { outbox: brokenOutbox() });
    t.reload = async () => {};
    await t.finish();
    t.load(indomieAt(t, 4000));
    await t.finish();
    assert.deepEqual([sent[1].checkout_key === sent[0].checkout_key, t.unsettled, t.totals.grand_total], [true, false, 8000]);
    await t.finish();
    assert.notEqual(sent[2].checkout_key, sent[0].checkout_key);
});

test('PAY-2: the other figures step down when the change does, so the change stays the largest', () => {
    const t = paying('tunai');
    assert.equal(t.figureClass, 'text-money-lg');
    t.paid = 2000000;
    assert.deepEqual([changeClass(t.change), t.figureClass], ['text-money-lg', 'text-money-md']);
    t.paid = null;
    assert.equal(t.figureClass, 'text-money-lg');
});

test('QRIS: a double tap does not get past the total warning; a tap after a second sends the new total once', async () => {
    const sent = serve(created, created);
    const t = quoted();
    t.load(indomieAt(t, 4000));
    await t.finishQris();
    for (const ms of [80, 900]) {
        tick += ms;
        await t.finishQris();
        assert.deepEqual([sent.length, t.view, t.confirmed, t.busy, t.toast.text], [0, 'pay', false, false, 'now Rp8.000']);
    }
    tick += 20;
    await t.finishQris();
    assert.deepEqual([sent.map((b) => b.client_total), t.view], [[8000], 'done']);
});

test('QRIS: no total warning while a discount no longer fits; it comes once the total can be paid', () => {
    const t = quoted();
    t.openDiscount(11, null);
    Object.assign(t, { discType: 'nominal', discText: '5000' });
    t.applyDiscount();
    t.quote = t.totals.grand_total;
    t.toast = null;
    t.load(indomieAt(t, 1200));
    t.checkQuote(); // the 30-second tick
    assert.deepEqual([t.totals.invalid, t.toast], [true, null]);
    t.load(indomieAt(t, 4000));
    assert.equal(t.toast.text, 'now Rp3.000');
});

const signedOutAnswers = { 401: { status: 401 }, 419: { status: 419 }, 'login redirect': { status: 0, type: 'opaqueredirect' } };
for (const [name, answer] of Object.entries(signedOutAnswers)) {
    test(`failed storage, ${name}: the server refused it, so it is not saved, the cart is free and the Kasir must sign in`, async () => {
        const sent = serve(answer);
        const t = paying('tunai', { outbox: brokenOutbox() });
        await t.finish();
        assert.deepEqual([sent.length, t.unsettled, t.view, t.toast.text, t.syncState], [1, false, 'pay', 'not_sent_signin', 'signin']);
        assert.equal(t.addUnit(11), null);
    });

    test(`failed storage, ${name} after a try without an answer: that first try may still be recorded`, async () => {
        const sent = serve(new Error('lost'), answer, created);
        const t = paying('tunai', { outbox: brokenOutbox() });
        await t.finish();
        await t.finish();
        assert.deepEqual([t.unsettled, t.toast.text, t.syncState], [true, 'maybe_recorded signin_retry', 'signin']);
        await t.finish();
        assert.deepEqual([sent[1], sent[2]], [sent[0], sent[0]]);
    });
}

test('the pause after a QRIS total warning does not hold up Tunai', async () => {
    const sent = serve(created);
    const t = quoted();
    t.load(indomieAt(t, 4000));
    await t.finishQris();
    t.method = 'tunai';
    t.paid = 8000;
    await t.finish();
    assert.deepEqual([sent.length, t.view], [1, 'done']);
});

test('a sale that is sent after a sign-in ends the signin state and wakes the sync loop', async () => {
    const loop = { resumed: 0, signin() {}, wake() {}, resume() { this.resumed++; } };
    serve({ status: 419 }, created);
    const t = paying('tunai', { outbox: brokenOutbox(), loop });
    await t.finish();
    assert.equal(t.syncState, 'signin');
    await t.finish();
    assert.deepEqual([t.view, t.syncState, loop.resumed], ['done', 'idle', 1]);
});

test('a sale sent while signed in leaves the sync loop alone', async () => {
    const loop = { resumed: 0, resume() { this.resumed++; } };
    serve(created);
    const t = paying('tunai', { loop });
    await t.finish();
    assert.deepEqual([t.view, t.syncState, loop.resumed], ['done', 'idle', 0]);
});
