/**
 * Opens the on-page picker of Page areas on the newest post (TTS-347): used
 * by the screen and by its main action in the header.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useState } from '@wordpress/element';

import { request } from '../api';
import { useApp } from '../app-context';

/** Asks the site for a post to open the picker on. */
export const PICKER_ROUTE = 'tta/v1/step-rail/sample-url?scope=global';

/**
 * @return {Object} { opening, openPicker }.
 */
export default function usePicker() {
	const { boot, notify } = useApp();
	const [ opening, setOpening ] = useState( false );

	const openPicker = async () => {
		setOpening( true );
		try {
			const sample = await request( boot, PICKER_ROUTE );
			if ( sample && sample.url ) {
				window.open( sample.url, '_blank', 'noopener' );
			} else {
				notify(
					( sample && sample.reason ) ||
						__(
							'There is no published post to open the picker on.',
							'text-to-audio'
						),
					'error'
				);
			}
		} catch ( error ) {
			notify(
				sprintf(
					/* translators: %s: error message from the site. */
					__( 'The picker could not be opened: %s', 'text-to-audio' ),
					error.message
				),
				'error'
			);
		}
		setOpening( false );
	};

	return { opening, openPicker };
}
