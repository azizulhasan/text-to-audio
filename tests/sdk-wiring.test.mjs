/**
 * TTS-378 step 3: Free runs on the JS core (admin/js/sdk) and keeps every old name.
 *
 * - The four moved files are re-exports: the old paths hand out the very same
 *   functions and objects as the core, so player 1's splitter and speech queue,
 *   and TextToSpeech.AudioJob, are the core's.
 * - Player 1's bundle reaches the core's splitter and queue through those paths.
 * - TextToSpeech.SDK is a member of the existing class (no new global): the core's
 *   lean object (registry, version, text, speech), in the built file that ships.
 *   The audio part is step 4 and is not in this bundle yet (size budget).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { reach, root } from './sdk/import-graph.mjs';

const read = (rel) => readFileSync(root + rel, 'utf8');

/** Old path -> its file in the core copy. */
const MOVED = {
    'admin/js/tts/sentence-splitter.js': 'admin/js/sdk/text/sentence-splitter.js',
    'admin/js/tts/speech-queue.js': 'admin/js/sdk/text/speech-queue.js',
    'admin/js/tts/browser-voices.js': 'admin/js/sdk/speech/browser-voices.js',
    'admin/js/tts/AtlasVoiceAudioJob.js': 'admin/js/sdk/audio/audio-job.js',
};

for (const [oldPath, corePath] of Object.entries(MOVED)) {
    test(`re-export: ${oldPath} hands out exactly the core's exports`, async () => {
        const old = await import(new URL(oldPath, 'file:///' + root.replace(/\\/g, '/')));
        const core = await import(new URL(corePath, 'file:///' + root.replace(/\\/g, '/')));
        assert.deepEqual(Object.keys(old).sort(), Object.keys(core).sort());
        for (const name of Object.keys(core)) assert.equal(old[name], core[name], `${oldPath} export "${name}"`);
    });

    test(`re-export: ${oldPath} holds no code of its own`, () => {
        const code = read(oldPath).split(/\r?\n/).filter((l) => l.trim() && !l.trim().startsWith('//'));
        assert.ok(code.length >= 1 && code.length <= 2, `${oldPath} has ${code.length} code lines`);
        for (const line of code) assert.match(line, /^export (\*|\{ default \}) from '\.\.\/sdk\/[a-z/-]+\.js';$/);
    });
}

test('player 1: its bundle reads sentences and speaks them with the core', () => {
    const files = reach('admin/js/text-to-audio-button.js');
    assert.ok(files.includes('admin/js/sdk/text/sentence-splitter.js'), 'splitter');
    assert.ok(files.includes('admin/js/sdk/text/speech-queue.js'), 'speech queue');
});

test('TextToSpeech.SDK: set on the existing class from the core WordPress entry, no new global', () => {
    const entry = read('admin/js/TextToSpeech.bundle.js');
    assert.match(entry, /import \{ createTextSDK \} from '\.\/sdk\/sdk-text\.js';/);
    // Tester finding F1: one SDK per page; a copy made earlier by another bundle is reused.
    // Tester finding F2: set with defineProperty, not enumerable (key lists unchanged).
    assert.match(entry, /^Object\.defineProperty\(TextToSpeech, 'SDK', \{\s+value: \(pageTts && \(pageTts\.SDK \|\| pageTts\.constructor\.SDK\)\) \|\| createTextSDK\(\),/m);
    assert.doesNotMatch(entry, /window\.[A-Za-z_$]+\s*=/);
});

test('TextToSpeech.SDK: the lean core object takes a module once, and has no audio part yet', async () => {
    const { createTextSDK } = await import(new URL('admin/js/sdk/sdk-text.js', 'file:///' + root.replace(/\\/g, '/')));
    const SDK = createTextSDK();
    assert.equal(typeof SDK.use, 'function');
    assert.equal(typeof SDK.version, 'string');
    assert.equal(typeof SDK.text.splitSentences, 'function');
    assert.equal(typeof SDK.speech.speakInSequence, 'function');
    assert.equal(SDK.audio, undefined, 'audio is step 4');
    let ran = 0;
    assert.equal(SDK.use({ name: 'test/step3-wiring', setup: () => { ran++; } }), true);
    assert.equal(SDK.use({ name: 'test/step3-wiring', setup: () => { ran++; } }), false, 'a module installs once');
    assert.equal(ran, 1);
});

test('TextToSpeech.SDK: the built TextToSpeech.min.js sets it', () => {
    // Since F2 it is set with defineProperty (not enumerable), reusing a page's SDK.
    assert.match(read('admin/js/build/TextToSpeech.min.js'), /defineProperty\([\w$]+,"SDK",\{value:[\w$]+&&\([\w$]+\.SDK\|\|/);
});

// TTS-378 step 4 changed this guard on purpose. Step 3 said only that the
// TextToSpeech bundle does not carry the audio core. Step 4 puts that core in
// exactly one file, atlasvoice-sdk-audio.js, loaded only with player 3: no
// player bundle may import it, player 3's included (it reads it from
// TextToSpeech.SDK), so no visitor downloads the cutters twice.
const AUDIO_CORE = ['admin/js/sdk/audio/generator.js', 'admin/js/sdk/audio/batch-cutters.js', 'admin/js/sdk/transport/host-transport.js', 'admin/js/sdk/sdk-audio.js'];

for (const entry of ['admin/js/TextToSpeech.bundle.js', 'admin/js/text-to-audio-button.js', 'admin/js/AtlasVoiceMp3Player.js']) {
    test(`audio core: ${entry} does not carry it (generator, cutters, transports)`, () => {
        const files = reach(entry);
        for (const f of AUDIO_CORE) {
            assert.ok(!files.includes(f), `${entry} reaches ${f}`);
        }
    });
}

test('audio core: atlasvoice-sdk-audio.js carries all of it and registers it with TextToSpeech.SDK.use(audio)', () => {
    const files = reach('admin/js/atlasvoice-sdk-audio.js');
    for (const f of AUDIO_CORE) {
        assert.ok(files.includes(f), `atlasvoice-sdk-audio.js does not reach ${f}`);
    }
    assert.match(readFileSync(root + 'admin/js/atlasvoice-sdk-audio.js', 'utf8'), /sdk\.use\(audio\)/);
});

test('package: the zip build leaves the core sources (admin/js/sdk) out', () => {
    // The bundles carry what they need; the sources include the cloud transport,
    // which must never ship in the WordPress plugin (tester mutation survivor).
    assert.match(read('gulpfile.js'), /^\s*'!admin\/js\/sdk\/\*\*',$/m);
});
