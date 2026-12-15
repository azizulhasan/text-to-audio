/*
 * text-to-speech-tts core (TTS-378): the two batch cutters of the AtlasVoice
 * players, so one generator can take either one as a setting.
 *
 * splitIntoBatches is moved from Free admin/js/AtlasVoiceMp3Player.js and
 * findBatchSplitPoint from Pro Assets/js/TTSProHelper.js (feature/TTS-347 @
 * 24e91c00 / eb398ab90). Their code is byte-identical to the plugins' and
 * test/fixtures/batch-cuts.json (written from the plugins themselves by
 * test/tools/pin-batch-cuts.mjs) pins every cut. Change a cut only together
 * with the plugins, and regenerate the fixture from them. The threshold edge
 * texts (batch-texts.json `edges`) sit on every threshold, and the test pins
 * the SHA-256 of each function's source, so even a change no text reaches fails.
 *
 * These cut WordPress batches only. They are not the cloud's 1,000-character
 * part contract: that is splitIntoParts (core/text/split-into-parts.js).
 */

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

/**
 * Finds a proper boundary to split content without breaking words or sentences.
 * This function is called BEFORE extracting a batch from the full content string.
 * It adjusts the charlen so that `substr(i, adjustedCharlen)` does not cut mid-word or mid-sentence.
 *
 * Priority order for finding a split point:
 * 1. Sentence boundary: `. `, `? `, `! `, `.\n`, `."`, `.'`, etc.
 * 2. Clause boundary: `, `, `; `, `: `, `) `
 * 3. Word boundary: last space character
 * 4. Fallback: original charlen (no good split point found)
 *
 * @param {string} fullContent - The entire content string.
 * @param {number} startIndex - The current position (i) in the full content string.
 * @param {number} charlen - The maximum batch character length.
 * @returns {number} adjustedCharlen - The adjusted length to use with substr so it doesn't split mid-word/sentence.
 */
export const findBatchSplitPoint = (fullContent, startIndex, charlen) => {
    const remaining = fullContent.length - startIndex;

    // If the remaining content is less than or equal to charlen, no adjustment needed (this is the last batch).
    if (remaining <= charlen) {
        return remaining;
    }

    const chunk = fullContent.substr(startIndex, charlen);
    const nextChar = fullContent[startIndex + charlen] || '';

    // If we already end at a whitespace or the next char is a space, the cut is fine at a word boundary.
    // But we still want to try for a sentence boundary first.

    // 1. Try to find the last REAL sentence boundary within the chunk.
    //    Covers punctuation for all supported languages:
    //    - Latin/European: . ! ? ; … (ellipsis U+2026)
    //    - Chinese/Japanese: 。！？；
    //    - Arabic/Urdu: ۔ (U+06D4) ؟ (U+061F)
    //    - Devanagari (Hindi/Nepali/Marathi): । (U+0964)
    //    - Thai: ฯ (U+0E2F, abbreviation mark — Thai rarely uses sentence-end punctuation)
    //    Followed by optional closing quotes/brackets for all scripts:
    //    - Latin: " ' ) ] » " '
    //    - CJK: 」 』 】 ）
    //    - Arabic: «
    //    Then whitespace or end-of-chunk.
    const sentenceBoundaryRegex = /[.!?;\u2026\u3002\uFF01\uFF1F\uFF1B\u06D4\u061F\u0964]["'\)\]\u00BB\u201D\u2019\u300D\u300F\uFF3D\uFF09\u00AB]*\s/g;
    let lastSentenceBoundary = -1;
    let match;
    while ((match = sentenceBoundaryRegex.exec(chunk)) !== null) {
        // The split point is right after the whitespace that follows the punctuation
        lastSentenceBoundary = match.index + match[0].length;
    }

    // For CJK languages (Chinese, Japanese, Korean), sentence-ending punctuation
    // is NOT followed by whitespace. Handle these separately.
    const cjkSentenceRegex = /[\u3002\uFF01\uFF1F\uFF1B]["'\u300D\u300F\uFF3D\uFF09]*/g;
    while ((match = cjkSentenceRegex.exec(chunk)) !== null) {
        const boundary = match.index + match[0].length;
        if (boundary > lastSentenceBoundary) {
            lastSentenceBoundary = boundary;
        }
    }

    // Only use sentence boundary if it's in the latter portion of the chunk.
    if (lastSentenceBoundary > charlen * 0.3) {
        return lastSentenceBoundary;
    }

    // 2. Try clause boundaries: `, ` or `: ` or `) ` and CJK comma 、
    const clauseBoundaryRegex = /[,:\)\uFF0C\u3001]\s/g;
    let lastClauseBoundary = -1;
    while ((match = clauseBoundaryRegex.exec(chunk)) !== null) {
        lastClauseBoundary = match.index + match[0].length;
    }

    if (lastClauseBoundary > charlen * 0.3) {
        return lastClauseBoundary;
    }

    // 3. Fall back to last space (word boundary)
    const lastSpace = chunk.lastIndexOf(' ');
    if (lastSpace > 0) {
        return lastSpace + 1; // include the space in the current chunk
    }

    // 4. No good split point found, return original charlen
    return charlen;
}

/**
 * Pro's batch loop (Assets/js/plyr.js #generateMP3) as a cutter: the first
 * batch is at most `first` characters, every later one at most `later`, each
 * ended by findBatchSplitPoint. Every batch is trimmed, as Pro sends it.
 *
 * @param {string} content The text, trimmed or not as the player does it.
 * @param {number} first   Characters in the first batch.
 * @param {number} later   Characters in later batches.
 * @returns {string[]}
 */
export function cutWithSplitPoint(content, first, later) {
    const batches = [];
    let charlen = first;
    for (let i = 0; i < content.length;) {
        if (i !== 0) {
            charlen = later;
        }
        const length = findBatchSplitPoint(content, i, charlen);
        const batch = content.substr(i, length);
        if (batch === '') {
            break;
        }
        batches.push(batch.trim());
        i += length;
    }
    return batches;
}
