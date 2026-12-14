/*
 * text-to-speech-tts core (TTS-378): moved from AtlasVoice Free admin/js/tts/browser-voices.js
 * (text-to-audio feature/TTS-347 @ 24e91c00). The code below is byte-identical
 * to that file; test/core/moved-files.test.mjs checks it.
 */
/**
 * chrome mobile available voices.
 */
export const chromeMobileVoices = [
    { voiceURI: 'German Germany', name: 'German Germany', lang: 'de_DE', localService: true, default: true },
    { voiceURI: 'English United Kingdom', name: 'English United Kingdom', lang: 'en_GB', localService: true, default: false },
    { voiceURI: 'English United States', name: 'English United States', lang: 'en_US', localService: true, default: false },
    { voiceURI: 'Spanish Spain', name: 'Spanish Spain', lang: 'es_ES', localService: true, default: false },
    { voiceURI: 'French France', name: 'French France', lang: 'fr_FR', localService: true, default: false },
    { voiceURI: 'Italian Italy', name: 'Italian Italy', lang: 'it_IT', localService: true, default: false },
    { voiceURI: 'Russian Russia', name: 'Russian Russia', lang: 'ru_RU', localService: true, default: false },
]

/**
 * firefox beta for testers mobile available voices.
 */
export const firFoxMobileBetaVoices = [
    {
        default: false,
        lang: "deu-DEU",
        localService: false,
        name: "German (DEU)",
        voiceURI: "moz-tts:android:deu_DEU"
    },
    {
        default: false,
        lang: "eng-USA",
        localService: false,
        name: "English (USA)",
        voiceURI: "moz-tts:android:eng_USA",
    },
    {
        default: false,
        lang: "rus-RUS",
        localService: false,
        name: "Russian (RUS)",
        voiceURI: "moz-tts:android:rus_RUS",
    },
    {
        default: false,
        lang: "fra-FRA",
        localService: false,
        name: "French (FRA)",
        voiceURI: "moz-tts:android:fra_FRA",
    },

    {
        default: false,
        lang: "ita-ITA",
        localService: false,
        name: "Italian (ITA)",
        voiceURI: "moz-tts:android:ita_ITA",
    },
    {
        default: false,
        lang: "eng-GBR",
        localService: false,
        name: "English (GBR)",
        voiceURI: "moz-tts:android:eng_GBR",
    },
    {
        default: false,
        lang: "spa-ESP",
        localService: false,
        name: "Spanish (ESP)",
        voiceURI: "moz-tts:android:spa_ESP",
    },
]

/**
 * firefox desktop available voices.
 */
export const fireFoxDesktopVoices = [
    {
        default: false,
        lang: "en-US",
        localService: true,
        name: "Microsoft David - English (United States)",
        voiceURI: "urn:moz-tts:sapi:Microsoft David - English (United States)?en-US",
    },
    {
        default: false,
        lang: "en-US",
        localService: true,
        name: "Microsoft Mark - English (United States)",
        voiceURI: "urn:moz-tts:sapi:Microsoft Mark - English (United States)?en-US",
    },
    {
        default: false,
        lang: "en-US",
        localService: true,
        name: "Microsoft Zira - English (United States)",
        voiceURI: "urn:moz-tts:sapi:Microsoft Zira - English (United States)?en-US",
    },
    {
        default: false,
        lang: "en-US",
        localService: true,
        name: "Microsoft David Desktop - English (United States)",
        voiceURI: "urn:moz-tts:sapi:Microsoft David Desktop - English (United States)?en-US",
    },
    {
        default: false,
        lang: "en-US",
        localService: true,
        name: "Microsoft Zira Desktop - English (United States)",
        voiceURI: "urn:moz-tts:sapi:Microsoft Zira Desktop - English (United States)?en-US",
    },
]



export const browsersVoiceStructure = {
    chromeMobile: { default: false, lang: 'en_US', localService: true, name: 'English United States', voiceURI: 'English United States', },
    chromeDesktop: { default: true, lang: "en-US", localService: true, name: "Microsoft David - English (United States)", voiceURI: "Microsoft David - English (United States)" },
    fireFoxMobile: { default: false, lang: "eng-USA", localService: false, name: "English (USA)", voiceURI: "moz-tts:android:eng_USA" },
    fireFoxDesktop: { default: false, lang: "en-US", localService: true, name: "Microsoft David - English (United States)", voiceURI: "urn:moz-tts:sapi:Microsoft David - English (United States)?en-US", },
    edgeDesktop: { default: true, lang: "en-US", localService: true, name: "Microsoft David - English (United States)", voiceURI: "Microsoft David - English (United States)", }
}