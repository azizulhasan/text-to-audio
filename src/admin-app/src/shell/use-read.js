/**
 * Reads a route once, for a card or a preview that only shows data: a slow
 * or failing read never holds back the screen around it.
 */
import { useEffect, useState } from '@wordpress/element';

import { request } from '../api';
import { useApp } from '../app-context';

/**
 * Reads a route once when the part opens.
 *
 * @param {string}   route Route path.
 * @param {Function} fits  True when the answer has the shape the part needs.
 * @param {Object}   query Query arguments.
 * @return {Object|null} The answer, or null while loading or when it failed.
 */
export default function useRead( route, fits, query ) {
	const { boot } = useApp();
	const [ answer, setAnswer ] = useState( null );

	useEffect( () => {
		let open = true;
		request( boot, route, { query } ).then(
			( data ) => open && fits( data ) && setAnswer( data ),
			// The part stays out; the screen that owns the data shows the error.
			() => {}
		);

		return () => {
			open = false;
		};
		// eslint-disable-next-line react-hooks/exhaustive-deps -- read once.
	}, [ boot, route ] );

	return answer;
}
