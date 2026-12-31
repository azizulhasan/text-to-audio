/**
 * TTS-430: which browser voice the setup wizard starts with, and whether the
 * site's language can be spoken at all.
 *
 * It follows the player's own rule (voice-choice.js), so the wizard shows the
 * voice visitors on the same device hear. No DOM access: unit-tested in
 * tests/site-language-voice.test.mjs.
 */
import { chooseVoice } from '../../../admin/js/tts/voice-choice.js';

/** Codes devices use for the same language. */
const SAME_LANGUAGE = { nb: 'no', nn: 'no', tl: 'fil', iw: 'he', in: 'id' };

const normalise = (code) => String(code || '').replace(/_/g, '-').toLowerCase();

const family = (code) => {
    const base = normalise(code).split('-')[0];
    return SAME_LANGUAGE[base] || base;
};

/**
 * Voices for a language: the exact language when there are any, else related
 * ones (fr-FR for a fr-CA site).
 *
 * @param {Object[]} voices Voices of this browser (name, lang, localService).
 * @param {string}   lang   Language code; empty means every voice.
 * @returns {Object[]}
 */
export function voicesForLanguage(voices, lang) {
    const list = Array.isArray(voices) ? voices : [];
    if (!lang) {
        return list;
    }
    const exact = list.filter((voice) => normalise(voice.lang) === normalise(lang));
    return exact.length ? exact : list.filter((voice) => family(voice.lang) === family(lang));
}

/**
 * The voice to preselect for a site whose settings hold no voice name yet.
 *
 * @param {Object[]} voices Voices of this browser.
 * @param {string}   lang   The site's language, e.g. "de-AT".
 * @returns {Object|null} Null when this browser has no voice for the language.
 */
export function pickSiteVoice(voices, lang) {
    return chooseVoice(voicesForLanguage(voices, lang), '', lang);
}
