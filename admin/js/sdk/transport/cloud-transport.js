/**
 * text-to-speech-tts core (TTS-378): AtlasVoice Cloud straight from the browser.
 *
 * For apps without a server of their own, with a PUBLISHABLE key (av_pub_…)
 * that the AtlasVoice dashboard ties to the app's website. WordPress never uses
 * this: its server holds the key and the browser talks to the site
 * (hostTransport). The WordPress bundle must not contain this file; a build test
 * in the plugin proves it.
 *
 * What it does, and nothing more (the service counts, bills, queues and makes
 * the audio):
 *   - cuts the text into the cloud's 1,000-character parts (splitIntoParts and
 *     contracts/split-vectors.json); the service lets a browser key send no more,
 *     whatever /v1/health says for site keys;
 *   - sends `X-Request-Id` (one per call, the same one on its retry) and
 *     `X-AtlasVoice-Client`;
 *   - sends an `Idempotency-Key` per part: "syn:" + SHA-1 of the request body,
 *     the same on its retry and for the same part asked again (the PHP SDK's
 *     form for jobs is ref + ":" + SHA-1 of the text). Where the page has no
 *     crypto.subtle (plain http), the key is "syn:" + the request id: still the
 *     same on the retry. Today the service honours the key on /v1/jobs and lets
 *     it through on /v1/synthesize (CORS), where it does nothing yet;
 *   - repeats a call only as contracts/retry-rule.json allows;
 *   - sends `total_chars` (code points, the billed count) with the first part only,
 *     as a hint so the service can refuse a text the plan cannot cover;
 *   - keeps made parts in a cache whose key holds text, language, voice and engine;
 *   - reads /v1/health for the hosts finished files come from, and downloads
 *     only from those, never sending the key there.
 */
import { splitIntoParts, PART_CHARS } from '../text/split-into-parts.js';
import { countChars } from '../text/char-count.js';
import { newRequestId, isRequestId } from './request-id.js';
import { retryWait, RETRY_RULE } from './retry-rule.js';
import { sleep } from './host-transport.js';
import { VERSION } from '../version.js';

export const API_URL = 'https://api.atlasvoice.cloud';
const PUBLISHABLE_KEY = /^av_pub_[A-Za-z0-9]{32}$/;

/** An error with the service's code, the HTTP status and the request id. */
export class CloudError extends Error {
    constructor(message, { code, status = 0, requestId = '' } = {}) {
        super(message);
        this.name = 'CloudError';
        this.code = code;
        this.status = status;
        this.requestId = requestId;
    }
}

/**
 * The cache key of one part. Voice and engine are part of it: the same text in
 * another voice is other audio (the classic player's key had text and language only).
 *
 * @returns {string} "av_tts_" and a 32-bit FNV-1a hash in base 36.
 */
export function cacheKey({ text, lang = '', voice = '', engine = '' }) {
    const str = [text, lang, voice, engine].map((v) => String(v ?? '')).join('\u0000');
    let hash = 0x811c9dc5;
    for (let i = 0; i < str.length; i++) {
        hash ^= str.charCodeAt(i);
        hash = Math.imul(hash, 0x01000193) >>> 0;
    }
    return 'av_tts_' + hash.toString(36);
}

/** A tiny cache that forgets the oldest entry past `limit` (parts are audio: keep few). */
export function memoryCache(limit = 50) {
    const map = new Map();
    return {
        get: (key) => map.get(key),
        set: (key, value) => {
            map.delete(key);
            map.set(key, value);
            if (map.size > limit) map.delete(map.keys().next().value);
        },
    };
}

/**
 * The Idempotency-Key of one part: "syn:" + SHA-1 (hex) of the JSON body, or
 * "syn:" + the request id where crypto.subtle is missing. Always 1 to 128 of
 * letters, digits and ". : - _", as the service requires.
 *
 * @param {Object} body The request body, as sent.
 * @param {string} id   The request id of this call.
 * @returns {Promise<string>}
 */
