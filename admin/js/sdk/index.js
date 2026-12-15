/**
 * text-to-speech-tts core (TTS-378), the WordPress-safe entry: pure modules,
 * no DOM, no WordPress, no licence check, and nothing that calls a server by
 * itself. A plugin copies src/core/** and imports this file.
 */
import { createSDK } from './sdk.js';

/** The shared SDK object of this bundle. */
export const SDK = createSDK();

export { createSDK } from './sdk.js';
export { createTextSDK } from './sdk-text.js';
export { attachAudio, audio } from './sdk-audio.js';
export { Registry } from './registry.js';
export { VERSION } from './version.js';
export { splitSentences } from './text/sentence-splitter.js';
export { splitIntoParts, PART_CHARS } from './text/split-into-parts.js';
export { countChars, utf16Length } from './text/char-count.js';
export { sentencesFrom, speakInSequence } from './text/speech-queue.js';
export * as voices from './speech/browser-voices.js';
export { default as AudioJob } from './audio/audio-job.js';
export { generate, classifyAnswer, LOCK_WAIT_MS, MAX_LOCK_RETRIES } from './audio/generator.js';
export { splitIntoBatches, findBatchSplitPoint, cutWithSplitPoint } from './audio/batch-cutters.js';
export { hostTransport } from './transport/host-transport.js';
export { newRequestId } from './transport/request-id.js';
export { RETRY_RULE, retryWait } from './transport/retry-rule.js';

export default SDK;
