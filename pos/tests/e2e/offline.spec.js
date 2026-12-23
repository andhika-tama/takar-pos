// Task 31: OFF-1, OFF-3, OFF-13, SELL-10, SELL-11, SC-2, SC-3, SC-15, Review Focus 3, and the Task 29 browser carries.
import { chromium, expect, test } from '@playwright/test';
import { artisan, BASE_URL, LOCAL, php } from './env.js';
import { cartBar, drained, expectRecordedOnce, KASIR_2, OWNER, outbox, product, sell, serverKeys, signIn, tillReady } from './till.js';

const PHONE = { width: 360, height: 740 };
const SMALL = { width: 360, height: 560 }; // REDESIGN.md 7.1: the hard minimum for SELL-10

/** A browser profile on disk, so closing and reopening keeps IndexedDB, the service worker and its cache. */
const device = (dir, options = {}) => chromium.launchPersistentContext(dir, { baseURL: BASE_URL, viewport: PHONE, ignoreHTTPSErrors: true, ...options });

const status = (page) => page.locator('header [role=status] > span:visible');

test('OFF-1, SC-3: five sales made offline reach the server once each when the network returns', async ({ page, context }) => {
    await signIn(page);
    await tillReady(page);
    const before = (await serverKeys()).length;

    await context.setOffline(true);
    for (const names of [['Teh Botol'], ['Indomie Goreng', 'Gula 1kg'], ['Produk 01'], ['Teh Botol', 'Teh Botol'], ['Produk 02']]) {
        expect(await sell(page, names)).toMatch(/^OFF-[0-9A-F]{8}$/);
    }
    await expect(status(page)).toHaveText('Offline · 5 belum terkirim');
    const keys = (await outbox(page)).map((s) => s.key);
    expect(keys).toHaveLength(5);

    await context.setOffline(false);
    await drained(page);
    await expect(status(page)).toHaveText('Online');
    const recorded = await serverKeys();
    expectRecordedOnce(keys, recorded);
    expect(recorded).toHaveLength(before + 5);
});

test('OFF-3: unsent sales survive closing and reopening the browser', async ({}, testInfo) => {
    const dir = testInfo.outputPath('profile');
    let browser = await device(dir);
    let page = browser.pages()[0];
    await signIn(page);
    await tillReady(page);
    await browser.setOffline(true);
    await sell(page, ['Teh Botol']);
    await sell(page, ['Gula 1kg']);
    const keys = (await outbox(page)).map((s) => s.key);
    await browser.close();

    browser = await device(dir, { offline: true });
    page = browser.pages()[0];
    await page.goto('/pos');
    await expect(product(page, 'Teh Botol')).toBeVisible();
    await expect(status(page)).toHaveText('Offline · 2 belum terkirim');
    expect((await outbox(page)).map((s) => s.key)).toEqual(keys);

    await browser.setOffline(false);
    await drained(page);
    expectRecordedOnce(keys, await serverKeys());
    await browser.close();
});

test('SC-15, OFF-13: after a restart with no network and no session, the till opens from cache and sells; sign-in sends it', async ({}, testInfo) => {
    const dir = testInfo.outputPath('profile');
    let browser = await device(dir);
    let page = browser.pages()[0];
    await signIn(page);
    await tillReady(page);
    await browser.close();

    browser = await device(dir, { offline: true });
    await browser.clearCookies(); // the session is gone as well
    page = browser.pages()[0];
    await page.goto('/pos');
    await expect(page).toHaveURL(/\/pos$/);
    expect(await sell(page, ['Indomie Goreng'])).toMatch(/^OFF-/);
    const [{ key }] = await outbox(page);

    // Syncing needs a valid session: back online the till asks to sign in again and keeps the sale.
    await browser.setOffline(false);
    await expect(status(page)).toHaveText('Masuk lagi · 1 belum terkirim');
    expect(await outbox(page)).toHaveLength(1);
    await signIn(page);
    await drained(page);
    expectRecordedOnce([key], await serverKeys());
    await browser.close();
});

