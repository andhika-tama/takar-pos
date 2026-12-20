// ESC/POS over Web Bluetooth LE for 58 mm thermal printers. The browser print dialog stays the fallback (RCPT-1, RCPT-3).

// Older Android phones silently drop the end of larger BLE writes.
export const CHUNK_SIZE = 20;

// Service ids used by common 58 mm BLE printers. Web Bluetooth hides any service not listed here.
const PRINTER_SERVICES = [
    '000018f0-0000-1000-8000-00805f9b34fb',
    'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
    '49535343-fe7d-4ae5-8fa9-9fafd205e455',
];

const INIT = [0x1b, 0x40];
const LINE_FEED = 0x0a;
const FEED_AND_CUT = [0x0a, 0x0a, 0x0a, 0x1d, 0x56, 0x01];
const UNPRINTABLE = 0x3f; // "?": printers have no UTF-8, so anything outside ASCII prints as "?"

/** @param {string[]} lines @returns {Uint8Array} */
export function encodeReceipt(lines) {
    const bytes = [...INIT];
    for (const line of lines) {
        for (const character of line) {
            const code = character.codePointAt(0);
            bytes.push(code >= 0x20 && code < 0x7f ? code : UNPRINTABLE);
        }
        bytes.push(LINE_FEED);
    }
    return Uint8Array.from([...bytes, ...FEED_AND_CUT]);
}

/** @returns {Uint8Array[]} pieces of at most `size` bytes, in order */
export function chunks(bytes, size = CHUNK_SIZE) {
    const parts = [];
    for (let start = 0; start < bytes.length; start += size) parts.push(bytes.slice(start, start + size));
    return parts;
}

let printer = null; // the chosen device, so only the first print asks

async function writableCharacteristic(device) {
    const server = await device.gatt.connect();
    for (const service of await server.getPrimaryServices()) {
        for (const characteristic of await service.getCharacteristics()) {
            if (characteristic.properties.write || characteristic.properties.writeWithoutResponse) return characteristic;
        }
    }
    throw new Error('printer_not_writable');
}

/**
 * Print over Bluetooth LE when the browser has it, otherwise (or when that fails) open the print dialog.
 * Call it straight from a tap: the device chooser needs the user gesture.
 * @param {string[]} lines
 * @param {() => void} [fallback]  what to do instead; the till opens the receipt page's print dialog
 */
export async function printReceipt(lines, fallback = () => window.print()) {
    if (!('bluetooth' in navigator)) return fallback();

    try {
        printer ??= await navigator.bluetooth.requestDevice({ acceptAllDevices: true, optionalServices: PRINTER_SERVICES });
        const characteristic = await writableCharacteristic(printer);
        // Waiting for each write keeps slow printers from losing data.
        for (const part of chunks(encodeReceipt(lines))) {
            await (characteristic.properties.write ? characteristic.writeValue(part) : characteristic.writeValueWithoutResponse(part));
        }
    } catch {
        printer = null;
        fallback();
    }
}
