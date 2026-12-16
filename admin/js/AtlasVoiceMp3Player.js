/**
 * TTS-314: player 3 (AtlasVoice TTS) in Free.
 *
 * A saved MP3 per post, so every device plays the same audio. The file is made
 * on the first play: the post's text goes to `tta/v1/gtts` in batches, the site
 * merges them into one MP3 and remembers its URL. When audio cannot be made
 * (the site is not connected, or the monthly allowance is used up) the post is
 * read by the browser voice instead, so a visitor never meets a dead player.
 *
 * Pro renders player 3 with its own player and does not load this bundle.
 * Exposed as window.AtlasVoiceMp3Player, the base the Pro player will extend.
 */
import Plyr from 'plyr';
import AtlasVoiceAnalytics from './AtlasVoiceAnalytics';
import AtlasVoiceProgressivePlayer from './tts/AtlasVoiceProgressivePlayer';
import RestNonce from './tts/RestNonce';
import EditorNote from './tts/AtlasVoiceEditorNote';
import StatusMeter from './tts/AtlasVoiceStatusMeter';
import AudioJob from './tts/AtlasVoiceAudioJob';
import BrowserVoiceFallback from './tts/BrowserVoiceFallback';
// TTS-378 step 4: the batch loop is the JS core's generator (admin/js/sdk, a
// checked copy of text-to-speech-tts). Its defaults are this player's rules:
// a lock wait of 10 s, at most 12 times, total_chars as string length. The
// audio part lives in this bundle only (player 3's pages), not in TextToSpeech.min.js.
import { generate as generateAudio } from './sdk/audio/generator.js';
import { hostTransport } from './sdk/transport/host-transport.js';
import { audio as sdkAudio } from './sdk/sdk-audio.js';
import { createAudioSentenceHighlighter } from './tts/AudioSentenceHighlighter';
import { guardAudioLoad } from './tts/AudioLoadGuard';

const { __, sprintf } = wp.i18n;

/**
 * TTS-347: whatever the reason, a visitor is never told that audio could not
 * be made: the post is read with the device's voice instead, and the people
 * who can edit the post get the reason in a note. Only a post with no text
 * to read has nothing to fall back to.
 */
const NO_FALLBACK_CODES = ['empty'];

/** One id per tab: the server's per-post lock tells two visitors apart with it. */
function visitorId() {
    const key = 'atlasvoice_mp3_visitor';
    try {
        let id = window.sessionStorage.getItem(key);
        if (!id) {
            id = (window.crypto?.randomUUID?.() || String(Date.now()) + Math.random()).replace(/[^a-zA-Z0-9-]/g, '');
            window.sessionStorage.setItem(key, id);
        }
        return id;
    } catch (e) {
        return 'anonymous';
    }
}

/**
 * Split text into batches, ending each at a sentence boundary when one is close.
 *
 * @param {string} text
 * @param {number} first Characters in the first batch (small, so audio starts soon).
 * @param {number} next  Characters in later batches.
 * @returns {string[]}
 */
// TTS-321: the first batch is the one the visitor waits for (parts play as
// they arrive), so it is short; ~1,000 characters took ~6 s to come back.
export function splitIntoBatches(text, first = 400, next = 1500) {
    const batches = [];
    let rest = text.trim();
    let size = first;

    while (rest.length > size) {
        const window_ = rest.slice(0, size);
        // Last sentence end in the window (Latin, CJK, Devanagari, Arabic).
        const match = window_.match(/[\s\S]*[.!?。！？।؟](?=\s|$)/);
        let cut = match && match[0].length > size * 0.5 ? match[0].length : window_.lastIndexOf(' ');
        if (cut <= 0) {
            cut = size;
        }
        batches.push(rest.slice(0, cut).trim());
        rest = rest.slice(cut).trim();
        size = next;
    }

    if (rest) {
        batches.push(rest);
    }

    return batches;
}

export class AtlasVoiceMp3Player extends AtlasVoiceProgressivePlayer {
    /**
     * @param {string}      buttonId Key into window.TTS.contents / extra.
     * @param {HTMLElement} host     The `.tts__listent_content` container.
     * @param {Object}      TTS      Page data printed by the plugin.
     */
    constructor(buttonId, host, TTS = window.TTS) {
        super();
        this.buttonId = buttonId;
        this.host = host;
        this.TTS = TTS;
        this.extra = TTS?.extra?.[buttonId] || {};
        this.content = TTS?.contents?.[buttonId] || '';
        this.url = this.storedUrl();
        this.generating = null;
        this.analytics = null;
    }

