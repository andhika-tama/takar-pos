// The till page (Alpine, bundled with Livewire): products, cart, payment and the finished sale. GET /pos embeds the
// catalog (#till-catalog) and the translated messages (#till-text); no Indonesian is written here.
import { createCart, cashSuggestions, parseDiscount, percentText, unitChoices } from './cart.js';
import { filterProducts } from './search.js';
import { angka, rupiah } from './money.js';
import { receiptLines } from './receipt.js';
import { printReceipt } from '../print/escpos.js';

const json = (doc, id) => JSON.parse(doc.getElementById(id).textContent);

// randomUUID needs a secure context; a shop till on plain http gets the same v4 UUID from getRandomValues.
const uuid = () => crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16));

export function till() {
    let cart = null;
    let skew = 0; // server clock minus device clock: the promo in force is decided on the server's time
    let toastTimer = null;

    return {
        catalog: null,
        text: {},
        urls: {}, // data-checkout-url and data-till-url on the root element
        rev: 0, // the cart lives outside Alpine; this counter tells the view it changed
        view: 'sell', // sell | cart | pay | done (sell and cart share the screen from 640 px)
        category: null,
        query: '',
        online: navigator.onLine,
        toast: null, // {text, kind, undo?}
        editing: null, // unit id or 'tx' while a discount editor is open
        discType: 'percent',
        discText: '',
        discError: '',
        method: 'tunai',
        paid: null,
        keypad: false,
        keyed: '',
        confirmed: false,
        showReference: false,
        reference: '',
        busy: false,
        saleKey: null,
        done: null,

        init() {
            this.text = json(document, 'till-text');
            this.urls = { checkout: this.$el.dataset.checkoutUrl, till: this.$el.dataset.tillUrl };
            this.load(json(document, 'till-catalog'));
            window.addEventListener('online', () => (this.online = true));
            window.addEventListener('offline', () => (this.online = false));
            setInterval(() => this.rev++, 30000); // a promo may start or end while the page is open
        },

        load(catalog) {
            skew = Date.parse(catalog.generated_at) - Date.now();
            const options = { promos: catalog.promos, taxBp: catalog.tax.enabled ? catalog.tax.rate_bp : 0, discountLimitBp: catalog.discount_limit_bp };
            if (cart) cart.rebase(catalog.products, options);
            else cart = createCart({ ...options, owner: catalog.user.role === 'owner', now: () => new Date(Date.now() + skew) });
            this.catalog = catalog;
            this.changed();
        },

        changed() {
            this.rev++;
            this.saleKey = null; // a changed cart is a new sale attempt
        },

        rupiah,
        angka,
        unitChoices,

        get products() {
            return filterProducts(this.catalog.products, { query: this.query, categoryId: this.category });
        },
        get lines() {
            this.rev;
            return cart.lines();
        },
        get totals() {
            this.rev;
            return cart.totals();
        },
        get txDiscount() {
            this.rev;
            return cart.txDiscount();
        },
        unitPrice(product, unit) {
            this.rev;
            return cart.unitPrice(product, unit ?? product.units[0]);
        },
        baseName: (product) => product.units[0].name,

        say(text, kind = 'success', undo = null) {
            clearTimeout(toastTimer);
            this.toast = { text, kind, undo };
            toastTimer = setTimeout(() => (this.toast = null), kind === 'success' && !undo ? 2000 : 4000);
        },

        refusal(code, product) {
            if (code === 'stock') return this.text.stock.replace(':name', product?.name ?? '');
            if (code === 'discount_limit') return this.text.discount_limit.replace(':percent', percentText(this.catalog.discount_limit_bp));
            return this.text[code] ?? this.text.invalid_discount;
        },

        /** One function that adds a unit by id: product taps and unit buttons use it, and so will the scanner (Task 22). */
        addUnit(unitId) {
            const product = this.catalog.products.find((p) => p.units.some((u) => u.id === unitId));
            if (!product) return 'unknown';
            const code = cart.add(product, product.units.find((u) => u.id === unitId));
            if (code) {
                this.say(this.refusal(code, product), 'danger');
                return code;
            }
            this.changed();
            if (this.view === 'done') this.newSale(); // tablets: a tap on a tile starts the next sale
            return null;
        },

        step(line, by) {
            const code = cart.setQty(line.unit.id, line.quantity + by);
            if (code) return this.say(this.refusal(code, line.product), 'danger');
            this.changed();
            if (line.quantity + by === 0) {
                const { product, unit, manual_discount: discount } = line;
                this.say(this.text.removed, 'success', () => {
                    if (!cart.add(product, unit) && discount) cart.setItemDiscount(unit.id, discount);
                    this.changed();
                    this.toast = null;
                });
                if (!this.lines.length && this.view === 'cart') this.view = 'sell';
            }
        },

        openDiscount(target, current) {
            this.editing = target;
            this.discType = current?.type ?? 'percent';
            this.discText = current ? (current.type === 'percent' ? percentText(current.value).replace('%', '') : String(current.value)) : '';
            this.discError = '';
        },

        applyDiscount(clear = false) {
            const d = clear ? null : parseDiscount(this.discType, this.discText);
            if (!clear && !d) return (this.discError = this.text.invalid_number);
            const code = this.editing === 'tx' ? cart.setTxDiscount(d) : cart.setItemDiscount(this.editing, d);
            if (code) return (this.discError = this.refusal(code));
            this.changed();
            this.editing = null;
        },

        pay() {
            this.view = 'pay';
            this.method = 'tunai';
            this.paid = null;
            this.keypad = false;
            this.keyed = '';
            this.confirmed = false;
            this.showReference = false;
            this.reference = '';
        },

        get suggestions() {
            return cashSuggestions(this.totals.grand_total);
        },

        press(key) {
            if (key === 'back') this.keyed = this.keyed.slice(0, -1);
            else if ((this.keyed + key).length <= 12) this.keyed = (this.keyed + key).replace(/^0+/, '');
            this.paid = this.keyed === '' ? null : Number(this.keyed);
        },

        get change() {
            return (this.paid ?? 0) - this.totals.grand_total;
        },

        /** Why Selesaikan cannot be tapped yet, or null (PAY-2, PAY-3). */
        get blocked() {
            if (this.method === 'qris') return this.confirmed ? null : this.text.qris_unconfirmed;
            return this.paid !== null && this.change >= 0 ? null : this.text.short.replace(':amount', rupiah(Math.max(-this.change, 0)));
        },

        async finish() {
            if (this.busy) return;
            if (this.blocked) return this.say(this.blocked, 'warning');
            this.busy = true;
            this.saleKey ??= uuid(); // kept across retries, so a lost answer never records the sale twice
            const payment = this.method === 'tunai'
                ? { method: 'tunai', paid: this.paid }
                : { method: 'qris', confirmed: true, reference: this.reference.trim() || null };
            const body = cart.toCheckoutRequest(this.saleKey, payment);
            try {
                const response = await fetch(this.urls.checkout, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                    body: JSON.stringify(body),
                });
                const answer = await response.json().catch(() => ({}));
                if (response.ok) return this.complete(body, answer);
                this.say(answer.reason ? answer.message : this.text.not_sent, 'danger');
                if (['price_mismatch', 'promo_changed'].includes(answer.reason)) await this.reload();
            } catch {
                this.say(this.text.no_connection, 'danger');
            } finally {
                this.busy = false;
            }
        },

        complete(body, answer) {
            const totals = this.totals;
            const lines = this.lines;
            const tunai = body.payment.method === 'tunai';
            this.done = {
                ...answer,
                method: body.payment.method,
                change: tunai ? body.payment.paid - totals.grand_total : 0,
                receipt: {
                    number: answer.number,
                    sold_at: new Date(Date.now() + skew).toISOString(),
                    cashier: this.catalog.user.name,
                    items: lines.map((l) => ({
                        product_name: l.product.name, unit_name: l.unit.name, unit_factor: l.unit.factor, quantity: l.quantity,
                        unit_price: l.unit.sell_price, item_discount: l.item_discount, promo_name: l.promo?.name ?? null,
                    })),
                    transaction_discount_amount: totals.transaction_discount_amount,
                    tax_amount: totals.tax_amount,
                    grand_total: totals.grand_total,
                    payment: { method: body.payment.method, amount_tendered: tunai ? body.payment.paid : totals.grand_total, change_amount: tunai ? body.payment.paid - totals.grand_total : 0 },
                },
            };
            // The catalog stock is what the till caps quantities by; take this sale off it until the next load.
            for (const l of lines) l.product.stock_on_hand -= l.base_quantity;
            cart.clear();
            this.changed();
            this.view = 'done';
        },

        /** After price_mismatch or promo_changed: fetch the catalog again and re-price the cart, which stays as it was. */
        async reload() {
            try {
                const html = await (await fetch(this.urls.till, { headers: { Accept: 'text/html' } })).text();
                this.load(json(new DOMParser().parseFromString(html, 'text/html'), 'till-catalog'));
            } catch {
                this.say(this.text.no_connection, 'danger');
            }
        },

        // RCPT-1, M3-7(d): Bluetooth first; cancelled or unsupported opens the print dialog of the receipt page.
        print() {
            printReceipt(receiptLines(this.done.receipt, this.catalog.shop), () => {
                const url = `${this.done.receipt_url}?print=1`;
                if (!window.open(url, '_blank')) window.location.assign(url);
            });
        },

        newSale() {
            this.done = null;
            this.view = 'sell';
            this.query = '';
        },
    };
}
