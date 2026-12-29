/**
 * TTS-423: with "Visitors" chosen, a visitor's press on play asks the site for
 * the post's first audio. The request holds no text; every refusal, a page in
 * another language and a page from before the choice keep the browser's voice.
 * Run with: npm test
 */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { register } from 'node:module';

register('./fixtures/player-loader.mjs', import.meta.url);

/** Just enough of an element for the player and the parts that play. */
function element(tag) {
    const listeners = {};
    const el = {
        tag, children: [], attrs: {}, dataset: {}, style: { setProperty(k, v) { el.style[k] = v; } }, hidden: false, textContent: '', className: '',
        paused: true, ended: false, currentTime: 0, duration: NaN, playbackRate: 1, isConnected: true,
        classList: { list: new Set(), toggle(c, on) { on ? this.list.add(c) : this.list.delete(c); }, contains(c) { return this.list.has(c); } },
        append(...more) { more.forEach((c) => { c.parentElement = el; el.children.push(c); }); },
        remove() {}, closest: () => null,
        querySelector: () => element('span'),
        setAttribute(k, v) { el.attrs[k] = v; }, getAttribute: (k) => el.attrs[k] ?? null,
        addEventListener(type, fn) { (listeners[type] ||= []).push(fn); },
        fire(type, event = {}) { return (listeners[type] || []).map((fn) => fn({ preventDefault() {}, stopPropagation() {}, target: el, ...event })); },
        play() { el.paused = false; played.push(el.src); return Promise.resolve(); },
        pause() { el.paused = true; }, load() {},
    };
    return el;
}

let played, sent, answers, Player, VisitorStart, fellBack;
const html = element('html');
const pressPlay = { target: { closest: () => true } };
const settle = async () => { for (let i = 0; i < 30; i++) { await new Promise((r) => setImmediate(r)); } };
const part = (n, of) => ({ status: true, data: { url: n === of ? 'whole.mp3' : `part-${n}.mp3`, message: n === of ? 'completed' : 'batch_stored', file_already_exists: false, parts: of, chars: 100, total_chars: 100 * of } });

beforeEach(async () => {
    played = [];
    sent = [];
    answers = [];
    fellBack = [];
    html.classList.list.clear();
    html.lang = 'en-US';
    const plain = (text) => text;
    globalThis.wp = { i18n: { __: plain, sprintf: (t, ...a) => t + a.join('/') }, hooks: { doAction: (name, code) => fellBack.push(code) } };
    globalThis.document = { documentElement: html, cookie: '', readyState: 'complete', head: element('head'), createElement: element, querySelectorAll: () => [] };
    globalThis.customElements = { get: () => undefined };
    globalThis.window = { wp: globalThis.wp, ttsObj: { rest_nonce: 'n', api_url: '/wp-json/' }, TTS: {}, sessionStorage: { getItem: () => 'tab', setItem() {} } };
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { userActivation: { isActive: true, hasBeenActive: true } } });
    globalThis.fetch = async (url, options) => {
        sent.push(JSON.parse(options.body));
        return { status: 200, json: async () => answers.shift() };
    };
    ({ AtlasVoiceMp3Player: Player } = await import('../admin/js/AtlasVoiceMp3Player.js'));
    ({ default: VisitorStart } = await import('../admin/js/tts/VisitorStart.js'));
});

function mount(extra) {
    const TTS = { contents: { 1: 'Text of the page. '.repeat(200) }, extra: { 1: { post_id: 7, language: 'en', file_name: 'name', file_url_key: 'en', ...extra } }, settings: { postId: 9, fileURLs: {} } };
    const player = new Player('1', element('div'), TTS);
    player.mount();
    return player;
}
const visitor = { can_generate: false, visitor_start: 'token' };

test('a press on play asks for the parts by number only, and plays them as they come', async () => {
    const player = mount(visitor);
    assert.ok(player.plyr, 'the real player is shown');
    assert.deepEqual(sent, [], 'nothing is asked while the page loads');

    answers = [part(1, 3), part(2, 3), part(3, 3)];
    player.wrapper.fire('click', pressPlay);
    await settle();
    assert.deepEqual(sent, [1, 2, 3].map((n) => ({ post_id: 7, visitor_start: 'token', part: n })));
    assert.equal(played[0], 'part-1.mp3');
    assert.equal(player.progressive.totalParts, 3);
    assert.equal(player.progressive.totalChars, 300);
    assert.equal(player.url, 'whole.mp3');
    assert.deepEqual(fellBack, []);
});

test('a script that starts the player starts no audio', async () => {
    navigator.userActivation.isActive = false;
    const player = mount(visitor);
    player.audio.fire('play');
    await settle();
    assert.deepEqual(sent, []);
    assert.equal(player.audio.paused, true);
});

