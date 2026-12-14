/**
 * The screens of AtlasVoice in WordPress's command palette (Ctrl+K, TTS-347).
 *
 * The palette belongs to WordPress (the core/commands store); AtlasVoice
 * only adds its screens to it while the app is open, from the same list as
 * the search box, and takes them out again when the app closes.
 */
import { sprintf, __ } from '@wordpress/i18n';

import { searchIndex } from './Search';

/**
 * The commands for this site.
 *
 * @param {Object}  site
 * @param {boolean} site.isPro         Whether Pro is active.
 * @param {boolean} site.setupFinished Whether the setup is finished.
 * @return {Array<{name: string, label: string, route: string}>} The commands.
 */
export function commandList( { isPro, setupFinished } ) {
	return searchIndex( { isPro, setupFinished, live: false } ).screens.map(
		( item ) => ( {
			name: 'atlasvoice/' + item.route,
			label: sprintf(
				/* translators: %s: a screen of AtlasVoice, e.g. "Voice › Pronunciation". */
				__( 'AtlasVoice: %s', 'text-to-audio' ),
				item.label
			),
			route: item.route,
		} )
	);
}

/**
 * Adds the commands to the palette, when WordPress has one.
 *
 * @param {Function} go   Opens a route of the app.
 * @param {Object}   site { isPro, setupFinished }.
 * @return {Function} Takes them out again.
 */
export function registerCommands( go, site ) {
	const store = window.wp?.data?.dispatch?.( 'core/commands' );
	if ( ! store || typeof store.registerCommand !== 'function' ) {
		return () => {};
	}

	const list = commandList( site );
	list.forEach( ( command ) =>
		store.registerCommand( {
			name: command.name,
			label: command.label,
			callback: ( { close } ) => {
				close();
				go( command.route );
			},
		} )
	);

	return () =>
		list.forEach( ( command ) => store.unregisterCommand( command.name ) );
}
