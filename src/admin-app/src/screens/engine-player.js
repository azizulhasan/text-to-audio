/**
 * TTS-347 (owner review 2026-12-16): every picture of the player (Home,
 * Player › Look, Voice's sample, the setup's Look step) draws the player
 * visitors get with the chosen engine. Before this, Home and Player › Look
 * always drew the Listen button, even for an engine that plays an MP3.
 */
import { __ } from '@wordpress/i18n';

import PlayerPicture, { AudioPlayerPicture } from '../shell/PlayerPicture';
import { useReadState } from '../shell/use-read';
import { engineWords } from './VoiceChoice';

/** The route with the saved voice and every player. */
export const VOICE_ROUTE = 'tta/v1/voice';

/**
 * Which player visitors get with an engine.
 *
 * @param {Object|null} player A player of tta/v1/voice.
 * @return {'mp3'|'bar'|'button'} The MP3 player, the Pro player for the
 *                                browser voice, or the Listen button.
 */
export function playerKind( player ) {
	if ( player && player.stores_audio ) {
		return 'mp3';
	}

	return player && player.pro ? 'bar' : 'button';
}

/**
 * The engine's name in pictures, e.g. "AtlasVoice Cloud".
 *
 * @param {Object|null} player    A player of tta/v1/voice.
 * @param {number}      naturalId The id of AtlasVoice TTS.
 * @return {string} The name, or '' without a player.
 */
export function playerName( player, naturalId ) {
	return player && player.id
		? engineWords( player, naturalId, true ).title
		: '';
}

/**
 * The saved voice: the chosen player and the list to pick a preview from.
 *
 * @return {{player: Object|null, players: Object[], naturalId: number, done: boolean}} `player` is null while loading or when the read failed; `done` says which.
 */
export function useSavedPlayer() {
	const { data: choice, done } = useReadState(
		VOICE_ROUTE,
		( data ) => !! data && Array.isArray( data.players )
	);
	if ( ! choice ) {
		return { player: null, players: [], naturalId: 0, done };
	}

	return {
		done,
		players: choice.players,
		naturalId: choice.natural_player_id,
		player:
			choice.players.find( ( item ) => item.id === choice.player_id ) ||
			null,
	};
}

/**
 * The picture of the player an engine gives visitors.
 *
 * @param {Object}      props
 * @param {Object}      props.look      The look (tta/v1/look, or the one on screen).
 * @param {Object|null} props.player    A player of tta/v1/voice.
 * @param {number}      props.naturalId The id of AtlasVoice TTS.
 * @param {string}      props.name      The engine's name, when it is known already (Home).
 * @param {string}      props.label     What a screen reader hears.
 * @param {boolean}     props.hover     Draw the hover colours.
 * @param {Object}      props.rest      Focus and pointer handlers, tabIndex.
 * @return {*} The picture.
 */
export function EnginePicture( {
	look,
	player,
	naturalId,
	name = '',
	label,
	hover = false,
	...rest
} ) {
	const kind = playerKind( player );
	if ( kind === 'button' ) {
		return (
			<PlayerPicture
				values={ look }
				hover={ hover }
				label={ label }
				{ ...rest }
			/>
		);
	}

	return (
		<AudioPlayerPicture
			look={ look }
			hover={ hover }
			label={ label }
			download={ kind === 'mp3' }
			voice={
				kind === 'mp3'
					? name || playerName( player, naturalId )
					: __( 'Browser voice', 'text-to-audio' )
			}
			{ ...rest }
		/>
	);
}
