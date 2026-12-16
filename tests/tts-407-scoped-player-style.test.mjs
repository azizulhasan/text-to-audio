/**
 * TTS-407 (arupgrade tester, 2026-12-16): with Pro on players 3-7, every post
 * showed an empty black rounded box around Pro's audio bar. Pro's player
 * wrapper is a <div class="tts__listent_content">, and the browser-voice
 * fallback (or Free's player 3) brings player 1's stylesheet, whose rules were
 * scoped by that class alone. Player 1's box is always a <button>, so every
 * rule is scoped to `:where(button).tts__listent_content` (no added specificity).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const read = (path) => readFileSync(root + path, 'utf8');
const noComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');

/** Selectors that would also reach Pro's <div> wrapper. */
function unscoped(css) {
    return noComments(css)
        .split('}')
        .map((rule) => rule.split('{')[0])
        .flatMap((prelude) => prelude.split(','))
        .map((s) => s.trim())
        .filter((s) => s.includes('.tts__listent_content'))
        .filter((s) => !s.includes(':where(button).tts__listent_content'));
}

test('TTS-407: player 1\'s stylesheet styles only its <button>, never Pro\'s <div> wrapper', () => {
    assert.deepEqual(unscoped(read('admin/css/text-to-audio-button.css')), []);
});

test('TTS-407: the shipped (minified) stylesheet is scoped the same way', () => {
    assert.deepEqual(unscoped(read('admin/css/minify/text-to-audio-button.min.css')), []);
});

test('TTS-407: the Customize colours printed in the page are scoped the same way', () => {
    const php = read('includes/helpers.php');
    const body = php.slice(php.indexOf('function tta_get_player_button_inline_css'));
    const selectors = [...body.slice(0, 4000).matchAll(/\$css\s*\.?=\s*'([^']*\{)/g)].map((m) => m[1]);
    assert.ok(selectors.length > 0, 'the colours rule was found');
    for (const selector of selectors) {
        assert.equal(unscoped(selector + '}').length, 0, selector);
    }
});

test('TTS-407: the fallback stand-in hides its screen-reader text too', () => {
    assert.match(noComments(read('admin/css/text-to-audio-button.css')), /atlasvoice-fallback-button \.tts-sr-only/);
});
