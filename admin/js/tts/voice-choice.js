/**
 * TTS-410: which browser voice to use when the site's saved voice is not on
 * this device.
 *
 * The old rule kept the LAST voice of the language in the browser's list.
 * Chrome lists its online "Google" voices after the voices installed on the
 * device, so a French site always got the online "Google français", which needs
 * the network and was the voice in use when reading stopped mid-sentence
 * (les-aramons.org). Now a voice on the device wins, and the site's exact
 * language (fr-FR before fr-CA) wins over a related one.
 * No DOM access here, so the rule is unit-tested (tests/voice-choice.test.mjs).
 */

/**
 * Normalise "fr_FR" / "FR-fr" to "fr-fr" for comparing.
 *
 * @param {string} lang
 * @returns {string}
 */
function normalise(lang) {
    return String(lang || '').replace('_', '-').toLowerCase();
}

/**
 * Pick the voice for a language.
 *
 * Order: the saved voice, if the device has it; then a device voice in the
 * exact language; then any voice in the exact language; then a device voice
 * of the language family; then, as before, the last voice of the family.
 *
 * @param {Object[]} voices        Voices of the language family (name, lang, localService).
 * @param {string}   savedVoice    The voice name saved in the settings.
 * @param {string}   savedLang     The language saved in the settings, e.g. "fr-FR".
 * @returns {Object|null} The chosen voice, or null when the list is empty.
 */
export function chooseVoice(voices, savedVoice, savedLang) {
    const list = Array.isArray(voices) ? voices.filter((voice) => voice && voice.name) : [];
    if (!list.length) {
        return null;
    }

    const saved = list.find((voice) => voice.name === savedVoice);
    if (saved) {
        return saved;
    }

    const lang = normalise(savedLang);
    const exact = list.filter((voice) => normalise(voice.lang) === lang);
    const onDevice = (voice) => voice.localService === true;

    return exact.find(onDevice)
        || exact[0]
        || list.find(onDevice)
        || list[list.length - 1];
}
