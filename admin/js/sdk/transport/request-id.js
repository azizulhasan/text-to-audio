/**
 * text-to-speech-tts core (TTS-378): an id for one request.
 *
 * Sent as `X-Request-Id`, so one call can be followed from the browser through
 * the site to the AtlasVoice service and back. Same form as the PHP SDK's ids
 * (16 hexadecimal characters). A retry of the same call keeps its id.
 */

/** @returns {string} 16 hexadecimal characters. */
export function newRequestId() {
    const bytes = new Uint8Array(8);
    const c = globalThis.crypto;
    if (c && typeof c.getRandomValues === 'function') {
        c.getRandomValues(bytes);
    } else {
        // No secure random source: the id is only a label, so a weaker one will do.
        for (let i = 0; i < bytes.length; i++) bytes[i] = Math.floor(Math.random() * 256);
    }
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
}

/** Whether a string looks like a request id a server may hand back (as the PHP SDK checks it). */
export function isRequestId(value) {
    return typeof value === 'string' && /^[\w.-]{8,64}$/.test(value);
}
