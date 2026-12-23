// Small screens and short ones (SELL-10, SELL-11, OFF-11; REDESIGN.md section 7.1): boxes are measured, not only seen.
import { expect, test } from '@playwright/test';
import { cartBar, OWNER, product, signIn } from './till.js';

test.use({ serviceWorkers: 'block' });

const PHONE = { width: 360, height: 560 };
const body = (page) => page.locator('aside fieldset').locator('..');
const button = (page, name) => page.getByRole('button', { name, exact: true });

const still = (page) => page.route('**/api/till/snapshot', (route) => route.abort()); // the till's own refresh would undo it
/** Loads a changed catalog into the open till: `change` gets each product and returns it, or null to take it off sale. */
const reload = (page, change, arg) => page.evaluate(([change, arg]) => {
    const till = Alpine.$data(document.querySelector('[x-data="till"]'));
    const fn = new Function('p', 'arg', `return (${change})(p, arg)`);
    const catalog = JSON.parse(JSON.stringify(till.catalog));
    till.load({ ...catalog, products: catalog.products.map((p) => fn(p, arg)).filter(Boolean) });
}, [String(change), arg]);

/** Whole on screen, at least 44 px each way, and nothing lies over its middle. */
async function tappable(control) {
    await expect(control).toBeInViewport({ ratio: 1 });
    const box = await control.boundingBox();
    expect(Math.min(box.width, box.height)).toBeGreaterThanOrEqual(44);
    expect(await control.evaluate((el) => {
        const r = el.getBoundingClientRect();
        return el.contains(document.elementFromPoint(r.x + r.width / 2, r.y + r.height / 2));
    })).toBe(true);
}

/** The payment body does not scroll, and every control in it and the finish button can be tapped. */
async function fits(page, finish) {
    expect(await body(page).evaluate((el) => [el.scrollHeight - el.clientHeight, el.scrollWidth - el.clientWidth])).toEqual([0, 0]);
    for (const control of [...await body(page).locator('button:visible:enabled, input:visible:enabled').all(), button(page, finish)]) await tappable(control);
}

test('a product in the cart whose stock drops to zero keeps its count in the phone list', async ({ page }) => {
    await still(page);
    await signIn(page);
    const row = page.locator('[data-product-list] li').filter({ hasText: 'Teh Botol' });
    await product(page, 'Teh Botol').click();
    await row.getByRole('button', { name: 'dus' }).click();
    await expect(row.locator('.tk-count:visible')).toHaveText(['1 di keranjang', '1']);
    await reload(page, (p) => ({ ...p, stock_on_hand: p.name === 'Teh Botol' ? 0 : p.stock_on_hand }));
    await expect(row.locator('.tk-count:visible')).toHaveText(['2 di keranjang']);
    const other = page.locator('[data-product-list] li').filter({ hasText: 'Gula 1kg' });
    await expect(other.locator('.tk-count:visible')).toHaveCount(0);
});

test('a tap outside the discount panel gives the focus back to its button, unless the tap chose another control', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await still(page);
    await signIn(page);
    await product(page, 'Teh Botol').click();
    const opener = page.locator('.tk-cline').getByRole('button', { name: 'Diskon' });
    const editor = page.getByRole('dialog', { name: 'Diskon barang' });
    for (const close of [() => page.keyboard.press('Escape'), () => page.mouse.click(1000, 500)]) {
        await opener.click();
        await editor.getByLabel('Potongan').focus();
        await close();
        await expect(editor).toBeHidden();
        await expect(opener).toBeFocused();
    }
    await opener.click();
    await editor.getByLabel('Potongan').focus();
    await page.getByRole('searchbox').click();
    await expect(editor).toBeHidden();
    await page.waitForTimeout(100);
    await expect(page.getByRole('searchbox')).toBeFocused();

    await product(page, 'Gula 1kg').click();
    await reload(page, (p) => (p.name === 'Gula 1kg' ? null : p));
    const all = page.getByRole('alert').filter({ hasText: 'Tidak dijual lagi' }).locator('summary');
    await opener.click();
    await editor.getByLabel('Potongan').focus();
    await all.click();
    await expect(editor).toBeHidden();
    await page.waitForTimeout(100);
    await expect(all).toBeFocused();
});

