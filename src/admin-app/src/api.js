/**
 * Talks to the site's REST API.
 *
 * The address comes from PHP (TTA_Cache::get_rest_api_url()), not from
 * WordPress's default root: it is right on sites with plain permalinks and on
 * multilingual sites that put a language in the URL (TTS-308, TTS-361).
 */

/**
 * Builds the full address of a route.
 *
 * @param {string} restUrl REST root, ending in "/wp-json/" or "?rest_route=/".
 * @param {string} path    Route, e.g. "tta/v1/mode".
 * @param {Object} query   Query arguments.
 * @return {string} The address.
 */
export function buildUrl( restUrl, path, query = {} ) {
	// A query written into the route ("x?range=7") is moved to the arguments:
	// with plain permalinks a second "?" would become part of rest_route.
	const [ route, inline = '' ] = String( path ).split( /\?(.*)/s );
	const url = String( restUrl ) + route.replace( /^\/+/, '' );
	const args = [ inline, new URLSearchParams( query ).toString() ]
		.filter( Boolean )
		.join( '&' );

	if ( ! args ) {
		return url;
	}

	// With plain permalinks the root already has a "?".
	return url + ( url.includes( '?' ) ? '&' : '?' ) + args;
}

/*
 * TTS-347: why a request failed. The first five mean the site's REST API as a
 * whole is not reachable, so the app shows one "can't reach" screen instead of
 * a spinner or a bare server message on every screen. An empty kind is an
 * ordinary refusal (a bad value, a missing licence) that the screen shows.
 */
export const KIND_NO_ANSWER = 'no_answer'; // Offline, blocked by the browser, mixed content.
export const KIND_SIGNED_OUT = 'signed_out'; // The login expired and no new nonce is given.
export const KIND_BLOCKED = 'blocked'; // 401/403/5xx: a security plugin, firewall or server error.
export const KIND_ROUTE_MISSING = 'route_missing'; // 404 rest_no_route: REST rewrites or a plugin removed it.
export const KIND_NOT_JSON = 'not_json'; // An answer that is not JSON: a PHP notice, a login or firewall page.

const SITE_WIDE = [
	KIND_NO_ANSWER,
	KIND_SIGNED_OUT,
	KIND_BLOCKED,
	KIND_ROUTE_MISSING,
	KIND_NOT_JSON,
];

const listeners = new Set();

/**
 * Whether a failure means the REST API itself is unusable.
 *
 * @param {Error} failure A rejection of request().
 * @return {boolean} True for the five site-wide kinds.
 */
export function isSiteWide( failure ) {
	return SITE_WIDE.includes( failure?.kind );
}

/**
 * Calls the listener whenever a read (GET) fails site-wide. Saves are left out:
 * a failed save keeps the form and its own message, so nothing typed is lost.
 *
 * @param {Function} listener Receives the failure.
 * @return {Function} Stops listening.
 */
export function onSiteWideFailure( listener ) {
	listeners.add( listener );
	return () => listeners.delete( listener );
}

/**
 * One line for a support ticket: what failed and how this site is set up.
 * It holds no nonce, cookie, key or address, so it is safe to paste anywhere.
 *
 * @param {Object} boot     Boot data.
 * @param {Error}  failure  A rejection of request().
 * @param {string} protocol The admin page's protocol, e.g. "https:".
 * @return {string} The line.
 */
export function supportLine( boot, failure, protocol ) {
	const apiScheme = String( boot.restUrl ).startsWith( 'https:' )
		? 'https'
		: 'http';
	const permalinks = String( boot.restUrl ).includes( 'rest_route=' )
		? 'plain permalinks'
		: 'pretty permalinks';

	return [
		`AtlasVoice ${ boot.version || '?' }`,
		`${ failure.method || 'GET' } ${ failure.path || '?' }`,
		String( failure.status ?? 0 ),
		failure.code || failure.kind || 'error',
		failure.html ? 'html' : 'json',
		permalinks,
		`page ${ String( protocol ).replace( ':', '' ) }, api ${ apiScheme }`,
	].join( ' | ' );
}

/**
 * Sorts a failed answer into one of the kinds above.
 *
 * @param {number}  status HTTP status (0 when nothing came back).
 * @param {string}  code   WordPress error code, if the answer was JSON.
 * @param {boolean} json   Whether the answer was JSON.
 * @return {string} A kind, or '' for an ordinary refusal.
 */
