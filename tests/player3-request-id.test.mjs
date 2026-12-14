/**
 * TTS-378 step 4: what player 3 adds on the JS core, apart from the golden.
 *
 * - Every batch request to tta/v1/gtts carries an X-Request-Id (16 hex
 *   characters, new per request), so one request can be followed in logs.
 * - A request sent again after the nonce is renewed keeps its id.
 * - No Idempotency-Key, on purpose: Free's PHP does not read it on tta/v1/gtts,
 *   and the cloud requests stay identical; the key comes with the step that
 *   changes PHP (Sage, 2026-12-14).
 * - The job and nonce requests are unchanged (no id).
 * - Loading player 3 gives TextToSpeech.SDK its audio part (sdk.use(audio)).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';

// The lean SDK object the TextToSpeech bundle sets, before player 3 loads.
const { createTextSDK } = await import('../admin/js/sdk/sdk-text.js');
const lean = createTextSDK();
globalThis.TextToSpeech = class TextToSpeech {};
globalThis.TextToSpeech.SDK = lean;

const { run } = await import('./player3/harness.mjs');
const { generate } = await import('../admin/js/sdk/audio/generator.js');

const ok = (data) => ({ status: 200, body: { status: true, data } });
const NO_JOB = { status: 404, body: { code: 'rest_no_route' } };
const TEXT = 'This is one sentence of the post. '.repeat(80);

test('request id: every batch request carries a new X-Request-Id', async () => {
    const { requests, requestIds, result } = await run({ content: TEXT, answers: [
        NO_JOB,
        ok({ message: 'batch_stored', url: 'p1' }),
        ok({ message: 'batch_stored', url: 'p2' }),
        ok({ message: 'completed', url: 'final' }),
    ] });
    assert.deepEqual(result, { url: 'final' });
    const batches = requests.filter((r) => r.url.endsWith('/gtts'));
    assert.equal(batches.length, 3);
    assert.equal(requestIds.length, 3, 'one id per batch request, none on the job request');
    for (const id of requestIds) assert.match(id, /^[0-9a-f]{16}$/);
    assert.equal(new Set(requestIds).size, 3, 'each request has its own id');
});

test('request id: the request sent again after a nonce renewal keeps its id', async () => {
    const { requestIds, requests, result } = await run({ content: TEXT.slice(0, 300), answers: [
        NO_JOB,
        { status: 403, body: { code: 'rest_cookie_invalid_nonce' } },
        { status: 200, body: { nonce: 'nonce-2' }, nonce: 'nonce-2' },
        ok({ message: 'completed', url: 'final' }),
    ] });
    assert.deepEqual(result, { url: 'final' });
    assert.deepEqual(requests.map((r) => r.url.replace('https://site.test/wp-json/tta/v1/', '')), ['audio/first-play', 'gtts', 'rest-nonce', 'gtts']);
    assert.equal(requestIds.length, 2);
    assert.equal(requestIds[0], requestIds[1]);
});

test('SDK: player 3 gives TextToSpeech.SDK the audio part, once', () => {
    assert.equal(TextToSpeech.SDK, lean, 'the same object, not a new one');
    assert.ok(lean.has('atlasvoice/audio'));
    assert.equal(typeof lean.audio.generate, 'function');
    assert.equal(lean.audio.generate, generate, "the core's generator");
    assert.deepEqual(lean.transportNames(), ['host']);
});


test('headers: no Idempotency-Key on any request, and only the known headers on the batches', async () => {
    const { headerNames, requests, result } = await run({ content: TEXT, answers: [
        NO_JOB,
        { status: 403, body: { code: 'rest_cookie_invalid_nonce' } },
        { status: 200, body: { nonce: 'nonce-2' }, nonce: 'nonce-2' },
        ok({ message: 'batch_stored', url: 'p1' }),
        ok({ message: 'batch_stored', url: 'p2' }),
        ok({ message: 'completed', url: 'final' }),
    ] });
    assert.deepEqual(result, { url: 'final' });
    for (const names of headerNames) {
        assert.ok(!names.some((n) => /idempotency/i.test(n)), `a request sent ${names.join(', ')}`);
    }
    requests.forEach((r, i) => {
        if (r.url.endsWith('/gtts')) {
            assert.deepEqual([...headerNames[i]].sort(), ['Content-Type', 'X-Request-Id', 'X-WP-Nonce']);
        }
    });
});
