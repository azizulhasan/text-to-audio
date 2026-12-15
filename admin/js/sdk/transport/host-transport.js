/**
 * text-to-speech-tts core (TTS-378): the site's own routes.
 *
 * WordPress (and any app with its own server) makes audio through its own
 * routes: the server holds the keys, the browser never sees one. The adapter
 * hands in how one request is sent (with its nonce, its route, its headers);
 * this transport adds a request id per call and a way to wait.
 *
 * It sends nothing by itself and knows no address, so it is safe in every
 * bundle.
 */
import { newRequestId } from './request-id.js';

/** Resolves after `ms` milliseconds. */
export const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * @param {Object}   options
 * @param {Function} options.send      (body, { requestId }) => Promise of the site's answer.
 *                                     The adapter puts requestId into an `X-Request-Id` header.
 * @param {Function} [options.wait]    (ms) => Promise; setTimeout by default.
 * @param {Function} [options.requestId] () => string; a new random id by default.
 * @returns {{name: string, send: Function, wait: Function}}
 */
export function hostTransport({ send, wait = sleep, requestId = newRequestId } = {}) {
    if (typeof send !== 'function') {
        throw new TypeError('hostTransport needs send(body, { requestId }).');
    }
    return {
        name: 'host',
        send: (body) => send(body, { requestId: requestId() }),
        wait,
    };
}

export default hostTransport;
