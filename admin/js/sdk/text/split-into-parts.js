/**
 * text-to-speech-tts core (TTS-378): the cloud's part contract.
 *
 * Cut text into parts of at most `max` characters at sentence ends; a longer
 * sentence is cut at its last space. The AtlasVoice service cuts a job the same
 * way (server/services/textParts.js), and contracts/split-vectors.json in the
 * service is the rule both must follow (copied to test/split-vectors.json).
 *
 * Only the cloud transport uses this. WordPress batches use the batch cutters
 * (core/audio/batch-cutters.js); highlighting and device speech use the
 * sentence splitter (core/text/sentence-splitter.js). Three jobs, three cutters.
 *
 * The classic player (text-to-speech-tts.js) still has its own copy until it is
 * rebuilt on the core in 3.0; test/core/split-into-parts.test.mjs proves both
 * give the same parts.
 */

/** What a publishable key may send in one request (the service's limit for browser keys). */
export const PART_CHARS = 1000;

// Sentence ends: Latin . ! ?, the Devanagari/Bengali danda, full-width CJK.
const SENTENCE = /[^.!?।॥。！？]+[.!?।॥。！？]+["'”’)」』]*\s*|[^.!?।॥。！？]+$/g;

/**
 * @param {string} text
 * @param {number} [max] Characters per part (JavaScript string length), 1,000 by default.
 * @returns {string[]}
 */
export function splitIntoParts(text, max) {
    max = max || PART_CHARS;
    const sentences = String(text).match(SENTENCE) || [String(text)];
    const out = [];
    let cur = '';
    for (let i = 0; i < sentences.length; i++) {
        let s = sentences[i];
        while (s.length > max) {
            const cut = s.lastIndexOf(' ', max) > max / 2 ? s.lastIndexOf(' ', max) : max;
            out.push((cur + s.slice(0, cut)).trim());
            cur = '';
            s = s.slice(cut);
        }
        if ((cur + s).length > max && cur) {
            out.push(cur.trim());
            cur = '';
        }
        cur += s;
    }
    if (cur.trim()) out.push(cur.trim());
    return out;
}

export default splitIntoParts;
