// RCPT-4: the receipt as WhatsApp text, the same lines as the printed one. Nothing is sent or stored: the Kasir taps the link.
import { receiptLines } from '../till/receipt.js';
import { waLink } from './whatsapp.js';

/** {url} for the wa.me link, or {error: 'invalid'} for a typed number that is not an Indonesian mobile number. Blank lets WhatsApp pick the contact. */
export function receiptShare(receipt, shop, { unsent = false, number = '' } = {}) {
    const text = receiptLines(receipt, shop, { unsent }).join('\n');
    if (!number.trim()) return { url: `https://wa.me/?text=${encodeURIComponent(text)}` };
    const url = waLink(number, text);
    return url ? { url } : { error: 'invalid' };
}