test('OFF-1: a network that hangs (lie-fi) does not hold the till: it opens from cache after 3 s and still sells', async ({ page, context }) => {
    test.setTimeout(90_000);
    await signIn(page);
    await tillReady(page);
    // Every request to the server hangs except the API: the page, its CSS and scripts (Alpine), the checkout.
    const hung = [];
    await context.route((url) => !url.pathname.startsWith('/api/'), (route) => void hung.push(new URL(route.request().url()).pathname));
    const started = Date.now();
    await page.goto('/pos');
    await expect(product(page, 'Teh Botol')).toBeVisible(); // drawn by Alpine: the styles and scripts came from the cache
    expect(Date.now() - started).toBeLessThan(6000);
    expect(hung).toContain('/pos'); // the shell came from the cache, not the network
    // The checkout hangs too: after its 20 s timeout the sale completes on the device, and the sync (not hung) sends it.
    expect(await sell(page, ['Gula 1kg'], 30_000)).toMatch(/^OFF-/);
    await drained(page);
    await context.unrouteAll({ behavior: 'ignoreErrors' });
});

test('a sign-in on a slow link gets a fresh till, never the copy kept for the Kasir before', async ({ page, context }) => {
    await signIn(page);
    await tillReady(page);
    await page.getByRole('button', { name: 'Menu' }).click();
    await page.getByRole('button', { name: 'Keluar' }).click();
    await page.waitForURL('**/login');
    await context.route(/\/pos$/, async (route) => { // GET /pos takes 4 s, more than the 3 s the kept shell waits
        await new Promise((resolve) => setTimeout(resolve, 4000));
        await route.continue().catch(() => {});
    });
    await signIn(page, KASIR_2);
    await expect(page.locator('header')).toContainText('Kasir Dua');
    expect(await sell(page, ['Gula 1kg'])).toMatch(/^TRX-/);
    expect(await php("DB::table('sales')->join('users', 'users.id', 'cashier_id')->orderByDesc('sales.id')->value('username')")).toBe('kasir2');
    await context.unrouteAll({ behavior: 'ignoreErrors' });
});

test('OFF-1, OFF-7: a till never opened on this device says to connect once first; other pages offline need a connection', async ({ page, context }) => {
    await page.goto('/login'); // the sign-in page installs the service worker, which keeps /offline
    await expect.poll(() => page.evaluate(async () => !!(await caches.match('/offline')))).toBe(true);
    await context.setOffline(true);

    await page.goto('/pos');
    await expect(page.getByText(/sambungkan internet sekali/i)).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Tidak ada koneksi' })).toBeVisible();

    await page.goto('/sales');
    await expect(page.getByRole('heading', { name: 'Tidak ada koneksi' })).toBeVisible();
});

test.describe('D15: plain HTTP on a shop address', () => {
    test.skip(!LOCAL, 'the compose stack only answers HTTPS');
    test.use({ baseURL: 'http://takar.test:8001' }); // playwright.config.js maps takar.test to 127.0.0.1

    test('the till warns that offline selling, camera and Bluetooth need HTTPS, and still sells online', async ({ page }) => {
        await signIn(page);
        await expect(product(page, 'Teh Botol')).toBeVisible();
        expect(await page.evaluate(() => [window.isSecureContext, 'serviceWorker' in navigator])).toEqual([false, false]);
        await expect(status(page)).toHaveText('Offline mati: buka lewat https');
        await page.locator('header button[popovertarget=till-status]').click();
        await expect(page.getByText(/Halaman ini tidak dibuka lewat HTTPS/)).toBeVisible();
        await page.keyboard.press('Escape');
        expect(await sell(page, ['Gula 1kg'])).toMatch(/^TRX-/);
    });

    for (const stores of [true, false]) {
        test(`the session ends and the Kasir signs in in another tab: a sale ${stores ? 'kept on the device' : 'nobody could keep'} is sent, once`, async ({ page, context }) => {
            if (!stores) await page.addInitScript(() => { indexedDB.open = () => { throw new Error('no storage'); }; });
            await signIn(page);
            await product(page, 'Gula 1kg').click();
            await page.getByRole('button', { name: /^Bayar Rp/ }).click();
            await page.getByRole('button', { name: 'Uang pas' }).click();
            const before = (await serverKeys()).length;
            php("DB::table('sessions')->delete()");
            const finish = page.getByRole('button', { name: 'Selesai', exact: true });
            await finish.click();
            await expect(status(page)).toContainText('Offline mati');
            if (stores) await expect(page.getByText('Penjualan selesai')).toBeVisible();
            else await expect(page.getByRole('alert').filter({ hasText: 'Sesi sudah habis' })).toBeVisible();
            expect(await serverKeys()).toHaveLength(before);

            const tab = await context.newPage();
            await signIn(tab);
            await tab.close();
            if (stores) {
                await page.getByRole('button', { name: 'Menu kasir' }).click();
                await page.locator('#till-menu').getByRole('button', { name: /Perbarui/ }).click();
                await drained(page);
            } else {
                await finish.click();
                await expect(page.getByText('Penjualan selesai')).toBeVisible();
            }
            expect(await serverKeys()).toHaveLength(before + 1);
        });
    }
});

