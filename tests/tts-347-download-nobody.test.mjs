/**
 * TTS-347: the new screens save "Nobody may download" as ['none']. The Classic
 * Customize picker lists that choice, and the usage report does not count it
 * as download allowed.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('..', import.meta.url));
const read = (p) => readFileSync(root + p, 'utf8');

test('TTS-347: the Classic download picker lists Nobody (none)', () => {
    const src = read('src/dashboard/components/dashboard/customize/button/TTSCustomizationButton.js');
    const picker = src.slice(src.indexOf('id={"who_can_download_mp3_file"}'));
    assert.match(picker.slice(0, 900), /none:\s*__\("Nobody", "text-to-audio"\)/);
});

test('TTS-347: the usage report does not count Nobody as download allowed', () => {
    const php = read('includes/TTA_Lib_AtlasAiDev.php');
    assert.match(php, /\$data\['av_download_enabled'\] = ! empty\( array_diff\( \$download_roles, array\( 'none' \) \) \);/);
});
