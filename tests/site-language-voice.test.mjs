/**
 * TTS-430 regression tests: a new site reads in its own language.
 * Run with: npm test
 *
 * Activation saves the site's language with an empty voice name when it knows
 * no voice for the locale. The player and the setup wizard must then pick a
 * voice of that language, and never quietly fall back to English.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const source = (path) => readFileSync(join(root, path), 'utf8');
const load = async (path) => {
    const full = join(root, path);
    assert.ok(existsSync(full), `${path} exists`);
    return import(pathToFileURL(full).href);
};

globalThis.window = globalThis.window || globalThis;
const { default: BrowserSupport } = await import('../admin/js/tts/BrowserSupport.js');
const { validateLocale } = await import('../admin/js/tts/speak-tts/lib/utils.js');

// A device with several languages; English first, as on most of them.
const DEVICE = [
    { name: 'Microsoft David', lang: 'en-US', localService: true },
    { name: 'Google UK English Female', lang: 'en-GB', localService: false },
    { name: 'Google Deutsch', lang: 'de-DE', localService: false },
    { name: 'Microsoft Sabina', lang: 'es-MX', localService: true },
    { name: 'Google español', lang: 'es-ES', localService: false },
    { name: 'Google français', lang: 'fr-FR', localService: false },
    { name: 'Microsoft Maria', lang: 'pt-BR', localService: true },
    { name: 'Dilara', lang: 'fa-IR', localService: true },
];

// Saved language, with no voice name => the voice that must speak.
const CASES = [
    ['de-AT', 'Google Deutsch'],
    ['es-MX', 'Microsoft Sabina'],
    ['fr-CA', 'Google français'],
    ['pt-PT', 'Microsoft Maria'],
    ['fa-IR', 'Dilara'],
];

for (const [lang, voice] of CASES) {
    test(`player: ${lang} with no saved voice name speaks with ${voice}`, () => {
        const support = new BrowserSupport({}, DEVICE, lang, '');
        assert.equal(support.getVoice(), voice);
        assert.equal(support.getLanguage().split('-')[0], lang.split('-')[0]);
    });

    test(`wizard: ${lang} with no saved voice name preselects ${voice}`, async () => {
        const { pickSiteVoice } = await load('src/dashboard/welcome/siteVoice.js');
        assert.equal(pickSiteVoice(DEVICE, lang).name, voice);
    });
}

test('player: a language the device has no voice for keeps its language, never an English voice', () => {
    const support = new BrowserSupport({}, DEVICE, 'ckb', '');
    assert.equal(support.getLanguage(), 'ckb');
    assert.notEqual(support.getVoice(), 'Google UK English Female');
});

test('the speech engine accepts every kind of language code activation saves', () => {
    for (const code of ['de-AT', 'es-MX', 'fr-CA', 'pt-PT', 'de-DE', 'ckb', 'ca', 'es-419', 'fil-PH']) {
        assert.equal(validateLocale(code), true, code);
    }
});

test('wizard: no voice for the language means none, not an English one', async () => {
    const { pickSiteVoice, voicesForLanguage } = await load('src/dashboard/welcome/siteVoice.js');
    assert.equal(pickSiteVoice(DEVICE, 'ckb'), null);
    assert.deepEqual(voicesForLanguage(DEVICE, 'ckb'), []);
    assert.equal(voicesForLanguage(DEVICE, '').length, DEVICE.length, 'All Languages lists every voice');
    assert.deepEqual(voicesForLanguage(DEVICE, 'es-ES').map((v) => v.name), ['Google español'], 'an exact match lists only itself');
});

test('AtlasVoice TTS starts in the site language, and says when it cannot', async () => {
    const { pickAtlasVoiceLanguage, hasAtlasVoiceLanguage } = await load('src/dashboard/components/dashboard/listening/gttsLanguages.js');
    const expected = {
        'de-AT': 'de', 'de-DE': 'de', 'es-MX': 'es', 'fr-CA': 'fr-ca', 'pt-PT': 'pt-pt',
        'nb-NO': 'no', 'nn-NO': 'no', 'fil-PH': 'fil-ph', tl: 'fil-ph',
        // Unchanged for sites that already use the switch.
        'en-US': 'en-us', 'en-GB': 'en', 'fr-FR': 'fr', 'zh-CN': 'zh-cn', '': 'en',
    };
    for (const [code, want] of Object.entries(expected)) {
        assert.equal(pickAtlasVoiceLanguage(code), want, code);
        assert.equal(hasAtlasVoiceLanguage(code), true, code);
    }
    assert.equal(hasAtlasVoiceLanguage('fa-IR'), false);
    assert.equal(hasAtlasVoiceLanguage('ckb'), false);
});

test('step 2 keeps the site language and never overwrites a saved voice', () => {
    const step = source('src/dashboard/welcome/steps/StepVoice.js');
    assert.match(step, /if \(!current\.voice\) \{\s*const voice = pickSiteVoice\(/, 'only a missing voice name is filled in');
    assert.match(step, /lang: current\.lang \|\| siteLang/, 'the site language stays');
    assert.doesNotMatch(step, /v\.lang === 'en-US'/, 'no silent English fallback');
    assert.match(step, /!hasAtlasVoiceLanguage\(/, 'it says when AtlasVoice TTS has no voice');
    assert.match(step, /\{noBrowserVoice && \(/, 'it says when the browser has no voice');
});

test('Listening offers the saved language even when this browser has no voice for it', () => {
    const page = source('src/dashboard/components/dashboard/listening/tts-providers/DefaultPlayerSettings.js');
    assert.match(page, /!languages\.includes\(savedLang\)\) \{\s*languages\.unshift\(savedLang\)/);
});

test('Listening page: with no saved voice, "Default Listening Voice" is the choice that is saved', () => {
    const page = source('src/dashboard/components/dashboard/listening/tts-providers/DefaultPlayerSettings.js');
    assert.match(page, /<option value="" disabled=\{!!listeningSettings\.tta__listening_voice\}>\s*\{__\("Default Listening Voice"/);
});
