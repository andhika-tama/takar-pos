// The till page (Alpine, bundled with Livewire): products, cart, payment and the finished sale. GET /pos embeds the
// catalog (#till-catalog) and the translated messages (#till-text); no Indonesian is written here.
import { createCart, cashSuggestions, overLimit, parseDiscount, percentText } from './cart.js';
import { filterProducts } from './search.js';
import { angka, rupiah } from './money.js';
import { receiptLines } from './receipt.js';
import { receiptShare } from '../share/receiptShare.js';
import { printReceipt } from '../print/escpos.js';
import { createDetector, resolveScan } from '../scan/detector.js';
import { cameraSupported, startCamera } from '../scan/camera.js';
import { createSound } from '../scan/sound.js';
import { openTillDb } from './db.js';
import { createOutbox } from './outbox.js';
import { availableBaseQty, offlineCashier, promoAt, requiresConnection } from './offlineRules.js';
import { loadSnapshot, requestPersistence, saveSnapshot } from './snapshot.js';
import { receiptNumber, staleHours, startSyncLoop, submitSale } from './sync.js';

// As in sync.js: a signed-out user is answered 401 or 419, or redirected to /login.
const signedOut = (response) => response?.type === 'opaqueredirect' || response?.status === 401 || response?.status === 419;

/**
 * fetch, for a page that outlives its session: after "Masuk lagi" in another tab the token in this page is an old one.
 * Browsers send Sec-Fetch-Site, which the server takes instead, only over HTTPS. So a 419, which records nothing, is
 * asked once more with the token of the session the browser holds now, from the cookie the server sets for that.
 */
async function request(url, options) {
    const response = await fetch(url, options);
    const token = response.status === 419 && /(?:^|; )XSRF-TOKEN=([^;]+)/.exec(globalThis.document?.cookie)?.[1];
    if (!token) return response;
    const { 'X-CSRF-TOKEN': old, ...headers } = options.headers;
    return fetch(url, { ...options, headers: { ...headers, 'X-XSRF-TOKEN': decodeURIComponent(token) } });
}

/** Product id -> base quantity of it in these cart lines. */
function baseByProduct(lines) {
    const sum = {};
    for (const l of lines) sum[l.product.id] = (sum[l.product.id] ?? 0) + l.base_quantity;
    return sum;
}

/** A line in a message: "Gula 1 kg (2 pcs)". */
const lineText = (l) => `${l.product.name} (${angka(l.quantity)} ${l.unit.name})`;

const json = (doc, id) => JSON.parse(doc.getElementById(id).textContent);

// randomUUID needs a secure context; a shop till on plain http gets the same v4 UUID from getRandomValues.
const uuid = () => crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (c) => (c ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (c / 4)))).toString(16));

/** SELL-10: the change figure steps down from money-xl to money-lg above Rp999.999, so it fits beside its label at 360 px. */
export const changeClass = (amount) => (rupiah(amount).length > 9 ? 'text-money-lg' : 'text-money-xl');

/** Puts lines and discounts into a cart through its own rules, quantities first; true when a discount was refused. */
function fill(target, lines, tx) {
    for (const l of lines) {
        target.add(l.product, l.unit);
        target.setQty(l.unit.id, l.quantity);
    }
    const refused = lines.filter((l) => l.manual_discount).map((l) => target.setItemDiscount(l.unit.id, l.manual_discount));
    if (tx && lines.length) refused.push(target.setTxDiscount(tx));
    return refused.some(Boolean);
}

