// REDESIGN.md T6.2: names, headings and references on every page, the way Tab and the panels treat the focus, and the
// contrast of what the shared tokens do not settle.
import { expect, test } from '@playwright/test';
import { php } from './env.js';
import { OWNER, product, signIn } from './till.js';

test.use({ serviceWorkers: 'block' });

const button = (page, name) => page.getByRole('button', { name, exact: true });
const till = (page, change) => page.evaluate((change) => new Function('till', change)(Alpine.$data(document.querySelector('[x-data="till"]'))), change);

/** What a screen reader would stumble over on this page, as messages. Names come from the browser's own accessibility tree. */
async function faults(page, what) {
    const cdp = await page.context().newCDPSession(page);
    const { nodes } = await cdp.send('Accessibility.getFullAXTree');
    await cdp.detach();
    const roles = ['button', 'link', 'textbox', 'searchbox', 'combobox', 'checkbox', 'radio', 'switch', 'dialog', 'image'];
    const nameless = nodes.filter((n) => !n.ignored && roles.includes(n.role?.value) && !n.name?.value?.trim()).map((n) => `${n.role.value} without a name`);
    const wrong = await page.evaluate(() => {
        const out = [];
        const h1 = [...document.querySelectorAll('h1')].filter((el) => el.checkVisibility()).length;
        if (h1 !== 1) out.push(`${h1} h1`);
        const ids = [...document.querySelectorAll('[id]')].map((el) => el.id);
        for (const id of new Set(ids.filter((id, i) => ids.indexOf(id) !== i))) out.push(`id ${id} twice`);
        if (document.querySelector('[tabindex]:not([tabindex="0"], [tabindex="-1"])')) out.push('positive tabindex');
        for (const name of ['aria-controls', 'aria-labelledby', 'aria-describedby', 'for', 'popovertarget']) {
            for (const el of document.querySelectorAll(`[${name}]`)) {
                for (const id of el.getAttribute(name).split(/\s+/)) if (!document.getElementById(id)) out.push(`${name} points to no ${id}`);
            }
        }
        return out;
    });
    return [...nameless, ...wrong].map((fault) => `${what}: ${fault}`);
}

/** Tabs through the page once. Every stop has a ring and is wholly in view, under no bar; returns what is not, as messages. */
async function tabThrough(page, what) {
    const wrong = [];
    let stops = 0;
    await page.evaluate(() => { document.activeElement.blur(); window.__stops = new Set(); });
    for (let blank = 0; stops < 90 && blank < 2;) {
        await page.keyboard.press('Tab');
        const stop = await page.evaluate(() => {
            const el = document.activeElement;
            if (el === document.body) return 'blank';
            if (window.__stops.has(el)) return el === window.__last ? 'same' : 'again'; // a date field has several stops
            window.__stops.add(window.__last = el);
            const name = el.getAttribute('aria-label') || el.id || el.textContent.trim().slice(0, 30);
            if (getComputedStyle(el).outlineStyle === 'none') return `${name}: no ring`;
            const drawn = el.offsetWidth > 2 ? el : el.closest('label'); // a radio button hidden for its label
            const box = drawn.getBoundingClientRect();
            const free = [0.15, 0.85].every((y) => {
                const top = document.elementFromPoint(box.x + box.width / 2, box.y + box.height * y);
                return top && (el.contains(top) || el.closest('label, .tk-field, .relative:not(main)')?.contains(top));
            });
            return free ? null : `${name}: covered or out of view`;
        });
        if (stop === 'blank') blank++;
        else if (stop === 'again') break;
        else if (stop !== 'same') {
            stops++;
            if (stop) wrong.push(`${what}: ${stop}`);
        }
    }
    expect(stops, what).toBeGreaterThan(1);
    return wrong;
}

test('every page has one h1, a name on every control, and ids that are unique and found', async ({ page }) => {
    const id = php("App\\Models\\Product::where('name', 'Teh Botol')->value('id')");
    const wrong = [];
    for (const path of ['/login', '/offline']) {
        await page.goto(path);
        wrong.push(...await faults(page, path));
    }
    await signIn(page, OWNER);
    for (const path of ['/', '/sales', '/sales/rejected', '/closing', '/products', `/products?edit=${id}`, '/stock/receipts', '/stock/adjustments', '/stock/counts',
        '/stock/gaps', `/stock/movements?product=${id}`, '/categories', '/restock', '/restock?tab=jarang-laku', '/restock/orders', '/suppliers', '/promos',
        `/promos?product=${id}`, '/reports/omzet', '/reports/omzet?tab=produk', '/reports/omzet?tab=jam', '/settings', '/staff', '/data']) {
        await page.goto(path);
        await expect(page.locator('h1')).toBeVisible();
        wrong.push(...await faults(page, path));
    }
    expect(wrong).toEqual([]);
});

test('with Tab no control is left under a sticky bar or cut by the edge, at 200% zoom and on a phone', async ({ page }) => {
    const id = php("App\\Models\\Product::where('name', 'Teh Botol')->value('id')");
    await signIn(page, OWNER);
    const wrong = [];
    for (const [width, height] of [[640, 400], [390, 740]]) { // 1280 × 800 at 200%
        await page.setViewportSize({ width, height });
        for (const path of ['/settings', `/products?edit=${id}`, '/products', `/promos?product=${id}`]) {
            await page.goto(path);
            wrong.push(...await tabThrough(page, `${path} at ${width} px`));
        }
        for (const [path, open] of [['/stock/receipts', 'Catat barang masuk'], ['/stock/adjustments', 'Sesuaikan stok']]) {
            await page.goto(path);
            await button(page, open).click();
            await expect(page.locator('main [type="submit"]:visible')).toBeVisible();
            wrong.push(...await tabThrough(page, `${path} form at ${width} px`));
        }
    }
    expect(wrong).toEqual([]);
});

