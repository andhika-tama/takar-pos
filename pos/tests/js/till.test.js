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
    t.text = { stock_low: 'sisa :count', stock_out: 'Habis' };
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
