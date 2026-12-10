/**
 * TTS-394: the voice engine picked in step 2 of the setup wizard, for the
 * steps after it. Steps 3 and 5 showed "Browser TTS" and played the browser
 * voice even when the owner had picked AtlasVoice TTS (MP3) or a Pro engine.
 *
 * @param {Object} listening    The wizard's listening state ({ engine, ... }).
 * @param {Array}  voiceOptions Pro's engines (wizardData.voice_options).
 * @return {{kind: 'browser'|'tts'|'pro', option: Object|null}}
 */
export function chosenEngine(listening, voiceOptions) {
    const engine = (listening && listening.engine) || 'browser';

    if (engine === 'tts') {
        return { kind: 'tts', option: null };
    }

    const option = (Array.isArray(voiceOptions) ? voiceOptions : []).find((o) => o && o.id === engine);
    if (option) {
        return { kind: 'pro', option };
    }

    return { kind: 'browser', option: null };
}