/** @param {{outbox?: object, loop?: object, deviceId?: string, tick?: () => number}} deps  set by start() in the browser, passed in by tests */
export function till(deps = {}) {
    let cart = null;
    let skew = 0; // server clock minus device clock, from a snapshot fetched this page session (Ruling M4-11); else 0
    let unsent = new Map(); // product id -> base quantity in this device's unsent sales; they hold stock back (OFF-5)
    const clock = () => new Date(Date.now() + skew);
    let drawn = null; // the promos in force when the list prices were last drawn
    let trial = null; // a copy of what the open discount editor is about; it prices the draft
    let toastTimer = null;
    let stopCamera = null;
    let opener = null; // what had focus when the camera opened
    let db = null;
    let attempt = null; // the sale being sent, or sent without an answer: a retry sends exactly this one (SELL-4)
    let held = null; // the load() arguments of a catalog that came in during an attempt
    let quietUntil = 0; // finish() ignores taps until then: a double tap must not answer the total warning
    let newSaleFrom = 0; // "Transaksi baru" ignores taps until then: the second of a double tap must not skip the change
    let tapsFrom = 0; // product taps are ignored until then: the second of a double tap on "Transaksi baru" lands on what was under it
    let taken = 0; // how often a recorded sale came off the stock: a snapshot asked for before that still counts its goods
    let { outbox = null, loop = null, deviceId = null, tick = () => performance.now() } = deps;

    return {
        catalog: null,
        text: {},
        urls: {}, // data-*-url on the root element
        rev: 0, // the cart lives outside Alpine; this counter tells the view it changed
        qty: { units: {}, products: {} }, // cart quantities by id, read by every row of the list: stored by changed()
        priceRev: 0, // list prices follow the catalog and the promos in force, never the cart: a tap does not redraw every row
        view: 'sell', // sell | cart | pay | done (sell and cart share the screen from 640 px)
        wide: false, // from 640 px: product tiles, with the cart pane beside them
        category: null,
        query: '',
        online: navigator.onLine,
        toast: null, // {text, kind, undo?, message}: message is the text without the goods warning
        gone: [], // lines a reload took out of the cart: warned about until "Tutup", or the Kasir empties or finishes it
        editing: null, // unit id or 'tx' while a discount editor is open
        discType: 'percent',
        discText: '',
        discError: '',
        discName: '', // the product being discounted
        discBase: 0, // the amount the discount applies to
        method: 'tunai',
        paid: null,
        keypad: false,
        keyed: '',
        confirmed: false,
        reference: '',
        quote: null, // the total the customer was shown for QRIS (PAY-3)
        busy: false, // a checkout request is in flight
        saleKey: null,
        counts: { unsent: 0, rejected: 0 }, // the device outbox (OFF-11)
        unsentList: [],
        rejectedList: [],
        dismissing: null, // the key of the rejected sale whose removal is being confirmed
        syncFailures: 0,
        syncState: 'idle', // idle | sending | retrying | signin (the sync loop)
        persisted: true, // false: the browser refused persistent storage (D16)
        refreshing: false, // "Perbarui" in the menu is fetching
        refreshResult: null, // ok | failed | held: how the last "Perbarui" ended
        done: null,
        shareError: false, // the typed WhatsApp number is read from its field when sent and never kept (PRIV-1)
        sound: null,
        muted: false, // scan sounds off on this device
        dark: false, // "Tampilan gelap" on this device, set by the head script before the first paint
        cameraOk: false, // SCAN-4: the browser can scan with the camera
        cameraOn: false, // the camera overlay is open
        lastScan: null, // {name, unit}: what the camera added last, offered for undo until the cart changes again

        init() {
            this.text = json(document, 'till-text');
            const data = this.$el.dataset;
            this.urls = { checkout: data.checkoutUrl, snapshot: data.snapshotUrl, sync: data.syncUrl, devices: data.devicesUrl, csrf: document.querySelector('meta[name="csrf-token"]').content };
            const embedded = json(document, 'till-catalog');
            this.load(embedded);
            const wide = window.matchMedia('(min-width: 640px)');
            this.wide = wide.matches;
            wide.addEventListener('change', (e) => (this.wide = e.matches));
            window.addEventListener('online', () => {
                this.online = true;
                this.connect();
            });
            window.addEventListener('offline', () => (this.online = false));
            setInterval(() => { // a promo may start or end, and another tab may send or queue sales, while the page is open
                this.reprice();
                this.checkQuote();
                this.refreshDiscount();
                this.refreshOutbox();
            }, 30000);
            setInterval(() => this.online && this.reload(true), 300000); // OFF-11: refresh the data every 5 minutes online
            this.start(embedded);
            this.sound = createSound();
            this.muted = this.sound.muted;
            this.dark = document.documentElement.dataset.theme === 'dark';
            // An open menu or sheet (popover) or a native dialog (SCAN-3). The done view is not locked: a scan starts the next sale.
            createDetector({ onScan: (code) => this.scan(code, this.dialogOpen()) });
            cameraSupported().then((ok) => (this.cameraOk = ok));
            // Paying or leaving the sell view ends scanning; a read from the done view (tablets) starts the next sale and keeps it.
            this.$watch('view', (view) => view !== 'sell' && view !== 'done' && this.closeCamera());
            this.watchBack();
            // The cart lives only in this page, and so does the key of an unsettled sale (its lines count here too).
            window.addEventListener('beforeunload', (event) => this.lines.length && event.preventDefault());
        },

        /** What the cart costs may have changed. The list is drawn again only when other promos are in force than it shows. */
        reprice() {
            this.rev++;
            const inForce = this.catalog.promos.filter((p) => promoAt({ promo_ids: [p.id] }, this.catalog, clock())).map((p) => p.id).join();
            if (inForce === drawn) return;
            drawn = inForce;
            this.priceRev++;
        },

        dialogOpen: () => !!document.querySelector('dialog[open], :popover-open'),

        /** SCAN-4: the camera feeds the same scan() as the keyboard scanner; its own overlay is not a dialog for SCAN-3. */
        openCamera() {
            if (this.refuseChange()) return;
            // Tablets keep the button beside the payment; every scan would be refused there.
            if (this.view === 'pay') return this.say(this.text.scan_locked, 'warning');
            opener = globalThis.document?.activeElement ?? null;
            this.cameraOn = true;
            this.$nextTick(() => {
                if (!this.cameraOn || stopCamera) return; // closed meanwhile, or already running: no second stream
                stopCamera = startCamera(this.$refs.cameraVideo, (code) => this.scan(code, this.dialogOpen()), {
                    onError: () => {
                        this.closeCamera();
                        this.say(this.text.camera_error, 'danger');
                    },
                });
            });
        },

        closeCamera() {
            stopCamera?.();
            stopCamera = null;
            this.cameraOn = false;
            this.lastScan = null;
            const back = opener;
            opener = null;
            // After the focus trap has let go. On a phone the opener is hidden in the cart view: the header's Kembali then.
            if (back) setTimeout(() => (back.checkVisibility() ? back : this.$refs.headerBack)?.focus());
        },

        /** fetchedAt: the device time a snapshot was fetched in this page session; only then does the skew change. */
        load(catalog, fetchedAt = null) {
            // The server may have recorded the attempt at the old prices: the cart keeps them until that is settled.
            if (attempt) return void (held = [catalog, fetchedAt]);
            if (fetchedAt !== null) skew = Date.parse(catalog.generated_at) - fetchedAt;
            // PROMO-7: the Owner has no limit but the amount itself. Told as a limit, as another tab may sign in another role.
            const discountLimitBp = catalog.user.role === 'owner' ? 10000 : catalog.discount_limit_bp;
            const options = { promos: catalog.promos, taxBp: catalog.tax.enabled ? catalog.tax.rate_bp : 0, discountLimitBp };
            const before = cart?.lines() ?? [];
            if (cart) cart.rebase(catalog.products, options);
            else cart = createCart({ ...options, available: (p) => this.available(p), now: clock });
            this.catalog = catalog;
            this.priceRev++;
            const kept = new Set(cart.lines().map((l) => l.unit.id));
            const left = before.filter((l) => !kept.has(l.unit.id));
            this.changed();
            if (left.length) this.sayGone(left);
            return left.length > 0;
        },

        /** SELL: goods on the counter must not go unbilled without a word. */
        sayGone(lines) {
            this.gone.push(...lines.map(lineText));
            if (!this.lines.length && this.inner) this.view = 'sell';
            // "Dihapus" keeps its Urungkan, and the server's refusal that led to this reload stays readable.
            const refused = this.toast?.kind === 'danger';
            const { message = '', undo = null } = refused || this.toast?.undo ? this.toast : {};
            this.say(message, refused ? 'danger' : 'warning', undo);
            this.checkQuote(); // on the QRIS screen the new total is said after it
        },

        /** OFF-5: base units of a product this device may still sell. */
        available(product) {
            return availableBaseQty(product, this.catalog, unsent.get(product.id) ?? 0);
        },

        /**
         * Opens the device store: the newer of the embedded catalog and the saved snapshot (Ruling M4-8), the outbox and
         * its sync loop, the device id (made once per browser) and the persistent-storage request (D16).
         */
        async start(embedded) {
            deviceId = localStorage.getItem('takar-device-id');
            if (!deviceId) localStorage.setItem('takar-device-id', (deviceId = uuid()));
            requestPersistence().then((ok) => (this.persisted = ok), () => (this.persisted = false));
            if (this.online) this.post(this.urls.devices, { id: deviceId }).catch(() => {}); // retried on the next load
            try {
                db = await openTillDb();
                const saved = await loadSnapshot(db);
                if (saved && Date.parse(saved.generated_at) > Date.parse(this.catalog.generated_at)) this.load(saved);
                else await saveSnapshot(db, embedded);
                outbox = createOutbox(db);
                this.refreshOutbox();
            } catch {
                return; // no IndexedDB: online selling only; a sale without an answer is reported as not saved
            }
            loop = startSyncLoop({
                fetch: request, outbox, url: this.urls.sync, csrf: () => this.urls.csrf,
                onChange: (state, failures) => {
                    this.syncState = state;
                    this.syncFailures = failures;
                    this.refreshOutbox();
                },
                onSent: (sale) => this.takeOffStock(sale.products), // the snapshot predates it; until the next one, it is gone
                onDrained: () => this.reload(true),
            });
            this.connect();
        },

        /** Online again (or at start): fresh data and the waiting sales sent. */
        connect() {
            if (!this.online) return;
            this.reload(true);
            loop?.wake();
        },

        async refreshOutbox() {
            if (!outbox) return;
            [this.counts, this.unsentList, this.rejectedList, unsent] = await Promise.all([outbox.counts(), outbox.unsent(), outbox.rejected(), outbox.unsentQtyByProduct()]);
            this.reprice();
        },

        /** "Kirim sekarang": not offline, without a loop, or while it waits for a sign-in (wake() would do nothing). */
        get canSend() {
            this.rev;
            return this.online && loop !== null && this.syncState !== 'signin';
        },
        sendNow() {
            if (this.canSend) loop.wake(); // the loop takes the Web Lock itself
        },

        /** A waiting or rejected sale in one line, from what was sent. */
        saleMeta(sale) {
            const count = sale.receipt.items.reduce((n, l) => n + l.quantity, 0);
            return [this.text.items_count.replace(':count', angka(count)), sale.body.payment.method === 'tunai' ? this.text.cash : this.text.qris, this.when(sale.created_at)].join(' · ');
        },

        /** How old the product data is, in words. */
        get dataAge() {
            this.rev;
            const minutes = Math.floor((Date.now() + skew - Date.parse(this.catalog.generated_at)) / 60000);
            if (minutes < 1) return this.text.data_now;
            if (minutes < 60) return this.text.data_minutes.replace(':count', minutes);
            if (minutes < 1440) return this.text.data_hours.replace(':count', Math.floor(minutes / 60));
            return this.text.data_at.replace(':time', () => this.when(this.catalog.generated_at));
        },

        /** "Perbarui": reload() on demand. Nothing is fetched while a sale is in flight or unsettled. */
        async refreshData() {
            if (this.refreshing) return;
            if (this.locked || this.unsettled) return void (this.refreshResult = this.locked ? 'locked' : 'unsettled');
            this.refreshing = true;
            this.refreshResult = null;
            const result = await this.reload(true);
            if (result === 'signin') { // as after a signed-out checkout: the status leads to the sign-in link
                this.syncState = 'signin';
                loop?.signin();
            }
            this.refreshResult = result !== 'held' ? result : this.locked ? 'locked' : 'unsettled';
            this.refreshing = false;
        },

        /** OFF-9: the Kasir clears a rejected sale off this device; the server keeps its own record. */
        async dismissRejected(key) {
            await outbox?.dismissRejected(key);
            this.dismissing = null;
            await this.refreshOutbox();
            // The focused button leaves with its row. By id: Alpine's $refs cannot be reached from a removed element.
            if (globalThis.document) setTimeout(() => document.getElementById('till-status-title')?.focus());
        },

        takeOffStock(products) {
            taken++;
            for (const { product_id: id, base_quantity: qty } of products) {
                const product = this.catalog.products.find((p) => p.id === id);
                if (product) product.stock_on_hand -= qty;
            }
            this.reprice();
        },

        /** OFF-7, SELL-4: a link away is refused while offline, or while a sale is being sent or unsettled. */
        needsConnection(event, action) {
            // Leaving would drop the key of a sale that may be recorded: entering the goods again could sell them twice.
            const why = this.locked ? this.text.locked
                : this.unsettled ? this.text.maybe_recorded
                : !this.online && requiresConnection(action) ? this.text.needs_connection : null;
            if (why === null) return;
            event.preventDefault();
            globalThis.document?.getElementById('till-menu')?.hidePopover(); // the menu's top layer would cover the toast
            this.say(why, 'warning');
        },

        post(url, body) {
            return request(url, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.urls.csrf },
                body: JSON.stringify(body),
                signal: AbortSignal.timeout(20000),
            });
        },

        get staleHours() {
            this.rev;
            return staleHours(this.catalog.generated_at, Date.now() + skew);
        },

        /** OFF-11, REDESIGN.md 7.1: one state, highest priority first; the unsent count is always in it. */
        get status() {
            const { unsent, rejected } = this.counts;
            const t = this.text;
            const tail = unsent ? ` · ${t.status_unsent.replace(':count', unsent)}` : '';
            if (globalThis.isSecureContext === false) return { kind: 'danger', icon: 'insecure', text: t.status_insecure + tail }; // D15: no service worker or Web Lock
            if (this.syncState === 'signin') return { kind: 'danger', icon: 'signin', text: t.status_signin + tail };
            if (rejected) return { kind: 'danger', icon: 'rejected', text: t.status_rejected.replace(':count', rejected) + tail };
            if (this.staleHours) return { kind: 'warning', icon: 'stale', text: t.status_stale.replace(':hours', this.staleHours) + tail };
            if (!this.online) return { kind: 'warning', icon: 'offline', text: t.offline + tail };
            if (unsent && this.syncFailures >= 3 && this.syncState !== 'idle') return { kind: 'warning', icon: 'sending', text: t.status_retrying.replace(':count', unsent) };
            if (unsent) return { kind: 'neutral', icon: 'sending', text: t.status_sending.replace(':count', unsent) };
            return { kind: 'online', icon: null, text: t.online };
        },

        /** A sale's time on the shop clock, for the outbox lists. */
        when(iso) {
            return new Date(iso).toLocaleString('id-ID', { timeZone: this.catalog.shop.time_zone, dateStyle: 'short', timeStyle: 'short' });
        },

        changed() {
            this.reprice();
            this.saleKey = null; // a changed cart is a new sale attempt
            this.lastScan = null;
            attempt = null;
            if (held) {
                const args = held;
                held = null;
                return this.load(...args); // comes back here
            }
            const units = {};
            const products = {};
            for (const l of cart.lines()) {
                units[l.unit.id] = l.quantity;
                products[l.product.id] = (products[l.product.id] ?? 0) + l.quantity;
            }
            // Written key by key, so only the rows whose count changed are drawn again.
            for (const [kept, next] of [[this.qty.units, units], [this.qty.products, products]]) {
                for (const id in kept) if (!(id in next)) delete kept[id];
                Object.assign(kept, next);
            }
            this.refreshDiscount();
            this.checkQuote();
        },

        rupiah,
        receiptNumber,
        angka,
        changeClass,

        /** While a sale is in flight, the cart and payment are frozen. */
        get locked() {
            return this.busy;
        },

        /** The last try got no answer and could not be stored: only a retry of that same sale, or release(), goes on. */
        get unsettled() {
            this.rev;
            return !this.busy && attempt !== null;
        },

        refuseLocked() {
            if (!this.locked) return false;
            this.say(this.text.locked, 'warning');
            return true;
        },

        /** The cart also stays as it is while unsettled: another cart is another sale, beside one that may be recorded (SELL-4). */
        refuseChange() {
            if (this.refuseLocked()) return true;
            if (!this.unsettled) return false;
            this.say(this.text.maybe_recorded, 'warning');
            return true;
        },

        /** "Buat transaksi baru": lets go of the unanswered sale; the cart stays, at today's prices, as a sale of its own. */
        release() {
            if (!this.unsettled) return;
            this.clearToast();
            this.view = 'cart';
            this.changed();
            if (this.lines.length) this.say(this.text.kept_in_cart, 'warning');
        },

        get products() {
            return filterProducts(this.catalog.products, { query: this.query, categoryId: this.category });
        },
        get lines() {
            this.rev;
            return attempt?.lines ?? cart.lines();
        },
        get totals() {
            this.rev;
            return attempt?.totals ?? cart.totals();
        },
        get txDiscount() {
            this.rev;
            return cart.txDiscount();
        },
        /** What the promos and the item discounts take off, for the cart's totals. */
        get savings() {
            const sum = { promo: 0, item: 0 };
            for (const l of this.lines) sum[l.promo ? 'promo' : 'item'] += l.item_discount;
            return sum;
        },
        unitPrice(product, unit) {
            this.priceRev;
            return cart.unitPrice(product, unit ?? product.units[0]);
        },
        baseName: (product) => product.units[0].name,

        /** Phones: the cart and payment are their own views, with Kembali and a title in the header. */
        get inner() {
            return this.view === 'cart' || this.view === 'pay';
        },
        unitQty(unitId) {
            return this.qty.units[unitId] ?? 0;
        },
        productQty(productId) {
            return this.qty.products[productId] ?? 0;
        },
        stockLevel(product) {
            if (product.stock_on_hand <= 0) return 'out';
            return product.stock_on_hand <= product.low_stock_threshold ? 'low' : 'ok';
        },
        stockText(product) {
            const level = this.stockLevel(product);
            if (level === 'out') return this.text.stock_out;
            if (level === 'low') return this.text.stock_low.replace(':count', angka(product.stock_on_hand));
            return `${angka(product.stock_on_hand)} ${this.baseName(product)}`;
        },

        /** The first `count` goods that left the cart, long names cut, and how many more: the toast opens the whole list. */
        goneNames(count) {
            const names = this.gone.slice(0, count).map((item) => (item.length > 22 ? `${item.slice(0, 21).trimEnd()}…` : item));
            if (this.gone.length > count) names.push(this.text.more.replace(':count', this.gone.length - count));
            return names.join(', ');
        },
        get goneText() {
            return this.text.lines_gone.replace(':items', () => this.goneNames(3));
        },
        /** The toast as shown: while paying, the change, the keys and the finish button need the room. */
        get toastText() {
            if (this.view !== 'pay' || !this.gone.length) return this.toast?.text;
            return `${this.text.not_sold.replace(':items', () => this.goneNames(1))} ${this.toast?.message ?? ''}`.trim();
        },

        /** What is left of the toast once a message is over: the goods warning, while there is one. */
        clearToast() {
            clearTimeout(toastTimer);
            this.toast = this.gone.length ? { text: this.goneText, kind: 'warning', undo: null } : null;
        },

        /** The Kasir has dealt with the warning: "Tutup", an emptied cart or a finished sale. Nothing else. */
        forgetGone() {
            if (!this.gone.length) return;
            this.gone = [];
            this.clearToast();
        },

        dismissToast() {
            this.gone = [];
            this.clearToast();
        },

        say(text, kind = 'success', undo = null) {
            clearTimeout(toastTimer);
            const ms = kind === 'success' && !undo ? 2000 : 4000;
            const message = text;
            // What left the cart is not replaced by the next message: it is said with it.
            if (this.gone.length) {
                text = `${this.goneText} ${text}`.trim();
                if (kind === 'success') kind = 'warning';
            }
            this.toast = { text, kind, undo, message };
            toastTimer = setTimeout(() => this.clearToast(), ms);
        },

        /** OFF-5: the first product in the cart with more of it than may be sold: a reload lowers the stock, never the cart. */
        overStock() {
            const held = baseByProduct(cart.lines());
            return cart.lines().find((l) => held[l.product.id] > this.available(l.product))?.product;
        },

        refusal(code, product) {
            // The cart refuses every change while any line is over its stock: that product is named, not the one tapped.
            if (code === 'stock') return this.text.stock.replace(':name', () => (this.overStock() ?? product)?.name ?? '');
            if (code === 'discount_limit') return this.text.discount_limit.replace(':percent', () => percentText(this.catalog.discount_limit_bp));
            return this.text[code] ?? this.text.invalid_discount;
        },

        /** One function that adds a unit by id: product taps and unit buttons use it, and so will the scanner (Task 22). */
        addUnit(unitId, scanned = false) {
            const product = this.catalog.products.find((p) => p.units.some((u) => u.id === unitId));
            if (!product) return 'unknown';
            if (!scanned && tick() < tapsFrom) return 'early';
            if (this.refuseChange()) return 'locked';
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
            if (this.unsettled) return fail(this.text.maybe_recorded, 'warning');
            if (this.locked || this.view === 'pay') return fail(this.text.scan_locked, 'warning');
            const found = resolveScan(barcode, this.catalog, baseByProduct(cart.lines()));
            if (found.error) return fail(this.text[`scan_${found.error}`].replace(':code', () => barcode), 'danger');
            if (this.addUnit(found.unit.id, true)) return this.sound?.error(); // addUnit has said why
            this.sound?.success();
            if (!this.cameraOn) return this.say(this.text.scan_added.replace(':name', () => found.product.name).replace(':unit', () => found.unit.name), 'success');
            this.clearToast(); // the camera shows it beside its undo instead
            this.lastScan = { name: found.product.name, unit: found.unit };
        },

        /** KasirScan: takes back exactly one of the unit just scanned. */
        undoScan() {
            if (this.refuseChange() || !this.lastScan) return;
            const line = this.lines.find((l) => l.unit.id === this.lastScan.unit.id);
            if (line) this.step(line, -1);
        },

        toggleSound() {
            this.sound.setMuted(!this.muted);
            this.muted = this.sound.muted;
        },

        toggleDark() {
            this.dark = !this.dark;
            globalThis.takarTheme(this.dark);
            try {
                localStorage.setItem('takar-theme', this.dark ? 'dark' : 'light');
            } catch {} // storage blocked: the theme holds until the page is left
        },

        step(line, by) {
            if (this.refuseChange()) return;
            const quantity = line.quantity + by;
            const tx = cart.txDiscount();
            const order = cart.lines().map((l) => l.unit.id);
            const change = (c) => c.setQty(line.unit.id, quantity);
            const code = change(cart);
            let note = null;
            // The cart refuses every change while any line is over its stock, or a discount over a limit the Owner has
            // lowered since; less must still get the Kasir out.
            if (by < 0 && (code === 'stock' || (code === 'discount_limit' && this.heldByOldDiscount(change)))) {
                note = this.restore(cart.lines().map((l) => (l.unit.id === line.unit.id ? { ...l, quantity } : l)).filter((l) => l.quantity), tx);
            } else if (code) return this.say(this.refusal(code, line.product), 'danger');
            this.changed();
            if (!this.lines.length) this.forgetGone();
            if (quantity === 0) {
                const lost = this.lines.length ? null : tx; // the transaction discount goes with the last line
                this.say(note ? `${this.text.removed} · ${note}` : this.text.removed, note ? 'warning' : 'success', () => this.putBack([{ ...line, quantity: 1 }], lost, order));
            } else if (note) this.say(note, 'warning');
            if (!this.lines.length && this.view === 'cart') this.view = 'sell';
        },

        /** PROMO-7: true when the cart takes this change once the discounts above a limit lowered since are gone. */
        heldByOldDiscount(change) {
            const { promos, discount_limit_bp: discountLimitBp } = this.catalog;
            const copy = createCart({ promos, discountLimitBp, now: clock, available: () => Infinity });
            return fill(copy, cart.lines(), cart.txDiscount()) && !change(copy);
        },

        /**
         * Rebuilds the cart from these lines, on today's catalog and within the stock. Returns what came back smaller (or
         * not at all) and whether a discount no longer applies, as text for a toast; null when all of it came back.
         */
        restore(lines, tx) {
            const fresh = lines.map((l) => {
                const product = this.catalog.products.find((p) => p.id === l.product.id);
                const unit = product?.units.find((u) => u.id === l.unit.id);
                return { ...l, ...(unit && { product, unit }), sold: !!unit };
            });
            const left = new Map();
            const fits = new Map();
            // The largest units first, so a shortage takes loose pieces before a whole dus.
            for (const l of [...fresh].sort((a, b) => b.unit.factor - a.unit.factor)) {
                const free = left.get(l.product.id) ?? this.available(l.product);
                const quantity = l.sold ? Math.min(l.quantity, Math.floor(free / l.unit.factor)) : 0;
                left.set(l.product.id, free - quantity * l.unit.factor);
                fits.set(l.unit.id, quantity);
            }
            const kept = fresh.map((l) => ({ ...l, quantity: fits.get(l.unit.id) })).filter((l) => l.quantity);
            const unsold = fresh.filter((l) => !l.sold).map(lineText);
            const reduced = fresh.filter((l) => l.sold && fits.get(l.unit.id) < l.quantity).map((l) => `${l.product.name} ${angka(fits.get(l.unit.id))} ${l.unit.name}`);
            cart.clear();
            const dropped = fill(cart, kept, tx);
            return [unsold.length && this.text.not_sold.replace(':items', () => unsold.join(', ')), reduced.length && this.text.stock_adjusted.replace(':items', () => reduced.join(', ')), dropped && this.text.discount_dropped].filter(Boolean).join(' ') || null;
        },

        /** "Kosongkan keranjang": no question first, but Urungkan brings everything back. */
        emptyCart() {
            if (this.refuseChange()) return;
            const lines = cart.lines();
            const tx = cart.txDiscount();
            cart.clear();
            this.forgetGone();
            this.changed();
            if (this.view === 'cart') this.view = 'sell';
            this.say(this.text.emptied, 'success', () => this.putBack(lines, tx));
        },

        /**
         * Undo of a removal or of emptyCart(): what was added since stays, counted together with what comes back, and
         * after the lines in `order` (unit ids), the cart as it was. A discount given since wins, and that is said.
         */
        putBack(lines, tx, order = lines.map((l) => l.unit.id)) {
            if (this.refuseChange()) return;
            const added = cart.lines();
            const same = (l) => (other) => other.unit.id === l.unit.id;
            const merged = lines.map((l) => {
                const now = added.find(same(l));
                return now ? { ...l, quantity: l.quantity + now.quantity, manual_discount: now.manual_discount ?? l.manual_discount } : l;
            });
            const place = (l) => (order.includes(l.unit.id) ? order.indexOf(l.unit.id) : order.length);
            const all = [...merged, ...added.filter((l) => !lines.some(same(l)))].sort((a, b) => place(a) - place(b));
            const differ = (now, old) => now && old && (now.type !== old.type || now.value !== old.value);
            const newer = differ(cart.txDiscount(), tx) || lines.some((l) => differ(added.find(same(l))?.manual_discount, l.manual_discount));
            const note = [this.restore(all, cart.txDiscount() ?? tx), newer && this.text.discount_newer].filter(Boolean).join(' ');
            this.changed();
            if (note) this.say(note, 'warning');
            else this.clearToast();
        },

        openDiscount(target, current) {
            if (this.refuseChange()) return;
            this.editing = target;
            this.discType = current?.type ?? 'percent';
            this.discText = current ? (current.type === 'percent' ? percentText(current.value).replace('%', '') : angka(current.value)) : '';
            this.discError = '';
            this.refreshDiscount();
        },

        /** Also on Escape, Back or a tap outside: the draft is dropped. */
        closeDiscount() {
            this.editing = null;
            this.discText = '';
            this.discError = '';
        },

        /** The open editor follows the cart, and closes when its line is gone or got a promo (PROMO-5). */
        refreshDiscount() {
            if (this.editing === null) return;
            const tx = this.editing === 'tx';
            const lines = tx ? cart.lines() : cart.lines().filter((l) => l.unit.id === this.editing && !l.promo).map((l) => ({ ...l, manual_discount: null }));
            if (!lines.length) return this.closeDiscount();
            const { promos, tax } = this.catalog;
            // No stock or limit here: the copy only prices. An item's price is shown without tax, like its cart line.
            trial = createCart({ promos, taxBp: tx && tax.enabled ? tax.rate_bp : 0, owner: true, now: clock, available: () => Infinity });
            fill(trial, lines, null);
            this.discName = tx ? '' : lines[0].product.name;
            this.discBase = trial.totals().net_total;
        },

        /** The price (or the transaction's total) with the draft, by the cart's own pricing; null when it cannot be applied. */
        get discountPreview() {
            this.rev;
            if (this.editing === null) return null;
            const none = !this.discText.trim();
            const d = none ? null : parseDiscount(this.discType, this.discText);
            if (!none && !d) return null;
            const { user, discount_limit_bp: limit } = this.catalog;
            if (user.role !== 'owner' && overLimit(d, this.discBase, limit)) return null;
            const code = this.editing === 'tx' ? trial.setTxDiscount(d) : trial.setItemDiscount(this.editing, d);
            return code ? null : trial.totals().grand_total;
        },

        /** PROMO-7: the most a Kasir may take off, rounded down as overLimit() measures it; null for the Owner. */
        get discountLimit() {
            const { user, discount_limit_bp: limit } = this.catalog;
            if (user.role === 'owner') return null;
            const most = Number((BigInt(this.discBase) * BigInt(limit)) / 10000n);
            return this.text.discount_max.replace(':percent', () => percentText(limit)).replace(':amount', () => rupiah(most));
        },

        applyDiscount(clear = false) {
            if (this.refuseChange()) return;
            const d = clear ? null : parseDiscount(this.discType, this.discText);
            if (!clear && !d) return (this.discError = this.text.invalid_number);
            const tx = this.editing === 'tx';
            const code = tx ? cart.setTxDiscount(d) : cart.setItemDiscount(this.editing, d);
            let note = null;
            // Clearing never breaks the limit: another discount is above a limit lowered since, and goes as in step().
            if (clear && code === 'discount_limit') {
                note = this.restore(cart.lines().map((l) => (l.unit.id === this.editing ? { ...l, manual_discount: null } : l)), tx ? null : cart.txDiscount());
            } else if (code) return (this.discError = this.refusal(code));
            this.closeDiscount();
            this.changed();
            if (note) this.say(note, 'warning');
        },

        pay() {
            if (this.refuseLocked()) return;
            if (this.toast?.undo) this.clearToast(); // the amount being paid no longer changes under the Kasir
            this.view = 'pay';
            if (this.unsettled) return; // its payment is part of what the server may have recorded
            this.method = 'tunai';
            this.paid = null;
            this.keypad = false;
            this.keyed = '';
            this.confirmed = false;
            this.reference = '';
        },

        get suggestions() {
            return cashSuggestions(this.totals.grand_total);
        },

        /** Shows QRIS and remembers the total the customer is asked for. */
        showQris() {
            if (this.method === 'qris') return this.checkQuote();
            this.method = 'qris';
            this.reprice(); // the total on screen is the one that is remembered
            this.quote = this.totals.grand_total;
        },

        /** A promo or a reload changed the total under the open QRIS screen: said at once, and on every tick until a tap has seen it. */
        checkQuote() {
            if (this.method !== 'qris' || this.view !== 'pay' || this.busy || attempt) return;
            const { grand_total: total, invalid } = cart.totals();
            if (invalid) return; // that total cannot be paid; the screen says why
            if (total !== this.quote) this.sayTotal(total);
        },

        sayTotal(total) {
            this.reprice();
            this.say(this.text.total_changed.replace(':amount', () => rupiah(total)), 'warning');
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

        /** PAY-2: the change is the largest figure, so the others step down when it does. */
        get figureClass() {
            return !this.short && changeClass(this.change) === 'text-money-lg' ? 'text-money-md' : 'text-money-lg';
        },

        /** Why the sale cannot be finished yet, or null (PAY-2). */
        get blocked() {
            if (this.totals.invalid) return this.text.fix_discount;
            return this.method === 'qris' ? null : this.short;
        },

        /** How many steps the phone's Back button has inside the till before it leaves the page, and the cart with it. */
        get depth() {
            const cart = this.wide ? 0 : 1; // from 640 px it is beside the products: Back would change nothing on screen
            if (this.view === 'pay') return cart + (this.keypad ? 2 : 1);
            if (this.view === 'done' || this.cameraOn) return 1;
            return this.view === 'cart' ? cart : 0;
        },

        stepBack() {
            const sheet = document.querySelector(':popover-open'); // Android closes it itself; other browsers come here
            if (sheet) sheet.hidePopover();
            else if (this.cameraOn) this.closeCamera();
            else if (this.view === 'pay') this.back();
            else if (this.view === 'done') {
                this.nextSale();
                tapsFrom = 0; // Back is no tap on the screen
            } else this.view = 'sell';
        },

        /**
         * One history entry per step. Entries are added on the tap that opens the step, never on Back: Chrome skips
         * entries made without a tap. history.go() lands later, so nothing else moves until its popstate is in.
         */
        watchBack() {
            let at = history.state?.till ?? 0; // after a reload the page may stand on a deeper entry
            let travelling = false;
            const go = (steps) => {
                travelling = true;
                history.go(steps);
            };
            const sync = () => {
                if (travelling) return;
                if (this.depth < at) go(this.depth - at);
                while (!travelling && at < this.depth) history.pushState({ till: ++at }, '');
            };
            window.addEventListener('popstate', (event) => {
                const from = at;
                at = event.state?.till ?? 0;
                if (!travelling) {
                    for (let step = from; step > at; step--) if (this.depth >= step) this.stepBack();
                    if (this.depth > at && this.depth <= from) return go(this.depth - at); // refused: a sale is being sent
                }
                travelling = false;
                sync();
            });
            this.$watch('depth', sync);
            sync();
        },

        back() {
            if (this.refuseLocked()) return;
            if (this.keypad) this.keypad = false;
            else this.view = 'cart';
        },

        /** "Uang sudah masuk" (PAY-3): the tap confirms this one try, however it ends. */
        async finishQris() {
            this.confirmed = true;
            try {
                await this.finish();
            } finally {
                this.confirmed = false;
            }
        },

        async finish() {
            if (this.busy || (this.method === 'qris' && tick() < quietUntil)) return;
            if (this.blocked) return this.say(this.blocked, 'warning');
            if (this.method === 'qris' && !this.confirmed) return this.say(this.text.qris_unconfirmed, 'warning');
            // OFF-5: online the server refuses it; offline nobody else would.
            if (!this.online && !attempt && this.overStock()) return this.say(this.refusal('stock'), 'danger');
            this.busy = true;
            try {
                let sale;
                try {
                    sale = this.prepare();
                } catch {
                    return this.say(this.text.fix_discount, 'danger'); // pricing refused the cart: nothing was sent
                }
                // Compared with the body itself, so no clock tick fits between the check and the sale.
                if (this.method === 'qris' && !attempt && sale.body.client_total !== this.quote) {
                    this.quote = sale.body.client_total;
                    quietUntil = tick() + 1000;
                    return this.sayTotal(this.quote);
                }
                await this.send(sale);
            } catch {
                this.sayUnsaved();
            } finally {
                this.busy = false;
            }
        },

        /** Only a sale that cannot have reached the server is "not saved". */
        sayUnsaved() {
            if (!attempt) return this.say(this.text.not_sent, 'danger');
            this.say(this.syncState === 'signin' ? `${this.text.maybe_recorded} ${this.text.signin_retry}` : this.text.maybe_recorded, 'danger');
        },

        /** One body for both routes (Ruling M4-4): the checkout body plus what the sync needs. */
        prepare() {
            if (attempt) return attempt;
            this.saleKey ??= uuid();
            const payment = this.method === 'tunai'
                ? { method: 'tunai', paid: this.paid }
                : { method: 'qris', confirmed: true, reference: this.reference.trim() || null };
            const { request, lines, totals, at } = cart.checkout(this.saleKey, payment);
            const body = { ...request, device_id: deviceId, sold_at: new Date(at).toISOString(), cashier_id: offlineCashier(this.catalog).id };
            return { body, lines, totals };
        },

        // Ruling M4-9: a sale without a definite answer (2xx or 422) goes to the outbox under the same key and body and
        // completes here; the server records its key once, whichever way it arrives.
        async send(sale) {
            const key = sale.body.checkout_key;
            const record = {
                key, body: sale.body, receipt: this.receiptFor(sale, receiptNumber(key)),
                products: sale.lines.map((l) => ({ product_id: l.product.id, base_quantity: l.base_quantity })),
            };
            const unanswered = attempt !== null; // an earlier try of this sale
            if (this.online) attempt = sale; // offline it does not leave the device
            let lostSession = false;
            const send = async (...args) => {
                const response = await request(...args);
                lostSession = signedOut(response);
                return response;
            };
            const result = await submitSale(record, { fetch: send, outbox, url: this.urls.checkout, csrf: this.urls.csrf, online: this.online });
            if (result.status === 'sent') {
                if (this.syncState === 'signin') { // the server took it, so somebody signed in again
                    this.syncState = 'idle';
                    loop?.resume();
                }
                return this.complete(sale, result.answer);
            }
            if (result.status === 'failed') {
                if (!lostSession) return this.sayUnsaved(); // an attempt stays, with its key
                this.syncState = 'signin'; // the status leads to the sign-in link, also without a sync loop
                loop?.signin();
                if (unanswered) return this.sayUnsaved();
                this.changed(); // the server refused it: nothing was recorded
                return this.say(this.text.not_sent_signin, 'danger');
            }
            if (result.status === 'refused') {
                const answer = result.answer;
                this.changed(); // refused: nothing was recorded, so the next try is a new sale
                this.say(answer.reason ? answer.message : this.text.not_sent, 'danger');
                if (answer.reason !== 'payment') await this.reload(); // stale prices, promos, limit, units or stock
                return;
            }
            if (result.signin) loop?.signin();
            await this.refreshOutbox().catch(() => {}); // its quantities hold stock back from the next sale; the sale is stored either way
            this.complete(sale, { number: record.receipt.number, receipt_url: null, offline: true });
            loop?.wake();
        },

        // Everything shown comes from what was sent, never from the live cart.
        receiptFor({ body, lines, totals }, number) {
            const tunai = body.payment.method === 'tunai';
            return {
                number,
                sold_at: body.sold_at,
                cashier: offlineCashier(this.catalog).name,
                items: lines.map((l) => ({
                    product_name: l.product.name, unit_name: l.unit.name, unit_factor: l.unit.factor, quantity: l.quantity,
                    unit_price: l.unit_price, item_discount: l.item_discount, promo_name: l.promo?.name ?? null,
                })),
                transaction_discount_amount: totals.transaction_discount_amount,
                tax_amount: totals.tax_amount,
                grand_total: body.client_total,
                payment: { method: body.payment.method, amount_tendered: tunai ? body.payment.paid : body.client_total, change_amount: tunai ? body.payment.paid - body.client_total : 0 },
            };
        },

        complete(sale, answer) {
            const { body, lines } = sale;
            this.done = {
                ...answer,
                method: body.payment.method,
                change: body.payment.method === 'tunai' ? body.payment.paid - body.client_total : 0,
                receipt: this.receiptFor(sale, answer.number),
            };
            const counted = held !== null; // fetched after an earlier try of this sale: its stock may be without these goods already
            cart.clear();
            this.forgetGone();
            this.changed(); // first: it may load a held catalog, which the stock comes off
            // A queued sale is held back as unsent (OFF-5) and comes off stock when it is sent; an online sale does now.
            if (!answer.offline) {
                this.takeOffStock(lines.map((l) => ({ product_id: l.product.id, base_quantity: l.base_quantity })));
                if (counted) this.reload(true); // too little stock until this answers, never too much
            }
            this.view = 'done';
            newSaleFrom = tick() + 500;
        },

        /**
         * Fetch the catalog again, keep it on the device and re-price the cart, which stays as it was: after a refusal,
         * and quietly whenever online (OFF-11). Returns ok, gone (lines left the cart), held, signin or failed.
         * A sale recorded while it was under way may not be counted in it: it is asked for again, `tries` times in all.
         */
        async reload(quiet = false, tries = 3) {
            const newest = () => held?.[0] ?? this.catalog;
            const [before, sales] = [newest(), taken];
            try {
                const res = await fetch(this.urls.snapshot, { headers: { Accept: 'application/json' }, redirect: 'manual', signal: AbortSignal.timeout(20000) });
                if (signedOut(res)) {
                    if (!quiet) this.say(this.text.no_connection, 'danger');
                    return 'signin';
                }
                if (!res.ok) throw new Error(res.status);
                const snapshot = await res.json();
                const fetchedAt = Date.now();
                if (this.syncState === 'signin') { // the server answered, so somebody signed in again
                    this.syncState = 'idle';
                    loop?.resume();
                }
                if (taken !== sales) {
                    if (tries > 1) return this.reload(quiet, tries - 1);
                    throw new Error('overtaken');
                }
                // Another reload was answered first. Only then: a shop server whose clock was set back is still believed.
                if (newest() !== before && Date.parse(snapshot.generated_at) < Date.parse(newest().generated_at)) return 'ok';
                const waits = attempt !== null;
                const left = this.load(snapshot, fetchedAt); // before the write: a sale may finish during that
                if (db) await saveSnapshot(db, snapshot).catch(() => {});
                return waits ? 'held' : left ? 'gone' : 'ok';
            } catch {
                if (!quiet) this.say(this.text.no_connection, 'danger');
                return 'failed';
            }
        },

        // RCPT-1, M3-7(d): Bluetooth first; cancelled or unsupported opens the print dialog of the receipt page.
        // The lines print and WhatsApp share (RCPT-2, RCPT-4): an offline sale says "belum terkirim" on both.
        shareLines() {
            return receiptLines(this.done.receipt, this.catalog.shop, { unsent: !!this.done.offline });
        },

        print() {
            printReceipt(this.shareLines(), () => {
                if (!this.done.receipt_url) return this.say(this.text.print_offline, 'warning'); // no receipt page until it syncs
                const url = `${this.done.receipt_url}?print=1`;
                if (!window.open(url, '_blank')) window.location.assign(url);
            });
        },

        /** RCPT-4: opens WhatsApp with the receipt text. Works offline: it is only a link the Kasir taps. */
        share() {
            const { url, error } = receiptShare(this.shareLines(), this.$refs.shareNumber.value);
            this.shareError = !!error;
            if (error) return;
            const w = window.open(url, '_blank');
            if (w) w.opener = null;
            else window.location.assign(url);
            document.getElementById('till-share')?.hidePopover();
        },

        clearShare() {
            this.$refs.shareNumber.value = '';
            this.shareError = false;
        },

        /** KasirSelesai: from the receipt, so it is what was sent. */
        get doneSummary() {
            if (!this.done) return '';
            const { receipt, method } = this.done;
            const count = receipt.items.reduce((n, l) => n + l.quantity, 0);
            const time = new Date(receipt.sold_at).toLocaleTimeString('id-ID', { timeZone: this.catalog.shop.time_zone, hour: '2-digit', minute: '2-digit' });
            return [method === 'tunai' ? this.text.cash : this.text.qris, this.text.items_count.replace(':count', angka(count)), rupiah(receipt.grand_total), time].join(' · ');
        },

        /** The "Transaksi baru" button. */
        nextSale() {
            if (tick() < newSaleFrom) return;
            tapsFrom = tick() + 500;
            this.newSale();
        },

        newSale() {
            this.done = null;
            this.view = 'sell';
            this.query = '';
        },
    };
}
