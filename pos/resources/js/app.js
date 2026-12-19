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

// The till page (GET /pos). Alpine comes with Livewire and starts on DOMContentLoaded, after this module has run.
document.addEventListener('alpine:init', () => window.Alpine.data('till', till));

// Owner product and stock screens: search field and scans (CAT-6). See resources/js/productPicker.js.
document.addEventListener('alpine:init', () => window.Alpine.data('productPicker', () => productPicker()));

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
    init() { this.$el.textContent = orderText(JSON.parse(this.$el.dataset.order)); },
})));

document.addEventListener('click', (event) => {
    const send = event.target.closest('[data-wa-order]');
    const link = send && waLink(send.dataset.waNumber, orderText(JSON.parse(send.dataset.waOrder)));
    if (link) window.open(link, '_blank', 'noopener');

    const copy = event.target.closest('[data-copy-order]');
    if (!copy) return;
    navigator.clipboard.writeText(orderText(JSON.parse(copy.dataset.copyOrder))).then(() => {
        const label = copy.querySelector('[data-copy-label]');
        const before = label.textContent;
        label.textContent = copy.dataset.copied;
        setTimeout(() => { label.textContent = before; }, 2000);
    }).catch(() => {});
});
