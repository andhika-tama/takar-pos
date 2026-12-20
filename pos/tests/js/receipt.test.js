import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { receiptLines } from '../../resources/js/till/receipt.js';
import { angka, rupiah } from '../../resources/js/till/money.js';

// The same cases ReceiptTest.php runs against the server receipt: both must print the same lines.
const { cases } = JSON.parse(readFileSync(new URL('../fixtures/receipt-cases.json', import.meta.url)));

for (const c of cases) {
    test(`receiptLines: ${c.name}`, () => {
        assert.deepEqual(receiptLines(c.sale, c.shop, { unsent: c.unsent }), c.lines);
    });
}

test('no line is wider than 32 characters, even for an unbroken long name', () => {
    const { sale, shop } = structuredClone(cases[0]);
    sale.items[0].product_name = 'X'.repeat(70);
    const lines = receiptLines(sale, shop);
    assert.ok(lines.every((line) => [...line].length <= 32));
    assert.deepEqual(lines.slice(6, 9), ['X'.repeat(32), 'X'.repeat(32), 'X'.repeat(6)]);
});

test('"belum terkirim" appears only for unsent sales', () => {
    const { sale, shop } = cases[0];
    assert.ok(!receiptLines(sale, shop).includes('         belum terkirim'));
    assert.ok(receiptLines(sale, shop, { unsent: true }).some((line) => line.trim() === 'belum terkirim'));
});

test('money formatting matches rupiah()/angka() in PHP', () => {
    assert.equal(rupiah(12500), 'Rp12.500');
    assert.equal(angka(0), '0');
    assert.equal(angka(-12000), '-12.000');
    assert.equal(angka(1234567890), '1.234.567.890');
});
