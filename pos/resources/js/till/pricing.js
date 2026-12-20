// Mirrors app/Support/Pricing.php; tests/fixtures/pricing-cases.json keeps them equal.
// Integer-only: products that can pass 2^53 go through BigInt, no float survives.

const invalid = () => new Error('invalid_discount');

function percentOf(amount, bp) {
    const product = BigInt(amount) * BigInt(bp);
    return Number(roundDiv(product, 10000n));
}

function roundDiv(numerator, divisor) {
    return numerator / divisor + (2n * (numerator % divisor) >= divisor ? 1n : 0n);
}

function discount(base, { type, value }) {
    if (type === 'percent' && value >= 0 && value <= 10000) return percentOf(base, value);
    if (type === 'nominal' && value >= 0 && value <= base) return value;
    throw invalid();
}

// Shares sum exactly to total, the last takes the remainder, none exceeds its weight.
function allocate(total, weights) {
    const sum = BigInt(weights.reduce((a, b) => a + b, 0));
    let cumulative = 0n;
    let given = 0;
    return weights.map((weight) => {
        cumulative += BigInt(weight);
        const upTo = sum === 0n ? 0 : Number(roundDiv(BigInt(total) * cumulative, sum));
        const share = upTo - given;
        given = upTo;
        return share;
    });
}

const sum = (xs) => xs.reduce((a, b) => a + b, 0);

// TIER-1: the price of the highest tier the quantity reaches, or null.
function tierPrice(tiers = [], quantity) {
    let best = null;
    for (const tier of tiers) {
        if (tier.min_qty <= quantity && (best === null || tier.min_qty > best.min_qty)) best = tier;
    }
    return best?.unit_price ?? null;
}

// Each line: unit_price is the sell price; the result line says the unit price it was charged at.
export function price(lines, txDiscount, taxBp) {
    const priced = lines.map((l) => {
        const value = l.unit_price * l.quantity;
        const tier = tierPrice(l.tiers, l.quantity);
        let promoDiscount = null;
        if (l.promo) {
            promoDiscount = l.promo.type === 'nominal' ? Math.min(l.promo.value * l.base_quantity, value) : discount(value, l.promo);
        }
        // TIER-2, D22: the lower of the tier total and the promo total, never both; a tie goes to the promo.
        if (tier !== null && (promoDiscount === null || tier * l.quantity < value - promoDiscount)) {
            const tierValue = tier * l.quantity;
            // TIER-4: a manual discount applies after the tier price.
            return { unitPrice: tier, value: tierValue, source: 'tier', itemDiscount: l.manual_discount ? discount(tierValue, l.manual_discount) : 0 };
        }
        if (promoDiscount !== null) return { unitPrice: l.unit_price, value, source: 'promo', itemDiscount: promoDiscount };
        return { unitPrice: l.unit_price, value, source: 'normal', itemDiscount: l.manual_discount ? discount(value, l.manual_discount) : 0 };
    });
    const values = priced.map((p) => p.value);
    const itemDiscounts = priced.map((p) => p.itemDiscount);
    const afterItems = values.map((v, i) => v - itemDiscounts[i]);
    const txAmount = txDiscount ? discount(sum(afterItems), txDiscount) : 0;
    const shares = allocate(txAmount, afterItems);
    const nets = afterItems.map((v, i) => v - shares[i]);
    const net = sum(nets);
    if (taxBp < 0 || taxBp > 10000) throw invalid();
    const tax = percentOf(net, taxBp);
    const taxShares = allocate(tax, nets);

    return {
        gross_total: sum(values),
        item_discount_total: sum(itemDiscounts),
        transaction_discount_amount: txAmount,
        net_total: net,
        tax_amount: tax,
        grand_total: net + tax,
        lines: priced.map((p, i) => ({
            unit_price: p.unitPrice,
            item_discount: itemDiscounts[i],
            price_source: p.source,
            transaction_discount_share: shares[i],
            net_total: nets[i],
            tax_share: taxShares[i],
        })),
    };
}
