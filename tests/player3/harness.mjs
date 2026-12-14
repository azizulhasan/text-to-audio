/**
 * TTS-378: run player 3's real generate() in Node, with a scripted site.
 *
 * The site is a list of answers, one per request, in order. Every request the
 * player makes is recorded (route, method, headers, body as sent), and so is
 * every call to the player's screen parts: status line, progressive start,
 * added parts. The step 4 golden (fixtures/parity/free/player3-generate.json)
 * holds these records as player 3 made them BEFORE it moved onto the JS core;
 * the test proves the core-based player makes exactly the same.
 */
import { register } from 'node:module';

register('./stub-loader.mjs', import.meta.url);

const storage = new Map();
globalThis.window = globalThis;
globalThis.document = { readyState: 'complete', querySelectorAll: () => [], addEventListener() {}, createElement: () => ({ setAttribute() {}, append() {}, addEventListener() {}, style: {}, dataset: {} }) };
globalThis.wp = {
    i18n: { __: (s) => s, sprintf: (f, ...a) => { let i = 0; return f.replace(/%(\d)\$d|%d|%s/g, () => String(a[i++])); } },
    hooks: { doAction() {}, applyFilters: (n, v) => v, addAction() {}, addFilter() {} },
};
Object.defineProperty(globalThis, 'sessionStorage', { value: { getItem: (k) => storage.get(k) ?? null, setItem: (k, v) => storage.set(k, v) }, configurable: true });
globalThis.ttsObj = { api_url: 'https://site.test/wp-json/', rest_nonce: 'nonce-1' };

// The lock wait (10 s) and the job's waits run at once in tests.
globalThis.setTimeout = (fn) => { queueMicrotask(fn); return 0; };

// The page's order: TextToSpeech.min.js sets the lean SDK (unless a test set
// its own), then atlasvoice-sdk-audio.min.js adds the audio part, then player 3.
if (!globalThis.TextToSpeech) {
    const { createTextSDK } = await import('../../admin/js/sdk/sdk-text.js');
    globalThis.TextToSpeech = class TextToSpeech {};
    globalThis.TextToSpeech.SDK = createTextSDK();
}
await import('../../admin/js/atlasvoice-sdk-audio.js');

/** The player module, loaded after the stubs above (a static import would load it first). */
export const playerModule = await import('../../admin/js/AtlasVoiceMp3Player.js');
export const { AtlasVoiceMp3Player } = playerModule;

/** The request headers worth pinning; an X-Request-Id is checked apart (it is random). */
const PINNED_HEADERS = ['Content-Type', 'X-WP-Nonce'];

/**
 * @param {Object} scene
 * @param {string} scene.content
 * @param {Object} scene.extra     The player's extra data (post_id, language, …).
 * @param {Array}  scene.answers   [{status, body}] in the order the player asks.
 * @returns {Promise<{result, requests, screen, requestIds}>}
 */
export async function run({ content, extra = { post_id: 7, language: 'en', file_url_key: 'en', file_name: 'my-post', date: '2026/12' }, answers }) {
    storage.clear();
    storage.set('atlasvoice_mp3_visitor', 'visitor-1');
    globalThis.ttsObj.rest_nonce = 'nonce-1';
    const queue = [...answers];
    const requests = [];
    const requestIds = [];

    globalThis.fetch = async (url, init = {}) => {
        const headers = init.headers || {};
        if ('X-Request-Id' in headers) requestIds.push(headers['X-Request-Id']);
        requests.push({
            url: String(url),
            method: init.method || 'GET',
            headers: Object.fromEntries(PINNED_HEADERS.filter((h) => h in headers).map((h) => [h, headers[h]])),
            body: init.body === undefined ? null : init.body,
        });
        const answer = queue.shift() || { status: 500, body: null };
        if (answer.nonce) globalThis.ttsObj.rest_nonce = answer.nonce;
        return { ok: answer.status >= 200 && answer.status < 300, status: answer.status, json: async () => answer.body };
    };

    const player = new AtlasVoiceMp3Player('b1', null, { extra: { b1: extra }, contents: { b1: content }, settings: {} });
    const screen = [];
    let progressive = false;
    player.showStatus = (text, share) => screen.push(['status', text, share === undefined ? null : Number(share.toFixed(4))]);
    player.isProgressiveActive = () => progressive;
    player.startProgressive = (o) => { progressive = true; screen.push(['startProgressive', o]); };
    player.addPart = (url, chars) => screen.push(['addPart', url, chars]);

    const result = await player.generate();
    return { result, requests, screen, requestIds, unused: queue.length };
}
