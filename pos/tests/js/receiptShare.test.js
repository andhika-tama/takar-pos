import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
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
const fenced = (lines) => '```\n' + lines.join('\n') + '\n```';

test('the WhatsApp text is the printed lines, unsent marker included', () => {
    for (const unsent of [false, true]) {
        const link = receiptShare(receiptLines(receipt, shop, { unsent }), NUMBER).url;
        const text = decodeURIComponent(new URL(link).searchParams.get('text'));
        assert.equal(text, fenced(receiptLines(receipt, shop, { unsent })));
        assert.equal(text.includes('belum terkirim'), unsent);
    }
});

test('a number opens that chat, blank opens the contact picker, an invalid one is an error', () => {
    assert.match(receiptShare(['a'], NUMBER).url, /^https:\/\/wa\.me\/6281234567890\?text=/);
    assert.match(receiptShare(['a'], '  ').url, /^https:\/\/wa\.me\/\?text=/);
    assert.deepEqual(receiptShare(['a'], '12345'), { error: 'invalid' });
});

test('sharing works with no network: it makes no request', () => {
    globalThis.fetch = () => { throw new Error('network used'); };
    assert.ok(receiptShare(['a'], NUMBER).url);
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

test('share() sends the till\'s shareLines: it fails if unsent is dropped', () => {
    const t = createTill();
    const opened = [];
    globalThis.window = { open: (url) => { opened.push(url); return {}; } };
    globalThis.document = { getElementById: () => null };
    t.catalog = { shop };
    t.$refs = { shareNumber: { value: NUMBER } };
    for (const offline of [true, false]) {
        t.done = { receipt, offline };
        opened.length = 0;
        t.share();
        const text = decodeURIComponent(new URL(opened[0]).searchParams.get('text'));
        assert.equal(text, fenced(t.shareLines()));
        assert.equal(text.includes('belum terkirim'), offline);
    }
    delete globalThis.window; delete globalThis.document;
});

test('the text is the printed lines in a monospace block', () => {
    const lines = ['Toko  1', 'Teh   8.000'];
    for (const number of ['', NUMBER]) {
        const text = decodeURIComponent(new URL(receiptShare(lines, number).url).searchParams.get('text'));
        assert.equal(text, fenced(lines));
        assert.equal(text.slice(4, -4), lines.join('\n'));
    }
});
