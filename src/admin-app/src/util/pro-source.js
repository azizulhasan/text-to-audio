/**
 * TTS-347: which Pro line sent the admin to the Plans tab. The pricing link
 * carries it as utm_content, so each Pro line can be measured on its own.
 * Kept for the browser tab only (sessionStorage); nothing leaves the site.
 */
const KEY = 'atlasvoice_pro_from';

/**
 * @param {string} from A short name, e.g. "voice_providers".
 */
export function rememberProSource( from ) {
	try {
		window.sessionStorage.setItem( KEY, String( from ) );
	} catch ( error ) {
		// Storage blocked: the link keeps its default utm_content.
	}
}

/**
 * @param {string} url A pricing link on our own site.
 * @return {string} The link, with utm_content naming the Pro line if one is known.
 */
export function withProSource( url ) {
	let from = '';
	try {
		from = window.sessionStorage.getItem( KEY ) || '';
	} catch ( error ) {
		return url;
	}

	return tagPlace( url, from );
}

/**
 * @param {string} url   A link on our own site.
 * @param {string} place A short name such as "voice_usage_low".
 * @return {string} The link with utm_content set to the place; unchanged for odd input.
 */
export function tagPlace( url, place ) {
	if ( ! url || ! /^[a-z0-9_]{1,40}$/.test( String( place ) ) ) {
		return url;
	}

	try {
		const link = new URL( url );
		link.searchParams.set( 'utm_content', place );
		return link.href;
	} catch ( error ) {
		return url;
	}
}
