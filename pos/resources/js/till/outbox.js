import { run } from './db.js';

const all = (db) => run(db, 'outbox', 'readonly', (s) => s.getAll()); // getAll returns in seq (insertion) order

export const createOutbox = (db) => ({
    // Idempotent: a key already stored is left untouched.
    add: (sale) => new Promise((resolve, reject) => {
        const tx = db.transaction('outbox', 'readwrite');
        const store = tx.objectStore('outbox');
        const found = store.index('key').count(sale.key);
        found.onsuccess = () => {
            if (!found.result) store.add({ ...sale, status: 'unsent', reason: null, created_at: sale.created_at ?? new Date().toISOString() });
        };
        tx.oncomplete = () => resolve();
        tx.onerror = tx.onabort = () => reject(tx.error);
    }),
    oldest: async () => (await all(db)).find((r) => r.status === 'unsent') ?? null,
    unsent: async () => (await all(db)).filter((r) => r.status === 'unsent'),
    rejected: async () => (await all(db)).filter((r) => r.status === 'rejected'),
    markSent: (key) => run(db, 'outbox', 'readwrite', (s) => s.index('key').getKey(key).addEventListener('success', (e) => {
        if (e.target.result !== undefined) s.delete(e.target.result);
    })),
    markRejected: (key, reason) => run(db, 'outbox', 'readwrite', (s) => s.index('key').get(key).addEventListener('success', (e) => {
        if (e.target.result) s.put({ ...e.target.result, status: 'rejected', reason });
    })),
    // The Kasir clears a rejected sale off the device; an unsent one is never removed this way.
    dismissRejected: (key) => run(db, 'outbox', 'readwrite', (s) => s.index('key').openCursor(key).addEventListener('success', (e) => {
        if (e.target.result?.value.status === 'rejected') e.target.result.delete();
    })),
    counts: async () => {
        const rows = await all(db);
        const rejected = rows.filter((r) => r.status === 'rejected').length;
        return { unsent: rows.length - rejected, rejected };
    },
    unsentQtyByProduct: async () => {
        const qty = new Map();
        for (const r of await all(db)) {
            if (r.status !== 'unsent') continue;
            for (const p of r.products) qty.set(p.product_id, (qty.get(p.product_id) ?? 0) + p.base_quantity);
        }
        return qty;
    },
});
