// TTS-378 step 3: the speech queue lives in the JS core (admin/js/sdk, a checked copy of
// text-to-speech-tts); this path stays so every old import keeps working.
export * from '../sdk/text/speech-queue.js';
