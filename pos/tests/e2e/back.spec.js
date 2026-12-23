// The phone's Back button steps back inside the till; it does not leave it (the cart lives only in the open page).
import { expect, test } from '@playwright/test';
import { cartBar, product, sell, signIn } from './till.js';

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
    await back(page);
    await expect(list(page)).toBeVisible();

    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
    await page.getByRole('button', { name: 'Kembali' }).filter({ visible: true }).click();
    await expect(list(page)).toBeVisible();
    await expect.poll(() => page.evaluate(() => history.state?.till ?? 0)).toBe(0);
    await sell(page); // the till still sells after all of it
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