test.describe('Review Focus 3: the till reloaded', () => {
    test('mid-sale: the cart comes back cleanly empty and nothing was recorded', async ({ page }) => {
        await signIn(page);
        await tillReady(page);
        const before = (await serverKeys()).length;
        await product(page, 'Teh Botol').click();
        await product(page, 'Gula 1kg').click();
        await page.getByRole('button', { name: /^Bayar Rp/ }).click();
        await page.reload();
        await expect(product(page, 'Teh Botol')).toBeVisible();
        await expect(page.getByRole('button', { name: /^Bayar Rp/ })).toBeHidden();
        expect(await outbox(page)).toEqual([]);
        expect(await serverKeys()).toHaveLength(before);
    });

    test('after queueing, and again when the answer to its sync was lost: sent once, never lost', async ({ page, context }) => {
        await signIn(page);
        await tillReady(page);
        const before = (await serverKeys()).length;
        await context.setOffline(true);
        await sell(page, ['Produk 03']);
        const queued = await outbox(page);
        await page.reload();
        await expect(product(page, 'Teh Botol')).toBeVisible();
        expect(await outbox(page)).toEqual(queued);

        // The server records the first sync, but its answer never arrives; the till is reloaded before it retries.
        let lost = false;
        await page.route('**/api/sync/sales', async (route) => {
            if (lost) return route.continue();
            await route.fetch(); // the server records the sale...
            lost = true;
            await route.abort(); // ...and the till never hears it
        });
        await context.setOffline(false);
        await expect.poll(() => lost).toBe(true);
        await page.reload();
        await drained(page);
        const recorded = await serverKeys();
        expectRecordedOnce([queued[0].key], recorded);
        expect(recorded).toHaveLength(before + 1);
    });
});

