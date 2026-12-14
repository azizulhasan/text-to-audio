/**
 * The keys of AtlasVoice, from the help menu (TTS-347).
 */
import { __ } from '@wordpress/i18n';
import { Modal } from '@wordpress/components';

/**
 * @param {Object}   props
 * @param {Function} props.onClose Closes the window.
 * @return {*} The window.
 */
export default function KeyboardShortcuts( { onClose } ) {
	const keys = [
		[ '/', __( 'Search AtlasVoice', 'text-to-audio' ) ],
		[
			'Ctrl + K',
			__(
				'Open the WordPress command palette, with every AtlasVoice screen',
				'text-to-audio'
			),
		],
		[ '↑ ↓', __( 'Move through the search results', 'text-to-audio' ) ],
		[ 'Enter', __( 'Open the result or the menu item', 'text-to-audio' ) ],
		[ 'Esc', __( 'Close a drawer, window or list', 'text-to-audio' ) ],
	];

	return (
		<Modal
			title={ __( 'Keyboard shortcuts', 'text-to-audio' ) }
			onRequestClose={ onClose }
			size="medium"
		>
			<dl className="atlasvoice-keys">
				{ keys.map( ( [ key, what ] ) => (
					<div key={ key } className="atlasvoice-keys-row">
						<dt>
							<kbd>{ key }</kbd>
						</dt>
						<dd>{ what }</dd>
					</div>
				) ) }
			</dl>
		</Modal>
	);
}
