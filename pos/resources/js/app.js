import { printReceipt } from "./print/escpos.js";
import { closingSummaryText, waLink } from "./share/whatsapp.js";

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

// Day closing result: open WhatsApp to the Owner with the summary (CLOSE-4). The button is only rendered with a number.
document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-wa-closing]');
    const link = button && waLink(button.dataset.waNumber, closingSummaryText(JSON.parse(button.dataset.waClosing)));
    if (link) window.open(link, '_blank', 'noopener');
});
