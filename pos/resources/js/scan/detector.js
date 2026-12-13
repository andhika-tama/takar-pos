// SCAN-1: tells a keyboard-mode scanner from typing. A scanner types its code in one fast burst and ends it with Enter;
// a person never keeps every gap under maxGapMs. Plain event-like objects work as well as DOM events (see scan.test.js).
// shortcut: a burst must end with Enter (scanner suffix). Scanners set to "no suffix" are not detected; add a
// timeout flush if a shop's scanner needs it.

/**
 * Listens to keydown on `doc`. Once a burst has minLength - 1 characters at scanner speed, the next characters are
 * swallowed (preventDefault); the first ones had already reached the focused field, so the Enter takes them back out.
 * Returns {stop, destroy} for the other scan sources (opname, camera) that feed the same onScan.
 */
export function createDetector({ onScan, minLength = 4, maxGapMs = 50, doc = document }) {
    let buffer = '';
    let last = 0;
    let leaked = 0; // characters of the current burst that reached a field before the burst was recognised

    const reset = () => {
        buffer = '';
        leaked = 0;
    };

    function handle(event) {
        if (event.ctrlKey || event.metaKey || event.altKey) return;

        if (event.key === 'Enter') {
            const scan = buffer.length >= minLength && event.timeStamp - last <= maxGapMs;
            const code = buffer;
            const field = event.target;
            const stray = leaked;
            reset();
            if (!scan) return;
            event.preventDefault(); // no form submit
            if (stray && typeof field?.value === 'string' && field.value.endsWith(code.slice(0, stray))) {
                field.value = field.value.slice(0, -stray);
                field.dispatchEvent?.(new Event('input', { bubbles: true })); // x-model hears the field change back
            }
            onScan(code);
            return;
        }

        if (event.key.length !== 1) return event.key === 'Shift' ? undefined : reset();

        if (buffer && event.timeStamp - last > maxGapMs) reset();
        buffer += event.key;
        last = event.timeStamp;
        if (buffer.length >= minLength) event.preventDefault();
        else leaked = buffer.length;
    }

    doc.addEventListener('keydown', handle);
    const stop = () => doc.removeEventListener('keydown', handle);
    return { stop, destroy: stop };
}

/**
 * The product and unit a barcode belongs to, or {error}: unknown (nobody has it), inactive (a deactivated unit or
 * product, listed in catalog.inactive_barcodes), out_of_stock (the unit's factor exceeds the base stock left after what
 * the cart already holds; `held` maps product id to base units in the cart).
 */
export function resolveScan(code, catalog, held = {}) {
    for (const product of catalog.products) {
        const unit = product.units.find((u) => u.barcode === code);
        if (!unit) continue;
        if (unit.factor > product.stock_on_hand - (held[product.id] ?? 0)) return { error: 'out_of_stock' };
        return { product, unit };
    }
    return { error: catalog.inactive_barcodes?.includes(code) ? 'inactive' : 'unknown' };
}