    /** REST URL for a Free route. */
    static route(name) {
        return String(window.ttsObj?.api_url || '/wp-json/').replace(/\/?$/, '/') + 'tta/v1/' + name;
    }

    /** The saved MP3 for this post and language, if any (keys compare case-insensitively). */
    storedUrl() {
        const urls = this.TTS?.settings?.fileURLs || {};
        const wanted = String(this.extra.file_url_key || this.extra.language || '').toLowerCase();
        const key = Object.keys(urls).find((k) => k.toLowerCase() === wanted);
        return key ? urls[key] : '';
    }

    mount() {
        this.host.innerHTML = '';

        this.wrapper = document.createElement('div');
        this.wrapper.className = 'player_content atlasvoice-mp3-player';
        this.wrapper.id = 'player_content_' + this.buttonId;

        this.audio = document.createElement('audio');
        this.audio.id = 'player_' + this.buttonId;
        this.audio.preload = this.url ? 'metadata' : 'none';
        if (this.url) {
            this.audio.src = this.url;
        }

        this.status = document.createElement('div');
        this.status.className = 'atlasvoice-mp3-player__status';
        this.status.setAttribute('role', 'status');
        this.status.setAttribute('aria-live', 'polite');
        this.status.hidden = true;

        this.wrapper.append(this.audio, this.status);
        this.host.append(this.wrapper);

        // TTS-347: editors see that visitors hear an older version, and can make it again.
        if (this.url) {
            EditorNote.showOutdated(this.wrapper, this.extra.editor, (route) => this.startJob(route));
        }

        this.plyr = new Plyr(this.audio, {
            controls: ['play', 'progress', 'current-time', 'mute', 'volume', 'settings'],
            settings: ['speed'],
            speed: { selected: 1, options: [0.5, 0.75, 1, 1.25, 1.5, 1.75] },
        });

        this.bindAnalytics();
        this.bindHighlighter();

        // TTS-417: a cancelled first load left the audio at NO_SOURCE and Play
        // silent until a reload; load it again. Parts that are playing have
        // their own error retry (retryLoad), so errors are theirs meanwhile.
        this.loadGuard = guardAudioLoad({
            getMedia: () => this.plyr?.media || this.audio,
            on: (type, fn) => this.plyr.on(type, fn),
            isBusy: (reason) => !!this.progressive && (this.progressive.active || (reason === 'error' && !!this.progressive.switching)),
        });

        // First play of a post with no audio yet: make it, then play it. A media
        // element without a source never fires `play`, so the click on Plyr's
        // play button is caught first (capture phase), keyboard included.
        const firstPlay = (event) => {
            if (this.hasAudio() || !event.target.closest?.('[data-plyr="play"]')) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            this.generateAndPlay();
        };
        this.wrapper.addEventListener('click', firstPlay, true);
        this.audio.addEventListener('play', () => {
            if (!this.hasAudio()) {
                this.audio.pause();
                this.generateAndPlay();
            }
        });
    }

    /**
     * TTS-413: read-along highlighting, like the Default player's, when it is
     * turned on in Highlight. Off, nothing is built or listened to.
     */
    bindHighlighter() {
        const settings = window.ttsObj?.settings?.highlight || {};
        if (!settings.tta__highlight_enabled) {
            return;
        }
        try {
            this.highlighter = createAudioSentenceHighlighter(this.buttonId, this.content);
        } catch (e) {
            this.highlighter = null;
        }
        if (!this.highlighter) {
            return;
        }
        const hl = this.highlighter;
        // Through Plyr, not this.audio: setting plyr.source after the first
        // play swaps in a new <audio>, and listeners on the old one go quiet.
        // While parts play, onProgressiveTime() drives it with the post's share.
        const plyr = this.plyr;
        plyr.on('timeupdate', () => {
            if (!this.isProgressiveActive() && plyr.duration) {
                hl.showAt(plyr.currentTime / plyr.duration);
            }
        });
        plyr.on('seeking', () => hl.reset());
        plyr.on('ended', () => {
            if (!this.isProgressiveActive()) {
                hl.reset(true);
            }
        });
    }

    /** TTS-413: parts are playing; `fraction` is how far through the post. */
    onProgressiveTime(fraction) {
        this.highlighter?.showAt(fraction);
    }

    /** A file, or (TTS-321) parts of it, to play. */
    hasAudio() {
        return !!this.url || !!this.progressive?.parts.length;
    }

