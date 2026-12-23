import { printReceipt } from "./print/escpos.js";
import { closingSummaryText, waLink } from "./share/whatsapp.js";
import { orderText } from "./share/orderText.js";
import { till } from "./till/app.js";
import { productPicker } from "./productPicker.js";
import { openTillDb } from "./till/db.js";
import { createOutbox } from "./till/outbox.js";
import { guardUnsent } from "./till/sync.js";

// OFF-11, Ruling M4-10: sign-out and the tutup kasir count wait until every sale on this device is sent. Capture phase,
// so the guard runs before Livewire's wire:submit; forms opt in with data-unsent-guard="<refusal message>".
document.addEventListener('submit', (event) => guardUnsent(event, async () => createOutbox(await openTillDb()).counts()), true);

// OFF-1, OFF-13: the service worker keeps the till for offline use (public/sw.js). Only in a secure context (D15).
if (navigator.serviceWorker) {
    navigator.serviceWorker.register('/sw.js').catch(() => {});
    // The worker keeps what it serves. A page it did not serve (the first visit, a page that loaded while the worker was
    // still starting, or one open while a new worker took over) hands it this page's address and files instead.
    const handOver = (worker) => worker?.postMessage({
        page: location.pathname,
        files: [...document.querySelectorAll('script[src], link[href]')].map((el) => el.src || el.href),
    });
    if (!(performance.getEntriesByType('navigation')[0]?.workerStart > 0)) navigator.serviceWorker.ready.then((reg) => handOver(reg.active));
    navigator.serviceWorker.addEventListener('controllerchange', () => handOver(navigator.serviceWorker.controller));
}

// Livewire sends a wholly changed array (two edited rows) as the live object itself and compares the reply against it,
// so whatever is typed while the request is out is overwritten. Compare against a copy of what was sent.
// `answers` holds a promise per request that is still out, for $focusAfter.
const answers = new Map();
document.addEventListener('livewire:init', () => window.Livewire.interceptMessage(({ message, onSend, onFinish }) => {
    onSend(() => { message.updates = JSON.parse(JSON.stringify(message.updates)); });
    answers.set(message, new Promise((done) => onFinish(() => { answers.delete(message); done(); })));
}));

// The till page (GET /pos). Alpine comes with Livewire and starts on DOMContentLoaded, after this module has run.
document.addEventListener('alpine:init', () => window.Alpine.data('till', till));

// Owner product and stock screens: search field and scans (CAT-6). See resources/js/productPicker.js.
document.addEventListener('alpine:init', () => window.Alpine.data('productPicker', () => productPicker()));

// Removing a row takes away the button that was pressed: the focus goes to the add button (`to`, within the row's panel or
// form) once the reply is in. Only a focus the removal lost: a field chosen meanwhile keeps it. Without scrolling, as the
// add button may be far below. From the press until the reply is applied, or the request fails, `removing` in the nearest
// x-data is true: the rows bind :inert to it, as what is typed there would be overwritten. wire:loading would only start when
// the removal is sent, and the reply to an earlier request takes its attribute away.
// The removal is sent once the field checks still out are answered: Livewire waits for the first of them only, and a later
// one's reply, made before the removal, would bring the row back. Until it is answered the form is not saved, however that is
// asked (a button, Enter): the save would go first and keep the row.
document.addEventListener('alpine:init', () => window.Alpine.magic('focusAfter', (el) => (remove, to) => {
    const [rows, scope] = [el.closest('table'), el.closest('[data-tiers], form')];
    const form = el.closest('form');
    const data = window.Alpine.$data(el);
    data.removing = true;
    const hold = (event) => {
        if (event.target !== form) return;
        event.preventDefault();
        event.stopPropagation();
    };
    document.addEventListener('submit', hold, true);
    const settled = () => setTimeout(() => {
        data.removing = false;
        document.removeEventListener('submit', hold, true);
        const at = document.activeElement;
        if (at === document.body || rows.contains(at)) scope.querySelector(to).focus({ preventScroll: true });
    });
    const send = async () => {
        const out = [...answers].filter(([message]) => message.component.el.contains(el)).map(([, answer]) => answer);
        if (!out.length) return remove();
        await Promise.all(out);
        return send(); // a check that was still waiting to be sent
    };
    send().then(settled, settled);
}));

