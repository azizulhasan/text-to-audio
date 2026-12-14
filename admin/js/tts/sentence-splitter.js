// TTS-378 step 3: the splitter lives in the JS core (admin/js/sdk, a checked copy of
// text-to-speech-tts); this path stays so every old import keeps working.
export * from '../sdk/text/sentence-splitter.js';
export { default } from '../sdk/text/sentence-splitter.js';
