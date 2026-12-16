/**
 * TTS-347 (owner review 2026-12-16): Home's "Your player" and Player › Look
 * drew the Listen button whatever the engine. They now draw the player
 * visitors get with the saved engine, and Player › Look says when another
 * player is only previewed.
 */
import '@testing-library/jest-dom';
import { fireEvent, screen } from '@testing-library/react';

import { renderWithApp } from '../test-utils';
import { playerKind } from './engine-player';
import { PlayerCard } from './HomeCards';
import { Preview } from './PlayerLook';

const LOOK = {
	background: '#184c53',
	text: '#ffffff',
	hover_background: '#0e3338',
	hover_text: '#ffffff',
	radius: 8,
	width: 100,
	height: 48,
	font_size: 16,
	border: 0,
	border_color: '#000000',
	margin_top: 0,
	margin_bottom: 0,
	margin_left: 0,
	margin_right: 0,
};

const PLAYERS = [
	{ id: 1, name: 'Default', pro: false, stores_audio: false },
	{ id: 2, name: 'Default Pro', pro: true, stores_audio: false },
	{ id: 3, name: 'AtlasVoice TTS', pro: false, stores_audio: true },
	{ id: 5, name: 'ChatGPT TTS', pro: true, stores_audio: true, kind: 'own' },
	{
		id: 7,
		name: 'AtlasVoice Cloud',
		pro: true,
		stores_audio: true,
		kind: 'cloud',
	},
];

/**
 * Answers the site's routes.
 *
 * @param {Object} routes Route part => body.
 */
function fakeSite( routes ) {
	window.fetch = jest.fn( ( url ) => {
		const key = Object.keys( routes ).find( ( k ) =>
			String( url ).endsWith( k )
		);
		return Promise.resolve( {
			ok: !! key,
			status: key ? 200 : 404,
			json: async () => ( key ? routes[ key ] : { message: 'nope' } ),
		} );
	} );
}

afterEach( () => {
	delete window.fetch;
} );

describe( 'playerKind', () => {
	it( 'gives the MP3 player to engines that save audio, the Pro bar to Default Pro, the button to Default', () => {
		expect( playerKind( PLAYERS[ 4 ] ) ).toBe( 'mp3' );
		expect( playerKind( PLAYERS[ 3 ] ) ).toBe( 'mp3' );
		expect( playerKind( PLAYERS[ 1 ] ) ).toBe( 'bar' );
		expect( playerKind( PLAYERS[ 0 ] ) ).toBe( 'button' );
		expect( playerKind( null ) ).toBe( 'button' );
	} );
} );

describe( 'Home’s player card', () => {
	it( 'draws the MP3 player of the saved engine and names it', async () => {
		fakeSite( { 'tta/v1/look': LOOK } );
		renderWithApp(
			<PlayerCard
				voice={ {
					player_id: 5,
					engine: 'ChatGPT TTS',
					stores_audio: true,
					pro: true,
				} }
			/>
		);

		const player = await screen.findByRole( 'img', {
			name: 'Your player with its saved look',
		} );
		expect( player ).toHaveClass( 'atlasvoice-audio-player' );
		expect( player ).toHaveTextContent( 'Listen to this article' );
		expect( player ).toHaveTextContent( 'ChatGPT TTS' );
		expect(
			screen.getByText(
				'Your player for ChatGPT TTS. It follows the voice you chose in Voice.'
			)
		).toBeInTheDocument();
	} );

	it( 'draws the Pro bar without a download for Default Pro', async () => {
		fakeSite( { 'tta/v1/look': LOOK } );
		renderWithApp(
			<PlayerCard
				voice={ {
					player_id: 2,
					engine: 'Default Pro',
					stores_audio: false,
					pro: true,
				} }
			/>
		);

		const player = await screen.findByRole( 'img', {
			name: 'Your player with its saved look',
		} );
		expect( player ).toHaveTextContent( 'Browser voice' );
		expect( player ).not.toHaveTextContent( '↓' );
	} );

	it( 'draws the Listen button for the browser voice', async () => {
		fakeSite( { 'tta/v1/look': LOOK } );
		renderWithApp(
			<PlayerCard
				voice={ {
					player_id: 1,
					engine: 'Default',
					stores_audio: false,
					pro: false,
				} }
			/>
		);

		const player = await screen.findByRole( 'img', {
			name: 'Your player with its saved look',
		} );
		expect( player ).toHaveClass( 'atlasvoice-look-player' );
	} );
} );

describe( 'Player › Look’s preview', () => {
	it( 'opens on the saved engine’s player and says when another one is only previewed', async () => {
		fakeSite( {
			'tta/v1/voice': {
				player_id: 7,
				natural_player_id: 3,
				players: PLAYERS,
			},
			'tta/v1/words': { show_icon: true, applies: false },
		} );
		renderWithApp( <Preview values={ LOOK } /> );

		const list = await screen.findByRole( 'combobox', { name: 'Player' } );
		expect( list.options[ list.selectedIndex ].textContent ).toBe(
			'AtlasVoice Cloud (your player)'
		);
		expect(
			screen.getByRole( 'img', { name: 'The player with this look' } )
		).toHaveTextContent( 'AtlasVoice Cloud' );
		expect(
			document.querySelector( '.components-notice' )
		).not.toBeInTheDocument();

		fireEvent.change( list, { target: { value: '1' } } );
		expect(
			screen.getAllByText(
				'Only a preview. Your visitors get the player of the voice you chose in Voice.'
			).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getByRole( 'img', { name: 'The player with this look' } )
		).toHaveClass( 'atlasvoice-look-player' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Show my player' } )
		);
		expect( list.options[ list.selectedIndex ].textContent ).toBe(
			'AtlasVoice Cloud (your player)'
		);
		expect(
			document.querySelector( '.components-notice' )
		).not.toBeInTheDocument();
	} );
} );

// Owner review 2026-12-16: at phone width Player › Look drew the Listen
// button for an AtlasVoice Cloud site, because the preview drew before the
// saved engine was known. It now waits, and falls back only when the read fails.
describe( 'Player › Look’s preview while the voice loads', () => {
	it( 'draws no player until the saved engine is known', async () => {
		window.fetch = jest.fn( () => new Promise( () => {} ) );
		renderWithApp( <Preview values={ LOOK } /> );

		expect(
			screen.queryByRole( 'img', { name: 'The player with this look' } )
		).not.toBeInTheDocument();
	} );

	it( 'draws the Listen button when the voice cannot be read', async () => {
		fakeSite( {} );
		renderWithApp( <Preview values={ LOOK } /> );

		expect(
			await screen.findByRole( 'img', {
				name: 'The player with this look',
			} )
		).toHaveClass( 'atlasvoice-look-player' );
	} );
} );
