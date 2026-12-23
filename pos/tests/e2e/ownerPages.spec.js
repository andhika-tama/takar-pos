// Owner pages on a small laptop and a phone: wide content scrolls inside its own box (tabs, tables), never the whole page.
// Nor does the page scroll as a whole: that would carry the bottom menu away.
import { expect, test } from '@playwright/test';
import { php } from './env.js';
import { OWNER, signIn } from './till.js';

/** What is wider or taller than the window on this page, as messages; nothing when it fits. */
async function overflow(page, what, width) {
    const [extra, taller] = await page.evaluate(() => {
        const main = document.querySelector('main');
        const root = document.documentElement;
        return [Math.max(root.scrollWidth - innerWidth, main.scrollWidth - main.clientWidth), root.scrollHeight - innerHeight];
    });
    return [
        ...(extra > 0 ? [`${what} at ${width} px: ${extra} px too wide`] : []),
        ...(taller > 0 ? [`${what} at ${width} px: ${taller} px too tall`] : []),
    ];
}

// A sale for the detail page: the one already there, or one made the way the till would.
const aSale = () => php(`App\\Models\\Sale::value('id') ?? (function () {
    $unit = App\\Models\\ProductUnit::where('barcode', '8991000000011')->first();
    return app(App\\Actions\\Checkout::class)->handle(App\\Actions\\CheckoutRequest::fromArray([
        'checkout_key' => (string) Illuminate\\Support\\Str::uuid(),
        'lines' => [['product_unit_id' => $unit->id, 'quantity' => 1, 'manual_discount' => null, 'promo_id' => null]],
        'transaction_discount' => null,
        'payment' => ['method' => 'tunai', 'paid' => $unit->sell_price],
        'client_total' => $unit->sell_price,
    ]), App\\Models\\User::where('username', 'kasir')->first())->id;
})()`);

test('Beranda: many hours do not slide the page on a phone, and a figure in the billions stays on one line in its card', async ({ page }) => {
    aSale(); // a shop without a sale shows the setup steps
    await signIn(page, OWNER);
    for (const [width, height] of [[360, 800], [1280, 800]]) {
        await page.setViewportSize({ width, height });
        await page.goto('/');
        const [slid, figures] = await page.evaluate(() => {
            const hours = document.querySelector('[aria-labelledby="hours-title"] ol');
            while (hours.children.length < 24) hours.append(hours.firstElementChild.cloneNode(true));
            const main = document.querySelector('main');
            main.scrollLeft = 500;
            const figures = [...document.querySelectorAll('.tk-stat__value')].filter((el) => el.offsetParent && el.textContent.includes('Rp')).map((el) => {
                el.textContent = 'Rp12.345.678.901';
                el.parentElement.style.setProperty('--chars', 16); // as x-stat sets it
                return el.scrollWidth <= el.clientWidth && el.offsetHeight < 1.5 * parseFloat(getComputedStyle(el).lineHeight);
            });
            return [main.scrollLeft, figures];
        });
        expect(slid).toBe(0);
        expect(figures.length).toBeGreaterThan(1);
        expect(figures).not.toContain(false);
    }
});

test('owner pages do not scroll sideways or away from the menu at 1024 and 390 px', async ({ page }) => {
    const product = php("App\\Models\\Product::orderBy('id')->value('id')");
    const pages = ['/', '/sales', `/sales/${aSale()}`, '/sales/rejected', '/closing', '/closing?business_date=2026-01-01', '/products', `/products?edit=${product}`,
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
            wide.push(...await overflow(page, path, width));
        }
    }
    expect(wide).toEqual([]);
});

test('the forms opened on a phone do not scroll sideways or away from the menu', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 800 });
    await signIn(page, OWNER);
    const wide = [];
    for (const [path, button] of [['/categories', 'Tambah kategori'], ['/suppliers', 'Tambah supplier'], ['/staff', 'Tambah kasir'],
        ['/stock/receipts', 'Catat barang masuk'], ['/stock/adjustments', 'Sesuaikan stok'], ['/promos', 'Buat promo'], ['/products', 'Tambah produk']]) {
        await page.goto(path);
        await page.getByRole('button', { name: button, exact: true }).click();
        await expect(page.locator('main [type="submit"]:visible')).toBeVisible();
        wide.push(...await overflow(page, `${path} form`, 390));
    }
    expect(wide).toEqual([]);
});

test('goods-in: a 4-digit quantity, its cost and its product can be read at 1024, 1280 and 1440 px', async ({ page }) => {
    await signIn(page, OWNER);
    const cut = [];
    for (const width of [1024, 1280, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/stock/receipts');
        const unit = page.locator('[id="lines.0.product_unit_id"]');
        await unit.selectOption({ index: 1 });
        await page.locator('[id="lines.0.quantity"]').fill('1000');
        await page.locator('[id="lines.0.unit_cost"]').fill('1250000');
        await page.locator('[id="lines.0.unit_cost"]').blur();
        await expect(page.locator('main tbody tr').first()).toContainText('Rp1.250.000.000');
        cut.push(...await overflow(page, '/stock/receipts', width));
        cut.push(...await page.evaluate((width) => {
            const row = document.querySelector('main form tbody tr');
            const out = [];
            for (const input of row.querySelectorAll('input')) {
                if (input.scrollWidth > input.clientWidth) out.push(`${input.id} cut at ${width} px`);
            }
            for (const cell of row.querySelectorAll('td')) {
                if (cell.scrollWidth > cell.clientWidth) out.push(`cell ${cell.cellIndex} overflows at ${width} px`);
            }
            const select = row.querySelector('select');
            const indent = Math.round(select.getBoundingClientRect().left - document.getElementById('supplier_id').getBoundingClientRect().left);
            if (indent) out.push(`product choice is ${indent} px off the fields above at ${width} px`);
            if (select.clientWidth < 260) out.push(`product choice is ${select.clientWidth} px at ${width} px`);
            return out;
        }, width));
    }
    expect(cut).toEqual([]);
});

test('products on a phone: the chosen filter chip is on screen when the page opens', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 740 });
    await signIn(page, OWNER);
    for (const filter of ['habis', 'menipis']) {
        await page.goto(`/products?filter=${filter}`);
        await expect(page.locator('.tk-chips [aria-pressed="true"]')).toBeInViewport({ ratio: 1 });
    }
});

test('the side menu count follows an action on the page', async ({ page }) => {
    php(`App\\Models\\RejectedSync::create(['checkout_key' => (string) Illuminate\\Support\\Str::uuid(),
        'device_id' => App\\Models\\Device::touchFor((string) Illuminate\\Support\\Str::uuid(), App\\Models\\User::where('username', 'kasir')->first(), 'HP')->id,
        'payload' => [], 'reason_code' => App\\Models\\RejectedSync::PRICE_MISMATCH, 'received_at' => now()])->id`);
    const open = php('App\\Models\\RejectedSync::openCount()');
    await page.setViewportSize({ width: 1280, height: 800 });
    await signIn(page, OWNER);
    await page.goto('/sales/rejected');
    const count = page.locator('.tk-side [data-menu-count="sales"]');
    await expect(count).toHaveText(String(open));
    await page.getByRole('button', { name: 'Tandai sudah ditangani' }).first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Tandai sudah ditangani' }).click();
    if (open > 1) await expect(count).toHaveText(String(open - 1));
    else await expect(count).toBeHidden();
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
