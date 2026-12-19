import { test } from 'node:test';
import assert from 'node:assert/strict';
import { availableBaseQty, offlineCashier, promoAt, requiresConnection } from '../../resources/js/till/offlineRules.js';
import { createCart } from '../../resources/js/till/cart.js';

const dusUnits = [{ id: 1, name: 'pcs', factor: 1, sell_price: 3000 }, { id: 2, name: 'dus', factor: 24, sell_price: 65000 }];
const mie = (stock = 20) => ({ id: 1, name: 'Mie', stock_on_hand: stock, promo_ids: [7, 8], units: dusUnits });
const promo = (id, starts_at, ends_at) => ({ id, name: `P${id}`, type: 'percent', value: 1000, starts_at, ends_at });
const snapshot = (over = {}) => ({ products: [mie()], promos: [], user: { id: 4, name: 'Rina', role: 'kasir' }, ...over });

test('available is the snapshot stock minus this device\'s unsent base quantity, never below zero', () => {
    assert.equal(availableBaseQty(mie(), snapshot(), 0), 20);
    assert.equal(availableBaseQty(mie(), snapshot(), 6), 14);
    assert.equal(availableBaseQty(mie(), snapshot(), 25), 0);
});

test('a line over the available base quantity is refused: 1 dus of 24 with 20 left', () => {
    const cart = createCart({ available: (p) => availableBaseQty(p, snapshot(), 0) });
    assert.equal(cart.add(mie(), dusUnits[1]), 'stock');
    assert.equal(cart.add(mie(), dusUnits[0]), null);
});

test('an unsent sale holds stock back from the next one', () => {
    const cart = createCart({ available: (p) => availableBaseQty(p, snapshot(), 19) });
    assert.equal(cart.add(mie(), dusUnits[0]), null);
    assert.equal(cart.add(mie(), dusUnits[0]), 'stock');
});

test('a queued sale is counted once: stock is the snapshot figure, the unsent quantity comes off it only here', () => {
    // 20 in the snapshot, a queued sale of 5: 15 are available, not 10.
    assert.equal(availableBaseQty(mie(20), snapshot(), 5), 15);
});

test('a rejected sale holds nothing back: only unsent quantities are passed in', () => {
    assert.equal(availableBaseQty(mie(), snapshot(), 0), 20);
});

test('the offline sale is recorded under the snapshot user', () => {
    assert.deepEqual(offlineCashier(snapshot()), { id: 4, name: 'Rina' });
});

test('a promo starts and stops by the clock it is given', () => {
    const snap = snapshot({ promos: [promo(7, '2026-11-10T00:00:00Z', '2026-11-12T00:00:00Z'), promo(8, '2026-11-01T00:00:00Z', '2026-12-01T00:00:00Z')] });
    const at = (iso) => promoAt(mie(), snap, Date.parse(iso))?.id ?? null;
    assert.equal(at('2026-11-09T23:59:59Z'), 8);
    assert.equal(at('2026-11-10T00:00:00Z'), 7); // first in promo_ids order that is in force
    assert.equal(at('2026-11-11T00:00:00Z'), 7);
    assert.equal(at('2026-11-12T00:00:00Z'), 8); // ends_at is exclusive
    assert.equal(at('2026-12-01T00:00:00Z'), null);
    assert.equal(promoAt(mie(), snap, new Date('2026-11-10T00:00:00Z'))?.id, 7); // a Date works too
});

test('void, return, stock, catalog, Owner, closing and sign-out need a connection; selling does not', () => {
    for (const a of ['void', 'return', 'stock', 'catalog', 'owner', 'closing', 'signout']) assert.equal(requiresConnection(a), true, a);
    for (const a of ['sell', 'scan', 'print', 'search']) assert.equal(requiresConnection(a), false, a);
});
