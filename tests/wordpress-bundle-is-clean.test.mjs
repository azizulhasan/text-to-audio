/**
 * TTS-378 step 3: the WordPress bundles never carry the JS core's cloud code.
 *
 * The core (admin/js/sdk) holds a cloud transport for apps without a server; it
 * calls our service straight from the browser with a key. A WordPress site must
 * only talk to its own routes (consent, keys stay on the server, wp.org
 * Guideline 7), and the core's WordPress entry (sdk/index.js) never imports it.
 *
 * Checked twice: in the import graph of the sources (fast, exact), and in the
 * built files that ship (the strings the cloud code would bring with it).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { reach, root } from './sdk/import-graph.mjs';

/** webpack.mix.js entries of the player bundles, and what they build. */
const ENTRIES = {
    'admin/js/TextToSpeech.bundle.js': 'admin/js/build/TextToSpeech.min.js',
    'admin/js/text-to-audio-button.js': 'admin/js/build/text-to-audio-button.min.js',
    'admin/js/AtlasVoiceMp3Player.js': 'admin/js/build/atlasvoice-mp3-player.min.js',
    // TTS-378 step 4: the core's audio part, loaded with player 3.
    'admin/js/atlasvoice-sdk-audio.js': 'admin/js/build/atlasvoice-sdk-audio.min.js',
};

const CLOUD_FILES = ['admin/js/sdk/transport/cloud-transport.js'];
const CLOUD_STRINGS = ['/v1/synthesize', 'api.atlasvoice.cloud', '/v1/listens', 'ContentCleaner', 'ListenStats', 'cloudTransport'];

for (const [entry, built] of Object.entries(ENTRIES)) {
    test(`clean bundle: ${entry} never imports the cloud transport`, () => {
        const files = reach(entry);
        assert.ok(files.length > 3, 'the import walk found the files');
        for (const cloud of CLOUD_FILES) assert.ok(!files.includes(cloud), `${entry} reaches ${cloud}`);
    });

    test(`clean bundle: ${built} holds no cloud-only code`, () => {
        const text = readFileSync(join(root, built), 'utf8');
        for (const s of CLOUD_STRINGS) assert.ok(!text.includes(s), `${built} contains "${s}"`);
    });
}

test('clean bundle: TextToSpeech.bundle.js reaches the core (the walk sees into admin/js/sdk)', () => {
    assert.ok(reach('admin/js/TextToSpeech.bundle.js').includes('admin/js/sdk/sdk-text.js'));
});
