// WhatsApp only through wa.me links the user taps (plan D13). Takar sends nothing itself and stores no customer number.
import { rupiah } from '../till/money.js';

// Indonesian literals: built in the browser, without the translation loader. Keep in step with lang/id.json.
const LABEL = {
    title: 'Tutup kasir',
    omzet: 'Omzet',
    tunai: 'Tunai',
    qris: 'QRIS',
    cashVariance: 'Selisih kas',
    qrisDifference: 'Selisih QRIS',
    balanced: 'Cocok',
    short: 'Kurang',
    over: 'Lebih',
    notEntered: 'Belum diisi',
    stockGaps: 'Selisih stok belum ditutup',
    rejected: 'Penjualan offline ditolak',
};

/** 08…, +62… or 62…, with or without spaces and dashes, becomes 628…; anything else is null. Mirrors WhatsAppNumber::normalize(). */
export function normalise62(raw) {
    if (typeof raw !== 'string') return null;
    const digits = raw.replace(/[\s-]/g, '').replace(/^(\+?62|0)(?=8)/, '62');
    return /^628\d{8,11}$/.test(digits) ? digits : null;
}

/** https://wa.me/62…?text=…, or null when the number is not a valid Indonesian mobile number. */
export function waLink(number62, text) {
    const number = normalise62(number62);
    return number ? `https://wa.me/${number}?text=${encodeURIComponent(text)}` : null;
}

/** A difference in words, never a bare minus (REDESIGN.md section 5): Cocok, Kurang Rp5.000, Lebih Rp1.000; null is not entered yet. */
function difference(amount) {
    if (amount === null || amount === undefined) return LABEL.notEntered;
    if (amount === 0) return LABEL.balanced;
    return `${amount < 0 ? LABEL.short : LABEL.over} ${rupiah(Math.abs(amount))}`;
}

/** CLOSE-4: the plain-text day summary for the Owner. Money is integer rupiah. */
export function closingSummaryText(closing) {
    const [year, month, day] = closing.business_date.split('-');
    return [
        `${LABEL.title} ${day}/${month}/${year}`,
        `${LABEL.omzet}: ${rupiah(closing.omzet)}`,
        `${LABEL.tunai}: ${rupiah(closing.tunai)}`,
        `${LABEL.qris}: ${rupiah(closing.qris_pos_total)}`,
        `${LABEL.cashVariance}: ${difference(closing.cash_variance)}`,
        `${LABEL.qrisDifference}: ${difference(closing.qris_difference)}`,
        // Ruling M4-14: only when there is something for the Owner to follow up.
        ...(closing.stock_gaps > 0 ? [`${LABEL.stockGaps}: ${closing.stock_gaps}`] : []),
        ...(closing.rejected_syncs > 0 ? [`${LABEL.rejected}: ${closing.rejected_syncs}`] : []),
    ].join('\n');
}
