/**
 * text-to-speech-tts core (TTS-378): how characters are counted.
 *
 * The AtlasVoice service bills Unicode code points of the text after trimming
 * (server/routes/v1.js: `unicodeLength(text.trim())`), PHP checks sizes with
 * mb_strlen, Python with len: all code points. Browsers measure strings in
 * UTF-16 units (`.length`), where an emoji counts 2. contracts/char-count-vectors.json
 * holds the cases every SDK must agree on.
 *
 * An SDK only ever ESTIMATES: the service counts and bills. `total_chars` a
 * client sends is a hint the service may use to refuse early, never a bill.
 */

/**
 * Characters as the service counts them: code points after trimming.
 *
 * @param {string} text
 * @returns {number}
 */
export function countChars(text) {
    return [...String(text ?? '').trim()].length;
}

/**
 * Characters as a browser string measures them (UTF-16 units, untrimmed).
 * This is what WordPress players send as `total_chars` today; kept for them.
 *
 * @param {string} text
 * @returns {number}
 */
export function utf16Length(text) {
    return String(text ?? '').length;
}
