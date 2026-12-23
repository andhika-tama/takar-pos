// The till's cart and discount editor (REDESIGN.md section 7.1): Kosongkan with Urungkan, and the editor as a popover.
import { expect, test } from '@playwright/test';
import { cartBar, product, signIn } from './till.js';

test.use({ serviceWorkers: 'block' });

const scan = async (page, code) => {
    await page.waitForTimeout(500); // a scan is a burst of its own
    await page.keyboard.type(code);
    await page.keyboard.press('Enter');
};

async function openCart(page) {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await product(page, 'Teh Botol').click();
    await cartBar(page).click();
}

test('SCAN-3: a scan while the discount editor is open is refused with its message and changes nothing', async ({ page }) => {
    await openCart(page);
    const line = page.locator('.tk-cline');
    const before = await line.innerText();
    await line.getByRole('button', { name: 'Diskon' }).click();
    const editor = page.getByRole('dialog', { name: 'Diskon barang' });
    await expect(editor).toBeVisible();
    await editor.getByLabel('Potongan').focus();

    await scan(page, '8991000000028'); // Teh Botol, dus
    await expect(editor.getByText('Tutup jendela yang terbuka dulu.')).toBeInViewport();
    await expect(editor).toBeVisible();
    await expect(editor.getByLabel('Potongan')).toHaveValue('');
    await expect(line).toHaveCount(1);
    expect(await line.innerText()).toBe(before);

    await page.keyboard.press('Escape');
    await expect(editor).toBeHidden();
    await scan(page, '8991000000028');
    await expect(line).toHaveCount(2); // closed: the same scan is taken
});

test('Escape, Tutup and a tap outside drop the draft; Terapkan charges the price it showed', async ({ page }) => {
    await openCart(page);
    const line = page.locator('.tk-cline');
    const editor = page.getByRole('dialog', { name: 'Diskon barang' });
    const amount = editor.getByLabel('Potongan');
    const total = page.locator('.tk-totals__grand b');
    const full = await total.innerText();
    for (const close of [() => page.keyboard.press('Escape'), () => editor.getByRole('button', { name: 'Tutup' }).click(), () => page.mouse.click(180, 20)]) {
        await line.getByRole('button', { name: 'Diskon' }).click();
        await expect(amount).toHaveValue('');
        await amount.fill('50');
        await close();
        await expect(editor).toBeHidden();
        await expect(total).toHaveText(full);
    }

    await line.getByRole('button', { name: 'Diskon' }).click();
    await editor.getByRole('button', { name: 'Persen' }).click();
    await amount.fill('10');
    const shown = await page.locator('[data-discount-preview]').innerText();
    expect(shown).not.toBe(full);
    await editor.getByRole('button', { name: 'Terapkan diskon' }).click();
    await expect(editor).toBeHidden();
    await expect(line.locator('.tk-cline__total')).toHaveText(shown);
    await expect(total).toHaveText(shown);
});

test('minus on the last piece removes the line until Urungkan is tapped', async ({ page }) => {
    await openCart(page);
    const line = page.locator('.tk-cline');
    await line.getByRole('button', { name: 'Kurangi' }).click();
    await line.getByRole('button', { name: 'Kurangi' }).click();
    await expect(page.getByRole('button', { name: 'Urungkan' })).toBeVisible();
    await expect(cartBar(page)).toBeHidden();
    await page.getByRole('button', { name: 'Urungkan' }).click();
    await expect(cartBar(page)).toHaveText('1 barang');
});

test('Kosongkan keranjang empties at once and Urungkan brings the cart back', async ({ page }) => {
    await openCart(page);
    await page.getByRole('button', { name: 'Kosongkan keranjang' }).click();
    await expect(page.getByText('Keranjang dikosongkan')).toBeVisible();
    await expect(cartBar(page)).toBeHidden();
    await page.getByRole('button', { name: 'Urungkan' }).click();
    await expect(cartBar(page)).toHaveText('2 barang');
});

test('a discount refused with the keyboard up scrolls its message into view', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 640 });
    await openCart(page);
    await page.locator('.tk-cline').getByRole('button', { name: 'Diskon' }).click();
    const editor = page.getByRole('dialog', { name: 'Diskon barang' });
    await page.setViewportSize({ width: 360, height: 300 });
    await editor.getByLabel('Potongan').fill('abc');
    await editor.getByLabel('Potongan').press('Enter');
    await expect(editor.getByRole('alert')).toBeInViewport({ ratio: 1 });
});

test('Urungkan takes the text colour of a tinted toast, light and dark', async ({ page }) => {
    await openCart(page);
    for (const theme of ['light', 'dark']) {
        for (const kind of ['warning', 'danger']) {
            await page.evaluate(([theme, kind]) => {
                document.documentElement.dataset.theme = theme;
                Alpine.$data(document.querySelector('[x-data="till"]')).say('x', kind, () => {});
            }, [theme, kind]);
            const toast = page.locator('.tk-toast');
            await expect(toast).toHaveClass(new RegExp(`text-${kind}`));
            const colour = await toast.evaluate((el) => getComputedStyle(el).color);
            await expect(toast.getByRole('button', { name: 'Urungkan' })).toHaveCSS('color', colour);
        }
    }
});

