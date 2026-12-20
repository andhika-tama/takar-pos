// SCAN-4: scans with the device camera through the built-in BarcodeDetector (plan D12). No library; where the browser
// lacks it, cameraSupported() is false and the till hides the button. Reads go to the same onScan as a keyboard scanner.
// shortcut: polls the video every intervalMs instead of per frame, and reads retail 1D codes only; add formats or
// a ZXing fallback if a shop's labels need them.
const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128'];

/** True when this page can open the camera and read at least one retail barcode format. `env` is the window (tests pass a fake). */
export async function cameraSupported(env = globalThis) {
    try {
        if (!env.isSecureContext || !env.BarcodeDetector || !env.navigator?.mediaDevices?.getUserMedia) return false;
        const have = await env.BarcodeDetector.getSupportedFormats();
        return FORMATS.some((f) => have.includes(f));
    } catch {
        return false;
    }
}

/**
 * Plays the rear camera in `video` and calls onScan(code) for each barcode read. The same code is not reported again
 * while it stays in view (a gap under repeatMs between sightings). Returns stop(), safe to call at any time, even
 * before the camera answered: it stops every track. A refused or missing camera calls onError(error).
 */
export function startCamera(video, onScan, { onError = () => {}, env = globalThis, repeatMs = 1500, intervalMs = 250 } = {}) {
    let stopped = false;
    let stream = null;
    let timer = null;
    let reading = false;
    const lastSeen = new Map();
    const detector = new env.BarcodeDetector({ formats: FORMATS });

    async function tick() {
        if (reading || stopped) return;
        reading = true;
        try {
            for (const { rawValue: code } of await detector.detect(video)) {
                const now = Date.now();
                const before = lastSeen.get(code);
                lastSeen.set(code, now);
                if (!stopped && (before === undefined || now - before >= repeatMs)) onScan(code);
            }
        } catch {
            // a frame that could not be read: the next tick tries again
        } finally {
            reading = false;
        }
    }

    env.navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false })
        .then(async (s) => {
            if (stopped) return s.getTracks().forEach((t) => t.stop());
            stream = s;
            video.srcObject = s;
            await video.play?.();
            if (!stopped) timer = setInterval(tick, intervalMs);
        })
        .catch((error) => !stopped && onError(error));

    return function stop() {
        stopped = true;
        clearInterval(timer);
        stream?.getTracks().forEach((t) => t.stop());
        if (video.srcObject) video.srcObject = null;
    };
}
