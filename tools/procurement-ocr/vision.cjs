'use strict';

const fs = require('node:fs');
const path = require('node:path');
const { spawn } = require('node:child_process');
const crypto = require('node:crypto');

// The workstation owns these paths. A remote job cannot supply a model, command,
// endpoint or prompt. The CLI has no tools and receives a single local raster.
function paths() {
    if (process.platform !== 'win32' || !process.env.LOCALAPPDATA) return null;
    const root = path.join(process.env.LOCALAPPDATA, 'SIMONPR', 'private-vision');
    const files = {
        cli: path.join(root, 'bin', 'llama-mtmd-cli.exe'),
        model: path.join(root, 'GLM-OCR-Q8_0.gguf'),
        projector: path.join(root, 'mmproj-GLM-OCR-Q8_0.gguf'),
    };
    return Object.values(files).every(file => fs.existsSync(file)) ? files : null;
}

function transcribe(files, image, timeout) {
    return new Promise((resolve, reject) => {
        const args = ['-m', files.model, '--mmproj', files.projector, '--image', image,
            '-p', 'Text Recognition:', '--offline', '--no-warmup', '--temp', '0',
            '-t', '4', '-c', '3072', '-n', '256'];
        const child = spawn(files.cli, args, { windowsHide: true, stdio: ['ignore', 'pipe', 'ignore'] });
        let output = '', expired = false, overflow = false;
        const timer = setTimeout(() => { expired = true; child.kill(); }, timeout);
        child.stdout.setEncoding('utf8');
        child.stdout.on('data', chunk => {
            output += chunk;
            if (output.length > 65536) { overflow = true; child.kill(); }
        });
        child.once('error', () => { clearTimeout(timer); reject(Error('vision_start')); });
        child.once('close', code => {
            clearTimeout(timer);
            // A slow page may still yield complete lines before the deadline.
            // Discard the unfinished line and pass the rest through OCR checks.
            if (overflow || (!expired && code !== 0)) return reject(Error('vision_incomplete'));
            resolve(expired ? output.slice(0, Math.max(0, output.lastIndexOf('\n'))) : output);
        });
    });
}

// Keep original evidence and never infer an unconfirmed number from generated
// text. Only use a line supported by OCR, or alphabetic text on an empty scan.
function supplement(original, candidate, evidence) {
    const tokens = value => value.toLowerCase().match(/[\p{L}\p{N}]+/gu) || [];
    const known = new Set(tokens(original));
    const observed = new Set(tokens(evidence));
    const added = [];
    for (const raw of candidate.split(/\r?\n/)) {
        const line = raw.trim();
        if (!line || line.length > 600 || /[<>{}\x00-\x08]|^(\[.*\]|text recognition:|assistant:)/i.test(line)) continue;
        const words = tokens(line);
        if (!words.length || words.some(word => /\p{N}/u.test(word) && !observed.has(word))) continue;
        const letters = words.filter(word => /^\p{L}{3,}$/u.test(word));
        if (!letters.some(word => !known.has(word))) continue;
        if (!letters.some(word => observed.has(word)) && (observed.size > 0 || letters.length < 2 || words.some(word => /\d/.test(word)))) continue;
        added.push(line);
        for (const word of words) known.add(word);
    }
    return added.join('\n');
}

async function recover(canvas, canvasLib, root, original, evidence, timeout) {
    const files = paths();
    if (!files || timeout < 10000) return null;
    const image = path.join(root, 'vision-' + crypto.randomBytes(16).toString('hex') + '.png');
    const scale = Math.min(1, 1100 / Math.max(canvas.width, canvas.height));
    const resized = canvasLib.createCanvas(Math.max(1, Math.round(canvas.width * scale)), Math.max(1, Math.round(canvas.height * scale)));
    try {
        resized.getContext('2d').drawImage(canvas, 0, 0, resized.width, resized.height);
        // Avoid generating words from a blank sheet. Inspect a sparse grid on
        // the downsampled white background before launching the model.
        const pixels = resized.getContext('2d').getImageData(0, 0, resized.width, resized.height).data;
        let ink = 0;
        for (let i = 0; i < pixels.length && ink < 40; i += 28) {
            if (pixels[i] + pixels[i + 1] + pixels[i + 2] < 630) ink++;
        }
        if (ink < 40) return '';
        fs.writeFileSync(image, resized.toBuffer('image/png'), { flag: 'wx', mode: 0o600 });
        const extra = supplement(original, await transcribe(files, image, timeout), evidence);
        return extra || '';
    } finally {
        resized.width = resized.height = 0;
        fs.rmSync(image, { force: true });
    }
}

module.exports = { paths, supplement, recover };
