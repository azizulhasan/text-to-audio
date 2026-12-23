/**
 * TTS-385: when an MP3 cannot be made, the visitor hears the browser voice
 * instead of an error. Run with: npm test
 *
 * A tiny stand-in DOM: just what BrowserVoiceFallback touches.
 */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';

function element(tag) {
    const el = {
        tag,
        children: [],
        attrs: {},
        dataset: {},
        listeners: {},
        innerHTML: '',
        className: '',
        style: { set: {}, setProperty(k, v) { this.set[k] = v; } },
        append(child) { this.children.push(child); child.parent = this; },
        querySelector() { return this.children.find((c) => c.dataset.atlasvoiceNoVoice) || null; },
        remove() { this.removed = true; },
        setAttribute(k, v) { this.attrs[k] = v; },
        addEventListener(type, fn) { this.listeners[type] = fn; },
        // As a browser does it: the parent's capture listener first.
        click() {
            this.clicked = true;
            let stopped = false;
            const event = { preventDefault() {}, stopPropagation() { stopped = true; } };
            this.parent?.listeners.click?.(event);
            if (!stopped) {
                this.listeners.click?.(event);
            }
        },
    };
    return el;
}

let spoken;
class FakeSpeaker {
    constructor(buttonId, content) {
        this.buttonId = buttonId;
        this.content = content;
    }
    playButtonContent() { return 'Listen'; }
    _init() { spoken.push(this.content); }
}

let fallback;
beforeEach(async () => {
    spoken = [];
    const head = element('head');
    globalThis.document = {
        head,
        createElement: (tag) => {
            if (tag === 'template') {
                const stand = element('atlasvoice-fallback-button');
                return { set innerHTML(v) {}, content: { firstElementChild: stand } };
            }
            const el = element(tag);
            if (tag === 'script') {
                // The bundle never loads in this test.
                setTimeout(() => el.onerror && el.onerror(), 0);
            }
            return el;
        },
    };
    globalThis.customElements = { get: () => undefined, whenDefined: () => Promise.resolve() };
    globalThis.window = {
        speechSynthesis: { getVoices: () => [] },
        SpeechSynthesisUtterance: function () {},
        ttsObj: { fallback_button_script: 'https://example.test/button.js' },
        TextToSpeech: FakeSpeaker,
        TTS: {},
    };
    // A fresh module each test: its load() result is cached per page.
    fallback = (await import('../admin/js/tts/BrowserVoiceFallback.js?t=' + Math.random())).default;
});

test('when player 1\'s bundle cannot load, the post is read with the browser-voice class at once', async () => {
    const wrapper = element('div');
    let cleared = false;
    const ok = await fallback.mount(wrapper, { buttonId: '7', content: 'Hello world.', clear: () => { cleared = true; } });
    assert.equal(ok, true);
    assert.equal(cleared, true, 'the old player is torn down');
    assert.deepEqual(spoken, ['Hello world.']);
    assert.equal(wrapper.children.length, 1);
    assert.equal(wrapper.children[0].tag, 'button');
});

test('Pro reaches it when window.TextToSpeech is an instance, not the class (TTS-344)', async () => {
    window.TextToSpeech = new FakeSpeaker('x', '');
    const ok = await fallback.mount(element('div'), { buttonId: '3', content: 'Bonjour.' });
    assert.equal(ok, true);
    assert.deepEqual(spoken, ['Bonjour.']);
});

test('a browser without speech, and no audio: the whole player goes, whatever stopped the audio', async () => {
    delete window.speechSynthesis;
    const host = element('tts-play-button');
    const wrapper = Object.assign(element('div'), { closest: () => host });
    let torn = 0;
    const done = await fallback.mount(wrapper, { buttonId: '3', content: 'Hi.', clear: () => { torn += 1; } });
    assert.equal(host.style.set.display, 'none');
    assert.equal(torn, 1, 'the old player is stopped');
    assert.equal(wrapper.children.length, 0, 'no button that does nothing');
    assert.equal(done, true, 'the caller has nothing left to say');
});

test('no fallback script on the page: still the browser voice', async () => {
    window.ttsObj = {};
    const ok = await fallback.mount(element('div'), { buttonId: '3', content: 'Hi.' });
    assert.equal(ok, true);
    assert.deepEqual(spoken, ['Hi.']);
});

/** A device with these voices, on a page that reads `language`. */
function device(voices, language) {
    window.speechSynthesis = { getVoices: () => voices.map((lang) => ({ lang })) };
    window.SpeechSynthesisUtterance = function () {};
    window.TTS = { extra: { 3: { language } } };
}

test('start: false shows the button and stays silent until it is pressed', async () => {
    device(['en-US'], 'en-GB');
    const wrapper = element('div');
    const ok = await fallback.mount(wrapper, { buttonId: '3', content: 'Hi.', start: false });
    assert.equal(ok, true);
    assert.deepEqual(spoken, [], 'nothing is read while the page loads');
    wrapper.children[0].click();
    assert.deepEqual(spoken, ['Hi.']);
});

test('nobody touched the page yet (an older Pro script failing on load): silent', async () => {
    device(['en-US'], 'en-US');
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: { userActivation: { hasBeenActive: false } } });
    try {
        await fallback.mount(element('div'), { buttonId: '3', content: 'Hi.' });
        assert.deepEqual(spoken, []);
    } finally {
        delete globalThis.navigator;
    }
});

test('no voice for the language: a clear line once, and no wrong voice', async () => {
    device(['en-US', 'de-DE'], 'bn-IN');
    const wrapper = element('div');
    await fallback.mount(wrapper, { buttonId: '3', content: 'Text.', start: false });
    wrapper.children[0].click();
    wrapper.children[0].click();
    assert.deepEqual(spoken, []);
    assert.equal(wrapper.children.length, 2, 'the button and one message');
    assert.match(wrapper.children[1].textContent, /no voice for this language/);
});

test('only a sure "no" counts as a missing voice', () => {
    const cases = [
        [['en-US'], 'bn-IN', true],
        [['en_US'], 'en-GB', false],
        [['he-IL'], 'iw', false],
        [['zh-TW'], 'cmn-CN', false],
        [['nb-NO'], 'no', false],
        [[], 'bn-IN', false], // Not loaded yet.
        [['eng_USA'], 'bn-IN', false], // A device with its own names.
        [['en-US'], '', false],
    ];
    for (const [voices, language, expected] of cases) {
        device(voices, language);
        assert.equal(fallback.lacksVoice(language), expected, `${voices} for ${language}`);
    }
});

test('no speech engine: canSpeak says no, and hide() takes the whole player away', () => {
    delete window.speechSynthesis;
    assert.equal(fallback.canSpeak(), false);
    const host = element('tts-play-button');
    fallback.hide({ closest: () => host });
    assert.equal(host.style.set.display, 'none');
});
