import { createDetector } from './scan/detector.js';

// CAT-6: scans on the Owner's product and stock screens. Used as x-data="productPicker" inside a Livewire component,
// so this.$wire is that component. The server resolves the code across every unit (wire method scanned); no catalog
// is shipped to the browser.
//
// Where a scan goes depends on the focused field's data-scan marker:
// - data-scan="fill" (the product form's barcode fields): the code is typed into that field and nothing is searched.
// - data-scan="search" (the screen's search field): the code goes into the field and the server resolves it.
// - anything else, or nothing focused: the server resolves it; the field keeps what it had (the detector restores it).
export function productPicker(doc = document) {
    return {
        detector: null,

        init() {
            this.detector = createDetector({ doc, onScan: (code) => this.scan(code, doc.activeElement) });
        },

        // Alpine calls destroy() when the element leaves the page, so the listener goes with the Livewire component.
        destroy() {
            this.detector?.stop();
        },

        scan(code, focused) {
            const mode = focused?.dataset?.scan;
            if (mode === 'fill' || mode === 'search') {
                focused.value = code;
                focused.dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (mode !== 'fill') this.$wire.scanned(code);
        },
    };
}
