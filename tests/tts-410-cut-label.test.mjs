/**
 * TTS-410 regression tests: the visible button label after another tab cuts the
 * speech. Run with: npm test (after npm run production: they load the built
 * bundles, which is what visitors run).
 *
 * Player 1's <tts-play-button> redraws its own button (the speech's own
 * `speakButton` is replaced) and player 2 is a React component, so both only
 * learn about a state change through `callBackAfterEnd`. Before this fix the cut
 * never called it, and player 1's callback forced "listen", so the button showed
 * "Pause" over silence.
 */
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const root = new URL('../admin/js/build/', import.meta.url);

const windows = [];
after(() => windows.forEach((w) => w.close()));

/** A page with the WordPress globals the bundles expect, and a silent engine. */
function page(bundle) {
    const dom = new JSDOM('<!doctype html><body><div id="b1">Listen</div></body>', { runScripts: 'outside-only', url: 'http://localhost/' });
    const w = dom.window;
    windows.push(w);
    w.wp = {
        hooks: { doAction() {}, addAction() {}, addFilter() {}, applyFilters: (name, value) => value, hasFilter: () => false },
        i18n: { __: (s) => s, _x: (s) => s, _n: (s) => s, sprintf: (s) => s },
    };
    w.ttsObj = { is_atlasvoice_addon_functional: true, settings: { settings: {} } };
    w.TTS = { contents: { b1: 'First sentence. Second sentence.' }, settings: { textArr: {}, listening: {}, postId: 1 }, extra: { player_id: 1 } };
    w.speechSynthesis = { speaking: false, paused: false, pending: false, speak() {}, cancel() {}, pause() {}, resume() {}, getVoices: () => [], addEventListener() {} };
    w.SpeechSynthesisUtterance = function () {};
    w.fetch = () => Promise.resolve({ ok: true, json: () => Promise.resolve({}) });
    w.eval(readFileSync(new URL(bundle, root), 'utf8'));
    // The bundles set themselves up on DOMContentLoaded, which jsdom already fired.
    w.document.dispatchEvent(new w.Event('DOMContentLoaded'));
    return w;
}

test('TTS-410: a cut by another tab tells the player\'s own UI (callBackAfterEnd) that it is now "resume"', () => {
    const w = page('TextToSpeech.min.js');
    const T = w.TextToSpeech;
    assert.equal(typeof T, 'function', 'the bundle exposes TextToSpeech');
    const speech = new T('b1', w.TTS.contents.b1, w.document.getElementById('b1'), w.TTS);
    speech.listenStatus = 'pause';
    let seen = null;
    speech.callBackAfterEnd = () => { seen = speech.listenStatus; };
    speech._onCutByOthers('Second sentence.');
    assert.equal(seen, 'resume');
});

test('TTS-410: player 1\'s button follows the speech state instead of always showing Replay', () => {
    const w = page('text-to-audio-button.min.js');
    const Button = w.customElements.get('tts-play-button');
    assert.ok(Button, 'the bundle defines <tts-play-button>');
    const drawn = [];
    for (const state of ['resume', 'pause', 'listen']) {
        const fake = {
            speech: { listenStatus: state, getData() { return this; } },
            useLightDom: true,
            buttonId: 'b1',
            updateButtonUI() { drawn.push(this.listenStatus); },
        };
        Button.prototype.callBackAfterEndNew.call(fake);
    }
    assert.deepEqual(drawn, ['resume', 'pause', 'listen']);
});
