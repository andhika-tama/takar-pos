import { test, mock } from 'node:test';
import assert from 'node:assert/strict';
import { cameraSupported, startCamera } from '../../resources/js/scan/camera.js';

const env = (over = {}) => ({
    isSecureContext: true,
    navigator: { mediaDevices: { getUserMedia: async () => ({}) } },
    BarcodeDetector: Object.assign(class {}, { getSupportedFormats: async () => ['ean_13', 'qr_code'] }),
    ...over,
});

test('cameraSupported is false without BarcodeDetector, a secure context, getUserMedia or a retail format', async () => {
    assert.equal(await cameraSupported(env()), true);
    assert.equal(await cameraSupported(env({ BarcodeDetector: undefined })), false);
    assert.equal(await cameraSupported(env({ isSecureContext: false })), false);
    assert.equal(await cameraSupported(env({ navigator: {} })), false);
    assert.equal(await cameraSupported(env({ BarcodeDetector: Object.assign(class {}, { getSupportedFormats: async () => ['qr_code'] }) })), false);
    assert.equal(await cameraSupported(env({ BarcodeDetector: Object.assign(class {}, { getSupportedFormats: async () => { throw new Error('x'); } }) })), false);
});

// A camera whose detector reports whatever `seen` holds at each tick.
function rig() {
    const tracks = [{ stopped: false, stop() { this.stopped = true; } }];
    const r = { seen: [], tracks, scans: [], errors: [], video: { play: async () => {} } };
    r.env = env({
        navigator: { mediaDevices: { getUserMedia: async () => ({ getTracks: () => tracks }) } },
        BarcodeDetector: class { detect = async () => r.seen.map((rawValue) => ({ rawValue })); },
    });
    r.start = () => startCamera(r.video, (c) => r.scans.push(c), { env: r.env, onError: (e) => r.errors.push(e) });
    return r;
}
const flush = () => new Promise((resolve) => setImmediate(resolve));

test('a read goes to onScan; the same code within 1500 ms of its last sighting is not repeated', async () => {
    mock.timers.enable({ apis: ['setInterval', 'Date'] });
    try {
        const r = rig();
        const stop = r.start();
        await flush();
        r.seen = ['8991000000011'];
        mock.timers.tick(250); await flush();
        mock.timers.tick(1000); await flush(); // still held in view
        assert.deepEqual(r.scans, ['8991000000011']);
        r.seen = [];
        mock.timers.tick(2000); await flush();
        r.seen = ['8991000000011'];
        mock.timers.tick(250); await flush();
        assert.deepEqual(r.scans, ['8991000000011', '8991000000011']);
        r.seen = ['8991000000028'];
        mock.timers.tick(250); await flush();
        assert.equal(r.scans.length, 3); // a different code is not held back
        stop();
    } finally {
        mock.timers.reset();
    }
});

test('stop() stops every track and further reads are ignored, even when called before the stream arrives', async () => {
    mock.timers.enable({ apis: ['setInterval', 'Date'] });
    try {
        const r = rig();
        const stop = r.start();
        stop(); // before getUserMedia resolved
        await flush();
        assert.ok(r.tracks.every((t) => t.stopped));
        const r2 = rig();
        const stop2 = r2.start();
        await flush();
        stop2();
        assert.ok(r2.tracks.every((t) => t.stopped));
        r2.seen = ['8991000000011'];
        mock.timers.tick(500); await flush();
        assert.deepEqual(r2.scans, []);
    } finally {
        mock.timers.reset();
    }
});

test('a refused camera calls onError and starts nothing', async () => {
    const r = rig();
    r.env.navigator.mediaDevices.getUserMedia = async () => { throw new DOMException('no', 'NotAllowedError'); };
    r.start();
    await flush();
    assert.equal(r.errors.length, 1);
});