/** Opened from the keyboard: the focus goes in, Tab and Shift+Tab keep it there, Escape closes, the opener has it again. */
async function holdsFocus(page, opener, panel) {
    await opener.focus();
    await page.keyboard.press('Enter');
    await expect(panel).toBeVisible();
    const inside = () => panel.evaluate((el) => el.contains(document.activeElement));
    await expect.poll(inside).toBe(true);
    for (const key of ['Tab', 'Shift+Tab']) {
        for (let i = 0; i < 12; i++) {
            await page.keyboard.press(key);
            expect(await inside(), `${key} ${i + 1}`).toBe(true);
        }
    }
    await page.keyboard.press('Escape');
    await expect(panel).toBeHidden();
    await expect(opener).toBeFocused();
}

test('Lainnya and the confirm sheet hold the focus, and Escape gives it back', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 740 });
    await signIn(page, OWNER);
    for (const path of ['/', '/data']) { // /data is a page without a Livewire component
        await page.goto(path);
        await holdsFocus(page, button(page, 'Lainnya'), page.locator('#more-menu'));
    }
    await button(page, 'Lainnya').click();
    await page.mouse.click(200, 30);
    await expect(page.locator('#more-menu')).toBeHidden();
    await expect(button(page, 'Lainnya')).toBeFocused();
    // A tap outside on a select or on a label: that field has the focus.
    await page.setViewportSize({ width: 390, height: 1100 });
    await page.goto('/stock/adjustments');
    await button(page, 'Sesuaikan stok').click();
    const select = page.locator('#product_id');
    await expect(select).toBeVisible();
    for (const tapped of [page.locator('label[for=product_id]'), select]) {
        await page.locator('nav [popovertarget=more-menu]').click();
        await expect(page.locator('#more-menu')).toBeVisible();
        await tapped.click();
        await expect(page.locator('#more-menu')).toBeHidden();
        await page.waitForTimeout(100);
        await expect(select).toBeFocused();
        await select.blur();
    }
    await page.setViewportSize({ width: 390, height: 740 });
    await page.goto('/staff');
    await holdsFocus(page, page.getByRole('button', { name: 'Nonaktifkan' }).first(), page.getByRole('dialog'));
    expect(php("App\\Models\\User::where('active', false)->count()")).toBe(0);
});

/** Contrast of two computed colours; the second is opaque. */
const contrast = (page, one, other) => page.evaluate((colors) => {
    const canvas = Object.assign(document.createElement('canvas'), { width: 1, height: 1 }).getContext('2d', { willReadFrequently: true });
    const [bottom, top] = colors.map((color) => { // painted over each other, as on the page
        canvas.fillStyle = color;
        canvas.fillRect(0, 0, 1, 1);
        return [...canvas.getImageData(0, 0, 1, 1).data].slice(0, 3).map((v) => (v / 255 <= 0.03928 ? v / 255 / 12.92 : ((v / 255 + 0.055) / 1.055) ** 2.4));
    }).map(([r, g, b]) => 0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05);
    return Math.max(top, bottom) / Math.min(top, bottom);
}, [other, one]);
const style = (locator, name, pseudo) => locator.evaluate((el, [name, pseudo]) => getComputedStyle(el, pseudo)[name], [name, pseudo]);

for (const theme of ['light', 'dark']) {
    test(`the till, ${theme}: names and headings in every view; placeholders and the ring on a toast can be seen`, async ({ page }) => {
        await page.addInitScript((theme) => localStorage.setItem('takar-theme', theme), theme);
        await page.route('**/api/till/snapshot', (route) => route.abort());
        await signIn(page);
        await product(page, 'Teh Botol').click();
        const wrong = await faults(page, 'products');
        for (const [what, change] of [['cart', "till.view = 'cart'"], ['cash', 'till.pay()'], ['keypad', 'till.keypad = true'], ['QRIS', 'till.keypad = false; till.showQris()']]) {
            await till(page, change);
            wrong.push(...await faults(page, what));
        }
        const reference = page.getByLabel('Referensi atau 4 digit terakhir (opsional)');
        expect(await contrast(page, await style(reference, 'color', '::placeholder'), await style(reference, 'backgroundColor'))).toBeGreaterThanOrEqual(4.5);
        for (const kind of ['success', 'warning', 'danger']) {
            await till(page, `till.view = 'sell'; till.say('Dihapus', '${kind}', () => {})`);
            const undo = button(page, 'Urungkan').filter({ visible: true });
            await page.locator('.tk-toast').evaluate((el) => [...el.querySelectorAll('button')].find((b) => b.checkVisibility()).focus({ focusVisible: true }));
            expect(await contrast(page, await style(undo, 'outlineColor'), await style(page.locator('.tk-toast'), 'backgroundColor')), kind).toBeGreaterThanOrEqual(3);
        }
        for (const id of ['till-status', 'till-menu']) {
            await page.evaluate((id) => document.getElementById(id).showPopover(), id);
            wrong.push(...await faults(page, id));
            await page.evaluate((id) => document.getElementById(id).hidePopover(), id);
        }
        await holdsFocus(page, page.locator('header [popovertarget=till-status]'), page.locator('#till-status'));
        await holdsFocus(page, button(page, 'Menu kasir'), page.locator('#till-menu'));
        expect(wrong).toEqual([]);
    });
}
