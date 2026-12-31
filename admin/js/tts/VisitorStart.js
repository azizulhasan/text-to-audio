/**
 * TTS-423: a visitor's play starts the first audio of a post ("Visitors" in
 * "Who Can Generate MP3 File").
 *
 * The request names the post and a part, nothing else: text, language, voice
 * and file name are the site's own, and only its answers say how many parts
 * there are. Any refusal means the browser's voice reads the post, as before.
 *
 * One surface for Free and Pro: Free's player 3 imports it, and Pro's players
 * reach it as TextToSpeech.VisitorStart.
 */

/** Stop waiting for somebody else's run after this many retries (10 s each). */
export const MAX_WAITS = 12;

const family = (code) => String(code || '').toLowerCase().split(/[-_]/)[0];

export default class VisitorStart {
    /**
     * Does this page let its visitor start audio?
     *
     * @param {Object} extra The player's own data (window.TTS.extra[id]).
     * @returns {boolean}
     */
    static isOffered(extra) {
        return extra?.can_generate === false && typeof extra.visitor_start === 'string' && extra.visitor_start !== '';
    }

    /** Did the visitor press something just now? A script or the page itself never starts audio. */
    static isPressed() {
        return navigator.userActivation?.isActive !== false;
    }

    /**
     * Is the page shown in another language than the site wrote it in? The
     * server would make audio in the site's language, so it is not asked.
     *
     * @returns {boolean}
     */
    static isPageTranslated() {
        const html = document.documentElement;
        // Google Translate: the browser's own, and GTranslate's free widget.
        if (html.classList.contains('translated-ltr') || html.classList.contains('translated-rtl')) {
            return true;
        }
        // GTranslate's choice "/from/to", also before the text has been replaced.
        const choice = /(?:^|;\s*)googtrans=([^;]*)/.exec(document.cookie || '');
        if (choice) {
            const [, from, to] = decodeURIComponent(choice[1]).split('/');
            if (to && family(from) !== family(to)) {
                return true;
            }
        }
        // GTranslate's paid versions translate on their own server.
        const paid = window.ttsObj?.compatible?.['gtranslate/gtranslate.php'];
        if (paid?.pro_version || paid?.enterprise_version) {
            return !paid.default_language || family(html.lang) !== family(paid.default_language);
        }

        return false;
    }

    /**
     * Ask for the audio part by part, and play the parts as they come. Never throws.
     *
     * @param {Object}   run
     * @param {Object}   run.player   The player: an AtlasVoiceProgressivePlayer, or null to only make the file.
     * @param {Object}   run.extra    The player's own data (window.TTS.extra[id]).
     * @param {string}   run.postId   Post id.
     * @param {Function} run.send     Sends a body, resolves to the route's answer.
     * @param {Function} [run.onPart] Told the part that is asked for and how many there are (0: not known yet).
     * @param {Function} [run.onWait] Somebody else's run has the post.
     * @param {Function} [run.onAudio] Told before the first part is given to the player.
     * @param {number}   [run.pause]  Milliseconds between two tries while waiting.
     * @returns {Promise<{url: string}|{code: string}>}
     */
    static async run({ player, extra, postId, send, onPart, onWait, onAudio, pause = 10000 }) {
        let parts = 0;
        let waits = 0;
        let part = 1;

        while (!parts || part <= parts) {
            onPart?.(part, parts);
            const answer = await send({ post_id: postId, visitor_start: extra.visitor_start, part });
            const data = answer?.data;

            if (!data || answer.status === false) {
                return { code: String(data?.message || 'service_unreachable') };
            }
            if (data.file_already_exists) {
                return data.url ? { url: data.url } : { code: 'service_unreachable' };
            }
            if (data.message === 'locked') {
                if (waits >= MAX_WAITS) {
                    return { code: 'locked' };
                }
                waits++;
                onWait?.();
                await new Promise((resolve) => setTimeout(resolve, pause));
                continue;
            }

            parts = Number(data.parts) || 0;
            if (!parts) {
                // Without the count a part could be taken for the whole post.
                return { code: 'service_unreachable' };
            }
            if (part === parts) {
                return data.url ? { url: data.url } : { code: 'service_unreachable' };
            }

            const url = data.part_url || data.url;
            if (url && player) {
                if (!player.progressive?.parts?.length) {
                    onAudio?.();
                    player.startProgressive({ totalChars: Number(data.total_chars) || 0, totalParts: parts, autoplay: true });
                }
                player.addPart(url, Number(data.chars) || 0);
            }
            part++;
        }

        return { code: 'service_unreachable' };
    }
}