test.describe('SELL-10, SELL-11: the till at 360 px', () => {
    test.use({ viewport: SMALL });

    test('a 30-line cart keeps the total, change and pay buttons on screen', async ({ page }) => {
        await signIn(page);
        await tillReady(page);
        for (let i = 1; i <= 30; i++) await product(page, `Produk ${String(i).padStart(2, '0')}`).click();
        await cartBar(page).click(); // the cart bar opens the cart
        await expect(page.getByRole('heading', { name: 'Keranjang · 30 barang' })).toBeVisible();
        await expect(page.locator('aside').getByText('Total', { exact: true }).filter({ visible: true })).toBeInViewport();
        await expect(page.locator('aside').getByRole('button', { name: 'Bayar', exact: true })).toBeInViewport();
        await page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }).click();
        await page.getByRole('button', { name: 'Uang pas' }).click();
        await expect(page.getByText('Kembalian')).toBeInViewport();
        await expect(page.getByRole('button', { name: 'Selesai', exact: true })).toBeInViewport();
        await expect(page.locator('aside').getByText('Total', { exact: true }).filter({ visible: true })).toBeInViewport();
    });

    test('a three-item cash sale needs no scrolling, and every till target is at least 44 × 44 px', async ({ page }) => {
        await signIn(page);
        await tillReady(page);
        const tap = async (locator) => {
            await expect(locator).toBeInViewport({ ratio: 1 });
            await locator.click();
        };
        await targetsAtLeast44(page);
        for (const name of ['Gula 1kg', 'Indomie Goreng', 'Produk 01']) await tap(product(page, name)); // the top of the list
        await cartBar(page).click();
        await targetsAtLeast44(page);
        await tap(page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }));
        await targetsAtLeast44(page);
        await tap(page.getByRole('button', { name: 'Uang pas' }));
        await expect(page.getByText('Kembalian')).toBeInViewport();
        await tap(page.getByRole('button', { name: 'Selesai', exact: true }));
        await expect(page.getByText('Penjualan selesai')).toBeInViewport();
        await targetsAtLeast44(page);
        expect(await page.evaluate(() => [document.scrollingElement.scrollTop, document.scrollingElement.scrollHeight <= innerHeight])).toEqual([0, true]);
    });

    test('OFF-11: the short status in the cart header still shows the unsent count', async ({ page, context }) => {
        await signIn(page);
        await tillReady(page);
        await context.setOffline(true);
        await sell(page, ['Produk 09']);
        await product(page, 'Produk 09').click();
        await cartBar(page).click();
        const figures = page.locator('header [role=status] span[aria-hidden=true]:visible');
        await expect(figures).toHaveText('1', { useInnerText: true });
        await context.setOffline(false);
        await drained(page);
    });

    test('KasirMenu and KasirPerangkat: "Perbarui" says how it went, the menu opens the sales, "Kirim sekarang" waits for the connection', async ({ page, context }) => {
        await signIn(page);
        await tillReady(page);
        await page.getByRole('button', { name: 'Menu kasir' }).click();
        const menu = page.locator('#till-menu');
        await menu.getByRole('button', { name: /Perbarui/ }).click();
        await expect(menu.getByText('Data barang sudah diperbarui.')).toBeVisible();
        const sound = menu.getByRole('switch', { name: /Suara scan/ });
        await expect(sound).toHaveAttribute('aria-checked', 'true');
        await sound.click();
        await expect(sound).toHaveAttribute('aria-checked', 'false');
        await page.keyboard.press('Escape');

        await context.setOffline(true);
        await sell(page, ['Produk 09']);
        await page.getByRole('button', { name: 'Menu kasir' }).click();
        await menu.getByRole('button', { name: /Perbarui/ }).click();
        await expect(menu.getByText('Gagal memperbarui. Periksa koneksi.')).toBeVisible();
        await targetsAtLeast44(page, '#till-menu');
        await menu.getByRole('button', { name: /Penjualan di HP ini/ }).click();
        const sheet = page.locator('#till-status');
        await expect(menu).toBeHidden();
        await expect(sheet.getByText(/^1 barang · Tunai · /)).toBeVisible();
        await expect.poll(() => sheet.evaluate((el) => el.contains(document.activeElement))).toBe(true);
        await expect(sheet.getByRole('button', { name: 'Kirim sekarang' })).toBeDisabled();
        await expect(sheet.getByText('Ini butuh koneksi. Coba lagi saat online.')).toBeVisible();
        await context.setOffline(false);
        await drained(page);
    });

    test('at 360 × 560 "Kirim sekarang" is in sight, the last sale scrolls clear of it, and focus stays in the sheet after "Hapus"', async ({ page, context }) => {
        await page.setViewportSize({ width: 360, height: 560 });
        await signIn(page);
        await tillReady(page);
        await context.setOffline(true);
        for (let i = 0; i < 3; i++) await sell(page, ['Produk 10']);
        await page.locator('header button[popovertarget=till-status]').click();
        const sheet = page.locator('#till-status');
        const send = sheet.getByRole('button', { name: 'Kirim sekarang' });
        await expect(send).toBeInViewport({ ratio: 1 });
        expect(await sheet.evaluate((el) => el.scrollTop)).toBe(0);
        const last = sheet.locator('ul li:visible').last();
        await last.evaluate((el) => el.scrollIntoView({ block: 'end' }));
        const [row, footer] = [await last.boundingBox(), await send.boundingBox()];
        expect(row.y + row.height).toBeLessThanOrEqual(footer.y);

        await page.evaluate(() => new Promise((resolve) => {
            const open = indexedDB.open('takar-till');
            open.onsuccess = () => {
                const store = open.result.transaction('outbox', 'readwrite').objectStore('outbox');
                store.getAll().onsuccess = (e) => { store.put({ ...e.target.result[0], status: 'rejected', reason: 'price_mismatch' }).onsuccess = () => { open.result.close(); resolve(); }; };
            };
        }));
        await page.keyboard.press('Escape');
        await page.locator('header button[popovertarget=till-status]').click();
        await sheet.getByRole('button', { name: 'Hapus dari perangkat' }).click();
        await sheet.getByRole('button', { name: 'Hapus', exact: true }).click();
        await expect(sheet.getByRole('heading', { name: 'Penjualan di HP ini' })).toBeFocused();
        await context.setOffline(false);
        await drained(page);
    });

    test('at 360 × 560 the goods that left the cart stay named after the menu closes, and cover nothing to pay with', async ({ page }) => {
        await page.setViewportSize({ width: 360, height: 560 });
        await signIn(page);
        await tillReady(page);
        await product(page, 'Produk 12').click();
        await product(page, 'Teh Botol').click();
        const off = (at) => php(`DB::table('products')->where('name', 'Produk 12')->update(['deactivated_at' => ${at}])`);
        off('now()');
        try {
            await page.getByRole('button', { name: 'Menu kasir' }).click();
            const menu = page.locator('#till-menu');
            await menu.getByRole('button', { name: /Perbarui/ }).click();
            await expect(menu.getByText('Data barang diperbarui. Ada barang yang keluar dari keranjang.')).toBeVisible();
            await page.waitForTimeout(7000); // longer than any toast's own time
            await menu.getByRole('button', { name: 'Tutup' }).click();

            const warning = page.getByRole('alert').filter({ hasText: 'Produk 12' });
            await expect(warning).toBeInViewport({ ratio: 1 });
            const clear = async (below) => {
                await expect(below).toBeInViewport({ ratio: 1 });
                const [top, under] = [await warning.boundingBox(), await below.boundingBox()];
                expect(top.y + top.height).toBeLessThanOrEqual(under.y);
            };
            await clear(page.getByRole('button', { name: /^Bayar Rp/ }));
            await page.getByRole('button', { name: /^Bayar Rp/ }).click();
            const total = page.locator('aside [aria-live=polite]:visible').first();
            const finishButton = page.locator('aside').getByRole('button', { name: /^(Selesai|Uang sudah masuk)$/ });
            await clear(total);
            await clear(finishButton);
            await page.getByRole('button', { name: 'QRIS' }).click();
            await clear(total);
            await clear(finishButton);
            await warning.getByRole('button', { name: 'Tutup' }).click();
            await expect(warning).toBeHidden();
        } finally {
            off('null');
        }
    });

    test('Task 29: the status sheet fits at 360 px', async ({ page, context }) => {
        await signIn(page);
        await tillReady(page);
        await context.setOffline(true);
        for (let i = 0; i < 3; i++) await sell(page, ['Produk 04']);
        await page.locator('header button[popovertarget=till-status]').click();
        const sheet = page.locator('#till-status');
        await expect(sheet.getByRole('heading', { name: 'Penjualan di HP ini' })).toBeVisible();
        const box = await sheet.boundingBox();
        expect(box.x).toBeGreaterThanOrEqual(0);
        expect(box.x + box.width).toBeLessThanOrEqual(SMALL.width);
        expect(box.height).toBeLessThanOrEqual(SMALL.height);
        expect(await sheet.evaluate((el) => el.scrollWidth <= el.clientWidth)).toBe(true);
        await expect(sheet.getByRole('button', { name: 'Tutup' })).toBeInViewport();
        await targetsAtLeast44(page, '#till-status');
        await context.setOffline(false);
        await drained(page);
    });
});

