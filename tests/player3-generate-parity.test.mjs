/**
 * TTS-378 step 4: player 3 sends and shows exactly what it did before it moved
 * onto the JS core's generator.
 *
 * The golden (fixtures/parity/free/player3-generate.json) was recorded from
 * player 3 on feature/TTS-378-step3 (its own batch loop), before the change.
 * For each situation it holds every request the player made (route, method,
 * Content-Type and nonce headers, body byte for byte), every call to its status
 * line and progressive player, and the result. The step 4 player must match it
 * exactly. The new X-Request-Id header is checked in player3-request-id.test.mjs.
 *
 * Record again only on purpose: PARITY_UPDATE=1 npm test.
 */
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';
import { run, AtlasVoiceMp3Player, playerModule } from './player3/harness.mjs';
import { PARITY_TEXTS } from './parity/texts.mjs';
import { matchGolden } from './parity/golden.mjs';

const golden = fileURLToPath(new URL('./fixtures/parity/free/player3-generate.json', import.meta.url));

const ok = (data) => ({ status: 200, body: { status: true, data } });
const NO_JOB = { status: 404, body: { code: 'rest_no_route' } };
const JOB_FALLBACK = { status: 200, body: { state: 'fallback', code: 'busy' } };
const stored = (n) => ok({ message: 'batch_stored', url: `https://site.test/part-${n}.mp3` });
const done = ok({ message: 'completed', url: 'https://site.test/post-7.mp3' });
const locked = ok({ message: 'locked', part: 2, parts: 5 });

/** Answers for one full pass: every batch stored, the last one completes the file. */
function fullPass(text) {
    const n = splitIntoBatches(text).length;
    return Array.from({ length: n }, (_, i) => (i === n - 1 ? done : stored(i + 1)));
}

const { splitIntoBatches } = playerModule;
const SHORT = PARITY_TEXTS.latin.slice(0, 900);

const SCENES = {
    // The job route is missing (older site): batch by batch, for every fixed text.
    ...Object.fromEntries(Object.entries(PARITY_TEXTS).map(([name, text]) => [
        `all-stored/${name}`, { content: text, answers: [NO_JOB, ...fullPass(text)] },
    ])),
    'job-ready': { content: SHORT, answers: [{ status: 200, body: { state: 'ready', url: 'https://site.test/job.mp3' } }] },
    'job-failed': { content: SHORT, answers: [{ status: 200, body: { state: 'failed', code: 'quota' } }] },
    'job-fallback-then-batches': { content: SHORT, answers: [JOB_FALLBACK, ...fullPass(SHORT)] },
    'file-already-exists': { content: SHORT, answers: [NO_JOB, ok({ file_already_exists: true, url: 'https://site.test/old.mp3' })] },
    'locked-then-made': { content: SHORT, answers: [NO_JOB, locked, ...fullPass(SHORT)] },
    'locked-locked-then-made': { content: SHORT, answers: [NO_JOB, stored(1), locked, locked, ...fullPass(SHORT)] },
    'locked-to-the-end': { content: SHORT, answers: [NO_JOB, ...Array.from({ length: 13 }, () => locked)] },
    'refused-on-batch-2': { content: SHORT, answers: [NO_JOB, stored(1), { status: 200, body: { status: false, data: { message: 'allowance_used_up' } } }] },
    'server-error': { content: SHORT, answers: [NO_JOB, { status: 500, body: null }] },
    'nonce-expired-then-renewed': { content: SHORT, answers: [
        NO_JOB,
        { status: 403, body: { code: 'rest_cookie_invalid_nonce' } },
        { status: 200, body: { nonce: 'nonce-2' }, nonce: 'nonce-2' },
        ...fullPass(SHORT),
    ] },
    'no-url-at-the-end': { content: SHORT, answers: [NO_JOB, ...fullPass(SHORT).slice(0, -1), ok({ message: 'completed' })] },
    'empty-text': { content: '   ', answers: [] },
};

test('player 3: requests, screen and result equal the recording for every situation', async () => {
    const out = {};
    for (const [name, scene] of Object.entries(SCENES)) {
        const { result, requests, screen, unused } = await run(scene);
        out[name] = { result, requests, screen, unused };
    }
    matchGolden(golden, out);
});

test('player 3: the class is still exported on window for code that extends it', () => {
    if (globalThis.window.AtlasVoiceMp3Player !== AtlasVoiceMp3Player) throw new Error('window.AtlasVoiceMp3Player changed');
});
