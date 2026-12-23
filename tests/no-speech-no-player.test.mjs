/**
 * A browser without a speech engine and a post without audio: no player at all,
 * so no "Listen" button that does nothing. Runs the built bundle visitors get.
 * Run with: npm test (after npm run production).
 */
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

const bundle = readFileSync(new URL('../admin/js/build/text-to-audio-button.min.js', import.meta.url), 'utf8');
const windows = [];
after(() => windows.forEach((w) => w.close()));

/** A page with one <tts-play-button>, drawn by the built bundle. */
function player(playerId, speech) {
    const dom = new JSDOM('<!doctype html><body><tts-play-button data-id="1"></tts-play-button></body>', { runScripts: 'outside-only', url: 'http://localhost/' });
    const w = dom.window;
    windows.push(w);
    w.console.log = () => {};
    w.wp = {
        hooks: { doAction() {}, addAction() {}, addFilter() {}, applyFilters: (name, value) => value, hasFilter: () => false },
        i18n: { __: (s) => s, _x: (s) => s, _n: (s) => s, sprintf: (s) => s },
    };
    w.ttsObj = { player_id: playerId, is_atlasvoice_addon_functional: true, settings: { settings: {}, customize: {} } };
    w.TTS = { contents: { 1: 'A sentence.' }, settings: { textArr: {}, listening: {}, postId: 1 }, extra: { player_id: playerId } };
    if (speech) {
        w.speechSynthesis = { speak() {}, cancel() {}, pause() {}, resume() {}, getVoices: () => [], addEventListener() {} };
        w.SpeechSynthesisUtterance = function () {};
    }
    w.fetch = () => Promise.resolve({ ok: true, json: () => Promise.resolve({}) });
    w.eval(bundle);
    w.document.dispatchEvent(new w.Event('DOMContentLoaded'));
    const host = w.document.querySelector('tts-play-button');
    return { host, drawn: (host.shadowRoot || host).innerHTML.includes('tts__listent_content_1') };
}

test('player 1 without a speech engine is not shown', () => {
    const { host, drawn } = player(1, false);
    assert.equal(host.style.getPropertyValue('display'), 'none');
    assert.equal(host.style.getPropertyPriority('display'), 'important');
    assert.equal(drawn, false);
});

test('player 1 with a speech engine is shown as before', () => {
    const { host, drawn } = player(1, true);
    assert.equal(host.style.getPropertyValue('display'), '');
    assert.equal(drawn, true);
});
