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
        append(child) { this.children.push(child); },
        remove() { this.removed = true; },
        setAttribute(k, v) { this.attrs[k] = v; },
        addEventListener(type, fn) { this.listeners[type] = fn; },
        click() { this.clicked = true; },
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
        speechSynthesis: {},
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

test('a browser without speech says so to the caller instead of throwing', async () => {
    delete window.speechSynthesis;
    const wrapper = element('div');
    const ok = await fallback.mount(wrapper, { buttonId: '3', content: 'Hi.' });
    assert.equal(ok, false);
    assert.equal(wrapper.children.length, 0, 'the player is left in place for the message');
});

test('no fallback script on the page: still the browser voice', async () => {
    window.ttsObj = {};
    const ok = await fallback.mount(element('div'), { buttonId: '3', content: 'Hi.' });
    assert.equal(ok, true);
    assert.deepEqual(spoken, ['Hi.']);
});
