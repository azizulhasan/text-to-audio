/**
 * TTS-378 step 0: pins where player 3 (Free) cuts a post into batches.
 *
 * `splitIntoBatches` (admin/js/AtlasVoiceMp3Player.js) decides what text goes
 * to `tta/v1/gtts` in each request. A different cut means different requests,
 * different audio parts and a different bill, so any change turns this red.
 *
 * The file imports Plyr and WordPress at the top, so the pure function is read
 * from the source and run on its own: exactly the shipped code, no bundler.
 * Run with: npm test (record again on purpose: PARITY_UPDATE=1 npm test).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { fileURLToPath } from 'node:url';
import { readFileSync } from 'node:fs';
import { PARITY_TEXTS } from './parity/texts.mjs';
import { matchGolden, extractSource } from './parity/golden.mjs';

const root = fileURLToPath(new URL('..', import.meta.url));
const golden = (name) => fileURLToPath(new URL(`./fixtures/parity/free/${name}`, import.meta.url));

const splitIntoBatches = new Function(
    extractSource(root + 'admin/js/AtlasVoiceMp3Player.js', 'splitIntoBatches') + '\nreturn splitIntoBatches;'
)();

function cutsFor(first, next) {
    const out = {};
    for (const [name, text] of Object.entries(PARITY_TEXTS)) {
        out[name] = splitIntoBatches(text, first, next);
    }
    return out;
}

test('splitIntoBatches: the defaults are 400 then 1,500 characters', () => {
    // Every fixed text: a text that cuts at a sentence end hides a changed
    // limit (400 and 401 give the same cut), the no-space text does not.
    assert.deepEqual(cutsFor(undefined, undefined), cutsFor(400, 1500));
    // The player calls it with the defaults: splitIntoBatches(this.content).
    assert.match(readFileSync(root + 'admin/js/AtlasVoiceMp3Player.js', 'utf8'), /splitIntoBatches\(this\.content\)/);
});

test('splitIntoBatches: cuts of every fixed text equal the recording (400 / 1,500)', () => {
    matchGolden(golden('batch-cuts-400-1500.json'), cutsFor(400, 1500));
});

test('splitIntoBatches: cuts of every fixed text equal the recording (1,500 / 1,500)', () => {
    matchGolden(golden('batch-cuts-1500-1500.json'), cutsFor(1500, 1500));
});

test('splitIntoBatches: no text is lost apart from whitespace at the cuts', () => {
    for (const [name, text] of Object.entries(PARITY_TEXTS)) {
        const joined = splitIntoBatches(text).join('').replace(/\s+/g, '');
        assert.equal(joined, text.replace(/\s+/g, ''), name);
    }
});
