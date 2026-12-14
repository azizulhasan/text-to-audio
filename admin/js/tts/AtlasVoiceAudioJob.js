// TTS-378 step 3: the audio job lives in the JS core (admin/js/sdk, a checked copy of
// text-to-speech-tts); this path stays so every old import, and TextToSpeech.AudioJob, keep working.
export * from '../sdk/audio/audio-job.js';
export { default } from '../sdk/audio/audio-job.js';
