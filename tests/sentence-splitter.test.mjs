/**
 * TTS-396 regression tests for the shared sentence splitter. Run with: npm test
 *
 * The splitter only started a new sentence before a capital letter, so text in
 * a script without capitals (Hebrew, Arabic, Japanese, Hindi...) stayed one
 * "sentence". The MP3 highlighter then searched for the whole text's first
 * words (the translated title, which is outside the article) and highlighted
 * nothing for the whole playback; browser voices got one very long utterance.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { splitSentences } from '../admin/js/tts/sentence-splitter.js';

test('Hebrew text is split into sentences', () => {
    assert.deepEqual(
        splitSentences('בני נוח מגיעים לירושלים. משהו יוצא דופן מתעצב. בני נוח מרחבי העולם מתכוננים.'),
        ['בני נוח מגיעים לירושלים.', 'משהו יוצא דופן מתעצב.', 'בני נוח מרחבי העולם מתכוננים.']
    );
});

test('Arabic text is split, including the Arabic question mark', () => {
    assert.deepEqual(
        splitSentences('مرحبا بكم. هل أنت بخير؟ هذا نص.'),
        ['مرحبا بكم.', 'هل أنت بخير؟', 'هذا نص.']
    );
});

test('Japanese and Chinese full stops split without a space', () => {
    assert.deepEqual(splitSentences('こんにちは。元気です。ありがとう！'), ['こんにちは。', '元気です。', 'ありがとう！']);
    assert.deepEqual(splitSentences('你好。今天天气很好？是的。'), ['你好。', '今天天气很好？', '是的。']);
});

test('Hindi danda ends a sentence', () => {
    assert.deepEqual(splitSentences('यह पहला वाक्य है। यह दूसरा है।'), ['यह पहला वाक्य है।', 'यह दूसरा है।']);
});

test('a sentence starting with an accented capital is split', () => {
    assert.deepEqual(
        splitSentences('La journée commence. École fermée aujourd’hui. Ça va.'),
        ['La journée commence.', 'École fermée aujourd’hui.', 'Ça va.']
    );
});

test('the translated title and body are separate sentences', () => {
    const text = 'בני נוח והקונגרס העולמי הראשון מגיעים לירושלים. משהו יוצא דופן מתעצב.';
    assert.equal(splitSentences(text)[0], 'בני נוח והקונגרס העולמי הראשון מגיעים לירושלים.');
});

// Behaviour that must not change (TTS-252).
test('English abbreviations, initialisms, decimals and versions stay whole', () => {
    assert.deepEqual(splitSentences('Dr. Smith paid $3.50 in the U.S.A. on v1.2.3 today.'), [
        'Dr. Smith paid $3.50 in the U.S.A. on v1.2.3 today.',
    ]);
    assert.deepEqual(splitSentences('Email info@example.com now. Then wait.'), ['Email info@example.com now.', 'Then wait.']);
});

test('a lower-case Latin word after a full stop still does not split', () => {
    assert.deepEqual(splitSentences('Use it e.g. daily. one more thing.'), ['Use it e.g. daily. one more thing.']);
});

test('English sentences split as before', () => {
    assert.deepEqual(splitSentences('Noahides are coming. Something remarkable! "Quoted" start? 42 is a number.'), [
        'Noahides are coming.',
        'Something remarkable!',
        '"Quoted" start?',
        '42 is a number.',
    ]);
});
