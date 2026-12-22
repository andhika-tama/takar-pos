// What the user types while a live request is out must survive its reply (money fields). Nothing is saved.
import { expect, test } from '@playwright/test';
import { OWNER, signIn } from './till.js';
import { php } from './env.js';

test.use({ viewport: { width: 1280, height: 900 }, serviceWorkers: 'block' });

const field = (page, id) => page.locator(`[id="${id}"]`);
const reply = (page) => page.waitForResponse((r) => /livewire[^/]*\/update/.test(r.url()));

/** From here on every Livewire reply takes 1.5 s. */
const slow = (page) => page.route(/livewire[^/]*\/update/, async (route) => {
    await new Promise((done) => setTimeout(done, 1500));
    await route.continue();
});

/** Leaves `from` (which sends a request), types `text` into `to` while the request is out, and waits for the reply. */
async function typeDuringReply(page, from, value, to, text) {
    await field(page, from).fill(value);
    const answered = reply(page);
    await field(page, to).click(); // blurs `from`
    await field(page, to).press('Control+a');
    await field(page, to).pressSequentially(text, { delay: 20 });
    await answered;
    await page.waitForTimeout(300); // the reply is applied after it arrives
    await expect(field(page, to)).toHaveValue(text);
}

async function openProduct(page) {
    await signIn(page, OWNER);
    await page.goto(`/products?edit=${php("App\\Models\\Product::where('name', 'Teh Botol')->value('id')")}`);
    await expect(field(page, 'units.1.factor')).toHaveValue('24');
}

test('product form: a sell price typed while the factor is being checked stays', async ({ page }) => {
    await openProduct(page);
    await slow(page);
    await typeDuringReply(page, 'units.1.factor', '30', 'units.1.sell_price', '61000');
});

test('product form: a tier price typed while the cost price is being checked stays', async ({ page }) => {
    await openProduct(page);
    await page.getByRole('button', { name: 'Tambah harga grosir' }).first().click();
    await field(page, 'units.0.tiers.0.min_qty').fill('5'); // goes along with the next request
    await slow(page);
    await typeDuringReply(page, 'cost_price', '2500', 'units.0.tiers.0.unit_price', '3100');
});

test('goods-in: a cost typed while the quantity is being checked stays, with two lines', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/receipts');
    await field(page, 'lines.0.product_unit_id').selectOption({ index: 1 });
    const added = reply(page);
    await page.getByRole('button', { name: 'Tambah baris' }).click();
    await added;
    await field(page, 'lines.1.product_unit_id').selectOption({ index: 2 }); // both rows changed: sent as one array
    await slow(page);
    await typeDuringReply(page, 'lines.0.quantity', '3', 'lines.0.unit_cost', '12000');
});

test('adjustment: a note typed while the quantity is being checked stays', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/adjustments');
    const chosen = reply(page);
    await field(page, 'product_id').selectOption({ index: 1 });
    await chosen;
    await slow(page);
    await typeDuringReply(page, 'quantity', '7', 'note', 'kemasan sobek');
});

test('stok opname: a count typed while the one before is being saved stays', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/counts');
    const started = reply(page);
    await page.getByRole('button', { name: 'Mulai opname' }).click();
    await started;
    const inputs = page.locator('input[aria-label^="Jumlah hitung"]');
    const [first, second] = [await inputs.nth(0).getAttribute('aria-label'), await inputs.nth(1).getAttribute('aria-label')];
    await slow(page);
    await inputs.nth(0).fill('3');
    const answered = reply(page);
    await page.getByLabel(second, { exact: true }).click(); // blurs the first
    await page.getByLabel(second, { exact: true }).pressSequentially('45', { delay: 20 });
    await answered;
    await page.waitForTimeout(300);
    await expect(page.getByLabel(second, { exact: true })).toHaveValue('45');
    await expect(page.getByLabel(first, { exact: true })).toHaveValue('3');
});
