/**
 * text-to-speech-tts core (TTS-378): how characters are counted.
 *
 * The AtlasVoice service bills Unicode code points of the text after
 * JavaScript's String.prototype.trim() (server/routes/v1.js:
 * `unicodeLength(text.trim())`). trim() removes Unicode white space at both
 * ends too (no-break space, U+3000, the byte-order mark, U+2028...), not only
 * ASCII; other SDKs must trim that same set (contract version 2). Browsers measure strings in
 * UTF-16 units (`.length`), where an emoji counts 2. contracts/char-count-vectors.json
 * holds the cases every SDK must agree on.
 *
 * An SDK only ever ESTIMATES: the service counts and bills. `total_chars` a
 * client sends is a hint the service may use to refuse early, never a bill.
 */

/**
 * Characters as the service counts them: code points after JavaScript trim().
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
