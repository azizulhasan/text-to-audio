import { __ } from "@wordpress/i18n";

/** The choice "Visitors" in "Who Can Generate MP3 File" (Audio_Makers::VISITORS in PHP). */
export const VISITORS = "atlasvoice_visitors";

/** Players whose provider charges the site owner's own API key: Google Cloud, OpenAI, ElevenLabs. */
const OWN_KEY_PLAYERS = [4, 5, 6];

/** Is "Visitors" chosen and does this site offer it? */
const visitorsMayStart = (chosen, offered) => (chosen || []).includes(VISITORS) && !!offered?.[VISITORS];

/**
 * TTS-423: what "Visitors" risks. The plugin sets no limit, so the owner must
 * know: bots with every player, and the bill where the owner's API key pays.
 *
 * @param {string[]}      chosen  The selected values.
 * @param {Object}        offered Value => name.
 * @param {number|string} player  The chosen player.
 * @returns {string[]} One sentence group per paragraph; empty: nothing to warn about.
 */
export const visitorsWarning = (chosen, offered, player) => {
  if (!visitorsMayStart(chosen, offered)) {
    return [];
  }
  const warning = [
    __("Anyone who opens your site, including automatic programs (bots), can create the MP3 of a post that does not have one yet.", "text-to-audio"),
  ];
  if (OWN_KEY_PLAYERS.includes(Number(player))) {
    warning.push(__("Your voice provider charges your own API key for every new MP3, and AtlasVoice sets no limit. Set a spending limit or a budget alert in your provider account.", "text-to-audio"));
  }
  return warning;
};

/**
 * TTS-423: what the setting means now. A saved choice that is not offered (an
 * older Pro runs the players) does nothing, so the text says nothing about it.
 *
 * @param {string[]} chosen  The selected values.
 * @param {Object}   offered Value => name.
 * @returns {string}
 */
export const generateHelpText = (chosen, offered) =>
  visitorsMayStart(chosen, offered)
    ? __("Roles: only for posts they can edit. Administrators can always generate. Visitors: the first play of a post without audio makes its MP3. If no MP3 can be made, they hear their browser's voice.", "text-to-audio")
    : __("Only for posts they can edit. Administrators can always generate. Visitors hear saved audio, or their browser's voice when a post has none.", "text-to-audio");
