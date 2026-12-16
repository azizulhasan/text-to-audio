/**
 * Voice › Voice: the live preview column (TTS-347, item 9). It shows the
 * player with its saved look and the engine, language, voice and speed on
 * screen, so a change is seen before it is saved. It plays nothing itself:
 * the form has the sample button.
 */
import { __ } from '@wordpress/i18n';

import { Facts, PreviewColumn } from '../shell/parts';
import PlayerPicture, { AudioPlayerPicture } from '../shell/PlayerPicture';
import useRead from '../shell/use-read';
import { engineWords } from './VoiceChoice';

/**
 * The speed as people say it: "1×", "1.25×".
 *
 * @param {number} rate The speech rate.
 * @return {string} The speed.
 */
export function speedText( rate ) {
	const value = Number( rate );

	return ( Number.isFinite( value ) && value > 0 ? value : 1 ) + '×';
}

/**
 * The column.
 *
 * @param {Object}  props
 * @param {Object}  props.values The voice form's values on screen.
 * @param {boolean} props.dirty  Whether they differ from the saved ones.
 * @return {*} The preview.
 */
export default function VoicePreview( { values, dirty } ) {
	const look = useRead(
		'tta/v1/look',
		( data ) => !! data && typeof data.background === 'string'
	);
	const player =
		( values.players || [] ).find(
			( item ) => item.id === values.player_id
		) || {};
	const engine = player.id
		? engineWords( player, values.natural_player_id, true ).title
		: '';

	let note = player.stores_audio
		? __(
				'Saved as an MP3 the first time a post is played, so every visitor hears the same voice.',
				'text-to-audio'
		  )
		: __(
				'Each visitor’s own device reads it, so the voice can sound different from one device to the next.',
				'text-to-audio'
		  );
	if ( dirty ) {
		note += ' ' + __( 'Visitors hear it after you save.', 'text-to-audio' );
	}

	return (
		<PreviewColumn
			title={ __( 'Sample', 'text-to-audio' ) }
			label={ __( 'Sample of the voice', 'text-to-audio' ) }
			note={ note }
		>
			<div className="atlasvoice-preview-page">
				{ /* The player of the engine on screen: an engine that saves
				   audio plays it in the MP3 player, the others in the button. */ }
				{ look && player.stores_audio && (
					<AudioPlayerPicture
						look={ look }
						voice={ engine }
						label={ __(
							'The audio player with its saved look',
							'text-to-audio'
						) }
					/>
				) }
				{ look && ! player.stores_audio && (
					<PlayerPicture
						values={ look }
						label={ __(
							'Your player with its saved look',
							'text-to-audio'
						) }
					/>
				) }
				{ ! look && (
					<div
						className="atlasvoice-preview-player"
						aria-hidden="true"
					>
						<span>▶</span>
						{ __( 'Listen', 'text-to-audio' ) }
					</div>
				) }
				<p>
					{ __(
						'The old mill stands by the river, as it has for two hundred years.',
						'text-to-audio'
					) }
				</p>
			</div>
			<Facts
				rows={ [
					[ __( 'Engine', 'text-to-audio' ), engine ],
					[
						__( 'Language', 'text-to-audio' ),
						values.language || '',
					],
					[
						__( 'Voice', 'text-to-audio' ),
						values.voice ||
							__( 'The language’s own voice', 'text-to-audio' ),
					],
					[
						__( 'Speed', 'text-to-audio' ),
						speedText( values.rate ),
					],
				] }
			/>
		</PreviewColumn>
	);
}
