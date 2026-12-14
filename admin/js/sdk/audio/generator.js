/**
 * text-to-speech-tts core (TTS-378): make one MP3 from batches, through a server.
 *
 * The batch loop of Free's player 3 (admin/js/AtlasVoiceMp3Player.js
 * generate(), feature/TTS-347 @ 24e91c00) as a function with no DOM and no
 * WordPress. Everything that differs between players is a setting:
 *
 *   - which batches:   the adapter cuts them (core/audio/batch-cutters.js);
 *   - what is sent:    body(batch, info) builds each request body, exactly as
 *                      the player sends it today;
 *   - how it is sent:  send(body) and wait(ms), usually from hostTransport();
 *   - how an answer is read: classify(answer); Free's rules by default.
 *
 * What the player shows is the adapter's job: it listens to the events.
 *
 *   start    {attempt, count, totalChars}   a pass over the batches begins
 *   progress {index, count, share}          batch `index` is about to be sent
 *   part     {index, url, chars}            a batch was stored and can play
 *   locked   {attempt, data}                another visitor is making this audio
 *   done     {url}                          the file is there
 *   failed   {code}                         it cannot be made now
 *
 * Never throws: it resolves to {url} or {code}.
 */

/** Wait between two looks at another visitor's run (Free: 10 s). */
export const LOCK_WAIT_MS = 10000;

/** Stop waiting for another visitor's run after this many looks (Free: 12). */
export const MAX_LOCK_RETRIES = 12;

/**
 * Free's reading of one answer of `tta/v1/gtts`.
 *
 * @param {Object|null} answer
 * @returns {{kind: 'failed', code: string}|{kind: 'stop'}|{kind: 'locked'}|{kind: 'stored'}|{kind: 'next'}}
 *          failed: give up with code; stop: no more batches in this pass (the
 *          file exists, or another visitor holds the lock: then 'locked');
 *          stored: the batch is saved and playable; next: send the next batch.
 */
export function classifyAnswer(answer) {
    if (!answer?.status) {
        return { kind: 'failed', code: answer?.data?.message || 'service_unreachable' };
    }
    const data = answer.data || {};
    if (data.message === 'locked') {
        return { kind: 'locked' };
    }
    if (data.file_already_exists) {
        return { kind: 'stop' };
    }
    if (data.message === 'batch_stored') {
        return { kind: 'stored' };
    }
    return { kind: 'next' };
}

/**
 * @param {Object}   options
 * @param {string[]} options.batches  The text, already cut.
 * @param {Function} options.body     (batch, {index, count, isLast, totalChars}) => request body.
 * @param {Function} options.send     (body) => Promise of the answer (null when the request failed).
 * @param {Function} options.wait     (ms) => Promise.
 * @param {Function} [options.onEvent] ({type, ...}) => void.
 * @param {Function} [options.classify] Reads an answer; classifyAnswer by default.
 * @param {Function} [options.count]  How totalChars is measured; string length by
 *                                    default, as the WordPress players send it today.
 * @param {number}   [options.lockWaitMs]
 * @param {number}   [options.maxLockRetries]
 * @returns {Promise<{url: string}|{code: string}>}
 */
export async function generate({
    batches,
    body,
    send,
    wait,
    onEvent = () => {},
    classify = classifyAnswer,
    count = (batch) => batch.length,
    lockWaitMs = LOCK_WAIT_MS,
    maxLockRetries = MAX_LOCK_RETRIES,
}) {
    const emit = (type, detail) => {
        try {
            onEvent({ type, ...detail });
        } catch (e) {
            // A listener's mistake must not stop the audio.
        }
    };
    const fail = (code) => {
        emit('failed', { code });
        return { code };
    };

    if (!Array.isArray(batches) || !batches.length) {
        return fail('empty');
    }

    const total = batches.length;
    const totalChars = batches.reduce((n, b) => n + count(b), 0);

    for (let attempt = 0; attempt <= maxLockRetries; attempt++) {
        emit('start', { attempt, count: total, totalChars });
        let last = null;
        let verdict = { kind: 'next' };

        for (let index = 0; index < total; index++) {
            // The batches before this one are made.
            emit('progress', { index, count: total, share: total > 1 ? index / total : undefined });

            try {
                last = await send(body(batches[index], { index, count: total, isLast: index === total - 1, totalChars }));
            } catch (e) {
                last = null;
            }

            verdict = classify(last);
            if (verdict.kind === 'failed') {
                return fail(verdict.code);
            }
            if (verdict.kind === 'stop' || verdict.kind === 'locked') {
                break;
            }
            if (verdict.kind === 'stored') {
                emit('part', { index, url: last.data.url, chars: batches[index].length });
            }
        }

        if (verdict.kind === 'locked') {
            emit('locked', { attempt, data: last.data });
            await wait(lockWaitMs);
            continue;
        }

        const url = last?.data?.url;
        if (url) {
            emit('done', { url });
            return { url };
        }
        return fail('service_unreachable');
    }

    return fail('locked');
}

export default generate;