test('a tap outside the status, the menu or the share sheet does the same', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await still(page);
    await signIn(page);
    await product(page, 'Teh Botol').click();
    const search = page.getByRole('searchbox');
    const check = async (opener, sheet) => {
        for (const [tap, focused] of [[() => page.mouse.click(500, 700), opener], [() => search.click(), search]]) {
            await opener.click();
            await expect(sheet.getByRole('button', { name: 'Tutup' })).toBeFocused();
            await tap();
            await expect(sheet).toBeHidden();
            await page.waitForTimeout(100);
            await expect(focused).toBeFocused();
        }
    };
    await check(page.locator('header [popovertarget=till-status]'), page.locator('#till-status'));
    await check(button(page, 'Menu kasir'), page.locator('#till-menu'));
    await page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }).click();
    await button(page, 'Uang pas').click();
    await button(page, 'Selesai').click();
    await check(button(page, 'Kirim WA'), page.locator('#till-share'));
});

/** The middle of a control, to tap where it lies whatever covers it. */
const middle = async (control) => {
    await control.scrollIntoViewIfNeeded();
    const box = await control.boundingBox();
    return [box.x + box.width / 2, box.y + box.height / 2];
};

const read = (page, get) => page.evaluate((get) => new Function('t', `return ${get}`)(Alpine.$data(document.querySelector('[x-data="till"]'))), get);

test('a tap outside the till menu only closes it: the product under it is not added', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await still(page);
    await signIn(page);
    await expect(product(page, 'Teh Botol')).toBeVisible();
    const menu = page.locator('#till-menu');
    await button(page, 'Menu kasir').click();
    await page.mouse.click(...await middle(product(page, 'Teh Botol')));
    await expect(menu).toBeHidden();
    await page.waitForTimeout(100);
    expect(await read(page, 't.lines.length')).toBe(0);
    await product(page, 'Teh Botol').click(); // the next tap counts
    expect(await read(page, 't.totals.count')).toBe(1);

    // The opener itself still closes it.
    await button(page, 'Menu kasir').click();
    await expect(menu).toBeVisible();
    await page.mouse.click(...await middle(button(page, 'Menu kasir')));
    await expect(menu).toBeHidden();

    // A drag outside, then a tap on a product, a key press and a scan: all of them count.
    await button(page, 'Menu kasir').click();
    const [x, y] = await middle(product(page, 'Teh Botol'));
    await page.mouse.move(x, y);
    await page.mouse.down();
    await page.mouse.move(x, y + 200, { steps: 4 });
    await page.mouse.up();
    if (await menu.isVisible()) await page.keyboard.press('Escape');
    await expect(menu).toBeHidden();
    await product(page, 'Teh Botol').click();
    expect(await read(page, 't.totals.count')).toBe(2);
    await button(page, 'Menu kasir').click();
    await page.mouse.click(x, y);
    await expect(menu).toBeHidden();
    await product(page, 'Teh Botol').focus();
    await page.keyboard.press('Enter');
    expect(await read(page, 't.totals.count')).toBe(3);
    await page.waitForTimeout(500);
    await page.keyboard.type('8991000000028'); // Teh Botol, dus
    await page.keyboard.press('Enter');
    expect(await read(page, 't.totals.count')).toBe(4);
});

test('a tap outside the discount panel only closes it: the other line keeps its quantity', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await still(page);
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await product(page, 'Teh Botol').click();
    await product(page, 'Gula 1kg').click();
    const line = (name) => page.locator('.tk-cline').filter({ hasText: name });
    await line('Gula 1kg').getByRole('button', { name: 'Diskon' }).click();
    const editor = page.getByRole('dialog', { name: 'Diskon barang' });
    await expect(editor).toBeVisible();
    await page.mouse.click(...await middle(line('Teh Botol').getByRole('button', { name: 'Kurangi' })));
    await expect(editor).toBeHidden();
    await page.waitForTimeout(100);
    expect(await read(page, 't.totals.count')).toBe(3);
});

test('a tap outside Kirim WA only closes it: the change stays on screen', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await still(page);
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }).click();
    await button(page, 'Uang pas').click();
    await button(page, 'Selesai').click();
    await button(page, 'Kirim WA').click();
    await expect(page.locator('#till-share')).toBeVisible();
    await page.mouse.click(...await middle(product(page, 'Teh Botol')));
    await expect(page.locator('#till-share')).toBeHidden();
    await page.waitForTimeout(100);
    expect(await read(page, '[t.view, t.lines.length]')).toEqual(['done', 0]);
});

