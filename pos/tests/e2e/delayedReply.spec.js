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

/** Clicks a row removal whose reply is held, and expects the later row to refuse typing and to keep what it had. */
async function removeWhileTyping(page, remove, selector) {
    const last = page.locator(selector).last();
    const [had, rows] = [await last.inputValue(), await page.locator(selector).count()];
    await slow(page);
    const answered = reply(page);
    await remove.click();
    await expect.poll(() => last.evaluate((el) => el.closest('[inert]') !== null)).toBe(true);
    await last.click({ force: true });
    await page.keyboard.type('999');
    await expect(last).toHaveValue(had);
    await expect(page.locator(selector)).toHaveCount(rows); // still waiting for the reply
    await answered;
    await expect(page.locator(selector)).toHaveCount(rows - 1);
    await expect(page.locator(selector).last()).toHaveValue(had);
    await expect(page.locator('[inert]')).toHaveCount(0);
    await page.unroute(/livewire[^/]*\/update/);
}

/** Opens a product no other spec changes. */
async function openPlain(page, name) {
    await signIn(page, OWNER);
    await page.goto(`/products?edit=${php(`App\\Models\\Product::where('name', '${name}')->value('id')`)}`);
    await expect(field(page, 'units.0.sell_price')).toBeVisible();
}

const save = async (page) => {
    await page.getByRole('button', { name: 'Simpan', exact: true }).click();
    await expect(page.getByRole('status').filter({ hasText: 'tersimpan.' })).toBeVisible();
};

test('goods-in: a later line takes no text while a line is being removed, and what is typed after is saved', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/receipts');
    await field(page, 'supplier_id').selectOption({ index: 1 });
    for (const i of [0, 1, 2]) {
        if (i) await page.getByRole('button', { name: 'Tambah baris' }).click();
        await field(page, `lines.${i}.product_unit_id`).selectOption({ index: i + 1 });
        await field(page, `lines.${i}.unit_cost`).fill('1000');
    }
    const costs = 'input[id^="lines."][id$=".unit_cost"]';
    await removeWhileTyping(page, page.getByRole('button', { name: 'Hapus baris' }).first(), costs);
    await expect(page.getByRole('button', { name: 'Tambah baris' })).toBeFocused();
    await page.locator(costs).last().fill('12345');
    await page.getByRole('button', { name: 'Simpan barang masuk' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'Barang masuk tersimpan.' })).toBeVisible();
    expect(php("App\\Models\\PurchaseReceiptItem::orderByDesc('id')->limit(2)->pluck('unit_cost')")).toContain(12345);
});

test('product form: a later unit takes no text while a unit is being removed, and what is typed after is saved', async ({ page }) => {
    await openPlain(page, 'Produk 29');
    for (const [i, name, factor, price] of [[1, 'pak', '5', '19000'], [2, 'bal', '10', '37000']]) {
        await page.getByRole('button', { name: 'Tambah satuan' }).click();
        await field(page, `units.${i}.name`).fill(name);
        await field(page, `units.${i}.factor`).fill(factor);
        await field(page, `units.${i}.sell_price`).fill(price);
    }
    const prices = 'input[id^="units."][id$=".sell_price"]';
    await removeWhileTyping(page, page.getByRole('button', { name: 'Hapus satuan' }).first(), prices);
    await expect(page.getByRole('button', { name: 'Tambah satuan' })).toBeFocused();
    await page.locator(prices).last().fill('36000');
    await save(page);
    expect(php("App\\Models\\Product::where('name', 'Produk 29')->first()->units()->whereNull('deactivated_at')->orderBy('factor')->pluck('sell_price', 'name')"))
        .toEqual({ pcs: 3900, bal: 36000 });
    // As it was, for a repeat of this test on the same database.
    php("App\\Models\\Product::where('name', 'Produk 29')->first()->units()->where('factor', '>', 1)->update(['deactivated_at' => now()])");
});