    bindAnalytics() {
        try {
            this.analytics = new AtlasVoiceAnalytics(this.TTS?.settings?.postId);
        } catch (e) {
            this.analytics = null;
            return;
        }
        const a = this.analytics;
        // TTS-321: moving between parts, or onto the merged file, is one
        // listen; a part's own length and time are not the post's.
        const quiet = (type) => this.isProgressiveTransition(type);
        this.audio.addEventListener('playing', () => { if (!quiet('playing')) a?.trackPlay(); });
        this.audio.addEventListener('pause', () => { if (!this.audio.ended && !quiet('pause')) a?.trackPause(); });
        this.audio.addEventListener('ended', () => { if (!this.isProgressiveActive()) a?.trackEnd(); });
        this.audio.addEventListener('loadedmetadata', () => { if (!this.isProgressiveActive()) a?.setAudioDuration(this.audio.duration); });
        this.audio.addEventListener('timeupdate', () => { if (!this.isProgressiveActive()) a?.trackProgress(this.audio.currentTime); });
    }

    /**
     * The line under the player.
     *
     * @param {string} text  What to say; '' hides the line.
     * @param {number} share TTS-347: how much of the audio is made, 0 to 1.
     *                       With it the line also has a meter and a percentage.
     */
    showStatus(text, share) {
        this.status.textContent = text;
        this.status.hidden = !text;

        if (text) {
            this.status.append(...StatusMeter.meterFor(share, text));
        }
    }

    async generateAndPlay() {
        // Fetch player 1's button while the audio is being made: if it cannot be
        // made, the fallback starts reading at once, while the browser still
        // counts the visitor's click as the reason to speak.
        AtlasVoiceMp3Player.loadFallbackButton().catch(() => {});

        if (!this.generating) {
            this.generating = this.generate().finally(() => { this.generating = null; });
        }
        const result = await this.generating;

        if (result.url) {
            this.url = result.url;
            this.showStatus('');
            // TTS-321: parts were playing: carry on in the merged file.
            if (this.finishProgressive(result.url)) {
                return;
            }
            this.plyr.source = { type: 'audio', sources: [{ src: result.url, type: 'audio/mp3' }] };
            this.plyr.once('canplay', () => this.plyr.play());
            return;
        }

        // Parts are already playing: never swap in the fallback mid-listen.
        if (this.cancelProgressive()) {
            this.showStatus('');
            return;
        }

        this.fallBack(result.code);
    }

    /**
     * Send the post in batches. Resolves to {url} or {code} — never throws.
     */
    async generate() {
        const batches = splitIntoBatches(this.content);
        if (!batches.length) {
            return { code: 'empty' };
        }

        // TTS-359: TTS.settings belongs to the first player on the page; each
        // player's own post ID is in its extra data.
        const postId = this.extra.post_id || this.TTS?.settings?.postId;
        const title = String(this.extra.file_name || 'post-' + postId);
        const base = {
            title,
            path: this.extra.date || '',
            post_id: postId,
            user_id: visitorId(),
            settings: {
                language: this.extra.language || '',
                file_url_key: this.extra.file_url_key || '',
            },
        };

        // TTS-354: the audio is made as one job on the service. The player asks
        // once, shows how far it is, and plays the file when it is there; a
        // second visitor joins the same job. Only when the site says a job is
        // not the way (an older or busy service, a page in another language, a
        // very long text) is the audio made batch by batch below, as before.
        this.showStatus(__('Making the audio…', 'text-to-audio'));
        const job = await AudioJob.make({
            postId,
            content: this.content,
            fileKey: String(this.extra.file_url_key || ''),
            send: (method, params) => this.askAboutJob(method, params),
            wait: (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
            onProgress: ({ part, parts, share }) => this.showStatus(parts > 1
                /* translators: 1: current part, 2: number of parts. */
                ? sprintf(__('Making the audio · part %1$d of %2$d', 'text-to-audio'), part, parts)
                : __('Making the audio…', 'text-to-audio'),
            share),
        });
        if (job.url) {
            return { url: job.url };
        }
        if (!job.fallback) {
            return { code: job.code };
        }

        // TTS-378 step 4: batch by batch through the core's generator. The body
        // is built exactly as before; each request carries an X-Request-Id.
        const transport = hostTransport({
            send: (body, { requestId }) => this.send(body, false, requestId),
        });

        return generateAudio({
            batches,
            body: (batch, { index, count, isLast, totalChars }) => ({
                ...base,
                content: batch,
                temp_title: title + '-' + (index + 1),
                is_last_batch: isLast,
                // TTS-347: so a visitor who waits for this run can be told how far it is.
                total_parts: count,
                // The whole post's size, on the first batch: a Free site whose
                // allowance cannot cover it is refused before anything is billed.
                ...(index === 0 ? { total_chars: totalChars } : {}),
            }),
            send: transport.send,
            wait: transport.wait,
            onEvent: (event) => this.showGenerateEvent(event),
        });
    }

    /**
     * TTS-378 step 4: what the visitor sees while the generator makes the audio.
     *
     * @param {Object} event One event of the core's generate(): start, progress,
     *                       part, locked, done or failed.
     */
    showGenerateEvent(event) {
        switch (event.type) {
            case 'start':
                // TTS-321: the visitor pressed play, so each part plays as it arrives.
                if (!this.isProgressiveActive()) {
                    this.startProgressive({ totalChars: event.totalChars, totalParts: event.count, autoplay: true });
                }
                break;

            case 'progress':
                // Once parts play, the progressive status line takes over.
                if (!this.isProgressiveActive()) {
                    this.showStatus(event.count > 1
                        /* translators: 1: current part, 2: number of parts. */
                        ? sprintf(__('Making the audio · part %1$d of %2$d', 'text-to-audio'), event.index + 1, event.count)
                        : __('Making the audio…', 'text-to-audio'),
                    // The parts before this one are made.
                    event.share);
                }
                break;

            case 'part':
                this.showStatus('');
                this.addPart(event.url, event.chars);
                break;

            case 'locked': {
                // Another visitor is making this post's audio; the generator waits for it.
                // TTS-347: with the part that run is at, when the site knows it.
                const joined = StatusMeter.joinedProgress(event.data);
                this.showStatus(joined
                    /* translators: 1: the part being made, 2: number of parts. */
                    ? sprintf(__('This audio is being prepared · part %1$d of %2$d', 'text-to-audio'), joined.part, joined.parts)
                    : __('This audio is being prepared. One moment…', 'text-to-audio'),
                joined ? joined.share : undefined);
                break;
            }

            default:
                break;
        }
    }

    /**
     * TTS-347: starts the post's audio job from the editors' note.
     *
     * @param {string} route The site's route for this post's audio.
     * @return {Promise} Resolves when the job started; rejects with why not.
     */
    async startJob(route) {
        const base = String(window.ttsObj?.api_url || '/wp-json/').replace(/\/?$/, '/');
        const res = await fetch(base + route, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': window.ttsObj?.rest_nonce || '' },
        });
        const data = await res.json().catch(() => null);
        if (!res.ok) {
            throw new Error((data && data.message) || '');
        }
        return data;
    }