test('a tap outside Lainnya does not follow the link under it', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 1100 });
    await signIn(page, OWNER);
    await page.goto('/products');
    const link = page.locator('.tk-tabs a:not([aria-current])').first(); // Barang masuk, above the sheet
    await button(page, 'Lainnya').click();
    await expect(page.locator('#more-menu')).toBeVisible();
    await page.mouse.click(...await middle(link));
    await expect(page.locator('#more-menu')).toBeHidden();
    await page.waitForTimeout(300);
    expect(new URL(page.url()).pathname).toBe('/products');
    await Promise.all([page.waitForURL('**/stock/receipts'), link.click()]);
});

test('"Masuk lagi" opens a new tab while the cart holds goods, and with unsent sales the menu says why Keluar will not go', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await still(page);
    await signIn(page);
    const set = (change) => page.evaluate((change) => new Function('t', change)(Alpine.$data(document.querySelector('[x-data="till"]'))), change);
    const link = page.locator('#till-status a');
    await expect(product(page, 'Teh Botol')).toBeVisible();
    await set("t.syncState = 'signin'");
    await expect(link).not.toHaveAttribute('target');
    await product(page, 'Teh Botol').click();
    await expect(link).toHaveAttribute('target', '_blank');

    await button(page, 'Menu kasir').click();
    const menu = page.locator('#till-menu');
    const why = menu.getByText('Belum bisa keluar: 2 penjualan belum terkirim.');
    await expect(menu.getByRole('button', { name: 'Keluar' })).toHaveAccessibleDescription('');
    await expect(why).toBeHidden();
    await set('t.counts = { unsent: 2, rejected: 0 }');
    await expect(why).toBeVisible();
    await expect(menu.getByRole('button', { name: 'Keluar' })).toHaveAccessibleDescription('Belum bisa keluar: 2 penjualan belum terkirim.');
});

test('KasirJumlahLain: the title is "Uang diterima" while the keys are up, else "Bayar"', async ({ page }) => {
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    for (const [width, level] of [[360, 1], [1180, 2]]) {
        await page.setViewportSize({ width, height: 740 });
        const title = (name) => page.getByRole('heading', { name, exact: true, level });
        await expect(title('Bayar')).toBeVisible();
        await button(page, 'Jumlah lain').click();
        await expect(title('Uang diterima')).toBeVisible();
        await expect(title('Bayar')).toBeHidden();
        await page.getByRole('button', { name: 'Kembali' }).filter({ visible: true }).click();
    }
});

test('OFF-11: at 360 px the whole status is readable beside the Demo badge', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await page.addInitScript(() => Object.defineProperty(window, 'isSecureContext', { get: () => false }));
    await signIn(page);
    await expect(product(page, 'Teh Botol')).toBeVisible();
    // As the server draws it on a demo install (pos.blade.php).
    await page.locator('header button[popovertarget=till-status]').evaluate((el) => el.insertAdjacentHTML('afterend', '<span data-demo-badge class="tk-badge tk-badge--neutral shrink-0">Demo</span>'));
    const text = page.locator('header [role=status] [x-text="status.text"]:visible');
    for (const [unsent, said] of [[0, 'Offline mati: buka lewat https'], [12, 'Offline mati: buka lewat https · 12 belum terkirim']]) {
        await page.evaluate((unsent) => { Alpine.$data(document.querySelector('[x-data="till"]')).counts = { unsent, rejected: 0 }; }, unsent);
        await expect(text).toHaveText(said);
        expect(await text.evaluate((el) => [el.scrollWidth - el.clientWidth, el.scrollHeight - el.clientHeight])).toEqual([0, 0]);
        const [header, pill] = [await page.locator('header').boundingBox(), await text.locator('..').boundingBox()];
        expect(header.height).toBe(56);
        expect(pill.y).toBeGreaterThanOrEqual(header.y);
        expect(pill.y + pill.height).toBeLessThanOrEqual(header.y + header.height);
        await expect(page.locator('[data-demo-badge]')).toBeInViewport({ ratio: 1 });
        await tappable(button(page, 'Menu kasir'));
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(360);
    }
});

