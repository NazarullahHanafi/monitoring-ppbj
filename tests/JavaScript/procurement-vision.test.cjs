const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { supplement, paths, recover } = require('../../tools/procurement-ocr/vision.cjs');

test('vision preserves evidence and rejects unsupported numbers, markup and repeated words', () => {
    const observed = 'Pompa 0163';
    assert.equal(supplement(observed, 'Pompa sentrifugal 0163\nPompa sentrifugal 0163\nPompa salah 0263\n<script>abc</script>\nTeks imajinasi', observed), 'Pompa sentrifugal 0163');
    assert.equal(supplement('', 'PR 0263\nPermintaan pembelian', ''), 'Permintaan pembelian');
    assert.equal(supplement('Pompa', 'Pompa 01630', 'Pompa 0163'), '');
});

test('private GLM-OCR restores a real raster and removes its temporary image', { skip: !paths(), timeout: 115000 }, async () => {
    const canvasLib = require('../../tools/procurement-ocr/node_modules/@napi-rs/canvas');
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'vision-proof-'));
    const image = canvasLib.createCanvas(896, 512);
    try {
        const g = image.getContext('2d');
        g.fillStyle = 'white'; g.fillRect(0, 0, 896, 512);
        g.fillStyle = 'black'; g.font = '36px Arial';
        g.fillText('SURAT PENGADAAN BARANG', 50, 80);
        g.fillText('Nomor PR 0163/TEST/2026', 50, 168);
        g.fillText('Pompa sentrifugal dan katup', 50, 256);
        const extra = await recover(image, canvasLib, root, 'Pompa 0163 TEST 2026', 'Pompa 0163 TEST 2026', 95000);
        assert.match(extra, /sentrifugal/i);
        assert.match(extra, /0163/);
        assert.deepEqual(fs.readdirSync(root), []);
    } finally {
        image.width = image.height = 0;
        fs.rmSync(root, { recursive: true, force: true });
    }
});
