/**
 * AtlasVoice TTS free plan: characters a month per AtlasVoice account.
 *
 * The number has one source, TTA_AtlasVoice_Service::free_monthly_chars(),
 * printed as `freeChars` in window.atlasvoiceBoot (Admin_App::boot_data()).
 * Never write the number into a string; tests/free-allowance.test.mjs checks.
 */

/**
 * @return {number} 0 when the page was not given the number.
 */
export function freeMonthlyChars() {
	const chars = Number( window.atlasvoiceBoot?.freeChars );

	return chars > 0 ? chars : 0;
}

/**
 * @return {string} The allowance in the site's language, or "" when unknown.
 */
export function freeMonthlyCharsText() {
	const chars = freeMonthlyChars();

	return chars
		? chars.toLocaleString( document.documentElement.lang || undefined )
		: '';
}
