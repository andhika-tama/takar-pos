import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { price } from '../../resources/js/till/pricing.js';

const cases = JSON.parse(readFileSync(new URL('../fixtures/pricing-cases.json', import.meta.url), 'utf8'));

for (const c of cases) {
    test(c.name, () => {
        if (c.error) {
            assert.throws(() => price(c.lines, c.transaction_discount, c.tax_bp), { message: c.error });
            return;
        }
        assert.deepStrictEqual(price(c.lines, c.transaction_discount, c.tax_bp), c.expected);
    });
}