test('product form: a later grosir row takes no text while one is being removed, and what is typed after is saved', async ({ page }) => {
    await openPlain(page, 'Produk 28');
    const add = page.getByRole('button', { name: 'Tambah harga grosir' }).first();
    // Five rows, the most there can be, so the add button only comes back with the reply.
    for (const [j, quantity, price] of [[0, '5', '3700'], [1, '10', '3600'], [2, '15', '3500'], [3, '20', '3400'], [4, '25', '3300']]) {
        await add.click();
        await field(page, `units.0.tiers.${j}.min_qty`).fill(quantity);
        await field(page, `units.0.tiers.${j}.unit_price`).fill(price);
    }
    const prices = 'input[id^="units.0.tiers."][id$=".unit_price"]';
    await removeWhileTyping(page, page.getByRole('button', { name: 'Hapus harga grosir' }).first(), prices);
    await expect(add).toBeFocused();
    await page.locator(prices).last().fill('3200');
    await save(page);
    expect(php("App\\Models\\Product::where('name', 'Produk 28')->first()->units()->first()->tiers")).toEqual(
        [[10, 3600], [15, 3500], [20, 3400], [25, 3200]].map(([min_qty, unit_price]) => ({ min_qty, unit_price })));
});

/** Clicks a row removal whose reply is held, moves to `to` and types there meanwhile: all of it stays, and so does the focus. */
async function moveOnDuringRemoval(page, remove, to, text) {
    await slow(page);
    const answered = reply(page);
    await remove.click();
    await to.click();
    await to.pressSequentially(text, { delay: 20 });
    await answered;
    await expect(page.locator('[inert]')).toHaveCount(0);
    await page.waitForTimeout(300);
    await expect(to).toBeFocused();
    await to.pressSequentially(' lagi');
    expect(await to.inputValue()).toContain(`${text} lagi`);
    await page.unrouteAll({ behavior: 'ignoreErrors' }); // the search field may have asked again
}

test('a field chosen while a line, unit or grosir row is being removed keeps the focus and the typing', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/receipts');
    await page.getByRole('button', { name: 'Tambah baris' }).click();
    const lines = page.getByRole('button', { name: 'Hapus baris' });
    await expect(lines).toHaveCount(2);
    await moveOnDuringRemoval(page, lines.first(), page.getByLabel('Cari nama atau scan barcode'), 'teh');

    await page.goto(`/products?edit=${php("App\\Models\\Product::where('name', 'Produk 27')->value('id')")}`);
    await page.getByRole('button', { name: 'Tambah satuan' }).click();
    await moveOnDuringRemoval(page, page.getByRole('button', { name: 'Hapus satuan' }), field(page, 'name'), ' besar');
    await page.getByRole('button', { name: 'Tambah harga grosir' }).first().click();
    await moveOnDuringRemoval(page, page.getByRole('button', { name: 'Hapus harga grosir' }), field(page, 'name'), ' baru');
});

test('removing a line at the top of a long goods-in form does not scroll to the add button at its end', async ({ page }) => {
    await page.setViewportSize({ width: 1280, height: 500 });
    await signIn(page, OWNER);
    await page.goto('/stock/receipts');
    const lines = page.getByRole('button', { name: 'Hapus baris' });
    for (let i = 2; i <= 9; i++) {
        await page.getByRole('button', { name: 'Tambah baris' }).click();
        await expect(lines).toHaveCount(i);
    }
    await lines.first().scrollIntoViewIfNeeded();
    const top = () => page.evaluate(() => document.querySelector('main').scrollTop);
    const before = await top();
    await lines.first().click();
    await expect(lines).toHaveCount(8);
    await expect(page.getByRole('button', { name: 'Tambah baris' })).toBeFocused();
    expect(await top()).toBe(before);
});

/**
 * A row removal pressed while two field checks are out: the later rows refuse typing from the press until the removal is
 * answered, also after the second check has redrawn the table. With `lost`, the removal itself gets no answer.
 */
