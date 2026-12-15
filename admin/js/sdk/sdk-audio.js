/**
 * text-to-speech-tts core (TTS-378): the audio part of the SDK, step 4.
 *
 * Adds to a lean SDK (sdk-text.js) what createSDK() has on top of it: the
 * `audio` and `transports` namespaces, newRequestId, and the "host" transport.
 * Two ways in, one code path:
 *
 *   createSDK()              // calls attachAudio() itself
 *   leanSdk.use(audio)       // the same, as a module, e.g. a later bundle
 *
 * Nothing here calls a server by itself: the cloud transport stays in the npm
 * entry (src/index.js).
 */
import { defineCore } from './sdk-text.js';
import AudioJob from './audio/audio-job.js';
import { generate, classifyAnswer, LOCK_WAIT_MS, MAX_LOCK_RETRIES } from './audio/generator.js';
import { splitIntoBatches, findBatchSplitPoint, cutWithSplitPoint } from './audio/batch-cutters.js';
import { hostTransport } from './transport/host-transport.js';
import { newRequestId } from './transport/request-id.js';

/**
 * Give an SDK object its audio part. Safe to call twice: an SDK that already
 * has it is left as it is (a script loaded twice must not register twice).
 *
 * @param {Object} sdk A lean or full SDK object.
 * @returns {Object} The same object.
 */
export function attachAudio(sdk) {
    if (sdk.audio) {
        return sdk;
    }
    defineCore(sdk, {
        audio: Object.freeze({
            AudioJob, generate, classifyAnswer, LOCK_WAIT_MS, MAX_LOCK_RETRIES,
            splitIntoBatches, findBatchSplitPoint, cutWithSplitPoint,
        }),
        transports: Object.freeze({ hostTransport }),
        newRequestId,
    });
    sdk.registerTransport('host', (options) => hostTransport(options));
    return sdk;
}

/** The audio part as a module: `sdk.use(audio)`. */
export const audio = Object.freeze({
    name: 'atlasvoice/audio',
    version: '',
    setup(sdk) {
        attachAudio(sdk);
    },
});

export default audio;
