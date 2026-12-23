// The phone's Back button steps back inside the till; it does not leave it (the cart lives only in the open page).
import { expect, test } from '@playwright/test';
import { cartBar, OWNER, product, sell, signIn } from './till.js';

const list = (page) => page.locator('[data-product-list]');
const back = (page) => page.evaluate(() => history.back());

test('Back goes keypad, payment, cart, products, with the cart whole', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
    await expect(list(page)).toBeHidden();
    await page.getByRole('button', { name: /^Bayar/ }).filter({ visible: true }).click();
    await page.getByRole('button', { name: 'Jumlah lain' }).click();
    await expect(page.getByRole('button', { name: '000', exact: true })).toBeVisible();

    await back(page);
    await expect(page.getByRole('button', { name: 'Uang pas' })).toBeVisible();
    await back(page);
    await expect(page.getByRole('button', { name: 'Kosongkan keranjang' })).toBeVisible();
    await back(page);
    await expect(list(page)).toBeVisible();
    await expect(cartBar(page)).toHaveText('1 barang');
    expect(new URL(page.url()).pathname).toBe('/pos');
});

test('Back from the finished sale starts the next one; Kembali on screen leaves no extra step', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    await page.getByRole('button', { name: 'Selesai', exact: true }).click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    await page.waitForTimeout(500); // an earlier Back keeps the change on screen: next test
    await back(page);
    await expect(list(page)).toBeVisible();

    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
    await page.getByRole('button', { name: 'Kembali' }).filter({ visible: true }).click();
    await expect(list(page)).toBeVisible();
    await expect.poll(() => page.evaluate(() => history.state?.till ?? 0)).toBe(0);
    await sell(page); // the till still sells after all of it
});

test('SELL-11: Back right after the sale completes keeps the change on screen; a later Back starts the next sale', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    // Back in the same moment the change screen comes up, whatever the speed of the machine.
    await page.evaluate(() => {
        const t = Alpine.$data(document.querySelector('[x-data="till"]'));
        window.early = new Promise((resolve) => t.$watch('view', (view) => view === 'done' && setTimeout(() => {
            window.addEventListener('popstate', () => setTimeout(() => resolve(t.view), 50), { once: true });
            history.back();
        }, 100)));
    });
    await page.getByRole('button', { name: 'Selesai', exact: true }).click();
    expect(await page.evaluate(() => window.early)).toBe('done');
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    await expect.poll(() => till(page)).toBe(1);

    await page.waitForTimeout(500);
    await back(page);
    await expect(list(page)).toBeVisible();
    await expect.poll(() => till(page)).toBe(0);
    await sell(page);
});

test('Back while a sale is being sent stays on the payment, and the sale completes', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    await page.evaluate(() => (window.stayed = true));
    let release;
    const held = new Promise((resolve) => (release = resolve));
    await page.route('**/pos/checkout', async (route) => {
        await held;
        await route.continue();
    });
    await page.getByRole('button', { name: 'Selesai', exact: true }).click();
    await back(page);
    await expect(page.getByRole('alert')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Uang pas' })).toBeVisible();
    release();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    expect(await page.evaluate(() => window.stayed)).toBe(true); // the page was never left
});

const till = (page) => page.evaluate(() => history.state?.till ?? 0);

test('Back closes an open sheet first, and the cart behind it stays', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
    await page.locator('.tk-cline').getByRole('button', { name: 'Diskon' }).click();
    const editor = page.getByRole('dialog', { name: 'Diskon barang' });
    await expect(editor).toBeVisible();
    await back(page);
    await expect(editor).toBeHidden();
    await expect(page.getByRole('button', { name: 'Kosongkan keranjang' })).toBeVisible();
    await expect.poll(() => till(page)).toBe(1);
    await back(page);
    await expect(list(page)).toBeVisible();
});

test('a reload on a deeper step starts at the products, and Back still steps inside the till', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await expect.poll(() => till(page)).toBe(2);
    await page.reload();
    await expect(product(page, 'Teh Botol')).toBeVisible();
    await expect.poll(() => till(page)).toBe(0);
    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
    await back(page);
    await expect(list(page)).toBeVisible();
    await expect(cartBar(page)).toHaveText('1 barang');
});

test('turned from phone to tablet width, the cart is no step of its own any more', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
    await expect.poll(() => till(page)).toBe(1);
    await page.setViewportSize({ width: 740, height: 360 });
    await expect.poll(() => till(page)).toBe(0);
    await page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }).click();
    await expect.poll(() => till(page)).toBe(1);
    await page.setViewportSize({ width: 360, height: 740 });
    await expect.poll(() => till(page)).toBe(2);
    await back(page);
    await expect(page.getByRole('button', { name: 'Kosongkan keranjang' })).toBeVisible();
    await back(page);
    await expect(list(page)).toBeVisible();
    await expect(cartBar(page)).toHaveText('1 barang');
});

/** Answers the browser's own "leave this page?" and counts how often it was asked. */
function leaving(page) {
    const asked = { count: 0, leave: false };
    page.on('dialog', (dialog) => {
        expect(dialog.type()).toBe('beforeunload');
        asked.count++;
        return asked.leave ? dialog.accept() : dialog.dismiss();
    });
    return asked;
}

test('leaving with goods in the cart asks first; an empty or a finished cart does not', async ({ page }) => {
    const asked = leaving(page);
    const menu = page.locator('#till-menu');
    const open = () => page.getByRole('button', { name: 'Menu kasir' }).click();
    await signIn(page, OWNER);
    await page.goto('/pos');
    await sell(page);
    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
    await page.getByRole('button', { name: 'Kosongkan keranjang' }).click();
    await open();
    await menu.getByRole('link', { name: 'Tutup kasir' }).click();
    await page.waitForURL('**/closing');
    expect(asked.count).toBe(0);

    await page.goto('/pos');
    await product(page, 'Teh Botol').click();
    await back(page); // from the product list: out of the till
    await expect.poll(() => asked.count).toBe(1);
    await expect(cartBar(page)).toHaveText('1 barang');
    await open();
    await menu.getByRole('link', { name: 'Beranda' }).click();
    await expect.poll(() => asked.count).toBe(2);
    await menu.getByRole('button', { name: 'Keluar' }).click();
    await expect.poll(() => asked.count).toBe(3);
    expect(new URL(page.url()).pathname).toBe('/pos');
    await expect(cartBar(page)).toHaveText('1 barang');

    asked.leave = true;
    await menu.getByRole('link', { name: 'Tutup kasir' }).click();
    await page.waitForURL('**/closing');
    await page.goto('/pos');
    await product(page, 'Teh Botol').click();
    await open();
    await menu.getByRole('link', { name: 'Beranda' }).click();
    await page.waitForURL((url) => url.pathname === '/');
    await page.goto('/pos');
    await product(page, 'Teh Botol').click();
    await open();
    await menu.getByRole('button', { name: 'Keluar' }).click();
    await page.waitForURL('**/login');
    expect(asked.count).toBe(6);
});

test('SELL-4: leaving with an unsettled sale asks first', async ({ page }) => {
    const asked = leaving(page);
    await page.addInitScript(() => { indexedDB.open = () => { throw new Error('no storage'); }; });
    await page.route('**/pos/checkout', (route) => route.abort());
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await page.getByRole('button', { name: 'Uang pas' }).click();
    await page.getByRole('button', { name: 'Selesai', exact: true }).click();
    await expect(page.locator('#finish-unsettled')).toBeVisible();
    await page.evaluate(() => { location.reload(); });
    await expect.poll(() => asked.count).toBe(1);
    await expect(page.locator('#finish-unsettled')).toBeVisible();
});
