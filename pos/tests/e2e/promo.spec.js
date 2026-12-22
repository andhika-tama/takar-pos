// The promo form and the sales filters keep what is open and typed while the server replies.
import { expect, test } from '@playwright/test';
import { OWNER, signIn } from './till.js';
import { php } from './env.js';

test.use({ serviceWorkers: 'block' });

const settled = async (page, action) => {
    const answered = page.waitForResponse((r) => /livewire[^/]*\/update/.test(r.url()));
    await action();
    await answered;
    await page.waitForTimeout(300); // the reply is applied after it arrives
};

test('promo form: the typed product search and the open tab survive replies', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/promos');
    await page.getByRole('button', { name: 'Buat promo' }).click();
    const produk = page.getByRole('button', { name: 'Produk', exact: true });
    const kategori = page.getByRole('button', { name: 'Kategori', exact: true });

    await kategori.click();
    await settled(page, () => page.locator('input[wire\\:model\\.live="category_ids"]').first().check());
    await produk.click();
    const search = page.getByRole('searchbox', { name: 'Cari produk' });
    await search.fill('teh botol');
    const teh = page.getByRole('checkbox', { name: 'Teh Botol' });
    await settled(page, () => teh.check());

    await expect(search).toHaveValue('teh botol');
    await expect(produk).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('input[wire\\:model\\.live="product_ids"]:visible')).toHaveCount(1);

    // Removing the last product leaves the Produk tab open.
    await settled(page, () => page.getByRole('button', { name: 'Hapus Teh Botol' }).click());
    await expect(produk).toHaveAttribute('aria-pressed', 'true');
    await expect(search).toHaveValue('teh botol');
});

test('promo form: a promo that covers only categories opens on Kategori', async ({ page }) => {
    php("App\\Models\\Promo::create(['name' => 'Promo Kategori E2E', 'discount_type' => 'percent', 'discount_value' => 500, "
        + "'starts_at' => now()->addDays(30), 'ends_at' => now()->addDays(31), 'created_by' => App\\Models\\User::where('username', 'owner')->value('id')])"
        + "->categories()->attach(App\\Models\\Category::value('id'))");
    await signIn(page, OWNER);
    await page.goto('/promos');
    await page.getByRole('button', { name: 'Ubah Promo Kategori E2E' }).click();

    await expect(page.getByRole('button', { name: 'Kategori', exact: true })).toHaveAttribute('aria-pressed', 'true');
});

test('sales: the filters opened on a phone stay open when the last choice is cleared', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await signIn(page, OWNER);
    await page.goto('/sales');
    await page.getByRole('button', { name: 'Saring' }).click();
    const panel = page.locator('#sales-filters');
    const cashier = panel.locator('#cashier');

    await settled(page, () => cashier.selectOption({ index: 1 }));
    await settled(page, () => cashier.selectOption(''));

    await expect(panel).toBeVisible();
});
