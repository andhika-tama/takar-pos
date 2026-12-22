import { test } from 'node:test';
import assert from 'node:assert/strict';
import { normalise62, waLink, closingSummaryText } from '../../resources/js/share/whatsapp.js';

test('normalise62 mirrors WhatsAppNumber::normalize in PHP', () => {
    assert.equal(normalise62('0812-3456-789'), '628123456789');
    assert.equal(normalise62('+62 812 3456 7890'), '6281234567890');
    assert.equal(normalise62('62 812 3456 7890'), '6281234567890');
    assert.equal(normalise62('6281234567890'), '6281234567890');
    for (const invalid of ['', '12345', '0212345678', '+1 812 3456 7890', '08123', '0812345678901234', 'abc', null, undefined]) {
        assert.equal(normalise62(invalid), null, String(invalid));
    }
});

test('waLink builds a wa.me link with the text encoded, or null for an invalid number', () => {
    assert.equal(waLink('6281234567890', 'Omzet: Rp12.500\nTunai & QRIS'),
        'https://wa.me/6281234567890?text=Omzet%3A%20Rp12.500%0ATunai%20%26%20QRIS');
    assert.equal(waLink('0812 3456 7890', 'x'), 'https://wa.me/6281234567890?text=x');
    assert.equal(waLink('', 'x'), null);
    assert.equal(waLink(null, 'x'), null);
});

const closing = {
    business_date: '2026-12-13',
    omzet: 150000,
    tunai: 100000,
    qris_pos_total: 50000,
    cash_variance: -5000,
    qris_difference: 1000,
};

test('the closing summary lists omzet, Tunai, QRIS, cash variance and QRIS difference in words', () => {
    assert.equal(closingSummaryText(closing), [
        'Tutup kasir 13/12/2026',
        'Omzet: Rp150.000',
        'Tunai: Rp100.000',
        'QRIS: Rp50.000',
        'Selisih kas: Kurang Rp5.000',
        'Selisih QRIS: Lebih Rp1.000',
    ].join('\n'));
});

test('a balanced count says Cocok and a missing merchant total says so', () => {
    const text = closingSummaryText({ ...closing, cash_variance: 0, qris_difference: null });
    assert.match(text, /^Selisih kas: Cocok$/m);
    assert.match(text, /^Selisih QRIS: Belum diisi$/m);
    assert.match(closingSummaryText({ ...closing, cash_variance: 2500 }), /^Selisih kas: Lebih Rp2\.500$/m);
});

test('open stock gaps and rejected sales are appended only when above zero', () => {
    const plain = closingSummaryText(closing);
    assert.doesNotMatch(plain, /Selisih stok|ditolak/);
    assert.equal(closingSummaryText({ ...closing, stock_gaps: 0, rejected_syncs: 0 }), plain);
    assert.equal(closingSummaryText({ ...closing, stock_gaps: 2, rejected_syncs: 0 }), `${plain}\nSelisih stok belum ditutup: 2`);
    assert.equal(closingSummaryText({ ...closing, stock_gaps: 0, rejected_syncs: 3 }), `${plain}\nPenjualan offline ditolak: 3`);
    assert.equal(closingSummaryText({ ...closing, stock_gaps: 1, rejected_syncs: 4 }), `${plain}\nSelisih stok belum ditutup: 1\nPenjualan offline ditolak: 4`);
});