function kindOf( status, code, json ) {
	if ( status === 0 ) {
		return KIND_NO_ANSWER;
	}
	if ( ! json ) {
		if (
			status >= 400 &&
			status < 500 &&
			status !== 401 &&
			status !== 403
		) {
			return KIND_ROUTE_MISSING;
		}
		return status >= 200 && status < 300 ? KIND_NOT_JSON : KIND_BLOCKED;
	}
	if ( code === 'rest_no_route' ) {
		return KIND_ROUTE_MISSING;
	}
	if ( code === 'rest_not_logged_in' ) {
		return KIND_SIGNED_OUT;
	}
	if ( status === 401 || status >= 500 ) {
		return KIND_BLOCKED;
	}
	// A 403 from WordPress's own permission check is ordinary; one from a
	// security plugin closing the whole API is not.
	if ( status === 403 && code === 'rest_cannot_access' ) {
		return KIND_BLOCKED;
	}
	return '';
}

/**
 * Asks WordPress core for a new REST nonce (admin-ajax "rest-nonce", the same
 * call the block editor makes). Returns '' when the admin is signed out.
 *
 * @param {Object} boot Boot data (ajaxUrl).
 * @return {Promise<string>} The new nonce, or ''.
 */
async function freshNonce( boot ) {
	if ( ! boot.ajaxUrl ) {
		return '';
	}
	try {
		const response = await window.fetch(
			`${ boot.ajaxUrl }?action=rest-nonce`,
			{ credentials: 'same-origin' }
		);
		const nonce = String( await response.text() ).trim();
		return response.ok && /^[a-f0-9]{6,}$/i.test( nonce ) ? nonce : '';
	} catch ( error ) {
		return '';
	}
}

/**
 * Sends a request and returns the decoded answer.
 *
 * A failed request rejects with an Error whose message is the one the server
 * sent, so screens can show it as it is. It also carries `kind` (see above),
 * `status`, `code`, `method`, `path` and `html`. An expired nonce is renewed
 * once and the request sent again, so the admin never sees it.
 *
 * @param {Object} boot           Boot data (restUrl, restNonce, ajaxUrl).
 * @param {string} path           Route, e.g. "tta/v1/mode".
 * @param {Object} options
 * @param {string} options.method HTTP method. Default GET.
 * @param {Object} options.data   JSON body for POST and friends.
 * @param {Object} options.query  Query arguments.
 * @return {Promise<*>} The decoded response.
 */
export async function request(
	boot,
	path,
	{ method = 'GET', data, query } = {}
) {
	try {
		return await send( boot, path, { method, data, query }, true );
	} catch ( failure ) {
		if ( method === 'GET' && isSiteWide( failure ) ) {
			listeners.forEach( ( listener ) => listener( failure ) );
		}
		throw failure;
	}
}

async function send( boot, path, { method, data, query }, mayRenew ) {
	let response;
	try {
		response = await window.fetch( buildUrl( boot.restUrl, path, query ), {
			method,
			credentials: 'same-origin',
			headers: {
				'X-WP-Nonce': boot.restNonce,
				...( data ? { 'Content-Type': 'application/json' } : {} ),
			},
			body: data ? JSON.stringify( data ) : undefined,
		} );
	} catch ( error ) {
		throw fail( error.message, 0, '', { method, path, html: false } );
	}

	let body = null;
	let json = true;
	try {
		body = await response.json();
	} catch ( error ) {
		// Not JSON: a PHP notice, a login or firewall page.
		json = false;
	}

	if ( response.ok && json ) {
		return body;
	}

	if (
		mayRenew &&
		response.status === 403 &&
		body?.code === 'rest_cookie_invalid_nonce'
	) {
		const nonce = await freshNonce( boot );
		if ( ! nonce ) {
			throw fail( body.message, 403, body.code, {
				method,
				path,
				html: false,
				kind: KIND_SIGNED_OUT,
			} );
		}
		// Kept on the boot object so every later request uses it too.
		boot.restNonce = nonce;
		return send( boot, path, { method, data, query }, false );
	}

	throw fail(
		body?.message || `HTTP ${ response.status }`,
		response.status,
		body?.code,
		{ method, path, html: ! json, data: body?.data, json }
	);
}

function fail( message, status, code, extra ) {
	const failure = new Error( message );
	failure.status = status;
	failure.code = code;
	// What the site added to its refusal, e.g. who owns a site that is already connected.
	failure.data = extra.data;
	failure.method = extra.method;
	failure.path = extra.path;
	failure.html = !! extra.html;
	failure.kind =
		extra.kind !== undefined
			? extra.kind
			: kindOf( status, code, extra.json !== false && ! extra.html );
	return failure;
}
