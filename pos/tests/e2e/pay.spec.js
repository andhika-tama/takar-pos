// The payment screen (SELL-4, SELL-10, PAY-2, PAY-3; REDESIGN.md section 7.1): Tunai, the keypad and QRIS.
import { expect, test } from '@playwright/test';
import { php } from './env.js';
import { KASIR, KASIR_2, serverKeys, product, signIn } from './till.js';

test.use({ serviceWorkers: 'block' });

const body = (page) => page.locator('aside fieldset').locator('..');
const finish = (page, name) => page.getByRole('button', { name, exact: true });

/** The payment body does not scroll either way, and every control in it and the finish button are whole on screen, 44 px or more. */
async function fits(page, button) {
    expect(await body(page).evaluate((el) => [el.scrollHeight - el.clientHeight, el.scrollWidth - el.clientWidth, document.documentElement.scrollWidth - innerWidth])).toEqual([0, 0, 0]);
    const controls = [...await body(page).locator('button:visible, input:visible').all(), finish(page, button)];
    expect(controls.length).toBeGreaterThan(3);
    for (const control of controls) {
        await expect(control).toBeInViewport({ ratio: 1 });
        const box = await control.boundingBox();
        expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
    }
}

const fontSize = (locator) => locator.evaluate((el) => parseFloat(getComputedStyle(el).fontSize));

async function openPay(page, names, dus = 0) {
    await signIn(page);
    for (const name of names) await product(page, name).click();
    for (let i = 0; i < dus; i++) await page.locator('[data-product-list] li').filter({ hasText: 'Teh Botol' }).getByRole('button', { name: 'dus', exact: false }).last().click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
}

const THREE = ['Gula 1kg', 'Indomie Goreng', 'Produk 01'];

for (const viewport of [{ width: 360, height: 560 }, { width: 360, height: 640 }]) {
    test.describe(`SELL-10: ${viewport.width} × ${viewport.height}`, () => {
        test.use({ viewport });

        for (const [what, dus] of [['three items', 0], ['above Rp1.000.000', 9]]) {
            test(`Tunai, the keypad and QRIS need no scrolling: ${what}`, async ({ page }) => {
                await openPay(page, THREE, dus);
                const total = page.locator('aside p').filter({ hasText: /^\s*Total/ }).locator('[aria-live]');
                if (dus) await expect(total).toHaveText(/^Rp[1-9]\.\d{3}\.\d{3}$/);
                const change = page.locator('.tk-change b:visible');

                await expect(body(page).locator('.tk-cash')).toHaveCount(5);
                await fits(page, 'Selesai');
                await expect(change).toHaveText(/^Kurang Rp/);
                await page.getByRole('button', { name: 'Uang pas' }).click();
                await expect(change).toHaveText('Rp0');
                expect(await fontSize(change)).toBeGreaterThan(await fontSize(total));
                await fits(page, 'Selesai');

                await page.getByRole('button', { name: 'Jumlah lain' }).click();
                await fits(page, 'Selesai');
                for (const key of ['9', '000', '000']) await page.getByRole('button', { name: key, exact: true }).click();
                expect(await fontSize(change)).toBeGreaterThan(await fontSize(body(page).locator('output')));
                await fits(page, 'Selesai');
                await page.getByRole('button', { name: 'Kembali' }).filter({ visible: true }).click();
                expect(await fontSize(change)).toBeGreaterThan(await fontSize(total));

                await page.getByRole('button', { name: 'QRIS' }).click();
                await expect(page.getByLabel('Referensi atau 4 digit terakhir')).toBeVisible();
                await fits(page, 'Uang sudah masuk');
            });
        }
    });
}

test('PAY-3, SELL-4: a double tap on Uang sudah masuk makes one sale', async ({ page }) => {
    await openPay(page, ['Produk 11']);
    const before = (await serverKeys()).length;
    await page.route('**/pos/checkout', async (route) => {
        await new Promise((done) => setTimeout(done, 700));
        await route.continue();
    });
    await page.getByRole('button', { name: 'QRIS' }).click();
    await finish(page, 'Uang sudah masuk').dblclick();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    expect(await serverKeys()).toHaveLength(before + 1);
});