/** Every visible control in the till (or in `scope`) is at least 44 × 44 px; a checkbox counts by its label. */
async function targetsAtLeast44(page, scope = 'body') {
    const small = await page.locator(scope).evaluate((root) => [...root.querySelectorAll('button, a[href], input, select, textarea')]
        .map((el) => (el.type === 'checkbox' ? el.closest('label') : el))
        .filter((el) => el.checkVisibility() && el.closest('[popover]:not(:popover-open)') === null)
        .map((el) => [el.textContent.trim() || el.getAttribute('aria-label') || el.outerHTML.slice(0, 60), el.getBoundingClientRect()])
        .filter(([, r]) => r.width < 44 || r.height < 44)
        .map(([name, r]) => `${name} ${Math.round(r.width)}×${Math.round(r.height)}`));
    expect(small).toEqual([]);
}

test.describe('Task 29 on one device', () => {
    test('two till tabs send each queued sale once (Web Lock)', async ({ context }) => {
        const a = await context.newPage();
        await signIn(a);
        await tillReady(a);
        const b = await context.newPage();
        await b.goto('/pos');
        await tillReady(b);
        const before = (await serverKeys()).length;

        await context.setOffline(true);
        for (let i = 0; i < 3; i++) await sell(a, ['Produk 05']);
        for (let i = 0; i < 2; i++) await sell(b, ['Produk 06']);
        const keys = (await outbox(a)).map((s) => s.key);
        expect(keys).toHaveLength(5);

        const posted = [];
        context.on('request', (request) => {
            if (request.url().endsWith('/api/sync/sales')) posted.push(request.postDataJSON().checkout_key);
        });
        await context.setOffline(false);
        await drained(a);
        await expect.poll(() => posted.length).toBe(5);
        await drained(b);
        await a.waitForTimeout(3000); // both loops have had time to send anything twice
        expect(posted.toSorted()).toEqual(keys.toSorted());
        const recorded = await serverKeys();
        expectRecordedOnce(keys, recorded);
        expect(recorded).toHaveLength(before + 5);
    });

    test('sign-out is refused while a sale is unsent, and goes through once it is sent', async ({ page, context }) => {
        await signIn(page);
        await tillReady(page);
        await context.setOffline(true);
        await sell(page, ['Produk 07']);
        await page.getByRole('button', { name: 'Menu' }).click();
        await page.getByRole('button', { name: 'Keluar' }).click();
        await expect(page.getByText('Keluar tidak bisa: 1 transaksi belum terkirim.')).toBeVisible();
        await expect(page).toHaveURL(/\/pos$/);

        await context.setOffline(false);
        await drained(page);
        await page.getByRole('button', { name: 'Keluar' }).click();
        await page.waitForURL('**/login');
    });

    test('Ruling M4-10: the tutup kasir count is refused while a sale is unsent, and goes on to the confirm once it is sent', async ({ page, context }) => {
        await signIn(page);
        await tillReady(page);
        await context.setOffline(true);
        await sell(page, ['Produk 08']);
        // Block the sync first: the till sends the moment the browser is online again, and a request already in flight would get through.
        await context.route('**/api/sync/sales', (route) => route.abort());
        await context.setOffline(false);
        // Online again, but the sale cannot reach the server yet, so it stays unsent while the closing page is open.
        expect(await outbox(page)).toHaveLength(1);

        const lockCount = async () => {
            await page.goto('/closing');
            await page.getByLabel('Modal awal').fill('0');
            await page.getByLabel('Uang di laci (dihitung)').fill('50000');
            await page.getByRole('button', { name: 'Kunci hitungan' }).click();
        };
        await lockCount();
        await expect(page.getByText('Tutup kasir belum bisa: 1 transaksi belum terkirim. Sambungkan internet dan tunggu sampai terkirim.')).toBeVisible();
        await expect(page.getByRole('dialog')).toHaveCount(0);

        await context.unroute('**/api/sync/sales');
        await page.goto('/pos');
        await drained(page);
        await lockCount();
        const sheet = page.getByRole('dialog', { name: 'Kunci hitungan?' });
        await expect(sheet).toBeVisible();
        await expect(page.getByText(/^Tutup kasir belum bisa/)).toBeHidden();
        await sheet.getByRole('button', { name: 'Kembali' }).click(); // the e2e database stays without a closing
        await expect(sheet).toHaveCount(0);
    });

    test('OFF-7: sign-out offline with nothing unsent says it needs a connection instead of the browser error page', async ({ page, context }) => {
        await signIn(page);
        await tillReady(page);
        await context.setOffline(true);
        await page.getByRole('button', { name: 'Menu' }).click();
        await page.getByRole('button', { name: 'Keluar' }).click();
        await expect(page.getByText('Ini butuh koneksi. Coba lagi saat online.')).toBeVisible();
        await expect(page).toHaveURL(/\/pos$/);
        await expect(product(page, 'Teh Botol')).toBeAttached(); // still the till, not a network error page

        await context.setOffline(false);
        await page.getByRole('button', { name: 'Menu' }).click(); // the refusal closed the menu, to be seen
        await page.getByRole('button', { name: 'Keluar' }).click();
        await page.waitForURL('**/login');
    });
});

