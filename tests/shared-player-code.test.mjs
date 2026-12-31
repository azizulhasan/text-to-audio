/**
 * TTS-423: Pro's players find Free's shared code whichever of Free's two scripts
 * with the TextToSpeech class runs last. One of them is loaded "async", so the
 * order changes from visit to visit.
 *
 * Runs the built files, as a page does: npm run production first.
 *   node --test tests/shared-player-code.test.mjs
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = fileURLToPath(new URL('..', import.meta.url));
const jsdom = [process.env.ATLASVOICE_NODE_MODULES, path.join(root, 'node_modules')].filter(Boolean).map((folder) => {
    try {
        return createRequire(path.join(folder, 'x.js'))(path.join(folder, 'jsdom'));
    } catch (e) {
        return null;
    }
}).find(Boolean);
const skip = !jsdom && 'jsdom not found';
const PLAYERS = 'TextToSpeech.min.js';
const BUTTON = 'text-to-audio-button.min.js';

for (const order of [[PLAYERS, BUTTON], [BUTTON, PLAYERS]]) {
    test(`${order.join(', then ')}: the shared code is there`, { skip }, async () => {
        const { window: w } = new jsdom.JSDOM('<!doctype html><body></body>', { url: 'https://site.test/post/', runScripts: 'outside-only', virtualConsole: new jsdom.VirtualConsole() });
        const none = () => {};
        w.ttsObj = { is_atlasvoice_addon_functional: true, settings: { settings: {}, listening: {}, customize: { buttonSettings: { id: 4 } } }, compatible: {} };
        w.wp = { i18n: { __: (s) => s, sprintf: (s) => s }, hooks: { addAction: none, doAction: none, addFilter: none, applyFilters: (name, value) => value } };
        w.speechSynthesis = { getVoices: () => [], addEventListener: none, cancel: none };
        try {
            for (const file of order) {
                w.eval(readFileSync(path.join(root, 'admin/js/build', file), 'utf8'));
            }
            assert.equal(typeof w.TextToSpeech, 'function');
            assert.equal(typeof w.atlasvoicePlayers?.VisitorStart?.run, 'function');
            assert.equal(typeof w.atlasvoicePlayers?.ProgressivePlayer, 'function');
        } finally {
            w.close();
        }
    });
}
