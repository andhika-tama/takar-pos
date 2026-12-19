// The till cart (SELL-2, PROMO-5..PROMO-7, UNIT-3, TIER-1..TIER-4). Lines are keyed by product_unit_id; money is integer rupiah.
// Every change is checked against the whole cart and refused (left undone) when it breaks a rule. Methods return
// null when the change was made, or the reason it was refused: stock, quantity, promo, discount_limit, invalid_discount.
import { promoAt } from './offlineRules.js';
import { price } from './pricing.js';

const baseUnit = (product) => product.units.find((u) => u.factor === 1) ?? product.units[0];

/** The units to offer as buttons: all of them when there is more than one. */
export const unitChoices = (product) => (product.units.length > 1 ? product.units : []);

/** Same integer comparison as Checkout::overLimit; BigInt because limit × amount can pass 2^53. */
export function overLimit(discount, amount, limitBp) {
    if (!discount) return false;
    if (discount.type === 'percent') return discount.value > limitBp;
    return BigInt(limitBp) * BigInt(amount) < BigInt(discount.value) * 10000n;
}

const validDiscount = (d) => d === null || (['percent', 'nominal'].includes(d?.type) && Number.isInteger(d.value) && d.value >= 0);

/** PAY-2: exact, then the next Rp5.000, Rp50.000, Rp100.000 and Rp10.000 above it; deduplicated, at most 4, ascending. */
export function cashSuggestions(total) {
    const next = (note) => (Math.floor(total / note) + 1) * note;
    return [...new Set([total, next(5000), next(50000), next(100000), next(10000)])].slice(0, 4).sort((a, b) => a - b);
}

/** What the Kasir typed: percent "10" or "12,5" (to basis points), nominal "5000" or "5.000". null when it is not a number. */
export function parseDiscount(type, text) {
    const t = String(text).trim();
    if (type === 'percent') {
        const m = /^(\d{1,3})(?:[.,](\d{1,2}))?$/.exec(t);
        return m ? { type, value: Number(m[1]) * 100 + Number((m[2] ?? '').padEnd(2, '0')) } : null;
    }
    const digits = t.replace(/\./g, '');
    return /^\d{1,13}$/.test(digits) ? { type: 'nominal', value: Number(digits) } : null;
}

/** Basis points as Indonesian percent text: 1000 -> "10%", 1250 -> "12,5%". */
export function percentText(bp) {
    const fraction = String(bp % 100).padStart(2, '0').replace(/0$/, '');
    return `${Math.floor(bp / 100)}${bp % 100 ? `,${fraction}` : ''}%`;
}

/**
 * @param {object} options
 * @param {Array} options.promos  the catalog promos: {id, name, type, value, starts_at, ends_at, product_ids}
 * @param {number} options.taxBp  0 when tax is off
 * @param {number} options.discountLimitBp  the Owner's manual discount limit (PROMO-7)
 * @param {boolean} options.owner  the Owner is exempt from the limit
 * @param {() => Date} options.now  the moment of sale decides which promo is in force
 * @param {(product) => number} options.available  base units that may be sold of a product (OFF-5); default its stock
 */
