import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { IDBFactory } from 'fake-indexeddb';
import { openTillDb } from '../../resources/js/till/db.js';
import { createOutbox } from '../../resources/js/till/outbox.js';
import { saveSnapshot, loadSnapshot, requestPersistence } from '../../resources/js/till/snapshot.js';

let factory;
beforeEach(() => { factory = new IDBFactory(); });

const sale = (key, products = [{ product_id: 1, base_quantity: 2 }]) => ({ key, body: { checkout_key: key }, products });
const open = async () => { const db = await openTillDb(factory); return { db, outbox: createOutbox(db) }; };

test('add then oldest is FIFO; markSent removes', async () => {
    const { outbox } = await open();
    await outbox.add(sale('b'));
    await outbox.add(sale('a'));
    assert.equal((await outbox.oldest()).key, 'b');
    await outbox.markSent('b');
    assert.equal((await outbox.oldest()).key, 'a');
    await outbox.markSent('a');
    assert.equal(await outbox.oldest(), null);
});

test('adding the same key twice keeps the first record', async () => {
    const { outbox } = await open();
    await outbox.add({ ...sale('a'), body: { v: 1 } });
    await outbox.add({ ...sale('a'), body: { v: 2 } });
    assert.deepEqual(await outbox.counts(), { unsent: 1, rejected: 0 });
    assert.equal((await outbox.oldest()).body.v, 1);
});

test('rejected stays with reason, is skipped by oldest and unsent quantities', async () => {
    const { outbox } = await open();
    await outbox.add(sale('a', [{ product_id: 1, base_quantity: 3 }]));
    await outbox.add(sale('b', [{ product_id: 1, base_quantity: 5 }, { product_id: 2, base_quantity: 1 }]));
    await outbox.markRejected('a', 'price_changed');
    assert.equal((await outbox.oldest()).key, 'b');
    assert.deepEqual(await outbox.counts(), { unsent: 1, rejected: 1 });
    const rejected = await outbox.rejected();
    assert.deepEqual(rejected.map((r) => [r.key, r.status, r.reason]), [['a', 'rejected', 'price_changed']]);
    assert.deepEqual([...(await outbox.unsentQtyByProduct())], [[1, 5], [2, 1]]);
});

test('dismissRejected removes a rejected sale from the device and never an unsent one', async () => {
    const { outbox } = await open();
    await outbox.add(sale('a'));
    await outbox.add(sale('b'));
    await outbox.markRejected('a', 'price_mismatch');
    await outbox.dismissRejected('b'); // unsent: kept, it still has to reach the server
    await outbox.dismissRejected('a');
    await outbox.dismissRejected('missing');
    assert.deepEqual(await outbox.counts(), { unsent: 1, rejected: 0 });
    assert.deepEqual(await outbox.rejected(), []);
    assert.equal((await outbox.oldest()).key, 'b');
});

test('unsent quantities sum per product across sales', async () => {
    const { outbox } = await open();
    await outbox.add(sale('a', [{ product_id: 1, base_quantity: 3 }]));
    await outbox.add(sale('b', [{ product_id: 1, base_quantity: 24 }]));
    assert.equal((await outbox.unsentQtyByProduct()).get(1), 27);
});

test('outbox and snapshot survive close and reopen', async () => {
    let { db, outbox } = await open();
    await outbox.add({ ...sale('a'), receipt: { total: 7000 } });
    await saveSnapshot(db, { generated_at: 'x' });
    db.close();
    ({ db, outbox } = await open());
    assert.deepEqual((await outbox.oldest()).receipt, { total: 7000 });
    assert.equal((await loadSnapshot(db)).generated_at, 'x');
});

test('snapshot save replaces; load is null when empty', async () => {
    const { db } = await open();
    assert.equal(await loadSnapshot(db), null);
    await saveSnapshot(db, { generated_at: '1' });
    await saveSnapshot(db, { generated_at: '2' });
    assert.equal((await loadSnapshot(db)).generated_at, '2');
});

test('requestPersistence: already persisted, granted, refused, unsupported', async (t) => {
    const real = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    t.after(() => Object.defineProperty(globalThis, 'navigator', real)); // later tests see the real navigator
    const stub = (storage) => Object.defineProperty(globalThis, 'navigator', { value: { storage }, configurable: true });
    stub({ persisted: async () => true, persist: async () => false });
    assert.equal(await requestPersistence(), true);
    stub({ persisted: async () => false, persist: async () => true });
    assert.equal(await requestPersistence(), true);
    stub({ persisted: async () => false, persist: async () => false });
    assert.equal(await requestPersistence(), false);
    stub(undefined);
    assert.equal(await requestPersistence(), false);
});
