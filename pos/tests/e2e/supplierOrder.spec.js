// Task 35, ORD-2: the supplier order page in a browser: the message preview survives Livewire re-renders, follows the stepper,
// and the sticky footer clears the bottom nav at 360 px.
import { expect, test } from '@playwright/test';
import { OWNER, signIn } from './till.js';

test('ORD-2: the preview is filled, survives the confirm sheet, follows the stepper, and the footer clears the bottom nav', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/restock/orders');
    const preview = page.locator('pre[data-order]');

    await expect(preview).toContainText('2 dus Teh Botol');

    await page.getByRole('button', { name: 'Tandai sudah dipesan' }).click();
    await expect(page.getByText('Tandai sudah dipesan?')).toBeVisible();
    await expect(preview).toContainText('2 dus Teh Botol');
    await page.getByRole('dialog').getByRole('button', { name: 'Kembali' }).click();
    await expect(page.getByText('Tandai sudah dipesan?')).toBeHidden();
    await expect(preview).toContainText('2 dus Teh Botol');

    await page.getByRole('button', { name: 'Tambah jumlah' }).click();
    await expect(preview).toContainText('3 dus Teh Botol');
    await page.getByRole('button', { name: 'Kurangi jumlah' }).click(); // back to 2 for the next run
    await expect(preview).toContainText('2 dus Teh Botol');

    // Kirim WA opens WhatsApp with the same text; Salin is the secondary button beside it.
    const popup = page.waitForEvent('popup');
    await page.getByRole('button', { name: 'Kirim WA' }).click();
    // wa.me redirects to api.whatsapp.com on a live network, so check the number and the text, not the host.
    const url = (await popup).url();
    expect(url).toContain('6281234567890');
    expect(decodeURIComponent(url.replace(/\+/g, ' '))).toContain('2 dus Teh Botol');

    const footer = await page.getByRole('button', { name: 'Salin' }).locator('xpath=ancestor::div[contains(@class,"sticky")]').boundingBox();
    const nav = await page.getByRole('navigation', { name: 'Menu utama' }).boundingBox();
    expect(footer.y + footer.height).toBeLessThanOrEqual(nav.y + 1);
});