test('SELL-10: at 960 × 600 cash, the keypad, QRIS and an unsettled QRIS sale need no scrolling', async ({ page }) => {
    await page.setViewportSize({ width: 960, height: 600 });
    await page.addInitScript(() => { indexedDB.open = () => { throw new Error('no storage'); }; });
    await page.route('**/pos/checkout', (route) => route.abort());
    await signIn(page);
    await product(page, 'Teh Botol').click();
    for (let i = 0; i < 10; i++) await page.locator('[data-product-list] li').filter({ hasText: 'Teh Botol' }).getByRole('button', { name: '+ dus' }).click();
    await page.locator('aside').getByRole('button', { name: 'Bayar', exact: true }).click();
    await fits(page, 'Selesai');
    await button(page, 'Uang pas').click();
    await fits(page, 'Selesai');
    await button(page, 'Jumlah lain').click();
    await fits(page, 'Selesai');
    for (const key of ['9', '000', '000']) await button(page, key).click();
    await fits(page, 'Selesai');
    await page.locator('aside').getByRole('button', { name: 'Kembali' }).click();
    await button(page, 'QRIS').click();
    await fits(page, 'Uang sudah masuk');
    await button(page, 'Uang sudah masuk').click();
    await expect(page.locator('#finish-unsettled')).toBeVisible();
    const said = page.getByRole('alert').filter({ hasText: 'Server belum menjawab' });
    await expect(said).toBeInViewport({ ratio: 1 });
    const [toast, pane] = [await said.boundingBox(), await page.locator('aside').boundingBox()];
    expect(toast.x + toast.width).toBeLessThanOrEqual(pane.x); // clear of Kembali and the total
    await tappable(page.locator('aside').getByRole('button', { name: 'Kembali' }));
    await fits(page, 'Uang sudah masuk');
    await tappable(button(page, 'Buat transaksi baru'));
    await page.evaluate(() => { Alpine.$data(document.querySelector('[x-data="till"]')).syncState = 'signin'; });
    await fits(page, 'Uang sudah masuk');
});

const LONG = ['Minyak Goreng Bimoli Klasik Kemasan Pouch 2 Liter', 'Susu Kental Manis Frisian Flag Cokelat Kaleng 490 gram', 'Beras Pandan Wangi Cianjur Kualitas Super Karung 5 kg'];

test('SELL-10: goods with long names that left the cart cover nothing to pay with at 360 × 560, and all are named on a tap', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await still(page);
    await signIn(page);
    await expect(product(page, 'Teh Botol')).toBeVisible();
    const four = ['Produk 01', 'Produk 02', 'Produk 03', 'Produk 04'];
    const names = [...LONG, 'Produk 04'];
    await reload(page, (p, [from, to]) => ({ ...p, name: to[from.indexOf(p.name)] ?? p.name }), [four, names]);
    for (const name of ['Teh Botol', ...names]) await product(page, name).click();
    await reload(page, (p, names) => (names.includes(p.name) ? null : p), names);
    const warning = page.getByRole('alert').filter({ hasText: 'Tidak dijual lagi' });
    await expect(warning).toBeInViewport({ ratio: 1 });
    await tappable(warning.getByRole('button', { name: 'Tutup' }));

    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    const change = page.locator('.tk-change');
    const clear = async () => {
        await fits(page, 'Selesai');
        await expect(change).toBeInViewport({ ratio: 1 });
        const [top, under] = [await warning.boundingBox(), await body(page).boundingBox()];
        expect(top.y + top.height).toBeLessThanOrEqual(under.y);
        await tappable(warning.getByRole('button', { name: 'Tutup' }));
    };
    await clear();
    await button(page, 'Jumlah lain').click();
    await clear(); // with "Kurang Rp…" above the finish button
    for (const key of ['9', '000', '0']) await button(page, key).click();
    await clear();

    const all = warning.locator('summary');
    await tappable(all);
    await all.click();
    for (const name of names) {
        const item = warning.getByRole('listitem').filter({ hasText: name });
        await item.scrollIntoViewIfNeeded();
        await expect(item).toBeInViewport({ ratio: 1 });
    }
    await all.click();
    await clear();
    await button(page, 'Selesai').click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    await expect(warning).toBeHidden();
});