test('SC-2: 100 sales on 2 devices with 10 network cuts; every sale is recorded once and the ledger matches stock', async ({ browser }) => {
    test.setTimeout(600_000);
    const before = (await serverKeys()).length;
    const devices = await Promise.all([0, 1].map(async () => {
        const context = await browser.newContext({ viewport: PHONE });
        const page = await context.newPage();
        await signIn(page);
        await tillReady(page);
        return { context, page };
    }));

    // Each device makes 50 sales and cuts its network 5 times, for 5 sales each time; both run at once.
    const run = async ({ context, page }, d) => {
        for (let i = 0; i < 50; i++) {
            if (i % 10 === 2) await context.setOffline(true);
            if (i % 10 === 7) await context.setOffline(false);
            await sell(page, [['Teh Botol', 'Indomie Goreng', 'Gula 1kg', `Produk ${String(10 + d).padStart(2, '0')}`][i % 4], 'Teh Botol']);
        }
    };
    await Promise.all(devices.map(run));
    for (const { page } of devices) await drained(page, 120_000);

    expect(await serverKeys()).toHaveLength(before + 100);
    artisan('stock:verify'); // throws when it exits 1: a product's on-hand differs from its ledger sum
    for (const { context } of devices) await context.close();
});

test('RCPT-4: when the browser blocks the new tab, the same tab goes to WhatsApp', async ({ page, context }) => {
    await page.route('https://wa.me/**', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: 'wa' }));
    await page.addInitScript(() => { window.open = () => null; });
    await signIn(page);
    await tillReady(page);
    await context.setOffline(true);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    await page.getByRole('button', { name: 'Selesai', exact: true }).click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    await page.getByRole('button', { name: 'Kirim WA' }).first().click();
    const sheet = page.getByRole('dialog', { name: 'Kirim struk lewat WA' });
    await sheet.getByRole('button', { name: 'Buka WhatsApp' }).click();
    await page.waitForURL(/^https:\/\/wa\.me\//);
});

