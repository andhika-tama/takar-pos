// Owner pages on a small laptop and a phone: wide content scrolls inside its own box (tabs, tables), never the whole page.
// Nor does the page scroll as a whole: that would carry the bottom menu away.
import { expect, test } from '@playwright/test';
import { php } from './env.js';
import { OWNER, signIn } from './till.js';

test('owner pages do not scroll sideways or away from the menu at 1024 and 390 px', async ({ page }) => {
    const product = php("App\\Models\\Product::orderBy('id')->value('id')");
    const pages = ['/', '/sales', '/sales/rejected', '/closing', '/closing?business_date=2026-01-01', '/products', `/products?edit=${product}`,
        '/stock/receipts', '/stock/adjustments', '/stock/counts', '/stock/gaps', `/stock/movements?product=${product}`, '/categories',
        '/restock', '/restock?tab=jarang-laku', '/restock/orders', '/suppliers', '/promos', `/promos?product=${product}`,
        '/reports/omzet', '/reports/omzet?tab=produk', '/reports/omzet?tab=jam', '/settings', '/staff', '/data'];
    await signIn(page, OWNER);
    const wide = [];
    for (const width of [1024, 390]) {
        await page.setViewportSize({ width, height: 800 });
        for (const path of pages) {
            expect((await page.goto(path)).status(), path).toBe(200);
            await expect(page.locator('h1')).toBeVisible();
            const [extra, taller] = await page.evaluate(() => {
                const main = document.querySelector('main');
                const root = document.documentElement;
                return [Math.max(root.scrollWidth - innerWidth, main.scrollWidth - main.clientWidth), root.scrollHeight - innerHeight];
            });
            if (extra > 0) wide.push(`${path} at ${width} px: ${extra} px too wide`);
            if (taller > 0) wide.push(`${path} at ${width} px: ${taller} px too tall`);
        }
    }
    expect(wide).toEqual([]);
});

test('the saved notice shows where the owner is after saving a low row, then leaves', async ({ page }) => {
    await signIn(page, OWNER);
    for (const width of [390, 1280]) {
        await page.setViewportSize({ width, height: 400 });
        await page.goto('/products');
        const row = page.locator('[data-product]').last();
        const name = await row.textContent();
        await row.click();
        await page.getByRole('button', { name: 'Simpan', exact: true }).click();
        const notice = page.getByRole('status').filter({ hasText: `${name.trim()} tersimpan.` });
        await expect(row).toBeFocused();
        await expect(notice).toBeInViewport({ ratio: 1 });
        await expect(row).toBeInViewport();
        // The row is low, so the page stayed scrolled; nothing covers the notice.
        expect(await page.evaluate(() => document.querySelector('main').scrollTop), `${width} px`).toBeGreaterThan(0);
        expect(await notice.evaluate((el) => {
            const box = el.getBoundingClientRect();
            return el.contains(document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2));
        }), `${width} px: covered`).toBe(true);
        await page.screenshot({ path: `${process.env.SHOTS ?? 'test-results'}/notice-${width}.png` });
        await expect(notice).toBeHidden({ timeout: 8000 });
    }
});
