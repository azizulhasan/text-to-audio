import { __ } from "@wordpress/i18n";

/** The choice "Visitors" in "Who Can Generate MP3 File" (Audio_Makers::VISITORS in PHP). */
export const VISITORS = "atlasvoice_visitors";

/**
 * TTS-423: what the setting means now. A saved choice that is not offered (an
 * older Pro runs the players) does nothing, so the text says nothing about it.
 *
 * @param {string[]} chosen  The selected values.
 * @param {Object}   offered Value => name.
 * @returns {string}
 */
export const generateHelpText = (chosen, offered) =>
  (chosen || []).includes(VISITORS) && offered?.[VISITORS]
    ? __("Roles: only for posts they can edit. Administrators can always generate. Visitors: the first play of a post without audio makes its MP3. This uses your own voice credit, up to a daily limit. If no MP3 can be made, they hear their browser's voice.", "text-to-audio")
    : __("Only for posts they can edit. Administrators can always generate. Visitors hear saved audio, or their browser's voice when a post has none.", "text-to-audio");
