/**
 * TTS-398 follow-up. Run with: npm test
 *
 * The Excluded HTML Tags help said "script, style, figure, and figcaption are
 * always excluded automatically". Only script and style are forced
 * (TTA_Speech::have_exclude_tags()); figure is just part of the default list
 * used when the field is empty. A customer believed captions could never be
 * read and asked for a code change, when removing "figure" was the answer.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const files = [
    'src/dashboard/components/dashboard/settings/LegacyExtractionSettings.js',
    'src/dashboard/css-selectors/CSSSelectorsForPosts.js',
];

for (const file of files) {
    const source = readFileSync(new URL('../' + file, import.meta.url), 'utf8');

    test(`${file}: help text does not claim figure is always excluded`, () => {
        assert.ok(!source.includes('figure, and figcaption are always excluded'), 'stale help text is back');
    });

    test(`${file}: help text says only script and style are always skipped`, () => {
        assert.ok(source.includes('script and style are always skipped'));
    });
}
