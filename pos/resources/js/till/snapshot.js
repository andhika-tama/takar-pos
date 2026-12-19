import { run } from './db.js';

export const saveSnapshot = (db, snapshot) => run(db, 'snapshot', 'readwrite', (s) => s.put(snapshot, 'latest'));

export const loadSnapshot = async (db) => (await run(db, 'snapshot', 'readonly', (s) => s.get('latest'))) ?? null;

// D16: ask the browser not to evict the till's data. False means the till shows a warning.
export const requestPersistence = async () => {
    const storage = globalThis.navigator?.storage;
    if (!storage?.persist) return false;
    return (await storage.persisted?.()) || (await storage.persist());
};
