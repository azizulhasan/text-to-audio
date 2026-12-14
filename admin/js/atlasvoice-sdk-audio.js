/**
 * TTS-378 step 4: the audio part of the JS core (generator, batch cutters, host
 * transport), as its own file. It loads only where player 3 runs, after
 * TextToSpeech.min.js, and adds itself to the SDK object that bundle set:
 * TextToSpeech.SDK.use(audio). So TextToSpeech.min.js, on every player's page,
 * stays small, and player 3's own bundle does not carry the core's cutters next
 * to its own.
 *
 * window.TextToSpeech is the class, or at times an instance of it. With an older
 * TextToSpeech bundle (no SDK) nothing is added, and player 3 reads the post with
 * the device's voice instead of making audio.
 */
import { audio } from './sdk/sdk-audio.js';

const tts = window.TextToSpeech;
const sdk = tts?.SDK || tts?.constructor?.SDK;

if (sdk && typeof sdk.use === 'function') {
    sdk.use(audio);
}
