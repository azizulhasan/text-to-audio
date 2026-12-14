/**
 * text-to-speech-tts core (TTS-378): the SDK object an adapter hands out.
 *
 * WordPress Free sets it as `TextToSpeech.SDK` (a static member: no new global),
 * the npm package as `AtlasVoice.SDK` with `AtlasVoice.use`. Pro and other
 * extensions use only this object:
 *
 *   TextToSpeech.SDK.use({ name: 'atlasvoice-pro/read-along', setup(sdk) { ... } });
 *
 * The namespaces (text, speech, audio, transports) are frozen: an extension
 * adds through use(), registerTransport() and events, and cannot replace a core
 * function another player relies on.
 *
 * It is built from two parts, so each piece of code exists once: the lean
 * object (sdk-text.js: registry, version, text, speech) and the audio part
 * (sdk-audio.js: audio, transports, newRequestId, the "host" transport). A
 * bundle that needs only the first imports sdk-text.js; `use(audio)` adds the
 * second later.
 *
 * This file holds nothing that calls a server by itself: the cloud transport is
 * added by the npm entry (src/index.js), never by WordPress.
 */
import { createTextSDK } from './sdk-text.js';
import { attachAudio } from './sdk-audio.js';

/**
 * A new SDK object with its own registry. Adapters normally use the shared one
 * (`SDK` from core/index.js); tests make their own.
 */
export function createSDK() {
    return attachAudio(createTextSDK());
}

export default createSDK;
