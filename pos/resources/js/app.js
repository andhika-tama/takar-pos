import { printReceipt } from "./print/escpos.js";
import { closingSummaryText, waLink } from "./share/whatsapp.js";
import { till } from "./till/app.js";
import { productPicker } from "./productPicker.js";
import { openTillDb } from "./till/db.js";
import { createOutbox } from "./till/outbox.js";
import { guardUnsent } from "./till/sync.js";

// OFF-11, Ruling M4-10: sign-out and the tutup kasir count wait until every sale on this device is sent. Capture phase,
// so the guard runs before Livewire's wire:submit; forms opt in with data-unsent-guard="<refusal message>".
document.addEventListener('submit', (event) => guardUnsent(event, async () => createOutbox(await openTillDb()).counts()), true);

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
