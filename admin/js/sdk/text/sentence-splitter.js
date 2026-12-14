/*
 * text-to-speech-tts core (TTS-378): moved from AtlasVoice Free admin/js/tts/sentence-splitter.js
 * (text-to-audio feature/TTS-347 @ 24e91c00). The code below is byte-identical
 * to that file; test/core/moved-files.test.mjs checks it.
 */
/**
 * TTS-252: Shared sentence splitter used by BOTH the highlighter
 * (admin/js/tts/utilities.js) and the audio engine
 * (admin/js/tts/speak-tts/lib/utils.js), so the spoken utterances and the
 * highlighted ranges are always chunked identically.
 *
 * The legacy splitter broke on EVERY "." "?" "!", which shattered:
 *   - abbreviations:  "Dr. Smith"      -> "Dr." | "Smith"
 *   - initialisms:    "U.S.A."         -> "U." | "S." | "A."
 *   - decimals:       "$3.50"          -> "It cost $3." | "50"
 *   - emails/domains: "info@example.com" -> "info@example." | "com"
 *   - versions:       "v1.2.3"         -> "v1." | "2." | "3"
 * into separate utterances (choppy audio + jumpy highlighting).
 *
 * This version only ends a sentence on terminal punctuation that is FOLLOWED BY
 * whitespace and a plausible sentence start, and never inside a known
 * abbreviation, an initialism, or a number. "?" and "!" always terminate.
 *
 * Known, accepted trade-off: an abbreviation that genuinely ends a sentence and
 * is followed by a capitalised word (e.g. "...in the U.S. Today we...") stays
 * merged. We deliberately err toward under-splitting rather than the previous
 * shredding.
 */

// Abbreviations whose trailing "." is NOT a sentence end. Compared lower-cased
// with internal dots removed, so "e.g" matches "e.g.", "U.S" matches "U.S.".
const ABBREVIATIONS = [
    'mr', 'mrs', 'ms', 'dr', 'prof', 'sr', 'jr', 'st', 'ave', 'rd', 'blvd',
    'inc', 'ltd', 'co', 'corp', 'vs', 'etc', 'no', 'vol', 'fig', 'dept', 'est',
    'approx', 'min', 'max',
    'jan', 'feb', 'mar', 'apr', 'jun', 'jul', 'aug', 'sep', 'sept', 'oct', 'nov', 'dec',
    'mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun',
    'eg', 'ie', 'am', 'pm', 'us', 'uk', 'eu', 'ph', 'phd', 'mit', 'usa',
];

const ABBREVIATION_SET = new Set(ABBREVIATIONS);

/**
 * Is the token immediately before a "." an abbreviation or single-letter
 * initialism (so the "." should not end the sentence)?
 * @param {string} token
 * @returns {boolean}
 */
function isAbbreviation(token) {
    if (!token) return false;
    const cleaned = token.toLowerCase().replace(/[^a-z.]/g, '').replace(/\./g, '');
    if (!cleaned) return false;
    // Single letter before the dot => initialism (U.S.A., M.I.T., "J. Smith").
    // But a token carrying digits is a version number like "v1.2.3", not an
    // initialism — it genuinely ends the sentence, so let it split.
    if (/^[a-z]$/.test(cleaned)) return !/[0-9]/.test(token);
    return ABBREVIATION_SET.has(cleaned);
}

/**
 * TTS-396: does the next sentence start here? A capital (any alphabet: É, Ç, Ж),
 * a digit, an opening quote/bracket, or a letter of a script with no capitals
 * at all (Hebrew, Arabic, Thai, Devanagari, CJK). A lower-case Latin letter
 * stays a non-start, so "e.g. daily" is still one sentence.
 * @param {string} ch
 * @returns {boolean}
 */
function startsSentence(ch) {
    if (ch === '' || /[0-9"'“‘«(\[¿¡]/.test(ch)) return true;
    const lower = ch.toLowerCase();
    const upper = ch.toUpperCase();
    if (lower !== upper) return ch === upper; // a cased letter: only a capital starts one
    // No case: a letter of Hebrew onwards (U+0590+), but not the general/CJK/
    // full-width punctuation blocks. Kept as plain ranges: Unicode property
    // escapes (\p{L}) are expanded by Babel into ~15 KB per player bundle.
    const code = ch.codePointAt(0);
    return code >= 0x0590
        && !(code >= 0x2000 && code <= 0x2BFF)
        && !(code >= 0x3000 && code <= 0x303F)
        && !(code >= 0xFE30 && code <= 0xFE4F)
        && !(code >= 0xFF00 && code <= 0xFF0F);
}

/**
 * Split text into sentences for speaking + highlighting.
 * @param {string} text
 * @returns {string[]}
 */
export const splitSentences = function splitSentences(text = '') {
    if (!text || typeof text !== 'string') return [];

    const sentences = [];
    let start = 0;

    // Candidate boundary: terminal punctuation, optional closing quotes/brackets,
    // then whitespace. Requiring trailing whitespace is what protects decimals,
    // emails, domains and versions (their dots have no space after them).
    // TTS-396: also the Arabic "؟" and Hindi "।", and the full-width CJK marks
    // ("。！？"), which end a sentence with no space after them.
    const boundary = /([.!?؟।]+)(["'”’»)\]]*)(\s+)|([。！？]+)(["'”’」』)\]]*)(\s*)/g;
    let match;

    while ((match = boundary.exec(text)) !== null) {
        const fullWidth = match[4] !== undefined;
        const punctuation = fullWidth ? match[4] : match[1];
        const boundaryEnd = boundary.lastIndex;       // just past the whitespace
        const segment = text.slice(start, match.index); // text before the punctuation
        const codePoint = text.codePointAt(boundaryEnd);
        const nextChar = codePoint === undefined ? '' : String.fromCodePoint(codePoint); // first char of the next sentence

        // Only a sentence end if what follows looks like a new sentence.
        if (!fullWidth && !startsSentence(nextChar)) continue;

        // "." inside an abbreviation/initialism is not a sentence end. "?"/"!" are.
        if (punctuation === '.') {
            const lastToken = (segment.match(/(\S+)$/) || [null, ''])[1];
            if (isAbbreviation(lastToken)) continue;
        }

        const piece = text.slice(start, boundaryEnd).trim();
        if (piece) sentences.push(piece);
        start = boundaryEnd;
    }

    const tail = text.slice(start).trim();
    if (tail) sentences.push(tail);
    // console.log(sentences)
    return sentences;
};

export default splitSentences;
