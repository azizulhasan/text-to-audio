/**
 * TTS-314: languages AtlasVoice TTS (player 3) can speak, code => name.
 *
 * One canonical list, generated from the AtlasVoice service (GET /v1/voices,
 * engine gtts). Regenerate it when the service adds a language.
 */
export const GTTS_LANGUAGES = {
    "af": "Afrikaans",
    "am": "Amharic",
    "sw": "Swahili",
    "ar": "Arabic",
    "hy": "Armenian",
    "eu": "Basque",
    "ca": "Catalan",
    "gl": "Galician",
    "zh": "Chinese",
    "zh-cn": "Chinese (Mandarin/China)",
    "zh-tw": "Chinese (Mandarin/Taiwan)",
    "zh-yue": "Chinese (Cantonese)",
    "yue-hant-hk": "Chinese Cantonese (Hong Kong)",
    "nl": "Dutch",
    "en": "English",
    "en-au": "English (Australia)",
    "en-in": "English (India)",
    "en-ng": "English (Nigeria)",
    "en-uk": "English (United Kingdom)",
    "en-us": "English (United States)",
    "fr": "French",
    "fr-ca": "French (Canada)",
    "de": "German",
    "el": "Greek",
    "he": "Hebrew",
    "hu": "Hungarian",
    "is": "Icelandic",
    "id": "Indonesian",
    "ms": "Malay",
    "it": "Italian",
    "ja": "Japanese",
    "ko": "Korean",
    "la": "Latin",
    "mk": "Macedonian",
    "pt": "Portuguese",
    "pt-br": "Portuguese (Brazil)",
    "pt-pt": "Portuguese (Portugal)",
    "ro": "Romanian",
    "ru": "Russian",
    "da": "Danish",
    "fi": "Finnish",
    "no": "Norwegian",
    "sv": "Swedish",
    "bg": "Bulgarian",
    "bg-bg": "Bulgarian (Bulgaria)",
    "bs": "Bosnian",
    "hr": "Croatian",
    "cs": "Czech",
    "lv": "Latvian",
    "lt": "Lithuanian",
    "pl": "Polish",
    "sr": "Serbian",
    "sk": "Slovak",
    "uk": "Ukrainian",
    "bn": "Bengali",
    "gu": "Gujarati",
    "hi": "Hindi",
    "kn": "Kannada",
    "ml": "Malayalam",
    "mr": "Marathi",
    "ne": "Nepali",
    "pa": "Punjabi",
    "si": "Sinhala",
    "ta": "Tamil",
    "te": "Telugu",
    "ur": "Urdu",
    "fil-ph": "Filipino (Philippines)",
    "jv": "Javanese",
    "km": "Khmer",
    "my": "Burmese",
    "su": "Sundanese",
    "es": "Spanish",
    "es-ar": "Spanish (Argentina)",
    "es-es": "Spanish (Spain)",
    "es-us": "Spanish (United States)",
    "th": "Thai",
    "tr": "Turkish",
    "vi": "Vietnamese",
    "cy": "Welsh",
    "et": "Estonian",
    "sq": "Albanian",
};

/**
 * The AtlasVoice TTS language closest to the one the browser voice used, so a
 * switched site keeps reading in its language (every player switch needs a
 * language that player supports).
 *
 * @param {string} code e.g. "en-US".
 * @returns {string}
 */
export function pickAtlasVoiceLanguage(code) {
  return findAtlasVoiceLanguage(code) || "en";
}

/**
 * TTS-430: can AtlasVoice TTS speak this language? The wizard says so when not,
 * instead of quietly reading the site in English.
 *
 * @param {string} code e.g. "fa-IR". No code counts as spoken.
 * @returns {boolean}
 */
export function hasAtlasVoiceLanguage(code) {
  return !code || !!findAtlasVoiceLanguage(code);
}

/** Codes WordPress and browsers use for a language the service names otherwise. */
const SERVICE_CODE = { nb: "no", nn: "no", tl: "fil" };

function findAtlasVoiceLanguage(code) {
  const codes = Object.keys(GTTS_LANGUAGES);
  const wanted = String(code || "").toLowerCase().replace("_", "-");
  const first = wanted.split("-")[0];
  const base = SERVICE_CODE[first] || first;

  return (
    codes.find((c) => c.toLowerCase() === wanted) ||
    codes.find((c) => c.toLowerCase() === base) ||
    codes.find((c) => c.toLowerCase().split("-")[0] === base)
  );
}
