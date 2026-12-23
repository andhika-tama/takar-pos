// Shared steps for the till specs. Text is the Indonesian the Kasir sees (lang/id.json).
import { expect } from '@playwright/test';
import { php } from './env.js';

export const KASIR = { username: 'kasir', password: 'kasir-e2e-pass' };
export const KASIR_2 = { username: 'kasir2', password: 'kasir2-e2e-pass' };
export const OWNER = { username: 'owner', password: 'owner-e2e-pass' };

export async function signIn(page, who = KASIR) {
    await page.goto('/login');
    await page.getByLabel('Nama pengguna').fill(who.username);
    await page.getByLabel('Kata sandi', { exact: true }).fill(who.password);
    await page.getByRole('button', { name: 'Masuk' }).click();
    await page.waitForURL(who === OWNER ? '**/' : '**/pos');
}

/** The till is up, and the service worker holds it and every file it loads, so it can open offline. */
export async function tillReady(page) {
    await expect(product(page, 'Teh Botol')).toBeVisible(); // drawn by Alpine, so the till script runs
    // expect.poll, not waitForFunction: waitForFunction takes the promise an async function returns as truthy at once.
    await expect.poll(() => page.evaluate(async () => {
        const files = [...document.querySelectorAll('script[src], link[rel=stylesheet]')].map((el) => el.src || el.href);
        const kept = await Promise.all(['/pos', ...files].map((url) => caches.match(url)));
        return kept.every(Boolean);
    }), { timeout: 20_000 }).toBe(true);
}

/** A Tunai sale paid exactly, from the product list on a phone. Returns the receipt number on the done view. timeout: for the answer. */
export async function sell(page, names = ['Teh Botol'], timeout = 5000) {
    for (const name of names) await product(page, name).click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    await page.getByRole('button', { name: 'Selesai', exact: true }).click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible({ timeout });
    const number = (await page.locator('[x-text="done?.number"]').textContent()).trim();
    await page.waitForTimeout(500); // the till ignores this button for a moment, against a double tap on Selesai
    await page.getByRole('button', { name: 'Transaksi baru' }).click();
    await page.waitForTimeout(500); // and then the products, against a double tap on Transaksi baru
    return number;
}

/** The product row's add button (its name is the first text in it). */
export const product = (page, name) => page.locator('[data-product-list] li button').filter({ hasText: name }).first();

/** The cart bar's item count (phones): the role=status inside its button. */
export const cartBar = (page) => page.locator('[role=status]').filter({ hasText: / barang$/ });

/** The checkout keys in this device's outbox, oldest first, with their status. */
export const outbox = (page) => page.evaluate(() => new Promise((resolve, reject) => {
    const open = indexedDB.open('takar-till', 1);
    open.onerror = () => reject(open.error);
    open.onsuccess = () => {
        const get = open.result.transaction('outbox').objectStore('outbox').getAll();
        get.onsuccess = () => {
            resolve(get.result.map((r) => ({ key: r.key, status: r.status })));
            open.result.close();
        };
    };
}));

/** Waits until this device's outbox is empty (every sale sent). */
export const drained = (page, timeout = 30_000) => expect.poll(async () => (await outbox(page)).length, { timeout }).toBe(0);

/** Every checkout key the server has recorded. */
export const serverKeys = () => php("DB::table('sales')->pluck('checkout_key')");

/** Each key recorded exactly once on the server. */
export function expectRecordedOnce(keys, recorded) {
    for (const key of keys) expect(recorded.filter((k) => k === key), key).toHaveLength(1);
}
