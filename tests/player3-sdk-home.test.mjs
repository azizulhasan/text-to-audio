/**
 * TTS-378 step 4: on a player 3 page the real built bundles give
 * TextToSpeech.SDK its audio part, and it stays reachable.
 *
 * TextToSpeech.min.js loads first (a dependency of player 3's script), then
 * atlasvoice-mp3-player.min.js calls TextToSpeech.SDK.use(audio). Both load
 * paths: window.TextToSpeech set at DOMContentLoaded, or at once (Pro add-on).
 */
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const { JSDOM } = createRequire(import.meta.url)('jsdom');

const pages = [];
after(() => pages.forEach((w) => w.close()));

function playerThreePage({ addonFunctional }) {
    const w = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'outside-only', url: 'https://site.test/post/' }).window;
    pages.push(w);
    w.ttsObj = { api_url: 'https://site.test/wp-json/', rest_nonce: 'n', is_atlasvoice_addon_functional: addonFunctional };
    w.TTS = { extra: { player_id: 3 }, settings: {} };
    w.wp = {
        i18n: { __: (s) => s, _x: (s) => s, _n: (s) => s, sprintf: (f) => f, setLocaleData() {} },
        hooks: { doAction() {}, applyFilters: (n, v) => v, addAction() {}, addFilter() {}, removeFilter() {}, hasFilter: () => false },
    };
    w.console.log = () => {};
    w.eval(readFileSync(root + 'admin/js/build/TextToSpeech.min.js', 'utf8'));
    // Player 3's script runs in the footer, before DOMContentLoaded.
    w.eval(readFileSync(root + 'admin/js/build/atlasvoice-mp3-player.min.js', 'utf8'));
    w.document.dispatchEvent(new w.Event('DOMContentLoaded'));
    return w;
}

for (const addonFunctional of [false, true]) {
    test(`player 3 page (${addonFunctional ? 'set at once' : 'set at DOMContentLoaded'}): TextToSpeech.SDK has the audio part`, () => {
        const w = playerThreePage({ addonFunctional });
        const sdk = w.TextToSpeech.SDK || w.TextToSpeech.constructor.SDK;
        assert.ok(sdk, 'TextToSpeech.SDK is reachable');
        assert.ok(sdk.has('atlasvoice/audio'), 'player 3 registered the audio part');
        assert.equal(typeof sdk.audio.generate, 'function');
        assert.deepEqual([...sdk.transportNames()], ['host']); // copied: the page's arrays are another realm
    });
}