test('SELL-4: the answer is lost and the device cannot store the sale: the cart is held, and the retry is recorded once', async ({ page }) => {
    await page.addInitScript(() => { indexedDB.open = () => { throw new Error('no storage'); }; });
    await openPay(page, ['Produk 12']);
    await page.setViewportSize({ width: 768, height: 1024 }); // the products stay in reach beside the payment
    const before = (await serverKeys()).length;
    let lost = false;
    await page.route('**/pos/checkout', async (route) => {
        if (lost) return route.continue();
        expect((await route.fetch()).status()).toBe(201); // the server records the sale and the till never hears it
        lost = true;
        await route.abort();
    });
    await page.getByRole('button', { name: 'QRIS' }).click();
    await finish(page, 'Uang sudah masuk').click();
    await expect(page.locator('#finish-unsettled')).toHaveText('Server belum menjawab. Transaksi mungkin sudah tercatat. Kirim lagi dari layar Bayar, jangan ubah keranjang.');
    await expect(page.getByRole('button', { name: 'Tunai' })).toBeDisabled(); // the payment belongs to the sale that may be recorded
    await expect(finish(page, 'Uang sudah masuk')).toHaveAccessibleDescription(/^Server belum menjawab/);
    await product(page, 'Teh Botol').click(); // refused
    await page.locator('aside').getByRole('button', { name: 'Kembali' }).click();
    await expect(page.locator('.tk-cline')).toHaveCount(1);
    await expect(page.locator('#cart-unsettled')).toBeVisible();
    await page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }).click();
    await finish(page, 'Uang sudah masuk').click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    expect(await serverKeys()).toHaveLength(before + 1);
});

test('SELL-4: with a server that never answers, Buat transaksi baru frees the cart', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 560 });
    await page.addInitScript(() => { indexedDB.open = () => { throw new Error('no storage'); }; });
    await page.route('**/pos/checkout', (route) => route.abort());
    await openPay(page, ['Produk 13']);
    await page.getByRole('button', { name: 'Uang pas' }).click();
    await expect(finish(page, 'Selesai')).toHaveAccessibleDescription(''); // hidden text would be read too
    await finish(page, 'Selesai').click();
    const release = page.getByRole('button', { name: 'Buat transaksi baru' });
    const apart = async (below) => {
        await expect(release).toBeVisible();
        const [upper, lower] = [await release.boundingBox(), await below.boundingBox()];
        expect(upper.height).toBeGreaterThanOrEqual(44);
        expect(lower.y - upper.y - upper.height).toBeGreaterThanOrEqual(16);
        await expect(below).toBeInViewport({ ratio: 1 });
        await expect(page.locator('aside [aria-live]').filter({ visible: true, hasText: 'Rp2.300' }).first()).toBeInViewport({ ratio: 1 });
    };
    await apart(finish(page, 'Selesai'));
    await page.getByRole('button', { name: 'Kembali' }).filter({ visible: true }).click();
    await apart(page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }));
    await release.click();
    await expect(release).toBeHidden();
    await page.getByRole('button', { name: 'Tambah jumlah' }).click();
    await expect(page.locator('.tk-cline output')).toHaveText('2');
});

test('a double tap on Urungkan undoes once and throws nothing', async ({ page }) => {
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.locator('[role=status]').filter({ hasText: / barang$/ }).click();
    await page.getByRole('button', { name: 'Kosongkan keranjang' }).click();
    await page.getByRole('button', { name: 'Urungkan' }).evaluate((el) => { el.click(); el.click(); });
    await expect(page.locator('[role=status]').filter({ hasText: / barang$/ })).toHaveText('1 barang');
    expect(errors).toEqual([]);
});

