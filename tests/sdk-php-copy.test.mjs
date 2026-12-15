/**
 * TTS-378 step 1: Free carries the SDK pieces the speech providers plug into.
 *
 * libs/AtlasVoice/Sdk is copied from the AtlasVoice PHP SDK by its own tool
 * (bin/copy-to-plugin.js). Pro's provider package and Free's MP3 pipeline need
 * the provider socket (Speech_Provider and the types around it); an older
 * copy without them would make Pro fall back to its old code everywhere.
 * With ATLASVOICE_SDK_PHP=<SDK checkout>, the copy must equal that
 * checkout's src/ (the tool's --check).
 *
 * Run: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const sdk = path.join(root, 'libs', 'AtlasVoice', 'Sdk');

const SOCKET = [
    'Contracts/Speech_Provider.php',
    'Speech_Request.php',
    'Speech_Result.php',
    'Provider_Capabilities.php',
    'Provider_Registry.php',
    'Audio_Format.php',
    'Text.php',
    'Voice.php',
];

test('the provider socket is in Free', () => {
    for (const rel of SOCKET) {
        assert.ok(fs.existsSync(path.join(sdk, rel)), `${rel} is there`);
    }
});

test('the error codes the providers answer with are known', () => {
    const codes = fs.readFileSync(path.join(sdk, 'Error_Codes.php'), 'utf8');
    for (const name of ['PROVIDER_AUTH_FAILED', 'PROVIDER_QUOTA', 'PROVIDER_REJECTED', 'PROVIDER_TEXT_TOO_LONG', 'PROVIDER_UNAVAILABLE']) {
        assert.match(codes, new RegExp(`const ${name}\\b`), name);
    }
});

test('no cURL transport is copied (plugins use the WordPress HTTP API)', () => {
    assert.equal(fs.existsSync(path.join(sdk, 'Adapters')), false);
});

test('the copy is the same as the SDK checkout', { skip: !process.env.ATLASVOICE_SDK_PHP && 'set ATLASVOICE_SDK_PHP to compare' }, () => {
    execFileSync(process.execPath, [path.join(process.env.ATLASVOICE_SDK_PHP, 'bin', 'copy-to-plugin.js'), root, '--check'], { stdio: 'pipe' });
});
