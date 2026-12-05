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
     * @return {Promise<boolean>} False when the browser cannot speak; the caller shows a message.
     */
    static mount(wrapper, { buttonId, content, TTS = window.TTS, clear = null }) {
        const teardown = () => {
            try { clear?.(); } catch (e) { /* already gone */ }
            wrapper.innerHTML = '';
        };

        return BrowserVoiceFallback.load()
            .then(() => BrowserVoiceFallback.mountButton(wrapper, buttonId, teardown)
                || BrowserVoiceFallback.mountBrowserVoice(wrapper, buttonId, content, TTS, teardown))
            .catch(() => BrowserVoiceFallback.mountBrowserVoice(wrapper, buttonId, content, TTS, teardown));
    }

    /**
     * Player 1's real button (settings included), reading right away.
     *
     * @return {boolean} False when there is no text for this slot.
     */
    static mountButton(wrapper, buttonId, teardown) {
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
        button.click();
        return true;
    }

    /**
     * Last resort when player 1's bundle cannot be loaded: read with the
     * browser-voice class already on the page, behind a plain button.
     *
     * @return {boolean} False when the browser cannot speak.
     */
    static mountBrowserVoice(wrapper, buttonId, content, TTS, teardown) {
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

        // Start reading right away: the visitor already pressed play.
        speaker._init(null, true);
        return true;
    }
}
