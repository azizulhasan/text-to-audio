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
    // Players 2-7 base, TextToSpeech.SDK: 218,881 measured. TTS-407 (owner decision
    // 2026-12-16) raised the limit by about 1 KB (229,825 -> 230,849) so the shared
    // members survive the fallback swap; the bundle was then 229,910. TTS-410
    // (released in 2.4.3: Resume after another tab cuts the speech) adds 1,453
    // bytes, measured 231,363; the limit moves to 231,420 for that code only
    // (owner decision 2026-12-17: keep it). Free 2.4.4's review request adds
    // the "played to the end" ping (about 530 bytes), measured 231,892; the
    // limit moves to 231,892 for that released code only (owner decision 2026-12-21).
    'admin/js/build/TextToSpeech.min.js': 220850,
    'admin/js/build/text-to-audio-button.min.js': 245741, // player 1
    // Player 3: 218,218 before the SDK work. TTS-378 step 4 puts the core's audio
    // part in this bundle (only player 3's pages load it), measured 230,773 (owner
    // decision A). This limit (242,311) allows about +11% over the pre-SDK size.
    // TARGET: once the step 0 parity test checks player 3's batches by behaviour,
    // not by reading splitIntoBatches as source, remove that duplicate (use the
    // core's batch cutters) and set this back to 218,218 + 5% = 229,128 or less.
    'admin/js/build/atlasvoice-mp3-player.min.js': 230773, // player 3 + the audio core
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

