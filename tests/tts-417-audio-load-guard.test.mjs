/**
 * TTS-417: Play sometimes did nothing right after a post's MP3 was made: the
 * browser's first request for it was cancelled and the <audio> stayed at
 * NO_SOURCE (readyState 0) until a reload. Free's player 3 now loads it again.
 * Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { join } from 'node:path';
import { cases } from './tts-417/guard-cases.mjs';

const root = fileURLToPath(new URL('..', import.meta.url));
const helper = await import(pathToFileURL(join(root, 'admin/js/tts/AudioLoadGuard.js')).href).catch(() => ({}));

cases(test, {
    guardAudioLoad: (o) => { assert.equal(typeof helper.guardAudioLoad, 'function', 'AudioLoadGuard.js exports guardAudioLoad'); return helper.guardAudioLoad(o); },
    isAudioStuck: (m) => { assert.equal(typeof helper.isAudioStuck, 'function'); return helper.isAudioStuck(m); },
});

test('TTS-417: Free player 3 guards its audio through Plyr', () => {
    const js = readFileSync(join(root, 'admin/js/AtlasVoiceMp3Player.js'), 'utf8');
    assert.match(js, /import \{ guardAudioLoad \} from '\.\/tts\/AudioLoadGuard'/);
    assert.match(js, /guardAudioLoad\(\{[\s\S]*?getMedia: \(\) => this\.plyr\?\.media \|\| this\.audio/);
    assert.match(js, /on: \(type, fn\) => this\.plyr\.on\(type, fn\)/);
});
