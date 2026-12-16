/**
 * TTS-347 (owner review, 2026-12-16): every engine says whether it can be
 * used, the setup's Look step and the Voice sample show the player of the
 * chosen engine, and the Done step says when AtlasMCP is already active.
 */
import '@testing-library/jest-dom';
import { act, fireEvent, screen } from '@testing-library/react';

import { renderWithApp } from '../test-utils';
import VoiceChoice, { engineStatus, providerLabel } from './VoiceChoice';
import VoicePreview from './VoicePreview';
import { AtlasmcpInstalled, SetupLookPreview } from './Setup';

const OWN = [
	{ id: 4, name: 'Google Cloud TTS', kind: 'own', account: 'connected' },
	{ id: 5, name: 'ChatGPT TTS', kind: 'own', account: 'missing' },
	{ id: 6, name: 'ElevenLabs TTS', kind: 'own', account: 'connected' },
];
const CONTEXT = { natural: 3, connected: false, pending: false, own: OWN };

const PLAYERS = [
	{ id: 1, name: 'Default', pro: false, stores_audio: false },
	{ id: 3, name: 'AtlasVoice TTS', pro: false, stores_audio: true },
	{ id: 2, name: 'Default Pro', pro: true, stores_audio: false },
	...OWN.map( ( p ) => ( { ...p, pro: true, stores_audio: true } ) ),
	{
		id: 7,
		name: 'AtlasVoice Cloud',
		pro: true,
		stores_audio: true,
		kind: 'cloud',
	},
];

const LOOK = { background: '#184c53', text: '#ffffff', radius: 8 };

/**
 * Answers the site's routes.
 *
 * @param {Object} routes Route part => body.
 */
