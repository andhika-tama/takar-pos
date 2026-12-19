// ORD-2: the plain-text supplier order sent through a wa.me link or copied (plan D13). Takar sends nothing itself.

// Indonesian literals: built in the browser, without the translation loader. Keep in step with lang/id.json.
const LABEL = { title: 'Pesanan' };

/**
 * @typedef {{ quantity: number, unit: string, name: string }} OrderLine quantity in whole purchase units
 * @typedef {{ shop: string, date: string, items: OrderLine[] }} Order date is YYYY-MM-DD
 * @param {Order} order
 * @returns {string} shop name, date, then one line per item: "2 dus Indomie Goreng"
 */
export function orderText(order) {
    const [year, month, day] = order.date.split('-');
    return [
        order.shop,
        `${LABEL.title} ${day}/${month}/${year}`,
        ...order.items.map((item) => `${item.quantity} ${item.unit} ${item.name}`),
    ].join('\n');
}