export async function idempotencyKey(body, id) {
    const subtle = globalThis.crypto && globalThis.crypto.subtle;
    if (subtle && typeof TextEncoder === 'function') {
        try {
            const digest = await subtle.digest('SHA-1', new TextEncoder().encode(JSON.stringify(body)));
            return 'syn:' + [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('');
        } catch (error) {
            // Fall through to the request id: a key that holds on the retry is what matters.
        }
    }
    return 'syn:' + id;
}

/**
 * @param {Object}   options
 * @param {string}   options.apiKey   A publishable key (av_pub_…). A secret key is refused.
 * @param {string}   [options.apiUrl] The service; https://api.atlasvoice.cloud by default.
 * @param {Function} [options.fetch]  fetch; the global one by default.
 * @param {Function} [options.wait]   (ms) => Promise; setTimeout by default.
 * @param {Object}   [options.cache]  {get, set}; a small memory cache by default. null turns it off.
 * @param {Function} [options.requestId] () => string.
 * @param {string}   [options.client] The X-AtlasVoice-Client value.
 */
export function cloudTransport({
    apiKey,
    apiUrl = API_URL,
    fetch: fetchFn = globalThis.fetch,
    wait = sleep,
    cache = memoryCache(),
    requestId = newRequestId,
    client = 'js-sdk/' + VERSION,
} = {}) {
    if (!PUBLISHABLE_KEY.test(String(apiKey || ''))) {
        throw new CloudError('cloudTransport needs a publishable key (av_pub_…). Never put a secret key in a web page.', { code: 'not_publishable_key' });
    }
    if (typeof fetchFn !== 'function') {
        throw new CloudError('cloudTransport needs fetch.', { code: 'no_fetch' });
    }
    const base = String(apiUrl).replace(/\/+$/, '');
    let health = null;

    /** POST one part, repeating it only as the retry rule allows (same id, same key). */
    async function post(body, id, key, retriesDone = 0) {
        const res = await fetchFn(base + '/v1/synthesize?raw=1', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Authorization: 'Bearer ' + apiKey,
                'X-AtlasVoice-Client': client,
                'X-Request-Id': id,
                'Idempotency-Key': key,
            },
            body: JSON.stringify(body),
        });
        if (res.ok) {
            return res.blob();
        }
        const waitMs = retryWait(res.status, res.headers.get('Retry-After'), retriesDone, RETRY_RULE);
        if (waitMs >= 0) {
            await wait(waitMs);
            return post(body, id, key, retriesDone + 1);
        }
        const answer = await res.json().catch(() => ({}));
        const e = (answer && answer.error) || {};
        const served = res.headers.get('X-Request-Id');
        throw new CloudError(e.message || 'AtlasVoice API returned ' + res.status, {
            code: e.code || 'http_' + res.status,
            status: res.status,
            requestId: isRequestId(served) ? served : id,
        });
    }

    const transport = {
        name: 'cloud',

        /** Characters per part: the browser key's limit, from the contract. */
        partChars: PART_CHARS,

        /**
         * One part of audio.
         *
         * @param {string} text At most partChars characters.
         * @param {{lang?: string, voice?: string, engine?: string, totalChars?: number}} [options]
         *        totalChars goes out as `total_chars` (send it with the first part only).
         * @returns {Promise<Blob>}
         */
        async synthesizePart(text, { lang = '', voice = '', engine = '', totalChars } = {}) {
            if (String(text).length > PART_CHARS) {
                throw new CloudError(`A part may have at most ${PART_CHARS} characters; cut it with splitIntoParts.`, { code: 'part_too_long' });
            }
            const key = cacheKey({ text, lang, voice, engine });
            const hit = cache && cache.get(key);
            if (hit) {
                return hit;
            }
            const body = { text, lang };
            if (voice) body.voice = voice;
            if (engine) body.engine = engine;
            if (Number.isInteger(totalChars) && totalChars > 0) body.total_chars = totalChars;
            const id = requestId();
            const audio = await post(body, id, await idempotencyKey(body, id));
            if (cache) cache.set(key, audio);
            return audio;
        },

        /**
         * A whole text, part by part, in order. `total_chars` (code points of the
         * whole text) goes with the first part only.
         *
         * @returns {Promise<{text: string, audio: Blob}[]>}
         */
        async synthesize(text, options = {}) {
            const parts = splitIntoParts(text, PART_CHARS);
            const totalChars = countChars(text);
            const out = [];
            for (let i = 0; i < parts.length; i++) {
                const audio = await transport.synthesizePart(parts[i], { ...options, totalChars: i === 0 ? totalChars : undefined });
                out.push({ text: parts[i], audio });
            }
            return out;
        },

        /**
         * What the service says about itself, read once: the hosts finished files
         * come from, and the size of a job. A failed read is tried again next time.
         *
         * @returns {Promise<{fileHosts: string[], jobMaxChars: number, maxCharsPerRequest: number}>}
         */
        health() {
            if (!health) {
                health = fetchFn(base + '/v1/health', { headers: { 'X-AtlasVoice-Client': client, 'X-Request-Id': requestId() } })
                    .then((res) => (res.ok ? res.json() : Promise.reject(new CloudError('AtlasVoice health returned ' + res.status, { code: 'http_' + res.status, status: res.status }))))
                    .then((h) => ({
                        fileHosts: Array.isArray(h.file_hosts) ? h.file_hosts.filter((x) => typeof x === 'string') : [],
                        jobMaxChars: Number(h.jobs && h.jobs.max_chars) || 0,
                        maxCharsPerRequest: Number(h.max_chars_per_request) || 0,
                    }))
                    .catch((error) => {
                        health = null;
                        throw error;
                    });
            }
            return health;
        },

        /**
         * Download a finished file, only from a host the service named. The key
         * is never sent there.
         *
         * @returns {Promise<Blob>}
         */
        async download(url) {
            const { fileHosts } = await transport.health();
            let host = '';
            try {
                const u = new URL(url);
                host = u.protocol === 'https:' ? u.host : '';
            } catch (e) {
                host = '';
            }
            if (!host || !fileHosts.includes(host)) {
                throw new CloudError('The file address is not on the AtlasVoice service.', { code: 'not_a_file_host' });
            }
            const res = await fetchFn(url, { headers: { 'X-Request-Id': requestId() } });
            if (!res.ok) {
                throw new CloudError('The file could not be downloaded (' + res.status + ').', { code: 'http_' + res.status, status: res.status });
            }
            return res.blob();
        },
    };

    return transport;
}

export default cloudTransport;