test('an editor still sends the text, as before', async () => {
    const player = mount({ can_generate: true, visitor_start: '' });
    answers = [{ status: true, data: { url: 'whole.mp3', file_already_exists: true } }];
    player.wrapper.fire('click', pressPlay);
    await settle();
    assert.ok(sent[0].content.startsWith('Text of the page.'));
    assert.equal(sent[0].part, undefined);
});

test('no token, or a page from an older version of the plugin\'s data: the browser\'s voice, nothing is asked', async () => {
    for (const extra of [{ can_generate: false, visitor_start: '' }, { can_generate: false }]) {
        const player = mount(extra);
        assert.equal(player.plyr, undefined);
        assert.equal(player.readsWithBrowserOnly(), true);
    }
    assert.deepEqual(sent, []);
});

test('a translated page: the browser\'s voice, also when it was translated after it opened', async () => {
    html.classList.list.add('translated-ltr');
    assert.equal(mount(visitor).plyr, undefined);
    html.classList.list.clear();

    const player = mount(visitor);
    html.classList.list.add('translated-rtl');
    player.wrapper.fire('click', pressPlay);
    await settle();
    assert.deepEqual(sent, []);
    assert.deepEqual(fellBack, ['audio_not_allowed']);
});

test('GTranslate: its cookie and its paid versions', () => {
    const translated = () => VisitorStart.isPageTranslated();
    document.cookie = 'a=b; googtrans=/en/fr';
    assert.equal(translated(), true);
    document.cookie = 'googtrans=%2Fen%2Fen';
    assert.equal(translated(), false);
    document.cookie = '';
    window.ttsObj.compatible = { 'gtranslate/gtranslate.php': { pro_version: '1', default_language: 'en' } };
    assert.equal(translated(), false);
    html.lang = 'fr';
    assert.equal(translated(), true);
    window.ttsObj.compatible['gtranslate/gtranslate.php'].default_language = '';
    html.lang = '';
    assert.equal(translated(), true, 'not sure means yes');
});

test('any refusal falls back to the browser\'s voice', async () => {
    for (const code of ['daily_limit', 'page_changed', 'text_not_available', 'audio_not_allowed']) {
        const player = mount(visitor);
        answers = [{ status: false, data: { url: '', message: code } }];
        player.wrapper.fire('click', pressPlay);
        await settle();
        assert.equal(fellBack.pop(), code);
    }
});

test('a refusal after the first part: what plays goes on, no fallback over it', async () => {
    const player = mount(visitor);
    answers = [part(1, 3), { status: false, data: { url: '', message: 'run_not_open' } }];
    player.wrapper.fire('click', pressPlay);
    await settle();
    assert.equal(played[0], 'part-1.mp3');
    assert.deepEqual(fellBack, []);
});

test('somebody else is making it: the same part is asked again, then the finished file plays', async () => {
    const locked = { status: true, data: { url: '', message: 'locked', file_already_exists: false } };
    const asked = [];
    const list = [locked, locked, { status: true, data: { url: 'whole.mp3', message: '', file_already_exists: true } }];
    let waited = 0;
    const result = await VisitorStart.run({ player: null, extra: visitor, postId: 7, pause: 0, onWait: () => waited++, send: async (b) => { asked.push(b.part); return list.shift(); } });
    assert.deepEqual(result, { url: 'whole.mp3' });
    assert.deepEqual(asked, [1, 1, 1]);
    assert.equal(waited, 2);

    let tries = 0;
    const forever = await VisitorStart.run({ player: null, extra: visitor, postId: 7, pause: 0, send: async () => { tries++; return locked; } });
    assert.deepEqual(forever, { code: 'locked' });
    assert.equal(tries, 13, 'two minutes, not for ever');
});

test('an answer without the number of parts is never taken for the whole post', async () => {
    const result = await VisitorStart.run({ player: null, extra: visitor, postId: 7, send: async () => ({ status: true, data: { url: 'part-1.mp3', message: 'batch_stored' } }) });
    assert.deepEqual(result, { code: 'service_unreachable' });
});

test('a part with nothing to say is skipped, the others play', async () => {
    const player = mount(visitor);
    const skipped = part(1, 3);
    skipped.data.url = '';
    skipped.data.message = 'batch_skipped';
    answers = [skipped, part(2, 3), part(3, 3)];
    player.wrapper.fire('click', pressPlay);
    await settle();
    assert.equal(played[0], 'part-2.mp3');
    assert.equal(sent.length, 3);

    const told = [];
    const list = [skipped, part(2, 3), part(3, 3)];
    const stand = { startProgressive() { this.progressive = { parts: [] }; }, addPart(url) { this.progressive.parts.push(url); told.push(url); } };
    await VisitorStart.run({ player: stand, extra: visitor, postId: 7, send: async () => list.shift(), onAudio: () => told.push('audio') });
    assert.deepEqual(told, ['audio', 'part-2.mp3'], 'the status line stays until there is something to hear');
});