async function removeWithChecksOut(page, checked, remove, selector, lost = false) {
    const last = page.locator(selector).last();
    const [had, rows] = [await last.inputValue(), await page.locator(selector).count()];
    let answered = 0;
    await page.route(/livewire[^/]*\/update/, async (route) => {
        const removal = /"method":"remove/.test(route.request().postData());
        await new Promise((done) => setTimeout(done, 1500));
        if (lost && removal) await route.abort();
        else await route.continue();
        answered++;
    });
    for (const [id, value] of checked) {
        await field(page, id).fill(value);
        await field(page, id).blur();
        await page.waitForTimeout(400); // each its own request
    }
    // Every frame from the press on in which the last row takes typing.
    await page.evaluate((selector) => {
        window.__open = 0;
        document.addEventListener('click', () => {
            const count = document.querySelectorAll(selector).length;
            const look = () => {
                const rows = document.querySelectorAll(selector);
                if (window.__done || rows.length < count) return;
                if (!rows[count - 1].closest('[inert]')) window.__open++;
                requestAnimationFrame(look);
            };
            window.__done = false;
            requestAnimationFrame(look);
        }, { once: true });
    }, selector);
    await remove.click();
    for (const seen of [0, 2]) { // before the removal is sent, and after the second check's reply
        await expect.poll(() => answered).toBeGreaterThanOrEqual(seen);
        if (seen) await page.waitForTimeout(300);
        await last.click({ force: true });
        await page.keyboard.type('9');
        await expect(last).toHaveValue(had);
        await expect(page.locator(selector)).toHaveCount(rows); // still waiting for the reply
    }
    if (lost) await page.evaluate(() => { window.__done = true; });
    expect(await page.evaluate(() => window.__open)).toBe(0);
    await expect(page.locator('[inert]')).toHaveCount(0);
    await expect(page.locator(selector)).toHaveCount(lost ? rows : rows - 1);
    await expect(page.locator(selector).last()).toHaveValue(had);
    await page.locator(selector).last().fill('4321'); // open again
    await page.unrouteAll({ behavior: 'ignoreErrors' });
}

test('a removed row stays away when the answer to an earlier field check comes last', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/receipts');
    const costs = page.locator('input[id^="lines."][id$=".unit_cost"]');
    await field(page, 'lines.0.unit_cost').fill('1000');
    await page.getByRole('button', { name: 'Tambah baris' }).click();
    await field(page, 'lines.1.unit_cost').fill('2000');
    await field(page, 'lines.1.unit_cost').blur();
    await page.waitForLoadState('networkidle');

    // Two checks out, the second one slow; the removal is answered at once.
    let checks = 0;
    await page.route(/livewire[^/]*\/update/, async (route) => {
        const response = await route.fetch();
        if (!/"method":"remove/.test(route.request().postData())) await new Promise((done) => setTimeout(done, ++checks === 1 ? 700 : 2500));
        await route.fulfill({ response });
    });
    for (const [id, value] of [['lines.0.quantity', '3'], ['lines.0.unit_cost', '1500']]) {
        await field(page, id).fill(value);
        await field(page, id).blur();
        await page.waitForTimeout(200); // each its own request
    }
    await page.getByRole('button', { name: 'Hapus baris' }).first().click();
    await page.waitForTimeout(4000);
    expect(checks).toBe(2);
    await expect(costs).toHaveCount(1);
    await expect(costs).toHaveValue('2000');
    await expect(page.locator('[inert]')).toHaveCount(0);
    await page.unrouteAll({ behavior: 'ignoreErrors' });
});

/**
 * Leaves a changed field by pressing a row removal, then saves in every way there is while that is under way, first behind
 * the field's own check and then behind the removal itself: nothing is saved. With `lost`, the removal gets no answer.
 */
