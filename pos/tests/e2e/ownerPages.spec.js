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
