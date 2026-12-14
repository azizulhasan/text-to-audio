/**
 * text-to-speech-tts core (TTS-378): the lean SDK object, for step 3.
 *
 * It holds the registry (use, events, transport names), the version and the
 * text and speech helpers, and nothing else: no audio, generator, batch
 * cutters or transports. A WordPress bundle that only needs these stays small
 * (measured on Free's TextToSpeech.min.js: +3.5% with this object, +9.6% with
 * the full one).
 *
 *   const sdk = createTextSDK();          // TextToSpeech.SDK in Free, step 3
 *   sdk.use(audio);                       // later: what createSDK() has (sdk-audio.js)
 *
 * createSDK() (sdk.js) is this object plus the audio part, so the code exists
 * once. The object itself is not frozen, so use() can add to it, but its core
 * names are read-only and its namespaces frozen (defineCore), so an extension
 * cannot replace or delete a core function.
 */
import { Registry } from './registry.js';
import { VERSION } from './version.js';
import { splitSentences } from './text/sentence-splitter.js';
import { splitIntoParts, PART_CHARS } from './text/split-into-parts.js';
import { countChars, utf16Length } from './text/char-count.js';
import { sentencesFrom, speakInSequence } from './text/speech-queue.js';
import * as voices from './speech/browser-voices.js';

/**
 * Put core names on an SDK object so nothing can replace or delete them: not
 * writable, not configurable. A module's setup that tries (`sdk.use = ...`,
 * `sdk.audio = ...`) throws in strict code, so use() reports it and does not
 * install that module. New names a module adds stay its own business.
 *
 * @param {Object} sdk
 * @param {Object} props name -> value
 * @returns {Object} The same object.
 */
export function defineCore(sdk, props) {
    for (const [name, value] of Object.entries(props)) {
        Object.defineProperty(sdk, name, { value, enumerable: true, writable: false, configurable: false });
    }
    return sdk;
}

/** A new lean SDK object with its own registry. */
export function createTextSDK() {
    const sdk = {};
    const registry = new Registry(sdk);

    defineCore(sdk, {
        version: VERSION,

        use: (module, options) => registry.use(module, options),
        has: (name) => registry.has(name),
        modules: () => registry.modules(),
        remove: (name) => registry.remove(name),

        registerTransport: (name, factory) => registry.registerTransport(name, factory),
        transport: (name, options) => registry.transport(name, options),
        transportNames: () => registry.transports(),

        on: (event, listener) => registry.on(event, listener),
        off: (event, listener) => registry.off(event, listener),
        emit: (event, payload) => registry.emit(event, payload),

        text: Object.freeze({ splitSentences, splitIntoParts, PART_CHARS, countChars, utf16Length }),
        speech: Object.freeze({ sentencesFrom, speakInSequence, voices }),
    });

    return sdk;
}

export default createTextSDK;
