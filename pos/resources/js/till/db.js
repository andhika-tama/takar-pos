// Tiny promise layer over raw IndexedDB: one database, a single-record snapshot store and the outbox.
export const openTillDb = (factory = globalThis.indexedDB) => new Promise((resolve, reject) => {
    const req = factory.open('takar-till', 1);
    req.onupgradeneeded = () => {
        const db = req.result;
        db.createObjectStore('snapshot');
        db.createObjectStore('outbox', { keyPath: 'seq', autoIncrement: true }).createIndex('key', 'key', { unique: true });
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error);
});

// Runs fn(store) in one transaction; resolves with fn's request result once the transaction commits.
export const run = (db, name, mode, fn) => new Promise((resolve, reject) => {
    const tx = db.transaction(name, mode);
    let result;
    const r = fn(tx.objectStore(name));
    if (r) r.onsuccess = () => { result = r.result; };
    tx.oncomplete = () => resolve(result);
    tx.onerror = tx.onabort = () => reject(tx.error);
});
