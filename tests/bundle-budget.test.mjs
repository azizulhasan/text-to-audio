/**
 * TTS-378 step 3: moving player code into the JS core must not make visitors
 * download much more. No player bundle may grow more than 5% over its size
 * before the SDK work (measured 2026-12-14 on feature/TTS-347 @ 24e91c00, the
 * same numbers as plan v2 section 1.4).
 *
 * Sizes are read with LF line ends, so a Windows checkout (CRLF) measures the same.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));

export const BASELINE_BYTES = {
    'admin/js/build/TextToSpeech.min.js': 218881, // players 2-7 base, TextToSpeech.SDK
    'admin/js/build/text-to-audio-button.min.js': 245741, // player 1
    'admin/js/build/atlasvoice-mp3-player.min.js': 218218, // player 3
};
export const MAX_GROWTH = 0.05;

const sizeOf = (rel) => Buffer.byteLength(readFileSync(root + rel, 'utf8').replace(/\r\n/g, '\n'), 'utf8');

for (const [rel, before] of Object.entries(BASELINE_BYTES)) {
    test(`bundle budget: ${rel} stays within +5% of ${before} bytes`, () => {
        const now = sizeOf(rel);
        const limit = Math.floor(before * (1 + MAX_GROWTH));
        assert.ok(now <= limit, `${rel} is ${now} bytes, over the limit of ${limit} (+${(((now - before) / before) * 100).toFixed(1)}%)`);
    });
}
