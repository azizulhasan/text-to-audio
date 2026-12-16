/**
 * TTS-407: the browser-voice fallback brings player 1's stylesheet and the
 * Customize colours, once per page. Before, Pro's MP3 players showed a bare
 * "Replay" button with its screen-reader text ("Audio stopped") visible.
 *
 * Player 1's bundle calls addFallbackStyle() when it is loaded as the fallback
 * (the source check below), so pages whose posts have audio download nothing.
 */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));

let head;
function element(tag) {
    return { tag, children: [], append(child) { this.children.push(child); } };
}

const OBJ = {
    fallback_button_script: 'https://site.test/button.js',
    fallback_button_style: 'https://site.test/button.css?ver=1',
    fallback_button_css: '.tts__listent_content{background-color:#184c53;}',
};

let addFallbackStyle;
beforeEach(async () => {
    head = element('head');
    globalThis.document = {
        head,
        getElementById: (id) => head.children.find((c) => c.id === id) || null,
        createElement: element,
    };
    globalThis.window = { ttsObj: { ...OBJ } };
    ({ addFallbackStyle } = await import('../admin/js/tts/FallbackStyle.js?t=' + Math.random()));
});

const links = () => head.children.filter((c) => c.tag === 'link');
const styles = () => head.children.filter((c) => c.tag === 'style');

test('TTS-407: the fallback adds player 1\'s stylesheet and the chosen colours', () => {
    addFallbackStyle();
    assert.equal(links().length, 1);
    assert.equal(links()[0].rel, 'stylesheet');
    assert.equal(links()[0].href, 'https://site.test/button.css?ver=1');
    assert.equal(styles().length, 1);
    assert.match(styles()[0].textContent, /#184c53/);
});

test('TTS-407: a second call on the same page adds no second stylesheet', () => {
    addFallbackStyle();
    addFallbackStyle();
    assert.equal(links().length, 1);
    assert.equal(styles().length, 1);
});

test('TTS-407: no style URL (Free\'s player 3 enqueues it already): nothing is added', () => {
    addFallbackStyle({ fallback_button_script: OBJ.fallback_button_script });
    assert.equal(links().length, 0);
    assert.equal(styles().length, 0);
});

test('TTS-407: player 1\'s bundle adds the style when it is loaded as the fallback', { skip: 'TTS-407 taken out of 2.4.3: it boxed Pro players (see tts-407-pulled-from-2-4); returns scoped with TTS-347' }, () => {
    const src = readFileSync(root + 'admin/js/text-to-audio-button.js', 'utf8');
    const branch = src.slice(src.indexOf("atlasvoiceRole === 'fallback'"));
    assert.match(branch.slice(0, 400), /addFallbackStyle\(\)/);
    const built = readFileSync(root + 'admin/js/build/text-to-audio-button.min.js', 'utf8');
    assert.ok(built.includes('atlasvoice-fallback-style'), 'the built bundle carries it');
});

test('TTS-407: Pro\'s MP3 pages get the style URL and colours; Free\'s player 3 does not', { skip: 'TTS-407 taken out of 2.4.3: it boxed Pro players (see tts-407-pulled-from-2-4); returns scoped with TTS-347' }, () => {
    const php = readFileSync(root + 'admin/TTA_Admin.php', 'utf8');
    const start = php.indexOf("'fallback_button_script'");
    const block = php.slice(start, php.indexOf("wp_enqueue_script('TextToSpeech'", start));
    assert.match(block, /if \(!\$renders_mp3_player\)[\s\S]*'fallback_button_style'[\s\S]*'fallback_button_css'/);
});
