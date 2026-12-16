/**
 * Reads a route once, for a card or a preview that only shows data: a slow
 * or failing read never holds back the screen around it.
 */
import { useEffect, useState } from '@wordpress/element';

import { request } from '../api';
import { useApp } from '../app-context';

/**
 * Reads a route once when the part opens, and says whether it has finished.
 * A part that would draw something wrong while loading (a player picture)
 * waits for `done`; on a failed read it draws its fallback.
 *
 * @param {string}   route Route path.
 * @param {Function} fits  True when the answer has the shape the part needs.
 * @param {Object}   query Query arguments.
 * @return {{data: Object|null, done: boolean}} The answer (null while loading,
 *         when it failed or did not fit) and whether the read has finished.
 */
export function useReadState( route, fits, query ) {
	const { boot } = useApp();
	const [ state, setState ] = useState( { data: null, done: false } );

	useEffect( () => {
		let open = true;
		request( boot, route, { query } ).then(
			( data ) =>
				open &&
				setState( { data: fits( data ) ? data : null, done: true } ),
			// The part draws its fallback; the screen that owns the data shows the error.
			() => open && setState( { data: null, done: true } )
		);

		return () => {
			open = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- read once.
	}, [ boot, route ] );

	return state;
}

/**
 * Reads a route once when the part opens.
 *
 * @param {string}   route Route path.
 * @param {Function} fits  True when the answer has the shape the part needs.
 * @param {Object}   query Query arguments.
 * @return {Object|null} The answer, or null while loading or when it failed.
 */
export default function useRead( route, fits, query ) {
	return useReadState( route, fits, query ).data;
}
