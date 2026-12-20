// RCPT-4: the receipt as WhatsApp text. Nothing is sent or stored: the Kasir taps the link.
import { waLink } from './whatsapp.js';

/** lines: the printed receipt lines. {url} for the wa.me link, or {error: 'invalid'} for a typed number that is not an Indonesian mobile number. Blank lets WhatsApp pick the contact. */
export function receiptShare(lines, number = '') {
    const text = '```\n' + lines.join('\n') + '\n```'; // WhatsApp shows a fenced block in monospace
    if (!number.trim()) return { url: `https://wa.me/?text=${encodeURIComponent(text)}` };
    const url = waLink(number, text);
    return url ? { url } : { error: 'invalid' };
}
