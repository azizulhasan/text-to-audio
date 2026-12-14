/**
 * Entry of the TextToSpeech bundle (players 2-7).
 *
 * TTS-321: adds the progressive-play base for MP3 players to TextToSpeech, so
 * Pro's player extends it from here (this bundle loads before Pro's), like it
 * calls TextToSpeech.replaceAliases(). Kept out of TextToSpeech.js itself so
 * player 1's bundle, which also imports that class, does not carry it.
 */
import TextToSpeech from './TextToSpeech';
import AtlasVoiceProgressivePlayer from './tts/AtlasVoiceProgressivePlayer';
import AtlasVoiceEditorNote from './tts/AtlasVoiceEditorNote';
import AtlasVoiceBrowserFallback from './tts/AtlasVoiceBrowserFallback';
import AtlasVoiceAudioJob from './tts/AtlasVoiceAudioJob';
import { createTextSDK } from './sdk/sdk-text.js';

TextToSpeech.ProgressivePlayer = AtlasVoiceProgressivePlayer;
// TTS-347: the editors-only note under a player, for an extension's player too.
TextToSpeech.EditorNote = AtlasVoiceEditorNote;
// TTS-347: the device's voice behind a Listen button, when audio cannot be made.
TextToSpeech.BrowserFallback = AtlasVoiceBrowserFallback;
// TTS-354: the first play of a post without audio, made by an audio job.
TextToSpeech.AudioJob = AtlasVoiceAudioJob;
// TTS-378 step 3: the JS core (text-to-speech-tts, copied into admin/js/sdk) for
// extensions: TextToSpeech.SDK.use({ name, setup }). A member of the existing class,
// no new global. The lean object (registry, version, text, speech) keeps this bundle
// within its size budget; step 4 adds the audio part with TextToSpeech.SDK.use(audio).
// TTS-378: one SDK per page. If another copy of the class (another bundle) made
// it already, this copy uses that one; otherwise it makes it. Not enumerable, so
// the class's key list stays as it was (as on the copies that borrow it).
const pageTts = window.TextToSpeech;
Object.defineProperty(TextToSpeech, 'SDK', {
    value: (pageTts && (pageTts.SDK || pageTts.constructor.SDK)) || createTextSDK(),
    writable: true,
    configurable: true,
});
