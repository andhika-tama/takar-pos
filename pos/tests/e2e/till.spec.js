// Ruling M4-13: the till renders at the smallest phone and the shortest tablet, and a keyboard scanner adds a line.
import { expect, test } from '@playwright/test';
import { cartBar, product, signIn } from './till.js';

for (const viewport of [{ width: 360, height: 560 }, { width: 960, height: 600 }]) {
    test.describe(`${viewport.width} × ${viewport.height}`, () => {
        test.use({ viewport });

        test('the till renders with no horizontal overflow', async ({ page }) => {
            await signIn(page);
            await expect(product(page, 'Teh Botol')).toBeVisible();
            await product(page, 'Teh Botol').click();
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(viewport.width);
        });
    });
}

test('SCAN-1: a scanner burst ending in Enter adds the unit and leaves the search field as it was', async ({ page }) => {
    await signIn(page);
    await expect(product(page, 'Teh Botol')).toBeVisible();
    const search = page.getByRole('searchbox');
    await search.focus();
    await page.keyboard.type('8991000000028'); // Teh Botol, dus
    await page.keyboard.press('Enter');
    await expect(cartBar(page)).toHaveText('1 barang');
    await expect(page.getByText('Teh Botol · 1 dus ditambahkan')).toBeVisible();
    await expect(search).toHaveValue('');
});
