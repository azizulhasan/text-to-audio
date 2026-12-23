/**
 * TTS-385: read a post with the browser voice when its MP3 cannot be made, so a
 * visitor never meets an error (allowance used up, voice not in the plan,
 * service down, site not connected…).
 *
 * One surface for every MP3 player: Free's player 3 imports it, and Pro's
 * players reach it as TextToSpeech.BrowserVoiceFallback (the class Free puts on
 * window). Moved here from AtlasVoiceMp3Player (TTS-314), unchanged in effect.
 *
 * Saved MP3s are never touched: this runs only after making a new one failed.
 */

/** Player 1's button, registered under this name when loaded for a fallback. */
export const FALLBACK_BUTTON_TAG = 'atlasvoice-fallback-button';

/** Give up on player 1's bundle after this long and use the plain button. */
export const FALLBACK_LOAD_TIMEOUT = 8000;

/** Codes some devices use for the same language. */
const SAME_LANGUAGE = { iw: 'he', in: 'id', ji: 'yi', tl: 'fil', cmn: 'zh', yue: 'zh', nb: 'no', nn: 'no' };

const family = (code) => {
    const base = String(code || '').toLowerCase().split(/[-_]/)[0];
    return SAME_LANGUAGE[base] || base;
};

const i18n = () => (typeof window !== 'undefined' && window.wp?.i18n?.__) || ((text) => text);

/** Free's player-1 class: window.TextToSpeech is sometimes the class, sometimes an instance (TTS-344). */
function speakerClass() {
    const T = typeof window !== 'undefined' ? window.TextToSpeech : null;
    if (typeof T === 'function') {
        return T;
    }
    return T && typeof T.constructor === 'function' && T.constructor !== Object ? T.constructor : null;
}

export default class BrowserVoiceFallback {
    /** Can this browser speak at all? Some in-app browsers cannot. */
    static canSpeak() {
        return typeof window !== 'undefined' && 'speechSynthesis' in window && !!window.speechSynthesis
            && typeof window.SpeechSynthesisUtterance === 'function';
    }

    /**
     * Does this device have no voice for the language? Only a sure "no" counts:
     * voices load late, and some devices name languages in their own way.
     *
     * @param {string} language e.g. "bn-IN".
     * @return {boolean}
     */
    static lacksVoice(language) {
        const wanted = family(language);
        const voices = BrowserVoiceFallback.canSpeak() ? window.speechSynthesis.getVoices() || [] : [];
        if (!wanted || !voices.length) {
            return false;
        }
        const known = voices.map((voice) => family(voice.lang));
        return !known.includes(wanted) && known.every((code) => code.length === 2 || code === 'fil');
    }

    /** No audio, and nothing here can read the post: show no player at all. */
    static hide(wrapper) {
        const host = wrapper?.closest?.('tts-play-button, .tts__listent_content') || wrapper;
        host?.style?.setProperty('display', 'none', 'important');
    }

    /** Say that this device cannot read the post's language, once per player. */
    static showNoVoice(wrapper) {
        if (wrapper.querySelector('[data-atlasvoice-no-voice]')) {
            return;
        }
        const note = document.createElement('div');
        note.className = 'atlasvoice-mp3-player__status';
        note.dataset.atlasvoiceNoVoice = '1';
        note.setAttribute('role', 'status');
        note.textContent = i18n()('This device has no voice for this language, so it cannot read this page aloud.', 'text-to-audio');
        wrapper.append(note);
    }

    /**
     * Load player 1's button bundle once per page, on demand: pages whose
     * posts already have audio never download it.
     *
     * @return {Promise<void>} Resolves once the stand-in element is defined.
     */
    static load() {
        if (!BrowserVoiceFallback.loading) {
            BrowserVoiceFallback.loading = new Promise((resolve, reject) => {
                if (customElements.get(FALLBACK_BUTTON_TAG)) {
                    resolve();
                    return;
                }
                const src = window.ttsObj?.fallback_button_script;
                if (!src) {
                    reject(new Error('No fallback button script.'));
                    return;
                }
                const timer = setTimeout(() => reject(new Error('Fallback button script timed out.')), FALLBACK_LOAD_TIMEOUT);
                const script = document.createElement('script');
                script.src = src;
                script.async = true;
                // Tells the bundle to register only the stand-in element.
                script.dataset.atlasvoiceRole = 'fallback';
                script.onload = () => customElements.whenDefined(FALLBACK_BUTTON_TAG).then(() => {
                    clearTimeout(timer);
                    resolve();
                });
                script.onerror = () => {
                    clearTimeout(timer);
                    reject(new Error('Fallback button script failed to load.'));
                };
                document.head.append(script);
            });
            // A failed load may succeed on the next fallback.
            BrowserVoiceFallback.loading.catch(() => {
                BrowserVoiceFallback.loading = null;
            });
        }
        return BrowserVoiceFallback.loading;
    }