test('SELL-4: answer lost, then the session ends: signing in in a new tab keeps the sale, and the retry is recorded once', async ({ page, context }) => {
    await page.setViewportSize({ width: 360, height: 560 });
    await page.addInitScript(() => { indexedDB.open = () => { throw new Error('no storage'); }; });
    await openPay(page, ['Produk 14']);
    const before = (await serverKeys()).length;
    const keys = [];
    await page.route('**/pos/checkout', async (route) => {
        keys.push(route.request().postDataJSON().checkout_key);
        if (keys.length > 1) return route.continue();
        expect((await route.fetch()).status()).toBe(201); // the server records the sale and the till never hears it
        await route.abort();
    });
    await page.getByRole('button', { name: 'QRIS' }).click();
    await finish(page, 'Uang sudah masuk').click();
    await expect(page.locator('#finish-unsettled')).toBeVisible();
    await expect(page.locator('#finish-unsettled')).not.toContainText('Masuk lagi');

    php("DB::table('sessions')->delete()"); // the session ends on the server
    await finish(page, 'Uang sudah masuk').click();
    await expect(page.locator('#finish-unsettled')).toContainText('Masuk lagi di tab baru, kembali ke sini, lalu kirim lagi dari layar Bayar.');
    await expect(page.locator('#till-status a')).toHaveAttribute('target', '_blank');
    const link = page.locator('aside').getByRole('link', { name: 'Masuk lagi' });
    await expect(link).toBeInViewport({ ratio: 1 });
    expect((await link.boundingBox()).height).toBeGreaterThanOrEqual(44);

    const opened = context.waitForEvent('page');
    await link.click();
    const tab = await opened;
    await tab.getByLabel('Nama pengguna').fill(KASIR.username);
    await tab.getByLabel('Kata sandi', { exact: true }).fill(KASIR.password);
    await tab.getByRole('button', { name: 'Masuk' }).click();
    await tab.waitForURL('**/pos');
    await tab.close();

    await finish(page, 'Uang sudah masuk').click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    expect(new Set(keys).size).toBe(1);
    expect(keys).toHaveLength(3);
    const recorded = await serverKeys();
    expect(recorded).toHaveLength(before + 1);
    expect(recorded.filter((key) => key === keys[0])).toHaveLength(1);
});

test('another Kasir signs in in a second tab: the open till records nothing under either name, keeps the cart and becomes theirs', async ({ page, context }) => {
    await openPay(page, ['Produk 16']);
    await expect(page.locator('#till-menu b').first()).toHaveText('Kasir Satu');
    await page.getByRole('button', { name: 'Uang pas' }).click();
    const before = (await serverKeys()).length;

    const tab = await context.newPage();
    await context.clearCookies();
    await signIn(tab, KASIR_2);
    await tab.close();

    await finish(page, 'Selesai').click();
    await expect(page.getByRole('alert').filter({ hasText: 'sekarang masuk sebagai Kasir Dua' })).toBeVisible();
    expect(await serverKeys()).toHaveLength(before);
    await expect(page.locator('#till-menu b').first()).toHaveText('Kasir Dua');

    await finish(page, 'Selesai').click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    expect(await serverKeys()).toHaveLength(before + 1);
    expect(php("App\\Models\\Sale::latest('id')->first()->cashier->name")).toBe('Kasir Dua');
});

/** A refused link closes the menu, which lies over the toast (top layer), and leaves the Kasir on the till. */
async function refused(page, open, message) {
    await page.getByRole('button', { name: 'Menu kasir' }).click();
    await open(page.locator('#till-menu'));
    await expect(page.locator('#till-menu')).toBeHidden();
    await expect(page.getByRole('alert').filter({ hasText: message })).toBeInViewport({ ratio: 1 });
    expect(new URL(page.url()).pathname).toBe('/pos');
}

test.describe('a refusal from the till menu is seen', () => {
    test.use({ viewport: { width: 360, height: 560 } });

    test('SELL-4: Tutup kasir with an unsettled sale', async ({ page }) => {
        await page.addInitScript(() => { indexedDB.open = () => { throw new Error('no storage'); }; });
        await page.route('**/pos/checkout', (route) => route.abort());
        await openPay(page, ['Produk 15']);
        await page.getByRole('button', { name: 'Uang pas' }).click();
        await finish(page, 'Selesai').click();
        await expect(page.locator('#finish-unsettled')).toBeVisible();
        for (let i = 0; i < 2; i++) await page.getByRole('button', { name: 'Kembali' }).filter({ visible: true }).click();
        await refused(page, (menu) => menu.getByRole('link', { name: 'Tutup kasir' }).click(), 'Server belum menjawab.');
    });

    test('OFF-7: Keluar while offline', async ({ page, context }) => {
        await signIn(page);
        await expect(product(page, 'Teh Botol')).toBeVisible();
        await context.setOffline(true);
        await refused(page, (menu) => menu.getByRole('button', { name: 'Keluar' }).click(), 'Ini butuh koneksi.');
    });
});
