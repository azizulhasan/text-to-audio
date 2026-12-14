/**
 * TTS-378 step 3 (tester finding F1): TextToSpeech.SDK has one home that every
 * copy of the TextToSpeech class reaches.
 *
 * A player 1 page loads two bundles, TextToSpeech.min.js and
 * text-to-audio-button.min.js, and each has its own copy of the class. The
 * page's window.TextToSpeech moves between them: each copy sets it to itself,
 * and player 1's getData() sets it to an instance of its own copy. Wherever it
 * points, TextToSpeech.SDK (or .constructor.SDK) must be the one SDK object,
 * so an extension's TextToSpeech.SDK.use(...) works when it runs late.
 *
 * The real built bundles run in jsdom, in the page's order.
 */
import { test, after } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const { JSDOM } = createRequire(import.meta.url)('jsdom');

const BUNDLES = {
    base: 'admin/js/build/TextToSpeech.min.js',
    player1: 'admin/js/build/text-to-audio-button.min.js',
};

/** Every page made here, closed at the end (their timers would keep Node running). */
const pages = [];
after(() => pages.forEach((w) => w.close()));

/** A page with the globals WordPress prints before the bundles. */
function page({ addonFunctional = false } = {}) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'outside-only', url: 'https://site.test/post/' });
    const w = dom.window;
    pages.push(w);
    w.ttsObj = { api_url: 'https://site.test/wp-json/', rest_nonce: 'n', is_atlasvoice_addon_functional: addonFunctional };
    w.TTS = { extra: { player_id: 1 }, settings: {} };
    w.wp = {
        i18n: { __: (s) => s, _x: (s) => s, _n: (s) => s, sprintf: (f) => f, setLocaleData() {} },
        hooks: { doAction() {}, applyFilters: (n, v) => v, addAction() {}, addFilter() {}, removeFilter() {}, hasFilter: () => false },
    };
    w.console.log = () => {};
    return w;
}

const load = (w, rel) => w.eval(readFileSync(root + rel, 'utf8'));
const sdkOf = (tts) => tts?.SDK || tts?.constructor?.SDK;

/** Both bundles as a player 1 page loads them, the class each copy sets kept apart. */
function playerOnePage(options) {
    const w = page(options);
    load(w, BUNDLES.base);
    const ready = () => w.document.dispatchEvent(new w.Event('DOMContentLoaded'));
    if (!options?.addonFunctional) ready();
    const baseClass = w.TextToSpeech;
    load(w, BUNDLES.player1);
    if (!options?.addonFunctional) ready();
    const playerClass = w.TextToSpeech;
    return { w, baseClass, playerClass };
}

/** player 1's getData() on an instance of its own copy (the constructor needs a real page). */
const getDataOfPlayerOne = (w, playerClass) => playerClass.prototype.getData.call(Object.create(playerClass.prototype));

for (const addonFunctional of [false, true]) {
    const when = addonFunctional ? 'set at once (Pro add-on path)' : 'set at DOMContentLoaded';
    test(`SDK home (${when}): both copies of the class reach the same SDK object`, () => {
        const { w, baseClass, playerClass } = playerOnePage({ addonFunctional });
        assert.notEqual(baseClass, playerClass, 'two copies of the class, as on the real page');
        const sdk = sdkOf(baseClass);
        assert.ok(sdk && typeof sdk.use === 'function', 'TextToSpeech.min.js made the SDK');
        assert.equal(sdkOf(w.TextToSpeech), sdk, 'window.TextToSpeech reaches it after both bundles');
    });

    test(`SDK home (${when}): after player 1's getData(), TextToSpeech.SDK is the same object and use() works`, () => {
        const { w, baseClass, playerClass } = playerOnePage({ addonFunctional });
        const sdk = sdkOf(baseClass);
        getDataOfPlayerOne(w, playerClass);
        assert.ok(w.TextToSpeech instanceof playerClass, 'window.TextToSpeech is now an instance of the player 1 copy');
        assert.equal(w.TextToSpeech.SDK, sdk, 'TextToSpeech.SDK');
        assert.equal(w.TextToSpeech.constructor.SDK, sdk, 'TextToSpeech.constructor.SDK');

        let ran = 0;
        w.TextToSpeech.SDK.use({ name: 'late/extension', version: '1', setup() { ran++; } });
        assert.equal(ran, 1);
        assert.ok(sdk.has('late/extension'));
    });
}

test('SDK home: the shared SDK is not enumerable on the copies that borrow it (old key lists unchanged)', () => {
    const { w, playerClass } = playerOnePage();
    getDataOfPlayerOne(w, playerClass);
    assert.ok(!Object.keys(w.TextToSpeech).includes('SDK'), 'not an own enumerable key of the instance');
    assert.ok(!Object.keys(playerClass).includes('SDK'), 'not an own enumerable key of the player 1 class');
});

test('SDK home: no new window global', () => {
    const before = new Set(Object.keys(page()));
    const { w } = playerOnePage();
    const added = Object.keys(w).filter((k) => !before.has(k));
    assert.deepEqual(added.filter((k) => /sdk/i.test(k)), []);
});

test('SDK home: not in the key list of the main TextToSpeech class either (tester finding F2)', () => {
    const { baseClass } = playerOnePage();
    const d = Object.getOwnPropertyDescriptor(baseClass, 'SDK');
    assert.ok(d, 'the main class has its own SDK');
    assert.equal(d.enumerable, false);
    assert.ok(!Object.keys(baseClass).includes('SDK'));
    // The old static names stay where they were.
    for (const name of ['ProgressivePlayer', 'EditorNote', 'BrowserFallback', 'AudioJob', 'RestNonce', 'BrowserVoiceFallback']) {
        assert.ok(Object.keys(baseClass).includes(name), name);
    }
});

test("SDK home: getData() also gives player 1's class the SDK when that class had none (tester mutation survivor)", () => {
    // The order where TextToSpeech.min.js's copy set window.TextToSpeech last:
    // player 1's class never borrowed the SDK before its getData() runs.
    const { w, baseClass, playerClass } = playerOnePage();
    const sdk = sdkOf(baseClass);
    delete playerClass.SDK;
    w.TextToSpeech = baseClass;
    assert.equal(playerClass.SDK, undefined);
    getDataOfPlayerOne(w, playerClass);
    assert.equal(playerClass.SDK, sdk, "player 1's class");
    assert.equal(Object.getOwnPropertyDescriptor(playerClass, 'SDK').enumerable, false);
    assert.equal(Object.getOwnPropertyDescriptor(w.TextToSpeech, 'SDK').value, sdk, 'the instance itself');
});