    /**
     * TTS-354: one question to the site about this post's audio job.
     *
     * @param {string}  method  POST to start or join, GET to ask how far it is.
     * @param {Object}  params  post_id, file_url_key and, to start, content.
     * @param {boolean} retried Whether the nonce was renewed already.
     * @return {Promise<Object|null>} The site's answer; null when it could not be asked.
     */
    async askAboutJob(method, params, retried = false) {
        try {
            let url = AtlasVoiceMp3Player.route(AudioJob.ROUTE);
            const init = {
                method,
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': window.ttsObj?.rest_nonce || '' },
            };
            if (method === 'GET') {
                url += (url.includes('?') ? '&' : '?') + new URLSearchParams(params).toString();
            } else {
                init.headers['Content-Type'] = 'application/json; charset=UTF-8';
                init.body = JSON.stringify(params);
            }

            const res = await fetch(url, init);
            const data = await res.json().catch(() => null);

            // TTS-343: the page came from a page cache with an expired nonce.
            if (!retried && RestNonce.isExpired(res.status, data) && await RestNonce.renew()) {
                return this.askAboutJob(method, params, true);
            }

            return res.ok ? data : null;
        } catch (e) {
            return null;
        }
    }

    /**
     * One batch to `tta/v1/gtts`.
     *
     * @param {Object}  body      The request body.
     * @param {boolean} retried   Whether the nonce was renewed already.
     * @param {string}  requestId TTS-378: sent as X-Request-Id, so one request can be
     *                            followed in the logs; the same on the retry. '' sends none.
     * @return {Promise<Object>} The site's answer; never rejects.
     */
    async send(body, retried = false, requestId = '') {
        try {
            const headers = {
                'Content-Type': 'application/json; charset=UTF-8',
                'X-WP-Nonce': window.ttsObj?.rest_nonce || '',
            };
            if (requestId) {
                headers['X-Request-Id'] = requestId;
            }
            const res = await fetch(AtlasVoiceMp3Player.route('gtts'), {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify(body),
            });
            const data = await res.json().catch(() => null);

            // TTS-343: the page came from a page cache with an expired nonce.
            if (!retried && RestNonce.isExpired(res.status, data) && await RestNonce.renew()) {
                return this.send(body, true, requestId);
            }

            return data || { status: false, data: { message: 'service_unreachable' } };
        } catch (e) {
            return { status: false, data: { message: 'service_unreachable' } };
        }
    }

