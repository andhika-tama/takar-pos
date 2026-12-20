// The 58 mm receipt as text lines. Mirrors app/Support/Receipt.php; tests/fixtures/receipt-cases.json keeps them equal.
import { angka, rupiah } from './money.js';

export const WIDTH = 32;

// Indonesian literals: the till is offline and has no translation loader. Keep in step with lang/id.json.
const LABEL = {
    cashier: 'Kasir',
    discount: 'Diskon',
    transactionDiscount: 'Diskon transaksi',
    tax: 'Pajak',
    total: 'TOTAL',
    tunai: 'Tunai',
    qris: 'QRIS',
    change: 'Kembalian',
    thanks: 'Terima kasih',
    unsent: 'belum terkirim',
};

// The TOTAL line is printed at 18 px, 16 columns, when it fits.
const TOTAL_WIDTH = 16;

const length = (text) => [...text].length;
const rule = '-'.repeat(WIDTH);
const center = (text) => ' '.repeat(Math.floor((WIDTH - length(text)) / 2)) + text;

/** Break text at spaces into lines of at most `width`; a word longer than that is cut. */
function wrap(text, width = WIDTH) {
    const lines = [];
    let line = '';
    for (const word of text.split(/\s+/).filter(Boolean)) {
        let rest = [...word];
        if (line !== '' && length(line) + 1 + rest.length <= width) {
            line += ` ${word}`;
            continue;
        }
        if (line !== '') lines.push(line);
        while (rest.length > width) {
            lines.push(rest.slice(0, width).join(''));
            rest = rest.slice(width);
        }
        line = rest.join('');
    }
    return line === '' ? lines : [...lines, line];
}

/** Left and right on one line; when they do not fit, the right part goes alone on the next line. */
function row(left, right, width = WIDTH) {
    const gap = width - length(left) - length(right);
    if (gap >= 1) return [left + ' '.repeat(gap) + right];
    return [...(length(left) <= width ? [left] : wrap(left, width)), right.padStart(width)];
}

function time(soldAt, timeZone) {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-GB', {
            timeZone, day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
        }).formatToParts(new Date(soldAt)).map((p) => [p.type, p.value]),
    );
    return `${parts.day}/${parts.month}/${parts.year} ${parts.hour}.${parts.minute}`;
}

/**
 * @typedef {object} ReceiptSale  Field names are the sales, sale_items and payments columns.
 * @property {string|null} number  "TRX-000123"; null for a sale the server has not numbered yet
 * @property {string} sold_at  ISO 8601 moment of the sale
 * @property {string} cashier  the cashier's name
 * @property {Array<{product_name: string, unit_name: string, unit_factor: number, quantity: number,
 *   unit_price: number, item_discount: number, promo_name: string|null}>} items
 * @property {number} transaction_discount_amount
 * @property {number} tax_amount
 * @property {number} grand_total
 * @property {{method: 'tunai'|'qris', amount_tendered: number, change_amount: number}} payment
 *
 * @typedef {{business_name: string, address: string, time_zone: string}} ReceiptShop
 */

/**
 * @param {ReceiptSale} sale
 * @param {ReceiptShop} shop
 * @param {{unsent?: boolean}} [options]  unsent adds "belum terkirim" (offline sale not yet synced)
 * @returns {string[]} lines of at most 32 characters
 */
export function receiptLines(sale, shop, { unsent = false } = {}) {
    const lines = [
        ...wrap(shop.business_name).map(center),
        ...wrap(shop.address ?? '').map(center),
        rule,
        ...(sale.number ? row(time(sale.sold_at, shop.time_zone), sale.number) : [time(sale.sold_at, shop.time_zone)]),
        ...wrap(`${LABEL.cashier}: ${sale.cashier}`),
        rule,
    ];

    for (const item of sale.items) {
        const unit = item.unit_factor > 1 ? `${item.unit_name} (${item.unit_factor})` : item.unit_name;
        lines.push(
            ...wrap(item.product_name),
            ...row(`  ${item.quantity} ${unit} x ${angka(item.unit_price)}`, angka(item.quantity * item.unit_price)),
        );
        if (item.item_discount > 0) {
            lines.push(...row(item.promo_name ?? LABEL.discount, angka(-item.item_discount)));
        }
    }

    lines.push(rule);
    if (sale.transaction_discount_amount > 0) {
        lines.push(...row(LABEL.transactionDiscount, angka(-sale.transaction_discount_amount)));
    }
    if (sale.tax_amount > 0) lines.push(...row(LABEL.tax, angka(sale.tax_amount)));

    const total = rupiah(sale.grand_total);
    lines.push(...row(LABEL.total, total, length(LABEL.total) + 2 + length(total) <= TOTAL_WIDTH ? TOTAL_WIDTH : WIDTH));

    const { method, amount_tendered: tendered, change_amount: change } = sale.payment;
    if (method === 'qris') {
        lines.push(...row(LABEL.qris, angka(sale.grand_total)));
    } else {
        lines.push(...row(LABEL.tunai, angka(tendered)), ...row(LABEL.change, angka(change)));
    }

    lines.push(rule, center(LABEL.thanks));
    if (unsent) lines.push(center(LABEL.unsent));

    return lines;
}
