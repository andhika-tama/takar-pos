import { test } from 'node:test';
import assert from 'node:assert/strict';
import { CHUNK_SIZE, chunks, encodeReceipt } from '../../resources/js/print/escpos.js';

test('encodeReceipt: init, lines with line feeds, feed and cut', () => {
    const bytes = encodeReceipt(['AB', 'C']);
    assert.ok(bytes instanceof Uint8Array);
    assert.deepEqual([...bytes.slice(0, 2)], [0x1b, 0x40]);
    assert.deepEqual([...bytes.slice(2, 7)], [0x41, 0x42, 0x0a, 0x43, 0x0a]);
    assert.deepEqual([...bytes.slice(-3)], [0x1d, 0x56, 0x01]);
});

test('encodeReceipt: characters a printer cannot print become ?', () => {
    assert.deepEqual([...encodeReceipt(['é€']).slice(2, 5)], [0x3f, 0x3f, 0x0a]);
});

test('chunks never exceed CHUNK_SIZE (20) and rejoin to the same bytes', () => {
    assert.equal(CHUNK_SIZE, 20);
    const bytes = encodeReceipt(Array.from({ length: 30 }, (_, i) => `Baris ${i} `.padEnd(32, '.')));
    const parts = chunks(bytes);
    assert.ok(parts.length > 1);
    assert.ok(parts.every((part) => part.length <= CHUNK_SIZE));
    assert.deepEqual([...Buffer.concat(parts)], [...bytes]);
});
