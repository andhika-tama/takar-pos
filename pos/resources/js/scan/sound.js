// SCAN-2, SCAN-3: a short high beep for a scan that worked, a lower double beep for one that did not. The choice to
// mute is kept per device in localStorage. Nothing plays when muted or when the browser has no Web Audio.

/** `storage` and `AudioContext` are parameters so tests can pass fakes. */
export function createSound({ storage = globalThis.localStorage, AudioContext = globalThis.AudioContext ?? globalThis.webkitAudioContext } = {}) {
    const key = 'takar.scan-sound-muted';
    let ctx = null;
    let muted = false;
    try {
        muted = storage?.getItem(key) === '1';
    } catch {}

    function beep(...tones) { // [frequency Hz, start s, length s]
        if (muted || !AudioContext) return;
        try {
            ctx ??= new AudioContext();
            ctx.resume?.();
            for (const [hz, start, length] of tones) {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.frequency.value = hz;
                gain.gain.value = 0.15;
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(ctx.currentTime + start);
                osc.stop(ctx.currentTime + start + length);
            }
        } catch {} // a till never fails because of a beep
    }

    return {
        get muted() {
            return muted;
        },
        setMuted(value) {
            muted = value;
            try {
                storage?.setItem(key, value ? '1' : '0');
            } catch {}
        },
        success: () => beep([1800, 0, 0.08]),
        error: () => beep([400, 0, 0.12], [400, 0.18, 0.12]),
    };
}
