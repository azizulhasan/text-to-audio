/**
 * TTS-413: read-along highlighting for Free's MP3 player (player 3, AtlasVoice
 * TTS). An MP3 has no speech events, only its play time, so this driver
 * estimates the sentence being read from how far through the audio the visitor
 * is (each sentence's share of the post's characters) and paints it with
 * Free's painter, window.AtlasVoiceHighlighter (tts/highlighter.js). Matching,
 * painting, dimming and scrolling are all the painter's.
 *
 * Returns null when the painter is missing, highlighting is off or there is no
 * text, so playback never depends on it.
 */

/** Each sentence's start as a 0-1 share of the post's characters. */
export function sentenceStartFractions(sentences) {
    const total = sentences.reduce((sum, s) => sum + s.length + 1, 0) || 1;
    const fractions = [];
    let seen = 0;
    for (const sentence of sentences) {
        fractions.push(seen / total);
        seen += sentence.length + 1;
    }
    return fractions;
}

/** The sentence at a 0-1 point of the audio, or -1. */
export function sentenceIndexAt(fractions, fraction) {
    if (!fractions.length || !Number.isFinite(fraction)) {
        return -1;
    }
    const at = Math.min(1, Math.max(0, fraction));
    let index = 0;
    for (let i = 0; i < fractions.length; i++) {
        if (at >= fractions[i]) {
            index = i;
        } else {
            break;
        }
    }
    return index;
}

export function createAudioSentenceHighlighter(buttonId, content, Base = typeof window !== 'undefined' ? window.AtlasVoiceHighlighter : null) {
    if (typeof Base !== 'function' || !String(content || '').trim()) {
        return null;
    }

    class AudioSentenceHighlighter extends Base {
        constructor() {
            super(buttonId);
            // An MP3 has no word timing: always paint whole sentences.
            if (this.cfg) {
                this.cfg.wantSentence = true;
                this.cfg.wantWord = false;
            }
            this.sentences = typeof Base.splitSentences === 'function' ? Base.splitSentences(content) : [content];
            this.fractions = sentenceStartFractions(this.sentences);
            this.active = -1;
        }

        /** Paint the sentence at a 0-1 point of the whole post's audio. */
        showAt(fraction) {
            if (!this.cfg || !this.cfg.enabled) {
                return;
            }
            const index = sentenceIndexAt(this.fractions, fraction);
            if (index >= 0 && index !== this.active && this.sentences[index]) {
                this.active = index;
                this.syncSentence(this.sentences[index]);
            }
        }

        /** Play time to text, for listen-to-selection (TTS-263). */
        rangeForText(payload, duration) {
            if (typeof this.estimateTimeRange !== 'function') {
                return null;
            }
            const range = this.estimateTimeRange(payload.start, payload.end, duration);
            if (range && payload.fromHere) {
                range.tEnd = null;
            }
            return range;
        }

        /** Forget the painted sentence (after a seek or at the end). */
        reset(clear = false) {
            this.active = -1;
            if (clear) {
                this.stop();
            }
        }
    }

    const highlighter = new AudioSentenceHighlighter();
    return highlighter.cfg && highlighter.cfg.enabled ? highlighter : null;
}
