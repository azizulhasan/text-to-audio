/**
 * text-to-speech-tts core (TTS-378): when a call to the service may be repeated.
 *
 * The rule is a contract shared by every SDK: contracts/retry-rule.json. The
 * values below are today's rule of the JS SDK (2.1, text-to-speech-tts.js
 * _fetchFromApi), written down unchanged; test/core/cloud-transport.test.mjs
 * checks them against the contract's vectors.
 *
 * A retry repeats the same request id and the same Idempotency-Key (the cloud
 * transport sends both), so the service can tell a retry from a new request.
 * The service de-duplicates by that key on /v1/jobs; on /v1/synthesize it lets
 * the header through and does not act on it yet.
 */
export const RETRY_RULE = Object.freeze({
    version: 1,
    statuses: Object.freeze([429, 503]),
    needsRetryAfter: true,
    maxWaitSeconds: 15,
    maxRetries: 1,
});

/**
 * How long to wait before the next try, or -1 for "do not retry".
 *
 * @param {number} status     HTTP status of the answer.
 * @param {*}      retryAfter The Retry-After header (seconds), or null.
 * @param {number} retriesDone How many retries were already made for this call.
 * @param {Object} [rule]
 * @returns {number} Milliseconds, or -1.
 */
export function retryWait(status, retryAfter, retriesDone, rule = RETRY_RULE) {
    if (!rule.statuses.includes(status) || retriesDone >= rule.maxRetries) {
        return -1;
    }
    const seconds = Number(retryAfter);
    const given = retryAfter !== null && retryAfter !== undefined && retryAfter !== '' && Number.isFinite(seconds);
    if (!given) {
        return rule.needsRetryAfter ? -1 : 0;
    }
    if (seconds <= 0 || seconds > rule.maxWaitSeconds) {
        return -1;
    }
    return seconds * 1000;
}
