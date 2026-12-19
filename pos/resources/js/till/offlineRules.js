// OFF-5, OFF-6, OFF-7, OFF-13: the rules the till applies from its snapshot. Pure functions; the cart and the till call them.

const NEEDS_SERVER = new Set(['void', 'return', 'stock', 'catalog', 'owner', 'closing', 'signout']);

/** OFF-5: base units a sale may still take: the snapshot's stock minus this device's unsent base quantity, never below 0. */
export function availableBaseQty(product, snapshot, unsentBaseQty = 0) {
    const stock = snapshot?.products?.find((p) => p.id === product.id)?.stock_on_hand ?? product.stock_on_hand;
    return Math.max(0, stock - unsentBaseQty);
}

/** OFF-6: the first of the product's promos (in promo_ids order) with starts_at <= now < ends_at. now: ms or Date. */
export function promoAt(product, snapshot, now) {
    const at = +now;
    return product.promo_ids.map((id) => snapshot.promos.find((p) => p.id === id))
        .find((p) => p && Date.parse(p.starts_at) <= at && at < Date.parse(p.ends_at)) ?? null;
}

/** OFF-7: true for actions that only the server can do. */
export const requiresConnection = (action) => NEEDS_SERVER.has(action);

/** OFF-13: offline sales are recorded under the Kasir last signed in on the device, the snapshot's user. */
export const offlineCashier = (snapshot) => ({ id: snapshot.user.id, name: snapshot.user.name });