test('RCPT-4: an offline sale is shared by WhatsApp with "belum terkirim", and the number is not kept', async ({ page, context }) => {
    const bodies = [];
    page.on('request', (r) => bodies.push(`${r.url()} ${r.postData() ?? ''}`));
    await page.addInitScript(() => { window.opened = []; window.win = { opener: 'set' }; window.open = (url) => { window.opened.push(url); return window.win; }; }); // captured, not followed
    await signIn(page);
    await tillReady(page);
    await context.setOffline(true);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    await page.getByRole('button', { name: 'Selesai', exact: true }).click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();

    await page.getByRole('button', { name: 'Kirim WA' }).first().click();
    const sheet = page.getByRole('dialog', { name: 'Kirim struk lewat WA' });
    await sheet.getByLabel('Nomor WA pembeli').fill('12345');
    await sheet.getByRole('button', { name: 'Buka WhatsApp' }).click();
    await expect(sheet.getByText('Masukkan nomor HP yang benar')).toBeVisible();
    expect(await page.evaluate(() => window.opened)).toEqual([]);

    await sheet.getByLabel('Nomor WA pembeli').fill('0812-3456-7890');
    await sheet.getByRole('button', { name: 'Buka WhatsApp' }).click();
    const [url] = await page.evaluate(() => window.opened);
    expect(url).toMatch(/^https:\/\/wa\.me\/6281234567890\?text=/);
    expect(decodeURIComponent(url)).toContain('belum terkirim');
    expect(await page.evaluate(() => window.win.opener)).toBeNull(); // the new tab gets no handle back to the till
    expect(page.url()).toMatch(/\/pos/); // the till stays where it is
    await expect(sheet).toBeHidden();

    await page.getByRole('button', { name: 'Kirim WA' }).first().click();
    await expect(sheet.getByLabel('Nomor WA pembeli')).toHaveValue(''); // cleared when the sheet closed

    // PRIV-1: after the queued sale is synced, no request and no IndexedDB record holds the number.
    await context.setOffline(false);
    await drained(page);
    const stored = await page.evaluate(() => new Promise((resolve, reject) => {
        const open = indexedDB.open('takar-till');
        open.onerror = () => reject(open.error);
        open.onsuccess = () => {
            const db = open.result;
            const names = [...db.objectStoreNames];
            const all = names.map((n) => new Promise((res) => { const g = db.transaction(n).objectStore(n).getAll(); g.onsuccess = () => res(g.result); }));
            Promise.all(all).then((rows) => { db.close(); resolve(JSON.stringify([names, rows])); });
        };
    }));
    expect(stored.length).toBeGreaterThan(100); // the stores were really read
    for (const digits of ['081234567890', '6281234567890', '0812-3456-7890', '12345']) {
        expect(stored).not.toContain(digits);
        expect(bodies.join('\n').replace(/\?text=[^\s]*/g, '')).not.toContain(digits);
    }
});

