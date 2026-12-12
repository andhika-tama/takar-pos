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

export function price(lines, txDiscount, taxBp) {
    const values = lines.map((l) => l.unit_price * l.quantity);
    const itemDiscounts = lines.map((l, i) => {
        if (l.promo) {
            return l.promo.type === 'nominal'
                ? Math.min(l.promo.value * l.base_quantity, values[i])
                : discount(values[i], l.promo);
        }
        return l.manual_discount ? discount(values[i], l.manual_discount) : 0;
    });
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
        lines: lines.map((l, i) => ({
            item_discount: itemDiscounts[i],
            price_source: l.promo ? 'promo' : 'normal',
            transaction_discount_share: shares[i],
            net_total: nets[i],
            tax_share: taxShares[i],
        })),
    };
}
