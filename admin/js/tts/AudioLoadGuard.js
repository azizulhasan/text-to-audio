/**
 * TTS-417: get an MP3 player's audio out of a failed first load.
 *
 * Right after a post's MP3 is made, the browser sometimes cancels its first
 * request for the file. The <audio> then sits at NETWORK_NO_SOURCE with
 * nothing loaded, and Play gives no sound until the page is reloaded. Two
 * safety nets, both acting only in that state, so a working player behaves
 * exactly as before:
 *  1. After an error, or a load that started and never got anywhere, load()
 *     the same URL again: at most `retries` times, with a growing delay.
 *  2. Play pressed while the audio is stuck: load() first, then play().
 *
 * Events come through Plyr (`on`), because setting `plyr.source` swaps in a
 * new <audio> and listeners on the old one go quiet; `getMedia` always names
 * the current element. Pro keeps a copy in Assets/js/audio-source.js.
 */

const NETWORK_EMPTY = 0;
const NETWORK_NO_SOURCE = 3;

/**
 * The URL the element is set to play: its `src`, or its <source> child's.
 *
 * @param {HTMLMediaElement} media
 * @returns {string}
 */
export function audioSourceUrl(media) {
    if (!media) {
        return '';
    }
    const own = media.getAttribute?.('src');
    if (own) {
        return own;
    }
    return media.querySelector?.('source[src]')?.getAttribute('src') || '';
}

/**
 * A source is set, nothing is loaded and the browser is not fetching it.
 * Still fetching (LOADING) or waiting for Play under preload="none" (IDLE)
 * are normal and never count.
 *
 * @param {HTMLMediaElement} media
 * @returns {boolean}
 */
export function isAudioStuck(media) {
    if (!media || media.readyState > 0 || !audioSourceUrl(media)) {
        return false;
    }
    return media.networkState === NETWORK_NO_SOURCE || media.networkState === NETWORK_EMPTY;
}

/** Call play() without leaving a rejected promise behind. */
function playQuietly(media) {
    const played = media.play?.();
    if (played && typeof played.catch === 'function') {
        played.catch(() => {});
    }
}

/**
 * @param {Object}   options
 * @param {Function} options.getMedia  Returns the current <audio>.
 * @param {Function} options.on        (type, handler): subscribe through Plyr.
 * @param {Function} [options.isBusy]  (reason) => true while another part of the
 *                                     player owns loading ('error' | 'stall' | 'play').
 * @param {number}   [options.retries]   Reloads per URL.
 * @param {number}   [options.backoffMs] First delay; the second is twice this.
 * @param {number}   [options.stallMs]   How long a started load may show nothing.
 * @returns {{check: Function}} check(): look again after a source was set.
 */
export function guardAudioLoad({
    getMedia,
    on,
    isBusy = () => false,
    retries = 2,
    backoffMs = 600,
    stallMs = 2500,
    playGapMs = 1500,
    schedule = (fn, ms) => setTimeout(fn, ms),
    cancel = (id) => clearTimeout(id),
    now = () => Date.now(),
}) {
    const state = { url: '', count: 0, boundTo: null, retryTimer: null, stallTimer: null, playKickAt: -Infinity };

    const current = () => {
        const media = getMedia();
        return media && typeof media.load === 'function' ? media : null;
    };
    const stuck = (media, reason) => !!media && !isBusy(reason) && isAudioStuck(media);

    function retry(reason) {
        const media = current();
        if (!stuck(media, reason)) {
            return;
        }
        const url = audioSourceUrl(media);
        if (url !== state.url) {
            state.url = url;
            state.count = 0;
        }
        if (state.count >= retries) {
            return;
        }
        state.count += 1;
        cancel(state.retryTimer);
        state.retryTimer = schedule(() => {
            if (current() !== media || audioSourceUrl(media) !== url || !stuck(media, reason)) {
                return;
            }
            // load() pauses; a Play the visitor already pressed is asked for again.
            const wantsPlay = !media.paused;
            media.load();
            if (wantsPlay) {
                playQuietly(media);
            }
        }, backoffMs * state.count);
    }

    // Capture phase: a <source> child's error does not bubble to the media,
    // and Plyr does not pass it on.
    const onError = () => retry('error');
    function followMedia() {
        const media = current();
        if (media === state.boundTo) {
            return;
        }
        state.boundTo?.removeEventListener('error', onError, true);
        media?.addEventListener('error', onError, true);
        state.boundTo = media;
    }

    function check() {
        followMedia();
        cancel(state.stallTimer);
        state.stallTimer = schedule(() => retry('stall'), stallMs);
    }

    function beforePlay() {
        followMedia();
        const media = current();
        // load() runs resource selection again, which reads NO_SOURCE at once:
        // the play() below must not count as another stuck press.
        if (!stuck(media, 'play') || now() - state.playKickAt < playGapMs) {
            return;
        }
        state.playKickAt = now();
        media.load();
        playQuietly(media);
    }

    followMedia();
    on('loadstart', check);
    on('emptied', followMedia);
    on('loadeddata', () => { state.count = 0; });
    on('play', beforePlay);

    return { check };
}