test('KasirGelap: the dark till is chosen in the menu, survives an offline reload without a white frame, and the Owner stays light', async ({ page, context }) => {
    // Records the theme at the moment <body> appears: nothing can be painted before that.
    await page.addInitScript(() => new MutationObserver((_, seen) => {
        if (!document.body) return;
        window.themeAtFirstPaint = document.documentElement.dataset.theme ?? 'light';
        seen.disconnect();
    }).observe(document, { childList: true, subtree: true }));
    const themeColor = page.locator('meta[name=theme-color]');
    const background = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
    await signIn(page, OWNER);
    await page.goto('/pos');
    await tillReady(page);
    await page.getByRole('button', { name: 'Menu kasir' }).click();
    const dark = page.locator('#till-menu').getByRole('switch', { name: 'Tampilan gelap' });
    await expect(dark).toHaveAttribute('aria-checked', 'false');
    await expect(themeColor).toHaveAttribute('content', '#FFFDF9');
    await dark.click();
    await expect(dark).toHaveAttribute('aria-checked', 'true');
    await expect(themeColor).toHaveAttribute('content', '#211d18');
    expect(await background()).toBe('rgb(21, 18, 14)');

    await context.setOffline(true);
    await page.reload();
    await expect(product(page, 'Teh Botol')).toBeVisible();
    expect(await page.evaluate(() => window.themeAtFirstPaint)).toBe('dark');
    expect(await background()).toBe('rgb(21, 18, 14)');
    expect(await page.evaluate(() => getComputedStyle(document.documentElement).colorScheme)).toBe('dark');
    await expect(themeColor).toHaveAttribute('content', '#211d18');
    await context.setOffline(false);

    await page.goto('/');
    expect(await background()).toBe('rgb(247, 242, 234)');
    await expect(themeColor).toHaveAttribute('content', '#FFFDF9');

    await page.goto('/pos');
    await page.getByRole('button', { name: 'Menu kasir' }).click();
    await expect(dark).toHaveAttribute('aria-checked', 'true');
    await dark.click();
    await expect(themeColor).toHaveAttribute('content', '#FFFDF9');
    await page.reload();
    await expect(product(page, 'Teh Botol')).toBeVisible();
    expect(await page.evaluate(() => window.themeAtFirstPaint)).toBe('light');
});
