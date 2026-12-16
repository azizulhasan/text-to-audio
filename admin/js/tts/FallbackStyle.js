/**
 * TTS-407: player 1's stylesheet and the colours chosen in Customize, for the
 * browser-voice fallback of an MP3 player.
 *
 * Pro's MP3 players never enqueue them (they would restyle Pro's own player),
 * so the fallback showed a bare button and its screen-reader text ("Audio
 * stopped") in plain view. Player 1's bundle adds them when it is loaded as the
 * fallback, so pages whose posts have audio download nothing more. Free's own
 * player 3 enqueues them already and gets no URL (nothing is added twice).
 */

/** Id of the stylesheet when the fallback adds it. */
export const FALLBACK_STYLE_ID = 'atlasvoice-fallback-style';

/**
 * Adds the stylesheet and the colours once per page.
 *
 * @param {Object} [obj] ttsObj: fallback_button_style (URL), fallback_button_css (rules).
 */
export function addFallbackStyle(obj = window.ttsObj) {
    if (!obj?.fallback_button_style || document.getElementById(FALLBACK_STYLE_ID)) {
        return;
    }
    const link = document.createElement('link');
    link.id = FALLBACK_STYLE_ID;
    link.rel = 'stylesheet';
    link.href = obj.fallback_button_style;
    document.head.append(link);
    if (obj.fallback_button_css) {
        const colours = document.createElement('style');
        colours.id = FALLBACK_STYLE_ID + '-colours';
        colours.textContent = String(obj.fallback_button_css);
        document.head.append(colours);
    }
}