export function createCart({ promos = [], taxBp = 0, discountLimitBp = 10000, owner = false, now = () => new Date(), available = (p) => p.stock_on_hand } = {}) {
    let allPromos = promos;
    let lines = []; // {product, unit, quantity, manual_discount}
    let tx = null;

    const promoFor = (product, at = now().getTime()) => promoAt(product, { promos: allPromos }, at);

    // A promo line ignores its manual discount (PROMO-5); the promo replaces it in pricing. A line whose grosir tier
    // beat the promo is not a promo line and keeps it (TIER-4). A discount that no longer fits what it applies to (a
    // promo started, a re-sync lowered a price) is left out and flagged, never thrown.
    function priced(ls, t) {
        const at = now().getTime();
        const inForce = ls.map((l) => promoFor(l.product, at));
        const input = ls.map((l, i) => ({
            unit_price: l.unit.sell_price,
            tiers: l.unit.tiers ?? [], // a catalog saved before grosir prices has none
            quantity: l.quantity,
            base_quantity: l.quantity * l.unit.factor,
            manual_discount: l.manual_discount,
            promo: inForce[i] && { type: inForce[i].type, value: inForce[i].value },
        }));
        const lineInvalid = input.map((line) => {
            try {
                price([line], null, 0);
                return false;
            } catch {
                return true;
            }
        });
        const kept = input.map((line, i) => (lineInvalid[i] ? { ...line, manual_discount: null } : line));
        let result;
        let txInvalid = false;
        try {
            result = price(kept, t, taxBp);
        } catch {
            txInvalid = true;
            result = price(kept, null, taxBp);
        }
        const promoLine = result.lines.map((l) => l.price_source === 'promo');
        return { result, inForce, promoLine, lineInvalid, txInvalid, invalid: txInvalid || lineInvalid.includes(true), at };
    }

    function attempt(nextLines, nextTx) {
        const taken = new Map();
        for (const l of nextLines) taken.set(l.product.id, (taken.get(l.product.id) ?? 0) + l.quantity * l.unit.factor);
        if (nextLines.some((l) => taken.get(l.product.id) > available(l.product))) return 'stock';

        // A change may leave stranded discounts as they are (or clear them) but never add one, so a Kasir can always get out.
        const strays = (q) => q.lineInvalid.filter(Boolean).length + (q.txInvalid ? 1 : 0);
        const p = priced(nextLines, nextTx);
        if (strays(p) > strays(priced(lines, tx))) return 'invalid_discount';
        if (!owner) {
            // TIER-4: measured on the line at the price it is charged, the grosir tier when that applies.
            const lineOver = nextLines.some((l, i) => !p.promoLine[i] && !p.lineInvalid[i] && overLimit(l.manual_discount, p.result.lines[i].unit_price * l.quantity, discountLimitBp));
            if (lineOver || (!p.txInvalid && overLimit(nextTx, p.result.gross_total - p.result.item_discount_total, discountLimitBp))) return 'discount_limit';
        }

        // A line the promo now prices drops its manual discount, so a hidden one cannot block a later change (PROMO-5).
        lines = nextLines.map((l, i) => (p.promoLine[i] && l.manual_discount ? { ...l, manual_discount: null } : l));
        tx = nextTx;
        return null;
    }

    const lineOf = (unitId) => lines.find((l) => l.unit.id === unitId);

    const view = (p) => lines.map((l, i) => ({
        product: l.product,
        unit: l.unit,
        quantity: l.quantity,
        base_quantity: l.quantity * l.unit.factor,
        manual_discount: p.promoLine[i] ? null : l.manual_discount,
        discount_invalid: p.lineInvalid[i],
        promo: p.promoLine[i] ? p.inForce[i] : null, // a grosir tier that beat the promo shows no promo (TIER-2)
        unit_price: p.result.lines[i].unit_price,
        price_source: p.result.lines[i].price_source,
        line_value: p.result.lines[i].unit_price * l.quantity,
        item_discount: p.result.lines[i].item_discount,
    }));

    const totalsOf = (p) => ({ ...p.result, count: lines.reduce((n, l) => n + l.quantity, 0), invalid: p.invalid, tx_invalid: p.txInvalid });

    return {
        promoFor: (product) => promoFor(product),

        /** The price of one unit now, after its promo: {price, normal, promo}. */
        unitPrice(product, unit) {
            const promo = promoFor(product);
            const net = promo
                ? price([{ unit_price: unit.sell_price, quantity: 1, base_quantity: unit.factor, promo: { type: promo.type, value: promo.value } }], null, 0).net_total
                : unit.sell_price;
            return { price: net, normal: unit.sell_price, promo };
        },

        /** Tapping a product adds its base unit; a unit button adds that unit. */
        add(product, unit = baseUnit(product)) {
            const line = lineOf(unit.id);
            return attempt(
                line ? lines.map((l) => (l === line ? { ...l, quantity: l.quantity + 1 } : l)) : [...lines, { product, unit, quantity: 1, manual_discount: null }],
                tx,
            );
        },

        /** Whole numbers only; 0 removes the line. */
        setQty(unitId, n) {
            const line = lineOf(unitId);
            if (!line || !Number.isInteger(n) || n < 0) return 'quantity';
            const next = n === 0 ? lines.filter((l) => l !== line) : lines.map((l) => (l === line ? { ...l, quantity: n } : l));
            return attempt(next, next.length ? tx : null);
        },

        /** null clears it. A line the promo prices takes no manual discount (PROMO-5); a grosir tier line does (TIER-4). */
        setItemDiscount(unitId, d) {
            const line = lineOf(unitId);
            if (!line || !validDiscount(d)) return 'invalid_discount';
            if (d && priced([line], null).promoLine[0]) return 'promo';
            return attempt(lines.map((l) => (l === line ? { ...l, manual_discount: d } : l)), tx);
        },

        setTxDiscount(d) {
            return validDiscount(d) ? attempt(lines, d) : 'invalid_discount';
        },

        txDiscount: () => tx,

        clear() {
            lines = [];
            tx = null;
        },

        /** After the catalog is reloaded: point the lines at the fresh products and units; a unit no longer sold drops out. */
        rebase(products, options = {}) {
            if (options.promos) allPromos = options.promos;
            taxBp = options.taxBp ?? taxBp;
            discountLimitBp = options.discountLimitBp ?? discountLimitBp;
            lines = lines.flatMap((l) => {
                const product = products.find((p) => p.id === l.product.id);
                const unit = product?.units.find((u) => u.id === l.unit.id);
                return unit ? [{ ...l, product, unit }] : [];
            });
            if (!lines.length) tx = null;
        },

        lines() {
            return view(priced(lines, tx));
        },

        /** invalid: a discount no longer fits (flagged on its line, or tx_invalid); the cart cannot be paid until it is fixed. */
        totals() {
            return totalsOf(priced(lines, tx));
        },

        /** The POST /pos/checkout body, with the lines and totals it was priced from and the moment `at` (ms) it was priced at. */
        checkout(key, payment) {
            const p = priced(lines, tx);
            if (p.invalid) throw new Error('invalid_discount');
            return {
                request: {
                    checkout_key: key,
                    lines: lines.map((l, i) => ({
                        product_unit_id: l.unit.id,
                        quantity: l.quantity,
                        unit_price: p.result.lines[i].unit_price, // OFF-2: the price the till charged (sell or grosir); sync checks it, checkout ignores it
                        promo_id: p.inForce[i]?.id ?? null, // the promo the till saw in force (null: none), even when a grosir tier beat it
                        manual_discount: p.promoLine[i] ? null : l.manual_discount,
                    })),
                    transaction_discount: tx,
                    payment,
                    client_total: p.result.grand_total,
                },
                lines: view(p),
                totals: totalsOf(p),
                at: p.at,
            };
        },

        toCheckoutRequest(key, payment) {
            return this.checkout(key, payment).request;
        },
    };
}