    /**
     * Replace a player with the browser voice and start reading: the visitor
     * already pressed play. Player 1's real button when its bundle loads, else
     * a plain button driven by the browser-voice class already on the page.
     *
     * @param {HTMLElement} wrapper Where the player was drawn (emptied).
     * @param {Object}      opts
     * @param {string}      opts.buttonId Key into window.TTS.contents.
     * @param {string}      opts.content  The post's text.
     * @param {Object}      [opts.TTS]    Page data printed by the plugin.
     * @param {Function}    [opts.clear]  Tears the old player down (e.g. Plyr's destroy).
     * @param {boolean}     [opts.start]  Read right away; false waits for a press.
     * Without a speech engine there is nothing to play and nothing to read with,
     * so the whole player goes, whatever stopped the audio.
     *
     * @return {Promise<boolean>} False when the post cannot be read here; the caller shows a message.
     */
    static mount(wrapper, { buttonId, content, TTS = window.TTS, clear = null, start = true }) {
        if (!BrowserVoiceFallback.canSpeak()) {
            try { clear?.(); } catch (e) { /* already gone */ }
            BrowserVoiceFallback.hide(wrapper);
            return Promise.resolve(true);
        }
        // Never speak on a page nobody has touched: Pro's players may fail while
        // the page is still loading.
        const begin = start && navigator.userActivation?.hasBeenActive !== false;
        const language = TTS?.extra?.[buttonId]?.language || '';
        window.speechSynthesis.getVoices(); // Asks the browser to load them.
        // Checked at every press: the voices are known by then.
        wrapper.addEventListener('click', (event) => {
            if (BrowserVoiceFallback.lacksVoice(language)) {
                event.preventDefault();
                event.stopPropagation();
                BrowserVoiceFallback.showNoVoice(wrapper);
            }
        }, true);
        const teardown = () => {
            try { clear?.(); } catch (e) { /* already gone */ }
            wrapper.innerHTML = '';
        };

        return BrowserVoiceFallback.load()
            .then(() => BrowserVoiceFallback.mountButton(wrapper, buttonId, teardown, begin)
                || BrowserVoiceFallback.mountBrowserVoice(wrapper, buttonId, content, TTS, teardown, begin))
            .catch(() => BrowserVoiceFallback.mountBrowserVoice(wrapper, buttonId, content, TTS, teardown, begin));
    }

    /**
     * Player 1's real button (settings included), reading right away.
     *
     * @return {boolean} False when there is no text for this slot.
     */
    static mountButton(wrapper, buttonId, teardown, start = true) {
        const __ = i18n();
        // Built in a template so data-id is set before the element is upgraded:
        // the button renders from it in its constructor.
        const tpl = document.createElement('template');
        tpl.innerHTML = `<${FALLBACK_BUTTON_TAG}></${FALLBACK_BUTTON_TAG}>`;
        const button = tpl.content.firstElementChild;
        button.setAttribute('data-id', buttonId);
        // Player 1's host classes, so player 1's stylesheet lays it out.
        button.className = 'tts_play_button tts-play-button';
        button.setAttribute('role', 'region');
        button.setAttribute('aria-label', __('Text to speech player', 'text-to-audio'));

        teardown();
        wrapper.append(button);

        if (!button.buttonId) {
            // No text for this slot: the stand-in drew nothing.
            button.remove();
            return false;
        }
        if (start) {
            button.click();
        }
        return true;
    }

    /**
     * Last resort when player 1's bundle cannot be loaded: read with the
     * browser-voice class already on the page, behind a plain button.
     *
     * @return {boolean} False when the browser cannot speak.
     */
    static mountBrowserVoice(wrapper, buttonId, content, TTS, teardown, start = true) {
        const Speaker = speakerClass();
        if (!Speaker || !('speechSynthesis' in window)) {
            return false;
        }

        teardown();

        // Player 1's own button class, styled by player 1's stylesheet, so the
        // fallback looks like player 1, not a stray button.
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'tts__listent_content atlasvoice-mp3-player__fallback';
        button.id = buttonId;
        wrapper.append(button);

        const speaker = new Speaker(buttonId, content, button, TTS);
        // The browser-voice class draws and updates its button only as player 1
        // (its own player); start it with player 1's normal "Listen" content.
        speaker.playButtonNo = 1;
        button.innerHTML = speaker.playButtonContent();
        button.addEventListener('click', () => speaker._init(null, true));

        // The visitor already pressed play. Through click(), so the check for a
        // missing voice runs here too.
        if (start) {
            button.click();
        }
        return true;
    }
}
