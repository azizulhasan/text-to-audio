/**
 * TTS-378 step 3: admin/js/sdk is a checked copy of the JS core (text-to-speech-tts
 * src/core), made by its `bin/copy-to-plugin.js`. Nobody edits it here: a change
 * goes to the SDK and is copied again. This test catches a hand edit.
 *
 * 1. Always: every file equals the SHA-256 in the copy's manifest.json (line ends
 *    as LF, the way the copy tool hashes), and no file is missing or extra.
 * 2. When the SDK repo is on this machine (ATLASVOICE_SDK_JS, or the usual local
 *    path): `node bin/copy-to-plugin.js <this plugin> --check` exits 0, so the
 *    copy is exactly the SDK version it claims to be. Skipped elsewhere (CI).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { existsSync, readFileSync, readdirSync } from 'node:fs';
import { join, relative } from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const sdkDir = join(root, 'admin/js/sdk');

const lf = (buf) => buf.toString('utf8').replace(/\r\n/g, '\n');
const sha256 = (text) => createHash('sha256').update(text).digest('hex');
const list = (dir) => readdirSync(dir, { withFileTypes: true })
    .flatMap((e) => (e.isDirectory() ? list(join(dir, e.name)) : [join(dir, e.name)]));

const manifest = JSON.parse(readFileSync(join(sdkDir, 'manifest.json'), 'utf8'));

test('sdk copy: the manifest names the JS core package', () => {
    assert.equal(manifest.package, 'text-to-speech-tts');
    assert.match(manifest.version, /^\d+\.\d+\.\d+/);
});

test('sdk copy: every file equals its manifest hash, none missing, none extra', () => {
    const onDisk = list(sdkDir).map((p) => relative(sdkDir, p).replace(/\\/g, '/')).filter((rel) => rel !== 'manifest.json').sort();
    assert.deepEqual(onDisk, Object.keys(manifest.files).sort());
    for (const [rel, hash] of Object.entries(manifest.files)) {
        assert.equal(sha256(lf(readFileSync(join(sdkDir, rel)))), hash, `admin/js/sdk/${rel} was edited by hand`);
    }
});

const SDK_REPO = process.env.ATLASVOICE_SDK_JS || 'D:/xampp/htdocs/azizulhasan/npm/text-to-speech-tts';
const copyTool = join(SDK_REPO, 'bin/copy-to-plugin.js');

test('sdk copy: copy-to-plugin.js --check says the plugin has exactly this version', { skip: !existsSync(copyTool) && 'SDK repo not on this machine (set ATLASVOICE_SDK_JS)' }, () => {
    const run = spawnSync(process.execPath, [copyTool, root, '--check'], { encoding: 'utf8' });
    assert.equal(run.status, 0, run.stdout + run.stderr);
    assert.match(run.stdout, new RegExp(`exactly text-to-speech-tts ${manifest.version.replace(/\./g, '\\.')}`));
});
