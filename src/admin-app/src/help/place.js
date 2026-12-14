/**
 * The place inside a screen that "How to" explains (TTS-347).
 *
 * The route says which screen and tab are open; a screen with steps or parts
 * of its own (Setup) names the one in front, e.g. "setup:voice", so the help
 * drawer opens on that step. A place only counts on the screen that set it.
 */
import { useEffect, useState } from '@wordpress/element';

let place = '';
const listeners = new Set();

/**
 * Names the place in front, or '' for none.
 *
 * @param {string} next A help topic key, e.g. "setup:voice".
 */
export function setHelpPlace( next ) {
	place = String( next || '' );
	listeners.forEach( ( listener ) => listener( place ) );
}

/**
 * The place in front, kept current.
 *
 * @return {string} The topic key, or ''.
 */
export function useHelpPlace() {
	const [ current, setCurrent ] = useState( place );

	useEffect( () => {
		listeners.add( setCurrent );

		return () => listeners.delete( setCurrent );
	}, [] );

	return current;
}

/**
 * What "How to" opens: the named place when it belongs to this screen,
 * otherwise the route.
 *
 * @param {Object} route The route ({ id, screen }).
 * @param {string} named The place a screen named.
 * @return {string} A route or topic key.
 */
export function helpPlace( route, named ) {
	const screen = route && route.screen ? route.screen : '';

	return named && screen && named.split( ':' )[ 0 ] === screen
		? named
		: route && route.id;
}
