/**
 * TTS-378 step 0: the JavaScript surface that Pro reads from Free.
 *
 * Live Pro 3.5.2 and Pro 3.6.0 (feature/TTS-347) read these globals and these
 * static members of the TextToSpeech class (sometimes through
 * window.TextToSpeech.constructor, because window.TextToSpeech is at times an
 * instance). If Free stops setting one, an older Pro on a newer Free breaks
 * on visitors' pages. The lists were taken from a grep of Pro's Assets/js on
 * release/3.5.2 and feature/TTS-347 (2026-12-14); Pro's own test
 * tests/compat-surface-reads.test.mjs fails when Pro starts reading a name
 * that is not on these lists.
 *
 * Checked twice: in the source, and in the committed built bundle that ships.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));

/** window.<name> that Pro reads and Free sets, with the file that sets it. */
export const GLOBALS_PRO_READS = {
    TextToSpeech: 'admin/js/TextToSpeech.js',
    TTS: 'admin/js/tts/payload-hydrator.js',
    BrowserSupport: 'admin/js/tts/BrowserSupport.js',
    AtlasVoiceHighlighter: 'admin/js/tts/highlighter.js',
    AtlasVoiceAliasEngine: 'admin/js/tts-alias-engine.js',
    AtlasVoiceAnalytics: 'admin/js/AtlasVoiceAnalytics.js',
    AtlasVoicePlayerInsights: 'admin/js/AtlasVoicePlayerInsights.js',
};

/** Static members of the TextToSpeech class that Pro reads, and where Free sets them. */
export const STATICS_PRO_READS = {
    ProgressivePlayer: 'admin/js/TextToSpeech.bundle.js', // Pro 3.5.2 and 3.6.0
    RestNonce: 'admin/js/TextToSpeech.js', // Pro 3.5.2 and 3.6.0
    BrowserVoiceFallback: 'admin/js/TextToSpeech.js', // Pro 3.5.2 and 3.6.0
    EditorNote: 'admin/js/TextToSpeech.bundle.js', // Pro 3.6.0
    AudioJob: 'admin/js/TextToSpeech.bundle.js', // Pro 3.6.0
};

/** Static methods of the class that Pro calls (TTSProHelper.js replaceAliases). */
const STATIC_METHODS_PRO_CALLS = ['replaceAliases'];

/** Built files: where each source above ends up on a visitor's page. */
const BUILT = {
    'admin/js/TextToSpeech.js': 'admin/js/build/TextToSpeech.min.js',
    'admin/js/TextToSpeech.bundle.js': 'admin/js/build/TextToSpeech.min.js',
    'admin/js/tts/payload-hydrator.js': 'admin/js/build/TextToSpeech.min.js',
    'admin/js/tts/BrowserSupport.js': 'admin/js/build/TextToSpeech.min.js',
    'admin/js/tts/highlighter.js': 'admin/js/build/TextToSpeech.min.js',
    'admin/js/tts-alias-engine.js': 'admin/js/build/tts-alias-engine.min.js',
    'admin/js/AtlasVoiceAnalytics.js': 'admin/js/build/AtlasVoiceAnalytics.min.js',
    'admin/js/AtlasVoicePlayerInsights.js': 'admin/js/build/AtlasVoicePlayerInsights.min.js',
};

const read = (rel) => readFileSync(join(root, rel), 'utf8');

for (const [name, file] of Object.entries(GLOBALS_PRO_READS)) {
    test(`Free sets window.${name} (read by Pro) in ${file} and its built bundle`, () => {
        assert.match(read(file), new RegExp(`window\\.${name}\\s*=(?!=)`), `source no longer sets window.${name}`);
        assert.match(read(BUILT[file]), new RegExp(`\\.${name}\\s*=(?!=)`), `built ${BUILT[file]} no longer sets ${name}`);
    });
}

for (const [member, file] of Object.entries(STATICS_PRO_READS)) {
    test(`Free sets TextToSpeech.${member} (read by Pro) in ${file} and its built bundle`, () => {
        assert.match(read(file), new RegExp(`TextToSpeech\\.${member}\\s*=(?!=)`), `source no longer sets TextToSpeech.${member}`);
        assert.match(read(BUILT[file]), new RegExp(`\\.${member}\\s*=(?!=)`), `built bundle no longer sets ${member}`);
    });
}

test('TextToSpeech keeps the static methods Pro calls', () => {
    for (const method of STATIC_METHODS_PRO_CALLS) {
        assert.match(read('admin/js/TextToSpeech.js'), new RegExp(`static\\s+${method}\\s*\\(`), method);
    }
});

test('TextToSpeech.bundle.js is still the entry of the built TextToSpeech bundle', () => {
    const mix = read('webpack.mix.js');
    assert.match(mix, /TextToSpeech\.bundle\.js/);
});

test('every global Pro reads is listed with a file that exists', () => {
    for (const file of [...Object.values(GLOBALS_PRO_READS), ...Object.values(STATICS_PRO_READS)]) {
        assert.ok(statSync(join(root, file)).isFile(), file);
    }
    assert.ok(readdirSync(join(root, 'admin/js/build')).length > 0);
});
