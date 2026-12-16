/**
 * TTS-407: a second copy of the TextToSpeech class keeps every member the first
 * copy offered.
 *
 * On a Pro MP3 page (players 3 and 7) TextToSpeech.min.js loads first and adds
 * AudioJob, EditorNote, ProgressivePlayer and BrowserFallback to its class.
 * Pro then loads player 1's bundle for the browser-voice fallback; that bundle
 * has its own copy of the class without those members, and it takes over
 * window.TextToSpeech. Before TTS-407 the job client vanished mid-job, Pro
 * counted three missed answers and showed the browser voice while the MP3 was
 * still being made. The real built bundles run in jsdom, in the page's order.
 */
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const { JSDOM } = createRequire(import.meta.url)('jsdom');

const BASE = 'admin/js/build/TextToSpeech.min.js';
const PLAYER1 = 'admin/js/build/text-to-audio-button.min.js';
const MEMBERS = ['AudioJob', 'EditorNote', 'ProgressivePlayer', 'BrowserFallback', 'SDK'];

const pages = [];
after(() => pages.forEach((w) => w.close()));

function page(addonFunctional) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'outside-only', url: 'https://site.test/post/' });
    const w = dom.window;
    pages.push(w);
    w.ttsObj = { api_url: 'https://site.test/wp-json/', rest_nonce: 'n', is_atlasvoice_addon_functional: addonFunctional };
    w.TTS = { extra: { player_id: 7 }, settings: {} };
    w.wp = {
        i18n: { __: (s) => s, _x: (s) => s, _n: (s) => s, sprintf: (f) => f, setLocaleData() {} },
        hooks: { doAction() {}, applyFilters: (n, v) => v, addAction() {}, addFilter() {}, removeFilter() {}, hasFilter: () => false },
    };
    w.console.log = () => {};
    return w;
}

const load = (w, rel) => w.eval(readFileSync(root + rel, 'utf8'));
// What Pro reads: the class, or the class of an instance (getData()).
const member = (tts, name) => tts?.[name] || tts?.constructor?.[name];

function bothBundles(addonFunctional) {
    const w = page(addonFunctional);
    const ready = () => w.document.dispatchEvent(new w.Event('DOMContentLoaded'));
    load(w, BASE);
    if (!addonFunctional) ready();
    const baseClass = w.TextToSpeech;
    load(w, PLAYER1);
    if (!addonFunctional) ready();
    return { w, baseClass, playerClass: w.TextToSpeech };
}

for (const addonFunctional of [true, false]) {
    const when = addonFunctional ? 'Pro active' : 'Pro inactive';

    test(`TTS-407 (${when}): after player 1's bundle loads, window.TextToSpeech still offers every member of TextToSpeech.min.js`, () => {
        const { w, baseClass, playerClass } = bothBundles(addonFunctional);
        assert.notEqual(baseClass, playerClass, 'two copies of the class, as on the real page');
        for (const name of MEMBERS) {
            assert.ok(baseClass[name], `${name} exists on TextToSpeech.min.js's class`);
            assert.equal(member(w.TextToSpeech, name), baseClass[name], `${name} is the same object`);
        }
    });

    test(`TTS-407 (${when}): after player 1's getData(), the instance's class still offers them`, () => {
        const { w, baseClass, playerClass } = bothBundles(addonFunctional);
        playerClass.prototype.getData.call(Object.create(playerClass.prototype));
        assert.ok(w.TextToSpeech instanceof playerClass, 'window.TextToSpeech is an instance of the player 1 copy');
        for (const name of ['AudioJob', 'EditorNote', 'ProgressivePlayer', 'BrowserFallback']) {
            assert.equal(member(w.TextToSpeech, name), baseClass[name], name);
        }
    });

    test(`TTS-407 (${when}): a member player 1's copy has itself is not replaced`, () => {
        const { w, playerClass } = bothBundles(addonFunctional);
        // Both copies define these; each keeps its own.
        assert.equal(member(w.TextToSpeech, 'RestNonce'), playerClass.RestNonce);
        assert.equal(member(w.TextToSpeech, 'BrowserVoiceFallback'), playerClass.BrowserVoiceFallback);
    });
}

test('TTS-407: the copied members do not change the class key list', () => {
    const { w, playerClass } = bothBundles(true);
    assert.equal(w.TextToSpeech, playerClass);
    for (const name of ['AudioJob', 'EditorNote', 'ProgressivePlayer', 'BrowserFallback']) {
        assert.ok(!Object.keys(playerClass).includes(name), `${name} is not enumerable on the borrowing copy`);
    }
});
