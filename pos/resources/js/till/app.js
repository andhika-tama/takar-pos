// The till page (Alpine, bundled with Livewire): products, cart, payment and the finished sale. GET /pos embeds the
// catalog (#till-catalog) and the translated messages (#till-text); no Indonesian is written here.
import { createCart, cashSuggestions, parseDiscount, percentText, unitChoices } from './cart.js';
import { filterProducts } from './search.js';
import { angka, rupiah } from './money.js';
import { receiptLines } from './receipt.js';
import { printReceipt } from '../print/escpos.js';
import { createDetector, resolveScan } from '../scan/detector.js';
import { createSound } from '../scan/sound.js';

const json = (doc, id) => JSON.parse(doc.getElementById(id).textContent);

// randomUUID needs a secure context; a shop till on plain http gets the same v4 UUID from getRandomValues.
const uuid = () => crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16));

/** SELL-10: the change figure steps down from money-xl to money-lg above Rp999.999, so it fits beside its label at 360 px. */
export const changeClass = (amount) => (rupiah(amount).length > 9 ? 'text-money-lg' : 'text-money-xl');

export function till() {
    let cart = null;
    let skew = 0; // server clock minus device clock: the promo in force is decided on the server's time
    let toastTimer = null;

    return {
        catalog: null,
        text: {},
        urls: {}, // data-checkout-url and data-snapshot-url on the root element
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
        busy: false, // a checkout request is in flight
        pending: null, // the sale sent without a definite answer: {request, lines, totals}; retried as is
        giveUpAsked: false,
        saleKey: null,
        done: null,
        sound: null,
        muted: false, // scan sounds off on this device

        init() {
            this.text = json(document, 'till-text');
            this.urls = { checkout: this.$el.dataset.checkoutUrl, snapshot: this.$el.dataset.snapshotUrl, csrf: document.querySelector('meta[name="csrf-token"]').content };
            this.load(json(document, 'till-catalog'));
            window.addEventListener('online', () => (this.online = true));
            window.addEventListener('offline', () => (this.online = false));
            setInterval(() => this.rev++, 30000); // a promo may start or end while the page is open
            this.sound = createSound();
            this.muted = this.sound.muted;
            // An open menu or sheet (popover) or a native dialog (SCAN-3). The done view is not locked: a scan starts the next sale.
            createDetector({ onScan: (code) => this.scan(code, !!document.querySelector('dialog[open], :popover-open')) });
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
        changeClass,

        /** While a sale is in flight or its answer was lost, the cart and payment are frozen. */
        get locked() {
            return this.busy || this.pending !== null;
        },

        refuseLocked() {
            if (!this.locked) return false;
            this.say(this.text.locked, 'warning');
            return true;
        },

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
            if (code === 'stock') return this.text.stock.replace(':name', () => product?.name ?? '');
            if (code === 'discount_limit') return this.text.discount_limit.replace(':percent', () => percentText(this.catalog.discount_limit_bp));
            return this.text[code] ?? this.text.invalid_discount;
        },

        /** One function that adds a unit by id: product taps and unit buttons use it, and so will the scanner (Task 22). */
        addUnit(unitId) {
            const product = this.catalog.products.find((p) => p.units.some((u) => u.id === unitId));
            if (!product) return 'unknown';
            if (this.refuseLocked()) return 'locked';
            const code = cart.add(product, product.units.find((u) => u.id === unitId));
            if (code) {
                this.say(this.refusal(code, product), 'danger');
                return code;
            }
            this.changed();
            if (this.view === 'done') this.newSale(); // tablets: a tap on a tile starts the next sale
            return null;
        },

        /** SCAN-1..3: a scanned barcode adds its unit, or leaves the cart as it was and says why. */
        scan(barcode, dialogOpen = false) {
            const fail = (text, kind) => {
                this.say(text, kind);
                this.sound?.error();
            };
            if (dialogOpen) return fail(this.text.scan_dialog, 'warning');
            if (this.locked || this.view === 'pay') return fail(this.text.scan_locked, 'warning');
            const held = {};
            for (const l of cart.lines()) held[l.product.id] = (held[l.product.id] ?? 0) + l.base_quantity;
            const found = resolveScan(barcode, this.catalog, held);
            if (found.error) return fail(this.text[`scan_${found.error}`].replace(':code', () => barcode), 'danger');
            if (this.addUnit(found.unit.id)) return this.sound?.error(); // addUnit has said why
            this.say(this.text.scan_added.replace(':name', () => found.product.name).replace(':unit', () => found.unit.name), 'success');
            this.sound?.success();
        },

        toggleSound() {
            this.sound.setMuted(!this.muted);
            this.muted = this.sound.muted;
        },

        step(line, by) {
            if (this.refuseLocked()) return;
            const code = cart.setQty(line.unit.id, line.quantity + by);
            if (code) return this.say(this.refusal(code, line.product), 'danger');
            this.changed();
            if (line.quantity + by === 0) {
                const { product, unit, manual_discount: discount } = line;
                this.say(this.text.removed, 'success', () => {
                    if (this.refuseLocked()) return;
                    if (!cart.add(product, unit) && discount) cart.setItemDiscount(unit.id, discount);
                    this.changed();
                    this.toast = null;
                });
                if (!this.lines.length && this.view === 'cart') this.view = 'sell';
            }
        },

        openDiscount(target, current) {
            if (this.refuseLocked()) return;
            this.editing = target;
            this.discType = current?.type ?? 'percent';
            this.discText = current ? (current.type === 'percent' ? percentText(current.value).replace('%', '') : String(current.value)) : '';
            this.discError = '';
        },

        applyDiscount(clear = false) {
            if (this.refuseLocked()) return;
            const d = clear ? null : parseDiscount(this.discType, this.discText);
            if (!clear && !d) return (this.discError = this.text.invalid_number);
            const code = this.editing === 'tx' ? cart.setTxDiscount(d) : cart.setItemDiscount(this.editing, d);
            if (code) return (this.discError = this.refusal(code));
            this.changed();
            this.editing = null;
        },

        pay() {
            if (this.refuseLocked()) return;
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
            if (this.locked) return;
            if (key === 'back') this.keyed = this.keyed.slice(0, -1);
            else if ((this.keyed + key).length <= 12) this.keyed = (this.keyed + key).replace(/^0+/, '');
            this.paid = this.keyed === '' ? null : Number(this.keyed);
        },

        get change() {
            return (this.paid ?? 0) - this.totals.grand_total;
        },

        /** Kurang Rp…, while Tunai received is below the total (PAY-2); null once it covers it. */
        get short() {
            return this.paid !== null && this.change >= 0 ? null : this.text.short.replace(':amount', () => rupiah(Math.max(-this.change, 0)));
        },

        /** Why Selesaikan cannot be tapped yet, or null (PAY-2, PAY-3). A pending sale is only ever retried as sent. */
        get blocked() {
            if (this.pending) return null;
            if (this.totals.invalid) return this.text.fix_discount;
            if (this.method === 'qris') return this.confirmed ? null : this.text.qris_unconfirmed;
            return this.short;
        },

        back() {
            if (this.refuseLocked()) return;
            if (this.keypad) this.keypad = false;
            else this.view = 'cart';
        },

        async finish() {
            if (this.busy) return;
            if (this.blocked) return this.say(this.blocked, 'warning');
            this.busy = true;
            try {
                if (!this.pending) {
                    this.saleKey ??= uuid();
                    const payment = this.method === 'tunai'
                        ? { method: 'tunai', paid: this.paid }
                        : { method: 'qris', confirmed: true, reference: this.reference.trim() || null };
                    this.pending = cart.checkout(this.saleKey, payment);
                }
                await this.send(this.pending);
            } catch {
                this.say(this.text.fix_discount, 'danger'); // pricing refused the cart: nothing was sent
            } finally {
                this.busy = false;
            }
        },

        // Until a 2xx or a 422 the server may or may not have recorded the sale, so the same body and key are kept for
        // "Coba lagi" and the cart stays frozen; a new key could record it twice.
        async send(sale) {
            let response;
            let answer;
            try {
                response = await fetch(this.urls.checkout, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.urls.csrf },
                    body: JSON.stringify(sale.request),
                    signal: AbortSignal.timeout(20000),
                });
                answer = await response.json().catch(() => ({}));
            } catch {
                return this.say(this.text.no_connection, 'danger');
            }
            if (response.ok) {
                this.pending = null;
                return this.complete(sale, answer);
            }
            if (response.status !== 422) return this.say(this.text.no_answer, 'danger');
            this.pending = null; // refused: nothing was recorded
            this.saleKey = null;
            this.say(answer.reason ? answer.message : this.text.not_sent, 'danger');
            if (answer.reason !== 'payment') await this.reload(); // stale prices, promos, limit, units or stock
        },

        /** The Kasir gives up on a sale whose answer was lost, after confirming: the cart unlocks, the key is kept. */
        giveUp() {
            if (this.busy) return;
            this.pending = null;
            this.giveUpAsked = false;
        },

        // Everything shown and taken off stock comes from what was sent, never from the live cart.
        complete({ request: body, lines, totals }, answer) {
            const tunai = body.payment.method === 'tunai';
            this.done = {
                ...answer,
                method: body.payment.method,
                change: tunai ? body.payment.paid - body.client_total : 0,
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
                    grand_total: body.client_total,
                    payment: { method: body.payment.method, amount_tendered: tunai ? body.payment.paid : body.client_total, change_amount: tunai ? body.payment.paid - body.client_total : 0 },
                },
            };
            // The catalog stock is what the till caps quantities by; take this sale off it until the next load.
            for (const l of lines) l.product.stock_on_hand -= l.base_quantity;
            cart.clear();
            this.changed();
            this.view = 'done';
            this.giveUpAsked = false;
        },

        /** After price_mismatch or promo_changed: fetch the catalog again and re-price the cart, which stays as it was. */
        async reload() {
            try {
                const res = await fetch(this.urls.snapshot, { headers: { Accept: 'application/json' } });
                if (!res.ok) throw new Error(res.status);
                this.load(await res.json());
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