// A popover closes: after Escape or its own buttons the browser gives the focus back to the opener. After a tap outside it
// does not: then what was tapped has it, or else the opener. That tap does nothing more: the scrim lets it through, so
// without this it would also press the product or button under it. A click from the keyboard or a script has no detail.
let tapped = null;
let outside = false;
const openers = new WeakMap();
document.addEventListener('pointerdown', (event) => {
    tapped = event.target;
    const open = document.querySelector(':popover-open');
    outside = !!open && !open.contains(tapped);
}, true);
document.addEventListener('click', (event) => {
    if (!outside || !event.detail) return;
    outside = false;
    if (document.querySelector(':popover-open')) return; // not closed by the tap: this is its own opener, which closes it now
    event.preventDefault();
    event.stopPropagation();
}, true);
document.addEventListener('beforetoggle', ({ target, newState }) => {
    if (newState !== 'open') return;
    openers.set(target, document.activeElement);
    tapped = null;
}, true);
document.addEventListener('toggle', ({ target, newState }) => {
    if (!target.popover || newState !== 'closed' || !tapped || target.contains(tapped)) return; // <details> toggles too
    (tapped.closest('button, a, input, select, textarea, summary') ?? tapped.closest('label')?.control ?? openers.get(target))?.focus();
}, true);

// Tab leaves a control that is partly under a sticky bar, or cut by the edge of a scrolling row, where it is: show all of
// it. The room the bars take is the scroll padding of <main> (layouts/app).
document.addEventListener('keyup', (event) => {
    if (event.key === 'Tab') event.target.scrollIntoView({ block: 'nearest', inline: 'nearest' });
});

// x-page-head's tabs scroll sideways on phones: bring the current one into view.
const showCurrentTab = () => document.querySelector('.tk-tabs [aria-current="page"]')?.scrollIntoView({ block: 'nearest', inline: 'center' });
showCurrentTab();
document.addEventListener('livewire:navigated', showCurrentTab);

// Show or hide a password field: <button data-password-toggle aria-controls="id" aria-pressed="false">.
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-password-toggle]');
    if (!button) return;

    const input = document.getElementById(button.getAttribute('aria-controls'));
    const show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    button.setAttribute('aria-pressed', String(show));
});

// Receipt page: print over Bluetooth when the browser can, else the print dialog (RCPT-1, RCPT-3).
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-print-receipt]');
    if (button) printReceipt(JSON.parse(button.dataset.lines));
});

// Opened by the till when Bluetooth printing is cancelled or missing: go straight to the print dialog.
if (document.querySelector('[data-print-receipt]') && new URLSearchParams(window.location.search).has('print')) {
    window.addEventListener('load', () => window.print());
}

// Day closing result: open WhatsApp to the Owner with the summary (CLOSE-4). The button is only rendered with a number.
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-wa-closing]');
    const link = button && waLink(button.dataset.waNumber, closingSummaryText(JSON.parse(button.dataset.waClosing)));
    if (link) window.open(link, '_blank', 'noopener');
});

// Supplier order (ORD-2): the message preview, Kirim WA and Salin all read the order JSON the view renders (data-order).
// The preview carries a wire:key that changes with the quantities, so Livewire replaces it and this runs again.
document.addEventListener('alpine:init', () => window.Alpine.data('orderPreview', () => ({
    // x-text, not a hand-set textContent: Alpine reapplies it after Livewire morphs the element.
    text() { return orderText(JSON.parse(this.$el.dataset.order)); },
})));

document.addEventListener('click', (event) => {
    const send = event.target.closest('[data-wa-order]');
    const link = send && waLink(send.dataset.waNumber, orderText(JSON.parse(send.dataset.waOrder)));
    if (link) window.open(link, '_blank', 'noopener');

    const copy = event.target.closest('[data-copy-order]');
    if (!copy) return;
    const label = copy.querySelector('[data-copy-label]');
    const before = label.textContent;
    copyText(orderText(JSON.parse(copy.dataset.copyOrder))).then(() => true, () => false).then((ok) => {
        label.textContent = ok ? copy.dataset.copied : copy.dataset.failed;
        setTimeout(() => { label.textContent = before; }, ok ? 2000 : 4000);
    });
});

// navigator.clipboard needs a secure context; a shop on plain http://<lan-ip> falls back to a temporary textarea.
async function copyText(text) {
    if (navigator.clipboard?.writeText) return navigator.clipboard.writeText(text);
    const area = Object.assign(document.createElement('textarea'), { value: text });
    document.body.append(area);
    area.select();
    const ok = document.execCommand('copy');
    area.remove();
    if (!ok) throw new Error('copy failed');
}