    /**
     * Read the post with the browser voice instead (Free's player 1 class).
     * TTS-385: every failure falls back, not only a list of codes: a visitor
     * never meets an error. The shared code is TextToSpeech.BrowserVoiceFallback.
     *
     * @param {string} code Why audio could not be made.
     */
    fallBack(code) {
        this.showStatus('');
        const unavailable = () => this.showStatus(__('Audio is not available right now. Please try again later.', 'text-to-audio'));
        if (NO_FALLBACK_CODES.includes(code) || !String(this.content || '').trim()) {
            unavailable();
            return;
        }

        // The reason, for the people who can edit the post only.
        EditorNote.showReason(this.wrapper, code, this.extra.editor);

        BrowserVoiceFallback.mount(this.wrapper, {
            buttonId: this.buttonId,
            content: this.content,
            TTS: this.TTS,
            clear: () => this.plyr.destroy(),
        }).then((spoken) => {
            if (!spoken) {
                unavailable();
            }
        });

        /**
         * Lets a site react when player 3 falls back to the browser voice
         * (e.g. to show its own message). Receives the reason code.
         */
        wp.hooks.doAction('atlasvoice.mp3Player.fallback', code, this);
    }

    /** Kept for code that extends this class; see BrowserVoiceFallback.mountButton. */
    mountFallbackButton() {
        const teardown = () => { try { this.plyr.destroy(); } catch (e) { /* already gone */ } this.wrapper.innerHTML = ''; };
        if (!BrowserVoiceFallback.mountButton(this.wrapper, this.buttonId, teardown)) {
            this.mountBrowserVoice();
        }
    }

    /** Kept for code that extends this class; see BrowserVoiceFallback.mountBrowserVoice. */
    mountBrowserVoice() {
        const teardown = () => { try { this.plyr.destroy(); } catch (e) { /* already gone */ } this.wrapper.innerHTML = ''; };
        if (!BrowserVoiceFallback.mountBrowserVoice(this.wrapper, this.buttonId, this.content, this.TTS, teardown)) {
            this.showStatus(__('Audio is not available right now. Please try again later.', 'text-to-audio'));
        }
    }

    /** Kept for code that extends this class; see BrowserVoiceFallback.load. */
    static loadFallbackButton() {
        return BrowserVoiceFallback.load();
    }

    /**
     * Mount on every player slot on the page: Free's <tts-play-button> (player
     * 1's element, inert here because player 1's bundle is not loaded) and the
     * `.tts__listent_content` container other markup filters may print.
     */
    static mountAll() {
        document.querySelectorAll('tts-play-button[data-id], .tts__listent_content[data-id]').forEach((host) => {
            const id = host.getAttribute('data-id');
            if (id && !host.dataset.atlasvoiceMounted && window.TTS?.contents?.[id] !== undefined) {
                host.dataset.atlasvoiceMounted = '1';
                new AtlasVoiceMp3Player(id, host).mount();
            }
        });
    }
}

window.AtlasVoiceMp3Player = AtlasVoiceMp3Player;

/**
 * TTS-378 step 4: the audio part of the JS core joins TextToSpeech.SDK on the
 * pages where player 3 runs, so TextToSpeech.min.js (every player's page) stays
 * small. The TextToSpeech bundle loads first (a dependency of this script).
 * window.TextToSpeech is the class, or at times an instance of it. With an older
 * TextToSpeech bundle (no SDK) nothing is added; this player does not need it.
 */
function textToSpeechSdk() {
    const tts = window.TextToSpeech;
    const sdk = tts?.SDK || tts?.constructor?.SDK;
    return sdk && typeof sdk.use === 'function' ? sdk : null;
}

/**
 * Give TextToSpeech.SDK the audio part. Without the Pro add-on, the TextToSpeech
 * bundle sets window.TextToSpeech only at DOMContentLoaded, after this footer
 * script ran; then it is done at DOMContentLoaded (that bundle's listener runs
 * first, it was added first). use() takes a module once.
 *
 * @return {boolean} Whether the SDK was there.
 */
function addAudioPart() {
    const sdk = textToSpeechSdk();
    sdk?.use(sdkAudio);
    return Boolean(sdk);
}

if (!addAudioPart()) {
    document.addEventListener('DOMContentLoaded', addAudioPart);
}

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => AtlasVoiceMp3Player.mountAll());
} else {
    AtlasVoiceMp3Player.mountAll();
}
