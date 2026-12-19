import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { IDBFactory } from 'fake-indexeddb';
import { openTillDb } from '../../resources/js/till/db.js';
import { createOutbox } from '../../resources/js/till/outbox.js';
import { submitSale } from '../../resources/js/till/sync.js';
import { receiptLines } from '../../resources/js/till/receipt.js';
import { receiptShare } from '../../resources/js/share/receiptShare.js';
import { till as createTill } from '../../resources/js/till/app.js';

const shop = { business_name: 'Toko Takar', address: 'Jl. Mawar 1', time_zone: 'Asia/Jakarta' };
const receipt = {
    number: 'OFF-0F8E3C1A', sold_at: '2026-12-20T03:00:00.000Z', cashier: 'Sari',
    items: [{ product_name: 'Teh Botol', unit_name: 'pcs', unit_factor: 1, quantity: 2, unit_price: 4000, item_discount: 0, promo_name: null }],
    transaction_discount_amount: 0, tax_amount: 0, grand_total: 8000,
    payment: { method: 'tunai', amount_tendered: 10000, change_amount: 2000 },
};
const NUMBER = '0812-3456-7890';

test('the WhatsApp text is the printed lines, unsent marker included', () => {
    for (const unsent of [false, true]) {
        const link = receiptShare(receipt, shop, { unsent, number: NUMBER }).url;
        const text = decodeURIComponent(new URL(link).searchParams.get('text'));
        assert.equal(text, receiptLines(receipt, shop, { unsent }).join('\n'));
        assert.equal(text.includes('belum terkirim'), unsent);
    }
});

test('a number opens that chat, blank opens the contact picker, an invalid one is an error', () => {
    assert.match(receiptShare(receipt, shop, { number: NUMBER }).url, /^https:\/\/wa\.me\/6281234567890\?text=/);
    assert.match(receiptShare(receipt, shop, { number: '  ' }).url, /^https:\/\/wa\.me\/\?text=/);
    assert.deepEqual(receiptShare(receipt, shop, { number: '12345' }), { error: 'invalid' });
});

test('sharing works with no network: it makes no request', () => {
    globalThis.fetch = () => { throw new Error('network used'); };
    assert.ok(receiptShare(receipt, shop, { unsent: true, number: NUMBER }).url);
    delete globalThis.fetch;
});

test('print and WhatsApp use the same lines: the till passes unsent for an offline sale', () => {
    const t = createTill();
    t.catalog = { shop };
    t.done = { receipt, offline: true };
    assert.ok(t.shareLines().some((l) => l.includes('belum terkirim')));
    t.done = { receipt, offline: false };
    assert.ok(!t.shareLines().some((l) => l.includes('belum terkirim')));
});

test('the typed number is never sent to the server or written to IndexedDB', async () => {
    const factory = new IDBFactory();
    const outbox = createOutbox(await openTillDb(factory));
    const sent = [];
    const fetch = async (url, init) => { sent.push(init.body); throw new Error('offline'); };
    const key = '0f8e3c1a-1111-4222-8333-444455556666';
    const body = { checkout_key: key, lines: [], client_total: 8000 };
    await submitSale({ key, body, receipt, products: [{ product_id: 1, base_quantity: 2 }] }, { fetch, outbox, url: '/pos/checkout', csrf: 't', online: true });

    receiptShare(receipt, shop, { unsent: true, number: NUMBER }); // the number is typed after the sale, and shared

    const stored = JSON.stringify(await outbox.all?.() ?? await outbox.oldest());
    for (const digits of ['081234567890', '6281234567890', '0812-3456-7890']) {
        assert.ok(!sent.join().includes(digits));
        assert.ok(!stored.includes(digits));
    }
});
