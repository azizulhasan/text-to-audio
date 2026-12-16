/**
 * TTS-407 taken out of 2.4.3: player 1's stylesheet is class-scoped
 * (`.tts__listent_content`), and Pro's MP3 players wrap the Plyr bar in a div
 * with that class, so adding it on Pro pages drew a black rounded box around
 * every Pro audio player. The fallback keeps its 2.4.2 look on the 2.4.x line;
 * the scoped fix comes back with TTS-347.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));

test('TTS-407 pulled: player 1\'s bundle adds no stylesheet when it loads as the fallback', { skip: 'TTS-347 brings back the scoped TTS-407 fix (920149b9); tts-407-fallback-style and tts-407-scoped-player-style test it here' }, () => {
    const src = readFileSync(root + 'admin/js/text-to-audio-button.js', 'utf8');
    assert.doesNotMatch(src, /addFallbackStyle/);
    const built = readFileSync(root + 'admin/js/build/text-to-audio-button.min.js', 'utf8');
    assert.ok(!built.includes('atlasvoice-fallback-style'), 'the built bundle must not inject player 1\'s style on Pro pages');
});

test('TTS-407 pulled: Pro\'s MP3 pages get no player 1 style URL or colours', { skip: 'TTS-347 brings back the scoped TTS-407 fix (920149b9); tts-407-fallback-style and tts-407-scoped-player-style test it here' }, () => {
    const php = readFileSync(root + 'admin/TTA_Admin.php', 'utf8');
    assert.ok(!php.includes("'fallback_button_style'"));
    assert.ok(!php.includes("'fallback_button_css'"));
});