async function saveDuringRemoval(page, [id, value], remove, save, selector, lost = false) {
    await field(page, id).focus();
    await page.waitForTimeout(500); // the check of the field before is answered
    const rows = await page.locator(selector).count();
    const sent = [];
    let answerRemoval;
    const tried = new Promise((done) => { answerRemoval = done; });
    await page.route(/livewire[^/]*\/update/, async (route) => {
        const body = route.request().postData();
        sent.push(/"method":"(remove|save)/.exec(body)?.[1] ?? 'check');
        // The removal waits for the second try, however slow this machine is: a save after its answer would be a good one.
        await (body.includes('"method":"remove') ? tried : new Promise((done) => setTimeout(done, 800)));
        if (lost && body.includes('"method":"remove')) await route.abort();
        else await route.continue();
    });
    const trySaving = async () => {
        await save.click();
        await page.evaluate(() => document.querySelector('main form[wire\\:submit]').requestSubmit()); // as Enter in a field does
    };
    await field(page, id).fill(value);
    await remove.click({ delay: 90 }); // the field's check is out before the button comes up
    await page.waitForTimeout(250);
    expect(sent).toEqual(['check']);
    await trySaving();
    await expect.poll(() => sent).toContain('remove');
    await trySaving();
    answerRemoval();
    await expect(page.locator('[inert]')).toHaveCount(0);
    await page.waitForTimeout(1200); // a save that was only put off would be answered by now
    expect(sent).toEqual(['check', 'remove']);
    await expect(page.locator(selector)).toHaveCount(lost ? rows : rows - 1);
    await page.unrouteAll({ behavior: 'ignoreErrors' });
}

test('a save pressed while a row is being removed does not go first: the removed row is never saved', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/receipts');
    await field(page, 'supplier_id').selectOption({ index: 1 });
    for (const i of [0, 1]) {
        if (i) await page.getByRole('button', { name: 'Tambah baris' }).click();
        await field(page, `lines.${i}.product_unit_id`).selectOption({ index: i + 1 });
        await field(page, `lines.${i}.unit_cost`).fill(`${i + 1}111`);
    }
    const receipts = () => php('App\\Models\\PurchaseReceipt::count()');
    const before = receipts();
    const costs = 'input[id^="lines."][id$=".unit_cost"]';
    const removeLine = page.getByRole('button', { name: 'Hapus baris' }).last();
    const saveLines = page.getByRole('button', { name: 'Simpan barang masuk' });
    await saveDuringRemoval(page, ['lines.0.quantity', '3'], removeLine, saveLines, costs, true);
    await saveDuringRemoval(page, ['lines.0.quantity', '4'], removeLine, saveLines, costs);
    expect(receipts()).toBe(before);
    await saveLines.click();
    await expect(page.getByRole('status').filter({ hasText: 'Barang masuk tersimpan.' })).toBeVisible();
    expect(receipts()).toBe(before + 1);
    expect(php("App\\Models\\PurchaseReceipt::latest('id')->first()->items()->get(['quantity', 'unit_cost'])")).toEqual([{ quantity: 4, unit_cost: 1111 }]);

    await page.goto(`/products?edit=${php("App\\Models\\Product::where('name', 'Produk 25')->value('id')")}`);
    const price = await field(page, 'units.0.sell_price').inputValue();
    await page.getByRole('button', { name: 'Tambah satuan' }).click();
    for (const [name, value] of [['name', 'pak'], ['factor', '5'], ['sell_price', '19000']]) await field(page, `units.1.${name}`).fill(value);
    await page.getByRole('button', { name: 'Tambah harga grosir' }).first().click();
    await field(page, 'units.0.tiers.0.min_qty').fill('5');
    await field(page, 'units.0.tiers.0.unit_price').fill('3000');
    const saveProduct = page.getByRole('button', { name: 'Simpan', exact: true }).filter({ visible: true });
    await saveDuringRemoval(page, ['units.0.sell_price', `${Number(price) + 100}`], page.getByRole('button', { name: 'Hapus harga grosir' }), saveProduct, 'input[id^="units.0.tiers."][id$=".unit_price"]');
    await saveDuringRemoval(page, ['units.0.sell_price', price], page.getByRole('button', { name: 'Hapus satuan' }), saveProduct, 'input[id^="units."][id$=".sell_price"]');
    await saveProduct.click();
    await expect(page.getByRole('status').filter({ hasText: 'tersimpan.' })).toBeVisible();
    expect(php("App\\Models\\Product::where('name', 'Produk 25')->first()->units()->whereNull('deactivated_at')->get(['factor', 'tiers'])")).toEqual([{ factor: 1, tiers: [] }]);
});

