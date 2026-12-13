// The till's product search (SELL-10): the category buttons, then every typed word in the name, or a unit's exact barcode.

export function filterProducts(products, { query = '', categoryId = null }) {
    const typed = query.trim();
    const words = typed.toLowerCase().split(/\s+/).filter(Boolean);
    return products.filter((p) => (categoryId === null || p.category_id === categoryId)
        && (words.every((w) => p.name.toLowerCase().includes(w)) || p.units.some((u) => u.barcode !== null && u.barcode === typed)));
}
