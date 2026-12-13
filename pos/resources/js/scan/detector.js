// SCAN-1: tells a keyboard-mode scanner from typing. A scanner types its code in one fast burst and ends it with Enter;
// a person never keeps every gap under maxGapMs. Plain event-like objects work as well as DOM events (see scan.test.js).
// shortcut: a burst must end with Enter (scanner suffix). Scanners set to "no suffix" are not detected; add a
// timeout flush if a shop's scanner needs it.

/**
 * Listens to keydown on `doc` in the capture phase, so a field's own Enter handler never sees a scan's Enter. No
 * character is ever held back: until Enter, a burst cannot be told from fast typing. At the first key of a burst the
 * focused field's value and selection are saved; when Enter confirms a scan, the field gets exactly that back and its
 * model is told with an input event. A burst that is not a scan touches nothing.
 * Returns {stop, destroy} for the other scan sources (opname, camera) that feed the same onScan.
 */
export function createDetector({ onScan, minLength = 4, maxGapMs = 50, doc = document }) {
    let buffer = '';
    let last = 0;
    let saved = null; // {field, value, start, end} before the burst's first character

    const reset = () => {
        buffer = '';
        saved = null;
    };

    function handle(event) {
        if (event.ctrlKey || event.metaKey || event.altKey) return;

        if (event.key === 'Enter') {
            const scan = buffer.length >= minLength && event.timeStamp - last <= maxGapMs;
            const code = buffer;
            const before = saved;
            reset();
            if (!scan) return;
            event.preventDefault(); // no form submit
            event.stopPropagation();
            if (before && event.target === before.field) {
                const field = before.field;
                field.value = before.value;
                try {
                    field.setSelectionRange?.(before.start, before.end);
                } catch {
                    // type=number and type=email have no selection: InvalidStateError. The value is back; that is enough.
                }
                field.dispatchEvent?.(new Event('input', { bubbles: true })); // x-model hears the field go back
            }
            onScan(code);
            return;
        }

        if (event.key.length !== 1) return event.key === 'Shift' ? undefined : reset();

        if (buffer && event.timeStamp - last > maxGapMs) reset();
        if (!buffer) {
            const field = event.target;
            saved = typeof field?.value === 'string' ? { field, value: field.value, start: field.selectionStart, end: field.selectionEnd } : null;
        }
        buffer += event.key;
        last = event.timeStamp;
    }

    doc.addEventListener('keydown', handle, true);
    const stop = () => doc.removeEventListener('keydown', handle, true);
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
