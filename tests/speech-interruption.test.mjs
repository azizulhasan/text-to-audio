/**
 * TTS-410 regression tests: reading cut by another tab.
 * Run with: npm test
 *
 * Chrome has one speech engine for all tabs. When another tab speaks, our
 * sentence ends with the error "interrupted" (Safari/Firefox: "canceled").
 * Before the fix the speak promise failed on that error, so even when Chrome
 * went on with our next sentence the reading never finished, and nothing
 * told the player, so the button stayed on "Pause".
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { isCutByOthers, isCutError } from '../admin/js/tts/interruption.js';

// A fake engine: utterances are kept so the test decides what happens to each.
class FakeUtterance { constructor() { this.text = ''; } }
const engine = {
    queue: [],
    speaking: false, paused: false, pending: false,
    speak(u) { this.queue.push(u); },
    cancel() { this.queue = []; },
    pause() {}, resume() {},
    getVoices() { return []; },
};
globalThis.SpeechSynthesisUtterance = FakeUtterance;
globalThis.speechSynthesis = engine;
globalThis.window = globalThis.window || { speechSynthesis: engine };

const { default: Speech } = await import('../admin/js/tts/speak-tts/lib/speak-tts.js');

/** Start a reading of three sentences through the real speak-tts code. */
function startReading(listeners = {}) {
    engine.queue = [];
    const speech = new Speech();
    speech.setSplitSentences && speech.setSplitSentences(true);
    let settled = 'pending';
    const promise = speech.speak({
        text: 'Premier. Deuxième. Troisième.',
        queue: false,
        listeners: { onstart() {}, onend() {}, onerror() {}, ...listeners },
    }).then(() => { settled = 'finished'; }, () => { settled = 'failed'; });
    return { utterances: [...engine.queue], promise, state: () => settled };
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 5));

test('a sentence cut by another tab does not fail the reading: Chrome goes on and it finishes', async () => {
    const { utterances, state } = startReading();
    assert.ok(utterances.length >= 2, 'the text is read as several sentences');
    utterances[0].onerror({ error: 'interrupted' });
    for (const u of utterances.slice(1)) u.onend({});
    await tick();
    assert.equal(state(), 'finished');
});

test('Safari/Firefox "canceled" is treated the same way', async () => {
    const { utterances, state } = startReading();
    utterances[0].onerror({ error: 'canceled' });
    for (const u of utterances.slice(1)) u.onend({});
    await tick();
    assert.equal(state(), 'finished');
});

test('a real failure (e.g. synthesis-failed) still fails the reading', async () => {
    const { utterances, state } = startReading();
    utterances[0].onerror({ error: 'synthesis-failed' });
    await tick();
    assert.equal(state(), 'failed');
});

test('the player is told about the cut (its onerror listener runs)', async () => {
    const seen = [];
    const { utterances } = startReading({ onerror: (e) => seen.push(e.error) });
    utterances[0].onerror({ error: 'interrupted' });
    assert.deepEqual(seen, ['interrupted']);
});

test('isCutByOthers: a cut while reading this speak call means "someone else stopped us"', () => {
    assert.equal(isCutByOthers({ error: 'interrupted' }, 3, 3, 'pause'), true);
    assert.equal(isCutByOthers({ error: 'canceled' }, 3, 3, 'pause'), true);
});

test('isCutByOthers: our own Pause (button already "resume") is not a cut by others', () => {
    assert.equal(isCutByOthers({ error: 'interrupted' }, 3, 3, 'resume'), false);
});

test('isCutByOthers: a new play cancelling the previous reading is not a cut by others', () => {
    assert.equal(isCutByOthers({ error: 'interrupted' }, 2, 3, 'pause'), false);
});

test('isCutByOthers / isCutError: other errors are not a cut', () => {
    assert.equal(isCutByOthers({ error: 'synthesis-failed' }, 3, 3, 'pause'), false);
    assert.equal(isCutByOthers(undefined, 3, 3, 'pause'), false);
    assert.equal(isCutError({ error: 'network' }), false);
    assert.equal(isCutError({ error: 'interrupted' }), true);
});