test('three goods with long names leave right after a line was removed: Urungkan and Tutup are both in reach', async ({ page }) => {
    await page.setViewportSize(PHONE);
    await still(page);
    await signIn(page);
    await expect(product(page, 'Teh Botol')).toBeVisible();
    await reload(page, (p, names) => ({ ...p, name: names[['Produk 01', 'Produk 02', 'Produk 03'].indexOf(p.name)] ?? p.name }), LONG);
    for (const name of ['Teh Botol', ...LONG, 'Gula 1kg']) await product(page, name).click();
    await cartBar(page).click();
    await page.locator('.tk-cline').filter({ hasText: 'Gula 1kg' }).getByRole('button', { name: 'Kurangi' }).click();
    await reload(page, (p, names) => (names.includes(p.name) ? null : p), LONG);
    const warning = page.getByRole('alert').filter({ hasText: 'Tidak dijual lagi' });
    await tappable(warning.getByRole('button', { name: 'Tutup' }));
    await tappable(warning.getByRole('button', { name: 'Urungkan' }));
    await warning.getByRole('button', { name: 'Urungkan' }).click();
    await expect(page.locator('.tk-cline')).toHaveCount(2);
    await expect(warning.getByRole('button', { name: 'Urungkan' })).toBeHidden();
    await expect(warning).toBeVisible();
});

for (const [who, user] of [['Kasir', undefined], ['Owner', OWNER]]) {
    test(`at 360 × 560 the whole till menu fits: ${who}`, async ({ page }) => {
        await page.setViewportSize(PHONE);
        await signIn(page, user);
        await page.goto('/pos');
        await button(page, 'Menu kasir').click();
        const menu = page.locator('#till-menu');
        await expect(menu).toBeVisible();
        expect(await menu.evaluate((el) => el.scrollHeight - el.clientHeight)).toBe(0);
        for (const row of await menu.locator('button:visible, a:visible').all()) await tappable(row);
        await menu.getByRole('button', { name: 'Perbarui' }).click();
        await expect(menu.getByText('Data barang sudah diperbarui.')).toBeVisible();
        await tappable(menu.getByRole('button', { name: 'Keluar' }));
    });
}

test('at 360 × 560 the status sheet with one waiting sale needs no scrolling to "Kirim sekarang"', async ({ page, context }) => {
    await page.setViewportSize(PHONE);
    await signIn(page);
    await product(page, 'Teh Botol').click();
    await context.setOffline(true);
    await page.getByRole('button', { name: /^Bayar Rp/ }).click();
    await button(page, 'Uang pas').click();
    await button(page, 'Selesai').click();
    await expect(page.getByText('Penjualan selesai')).toBeVisible();
    await page.locator('header button[popovertarget=till-status]').click();
    const sheet = page.locator('#till-status');
    await expect(sheet.getByText(/^1 barang · Tunai/)).toBeVisible();
    expect(await sheet.evaluate((el) => el.scrollHeight - el.clientHeight)).toBe(0);
    await expect(button(page, 'Kirim sekarang')).toBeInViewport({ ratio: 1 });
    await context.setOffline(false);
    await cartBar(page).waitFor({ state: 'hidden' });
});

test('KasirTablet: a long name shows two lines on its tile, never a slice of a third', async ({ page }) => {
    await page.setViewportSize({ width: 1180, height: 820 });
    await still(page);
    await signIn(page);
    await expect(product(page, 'Gula 1kg')).toBeVisible();
    await reload(page, (p, name) => ({ ...p, name: p.name === 'Gula 1kg' ? name : p.name }), LONG[0]);
    const name = page.locator('.tk-tile__name').filter({ hasText: LONG[0] });
    await expect(name).toBeVisible();
    // The tile as tall as the tallest in its row, as beside one with a promo and two units.
    await page.locator('.tk-tile').filter({ hasText: LONG[0] }).evaluate((el) => { el.style.height = '200px'; });
    expect((await name.boundingBox()).height).toBe(40);
});

test('at 640 px a longer message has the whole width of its toast, with the buttons below it', async ({ page }) => {
    await page.setViewportSize({ width: 640, height: 800 });
    await still(page);
    await signIn(page);
    await expect(product(page, 'Gula 1kg')).toBeVisible();
    await page.evaluate(() => { const t = Alpine.$data(document.querySelector('[x-data="till"]')); t.say(t.text.maybe_recorded, 'danger'); });
    const toast = page.locator('.tk-toast');
    const [text, close, pane] = [await toast.locator('[x-text="toast?.text"]').boundingBox(), await toast.getByRole('button', { name: 'Tutup' }).boundingBox(), await page.locator('aside').boundingBox()];
    expect(text.height).toBeLessThanOrEqual(100);
    expect(close.y).toBeGreaterThanOrEqual(text.y + text.height);
    expect(close.x + close.width).toBeLessThanOrEqual(pane.x);
});
