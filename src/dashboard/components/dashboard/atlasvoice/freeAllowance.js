/**
 * AtlasVoice TTS free plan: characters a month per AtlasVoice account.
 *
 * The number has one source, TTA_AtlasVoice_Service::free_monthly_chars()
 * (the service's own limit once it has answered), sent as `freeChars` in
 * tta_obj.atlasvoiceTts and ttsWizardData.atlasvoice_tts. Never write the
 * number into a string here; tests/free-allowance.test.mjs checks that.
 */

/** Average characters in a post, for the "about N posts" hint. */
const AVERAGE_POST_CHARS = 6500;

/**
 * @param {object} [data] An atlasvoiceTts summary, if the caller has one.
 * @return {number} 0 when the page was not given the number.
 */
export function freeMonthlyChars(data) {
  const sources = [data, window.tta_obj?.atlasvoiceTts, window.ttsWizardData?.atlasvoice_tts];
  for (const source of sources) {
    const chars = Number(source?.freeChars);
    if (chars > 0) {
      return chars;
    }
  }
  return 0;
}

/**
 * @param {object} [data]
 * @return {string} The allowance formatted in the site's language, or "" when unknown.
 */
export function freeMonthlyCharsText(data) {
  const chars = freeMonthlyChars(data);
  return chars ? chars.toLocaleString(document.documentElement.lang || undefined) : "";
}

/**
 * @param {object} [data]
 * @return {number} Roughly how many posts the free plan covers a month.
 */
export function freeMonthlyPosts(data) {
  return Math.max(1, Math.round(freeMonthlyChars(data) / AVERAGE_POST_CHARS));
}
