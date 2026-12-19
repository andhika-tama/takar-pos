import { test } from 'node:test';
import assert from 'node:assert/strict';
import { orderText } from '../../resources/js/share/orderText.js';
import { waLink } from '../../resources/js/share/whatsapp.js';

const order = {
    shop: 'Toko Takar',
    date: '2026-12-19',
    items: [
        { quantity: 2, unit: 'dus', name: 'Indomie Goreng' },
        { quantity: 10, unit: 'renceng', name: 'Kopi & Gula "Premium"' },
    ],
};

test('orderText lists shop, date and every item in purchase units', () => {
    assert.equal(orderText(order), 'Toko Takar\nPesanan 19/12/2026\n2 dus Indomie Goreng\n10 renceng Kopi & Gula "Premium"');
});

test('the order text is URL-encoded in the wa.me link', () => {
    const link = waLink('6281234567890', orderText(order));
    assert.ok(link.startsWith('https://wa.me/6281234567890?text='));
    assert.ok(link.includes(encodeURIComponent('2 dus Indomie Goreng')));
    assert.ok(link.includes('%0A') && !link.includes('&Gula') && !link.includes('"'));
});

test('a supplier without a valid number gets no link, so the view offers Salin', () => {
    assert.equal(waLink(null, orderText(order)), null);
});