test('rows take no text from the press on a removal until its answer, with two field checks still out', async ({ page }) => {
    await signIn(page, OWNER);
    await page.goto('/stock/receipts');
    for (const i of [0, 1, 2]) {
        if (i) await page.getByRole('button', { name: 'Tambah baris' }).click();
        await field(page, `lines.${i}.unit_cost`).fill(`${i + 1}000`);
    }
    const removeLine = page.getByRole('button', { name: 'Hapus baris' }).first();
    const costs = 'input[id^="lines."][id$=".unit_cost"]';
    await removeWithChecksOut(page, [['lines.0.quantity', '3'], ['lines.0.unit_cost', '1500']], removeLine, costs, true);
    await removeWithChecksOut(page, [['lines.0.quantity', '4'], ['lines.0.unit_cost', '1600']], removeLine, costs);

    await page.goto(`/products?edit=${php("App\\Models\\Product::where('name', 'Produk 26')->value('id')")}`);
    for (const [i, name, factor, price] of [[1, 'pak', '5', '19000'], [2, 'bal', '10', '37000']]) {
        await page.getByRole('button', { name: 'Tambah satuan' }).click();
        await field(page, `units.${i}.name`).fill(name);
        await field(page, `units.${i}.factor`).fill(factor);
        await field(page, `units.${i}.sell_price`).fill(price);
    }
    await removeWithChecksOut(page, [['units.0.sell_price', '3700'], ['cost_price', '2900']],
        page.getByRole('button', { name: 'Hapus satuan' }).first(), 'input[id^="units."][id$=".sell_price"]');
    for (const [j, quantity, price] of [[0, '5', '3500'], [1, '10', '3400']]) {
        await page.getByRole('button', { name: 'Tambah harga grosir' }).first().click();
        await field(page, `units.0.tiers.${j}.min_qty`).fill(quantity);
        await field(page, `units.0.tiers.${j}.unit_price`).fill(price);
    }
    await removeWithChecksOut(page, [['units.0.sell_price', '3800'], ['cost_price', '3000']],
        page.getByRole('button', { name: 'Hapus harga grosir' }).first(), 'input[id^="units.0.tiers."][id$=".unit_price"]');
});

test('a second Escape, or a double tap on Kembali, closes only the confirm sheet: the form behind it keeps its text', async ({ page }) => {
    await signIn(page, OWNER);
    const sheet = page.getByRole('dialog');
    const ways = {
        Escape: () => page.keyboard.press('Escape'),
        Kembali: () => sheet.getByRole('button', { name: 'Kembali' }).click(),
    };
    for (const [how, press] of Object.entries(ways)) {
        const close = async () => {
            await press();
            await page.waitForTimeout(100);
            await press();
        };
        await page.goto(`/products?edit=${php("App\\Models\\Product::where('name', 'Teh Botol')->value('id')")}`);
        await field(page, 'name').fill('Teh Botol Besar');
        await page.getByRole('switch', { name: 'Aktif' }).click();
        await expect(sheet).toBeVisible();
        await slow(page);
        await close();
        await expect(sheet).toBeHidden();
        await page.waitForTimeout(2000); // a second cancel would be answered by now
        await expect(field(page, 'name'), how).toHaveValue('Teh Botol Besar');
        await page.unrouteAll({ behavior: 'ignoreErrors' });

        await page.goto('/staff');
        const add = page.getByRole('button', { name: 'Tambah kasir' });
        if (await add.isVisible()) await add.click();
        await field(page, 'name').fill('Rina');
        await field(page, 'username').fill('rina');
        await page.getByRole('button', { name: 'Nonaktifkan' }).first().click();
        await expect(sheet).toBeVisible();
        await slow(page);
        await close();
        await expect(sheet).toBeHidden();
        await page.waitForTimeout(2000);
        await expect(field(page, 'name'), how).toHaveValue('Rina');
        await expect(field(page, 'username'), how).toHaveValue('rina');
        await page.unrouteAll({ behavior: 'ignoreErrors' });
    }
});