function fakeSite( routes ) {
	window.fetch = jest.fn( ( url ) => {
		const key = Object.keys( routes ).find( ( k ) => url.includes( k ) );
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

describe( 'engineStatus', () => {
	it( 'counts the providers whose key works on the own-account tile', () => {
		expect(
			engineStatus( { ...OWN[ 0 ], group: 'own' }, CONTEXT )
		).toEqual( { tone: 'ok', text: '2 of 3 connected' } );
		expect(
			engineStatus(
				{ ...OWN[ 0 ], group: 'own' },
				{
					...CONTEXT,
					own: [ { ...OWN[ 1 ] } ],
				}
			)
		).toEqual( { tone: 'warn', text: '0 of 1 connected' } );
	} );

	it( 'says Not connected for AtlasVoice TTS before it is connected, and Not approved yet while it waits', () => {
		const tts = { id: 3, stores_audio: true };
		expect( engineStatus( tts, CONTEXT ).text ).toBe( 'Not connected' );
		expect(
			engineStatus( tts, { ...CONTEXT, connected: true } ).text
		).toBe( 'Connected' );
		expect(
			engineStatus( tts, { ...CONTEXT, connected: true, pending: true } )
				.text
		).toBe( 'Not approved yet' );
	} );

	it( 'says AtlasVoice Cloud is in the licence until the site is connected', () => {
		const cloud = { id: 7, kind: 'cloud', stores_audio: true };
		expect( engineStatus( cloud, CONTEXT ).text ).toBe( 'In your licence' );
		expect(
			engineStatus( cloud, { ...CONTEXT, connected: true } ).text
		).toBe( 'Connected' );
	} );

	it( 'follows what the extension says about a provider', () => {
		expect( engineStatus( OWN[ 0 ], CONTEXT ).text ).toBe( 'Connected' );
		expect( engineStatus( OWN[ 1 ], CONTEXT ) ).toEqual( {
			tone: 'warn',
			text: 'Not connected',
		} );
	} );

	it( 'says a browser player needs no account, and says nothing when nothing is known', () => {
		expect( engineStatus( PLAYERS[ 2 ], CONTEXT ) ).toEqual( {
			tone: '',
			text: 'No account needed',
		} );
		expect(
			engineStatus( { id: 9, stores_audio: true }, CONTEXT )
		).toBeNull();
	} );
} );

describe( 'providerLabel', () => {
	it( 'names the provider with whether its key works', () => {
		expect( providerLabel( OWN[ 0 ] ) ).toBe(
			'Google Cloud TTS · Connected'
		);
		expect( providerLabel( OWN[ 1 ] ) ).toBe(
			'ChatGPT TTS · Not connected'
		);
		expect( providerLabel( { name: 'Piper' } ) ).toBe( 'Piper' );
	} );
} );

describe( 'the setup voice step with your own provider', () => {
	const form = ( playerId ) => {
		const values = {
			player_id: playerId,
			natural_player_id: 3,
			language: 'en',
			voice: '',
			rate: 1,
			volume: 1,
			pitch: 1,
			players: PLAYERS,
		};
		return { values, set: jest.fn(), saved: values };
	};

	it( 'lists each provider with its status and says how to add a missing key', async () => {
		const { context } = renderWithApp(
			<VoiceChoice form={ form( 5 ) } connected={ false } inSetup />
		);

		const list = screen.getByRole( 'combobox', { name: 'Provider' } );
		expect(
			Array.from( list.options ).map( ( option ) => option.textContent )
		).toEqual( [
			'Google Cloud TTS · Connected',
			'ChatGPT TTS · Not connected',
			'ElevenLabs TTS · Connected',
		] );
		// The notice is also spoken, so the words are on the page twice.
		expect(
			screen.getAllByText(
				'ChatGPT TTS is not connected yet. Add its key in Your own provider to use it.'
			).length
		).toBeGreaterThan( 0 );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add the key' } )
		);
		expect( context.go ).toHaveBeenCalledWith( 'voice:providers' );
	} );

	it( 'says a provider with a working key is connected', () => {
		renderWithApp(
			<VoiceChoice form={ form( 4 ) } connected={ false } inSetup />
		);

		// The notice is also spoken, so the words are on the page twice.
		expect(
			screen.getAllByText(
				'Google Cloud TTS is connected. The key works; they bill you directly.'
			).length
		).toBeGreaterThan( 0 );
	} );
} );

describe( 'the player a preview shows', () => {
	it( 'shows the MP3 player in the Look step when the chosen engine saves audio', async () => {
		fakeSite( {
			'tta/v1/voice': {
				player_id: 7,
				natural_player_id: 3,
				players: PLAYERS,
			},
		} );
		renderWithApp( <SetupLookPreview draft={ LOOK } /> );

		expect(
			await screen.findByText(
				'Your player for AtlasVoice Cloud. It follows the voice you chose in the Voice step.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Listen to this article' )
		).toBeInTheDocument();
	} );

	it( 'shows the Listen button in the Look step for the browser voice', async () => {
		fakeSite( {
			'tta/v1/voice': {
				player_id: 1,
				natural_player_id: 3,
				players: PLAYERS,
			},
		} );
		renderWithApp( <SetupLookPreview draft={ LOOK } /> );

		await screen.findByText( /It follows the voice you chose/ );
		expect( screen.getByText( 'Listen' ) ).toBeInTheDocument();
		expect(
			screen.queryByText( 'Listen to this article' )
		).not.toBeInTheDocument();
	} );

	it( 'shows the MP3 player in the Voice sample for an engine that saves audio', async () => {
		fakeSite( {
			'tta/v1/look': { ...LOOK, width: 100 },
			'tta/v1/words': {},
		} );
		renderWithApp(
			<VoicePreview
				values={ {
					player_id: 4,
					natural_player_id: 3,
					players: PLAYERS,
					rate: 1,
				} }
				dirty={ false }
			/>
		);

		expect(
			await screen.findByRole( 'img', {
				name: 'The audio player with its saved look',
			} )
		).toHaveTextContent( 'Google Cloud TTS' );
	} );

	it( 'shows the button in the Voice sample for a browser player', async () => {
		fakeSite( {
			'tta/v1/look': { ...LOOK, width: 100 },
			'tta/v1/words': {},
		} );
		renderWithApp(
			<VoicePreview
				values={ {
					player_id: 1,
					natural_player_id: 3,
					players: PLAYERS,
					rate: 1,
				} }
				dirty={ false }
			/>
		);

		expect(
			await screen.findByRole( 'img', {
				name: 'Your player with its saved look',
			} )
		).toBeInTheDocument();
		await act( async () => {} );
	} );
} );

describe( 'the Done step on a site where AtlasMCP is active', () => {
	it( 'says it is installed and links to its Connections screen', () => {
		renderWithApp(
			<AtlasmcpInstalled
				state={ {
					status: 'active',
					connect_url:
						'https://site.test/wp-admin/admin.php?page=ai-workflow-automation-ai-agent-hub&tab=connections',
					wporg_url:
						'https://wordpress.org/plugins/ai-workflow-automation-ai-agent-hub/',
				} }
			/>
		);

		expect(
			screen.getByText( 'AtlasMCP is installed' )
		).toBeInTheDocument();
		expect(
			screen.getByText( /It manages AtlasVoice too/ )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Connect an AI app' } )
		).toHaveAttribute(
			'href',
			'https://site.test/wp-admin/admin.php?page=ai-workflow-automation-ai-agent-hub&tab=connections'
		);
	} );
} );
