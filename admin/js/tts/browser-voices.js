// TTS-378 step 3: the browser voice lists live in the JS core (admin/js/sdk, a checked copy
// of text-to-speech-tts); this path stays so every old import keeps working.
export * from '../sdk/speech/browser-voices.js';
