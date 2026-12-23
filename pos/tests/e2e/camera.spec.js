// Task 40: SCAN-4. BarcodeDetector is stubbed (headless Chromium has none worth testing) and Chromium's fake camera
// supplies the stream, so the whole path from camera button to cart runs, offline included.
import { expect, test } from '@playwright/test';
import { cartBar, product, signIn, tillReady } from './till.js';

test.use({
    permissions: ['camera'],
    launchOptions: { args: ['--host-resolver-rules=MAP takar.test 127.0.0.1', '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] },
});

/** A detector that reports whatever window.__codes holds; getUserMedia remembers its tracks so a test can check they stop. */
const stubDetector = () => {
    window.__codes = [];
    window.__tracks = [];
    window.BarcodeDetector = class {
        static getSupportedFormats = async () => ['ean_13', 'qr_code'];
        detect = async () => window.__codes.map((rawValue) => ({ rawValue }));
    };
    const get = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
    navigator.mediaDevices.getUserMedia = async (c) => {
        const stream = await get(c);
        window.__tracks.push(...stream.getTracks());
        return stream;
    };
};

const camera = (page) => page.getByRole('button', { name: 'Scan dengan kamera' });
const overlay = (page) => page.getByRole('dialog', { name: 'Scan dengan kamera' });
const show = (page, ...codes) => page.evaluate((c) => (window.__codes = c), codes);

test('the camera button is hidden where BarcodeDetector is missing', async ({ page }) => {
    await page.addInitScript(() => delete window.BarcodeDetector);
    await signIn(page);
    await tillReady(page);
    await expect(camera(page)).toBeHidden();
});

test('SCAN-4: offline, the camera adds a unit by the same rules as a scanner, and closing stops the camera', async ({ page, context }) => {
    await page.addInitScript(stubDetector);
    await signIn(page);
    await tillReady(page);
    await context.setOffline(true);

    await expect(camera(page)).toBeVisible();
    expect((await camera(page).boundingBox()).width).toBe(48);
    await camera(page).click();
    await expect(overlay(page)).toBeVisible();

    await show(page, '8991000000028'); // Teh Botol dus
    await expect(overlay(page).getByText('Teh Botol · 1 dus ditambah')).toBeVisible();
    await expect(cartBar(page)).toHaveText('1 barang');

    await show(page, '0000000000000'); // the same refusal a scanner gets
    await expect(page.getByText('Barcode 0000000000000 belum terdaftar')).toBeVisible();
    await expect(cartBar(page)).toHaveText('1 barang');

    await page.keyboard.press('Escape');
    await expect(overlay(page)).toBeHidden();
    expect(await page.evaluate(() => window.__tracks.length > 0 && window.__tracks.every((t) => t.readyState === 'ended'))).toBe(true);
});

test('the close button stops the camera tracks', async ({ page }) => {
    await page.addInitScript(stubDetector);
    await signIn(page);
    await tillReady(page);
    await camera(page).click();
    await show(page, '8991000000011');
    await expect(cartBar(page)).toHaveText('1 barang');
    await page.getByRole('button', { name: 'Tutup kamera' }).click();
    await expect(overlay(page)).toBeHidden();
    expect(await page.evaluate(() => window.__tracks.every((t) => t.readyState === 'ended'))).toBe(true);
});

test('KasirScan: "Urungkan" takes back the last scan, and "Bayar" under the camera stops it', async ({ page }) => {
    await page.addInitScript(stubDetector);
    await signIn(page);
    await tillReady(page);
    await product(page, 'Gula 1kg').click();
    await camera(page).click();
    await show(page, '8991000000028');
    await expect(cartBar(page)).toHaveText('2 barang');
    await expect(overlay(page).getByText('· jadi 1 dus')).toBeVisible();
    await show(page); // out of view, then the same product again: the panel's text changes
    await page.waitForTimeout(1800);
    await show(page, '8991000000028');
    await expect(overlay(page).getByText('· jadi 2 dus')).toBeVisible();
    await overlay(page).getByRole('button', { name: 'Urungkan' }).click();
    await expect(cartBar(page)).toHaveText('2 barang');
    await show(page);
    await page.waitForTimeout(1800);
    await show(page, '8991000000028');
    await overlay(page).getByRole('button', { name: 'Urungkan' }).click();
    await expect(cartBar(page)).toHaveText('2 barang');
    await expect(overlay(page).getByRole('button', { name: 'Urungkan' })).toBeHidden();
    await page.keyboard.press('Escape'); // focus goes back to the button that opened the camera
    await expect(camera(page)).toBeFocused();
    await camera(page).click();
    await overlay(page).locator('.tk-cartbar__count').click(); // the opener is hidden in the cart view on a phone
    await expect(page.locator('header').getByRole('button', { name: 'Kembali' })).toBeFocused();
    await page.locator('header').getByRole('button', { name: 'Kembali' }).click();
    await camera(page).click();
    await show(page);
    await overlay(page).getByRole('button', { name: /^Bayar Rp/ }).click();
    await expect(overlay(page)).toBeHidden();
    await expect(page.getByRole('button', { name: 'Selesai', exact: true })).toBeVisible();
    expect(await page.evaluate(() => window.__tracks.every((t) => t.readyState === 'ended'))).toBe(true);
});

test('Back closes the camera and stays in the till', async ({ page }) => {
    await page.addInitScript(stubDetector);
    await signIn(page);
    await tillReady(page);
    await product(page, 'Gula 1kg').click();
    await camera(page).click();
    await expect(overlay(page)).toBeVisible();
    await page.evaluate(() => history.back());
    await expect(overlay(page)).toBeHidden();
    await expect(cartBar(page)).toHaveText('1 barang');
    await expect.poll(() => page.evaluate(() => window.__tracks.length > 0 && window.__tracks.every((t) => t.readyState === 'ended'))).toBe(true);
});

test('a refused camera says so and closes the overlay', async ({ page }) => {
    await page.addInitScript(stubDetector);
    await page.addInitScript(() => (navigator.mediaDevices.getUserMedia = async () => { throw new DOMException('no', 'NotAllowedError'); }));
    await signIn(page);
    await tillReady(page);
    await camera(page).click();
    await expect(page.getByText('Kamera tidak bisa dibuka. Periksa izin kamera.')).toBeVisible();
    await expect(overlay(page)).toBeHidden();
});

test.describe('on a tablet', () => {
    test.use({ viewport: { width: 960, height: 600 } });

    test('the camera opened from the done view keeps scanning into the next sale', async ({ page }) => {
        await page.addInitScript(stubDetector);
        await signIn(page);
        await tillReady(page);
        await product(page, 'Teh Botol').click();
        await page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }).click();
        await page.getByRole('button', { name: 'Uang pas' }).click();
        await page.getByRole('button', { name: 'Selesai', exact: true }).click();
        await expect(page.getByText('Penjualan selesai')).toBeVisible();

        await camera(page).click(); // still on screen beside the done view
        await show(page, '8991000000028'); // the first read starts the next sale
        await expect(overlay(page).getByText('Teh Botol · 1 dus ditambah')).toBeVisible();
        await expect(overlay(page)).toBeVisible();
        expect(await page.evaluate(() => window.__tracks.some((t) => t.readyState === 'live'))).toBe(true);
    });
});
