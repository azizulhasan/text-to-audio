/**
 * TTS-418: Google Cloud's Chirp voices refuse word timing (Google answers the
 * timing request with 400 INVALID_ARGUMENT), so they get sentence highlight
 * only. The Highlight screen must say so when the player is Google Cloud (4),
 * instead of promising precise word timing without exception.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync } from 'node:fs';

const src = readFileSync(new URL('../src/dashboard/components/dashboard/highlight/Highlight.js', import.meta.url), 'utf8');
// The Highlight tab is lazy-loaded from its own hashed chunk.
const chunks = new URL('../admin/js/build/chunks/', import.meta.url);
const bundle = readdirSync(chunks)
    .filter((f) => f.startsWith('tab-highlight.') && f.endsWith('.chunk.js'))
    .map((f) => readFileSync(new URL(f, chunks), 'utf8'))
    .join('\n');

test('the Highlight screen has a Chirp note shown only for Google Cloud (player 4)', () => {
    assert.match(src, /isGoogleCloudPlayer\s*=\s*currentPlayer\s*===\s*4/);
    assert.match(src, /isGoogleCloudPlayer\s*&&/);
    assert.match(src, /Chirp voices/);
    assert.match(src, /WaveNet/);
});

test('the note is translatable', () => {
    assert.match(src, /__\(\s*"Google Cloud's Chirp voices[^"]*",\s*"text-to-audio"\s*\)/);
});

test('the built dashboard bundle contains the note', () => {
    assert.ok(bundle.includes("Google Cloud's Chirp voices"), 'rebuild with npm run production');
});

test('the precise-timing note no longer promises word timing without exception', () => {
    assert.ok(!src.includes('real per-word timing, so word-by-word'), 'old unconditional wording is gone');
    assert.match(src, /real per-word timing when the voice provides it/);
});
