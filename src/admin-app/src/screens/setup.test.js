import '@testing-library/jest-dom';
import {
	cleanup,
	act,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { addFilter, removeFilter } from '@wordpress/hooks';
import { axe, toHaveNoViolations } from 'jest-axe';

import { renderWithApp } from '../test-utils';
import { getScreenComponent } from './registry';
import Setup, { shownSteps, stepNames } from './Setup';

expect.extend( toHaveNoViolations );

const SAMPLE = {
	id: 12,
	title: 'The old mill',
	text: 'The old mill. It stood by the river.',
	url: 'https://example.com/the-old-mill/',
	language: 'en-GB',
};

/** What a new site answers on each route the wizard uses. */
const SITE = {
	setup: {
		finished: false,
		mode: 'staging',
		steps: [ 'hear', 'where', 'voice', 'look', 'live' ],
		voice: 'Default',
		stores_audio: false,
		sample: SAMPLE,
		links: {
			demo: 'https://atlasaidev.com/plugins/text-to-speech-pro/demo/?utm_content=setup_demo',
			designs:
				'https://atlasaidev.com/plugins/text-to-speech-pro/demo/?utm_content=setup_designs',
		},
		atlasmcp: {
			status: 'active',
			can_add: false,
			wporg_url:
				'https://wordpress.org/plugins/ai-workflow-automation-ai-agent-hub/',
		},
	},
	// Voice › Voice's routes, which the voice step uses.
	voice: {
		player_id: 1,
		language: 'en-GB',
		voice: '',
		rate: 1,
		volume: 1,
		pitch: 1,
		connected: false,
		natural_player_id: 3,
		site_language: 'en-GB',
		players: [
			{ id: 1, name: 'Default', pro: false, stores_audio: false },
			{ id: 3, name: 'AtlasVoice TTS', pro: false, stores_audio: true },
		],
	},
	connection: {
		connected: false,
		pending_approval: false,
		key_revoked: false,
		license_not_on_site: false,
		license_seats_full: false,
		email: 'admin@site.test',
		key_prefix: '',
		plan: '',
		diagnostics: { offer: false, items: [] },
		links: {
			terms: 'https://atlasaidev.com/terms-and-conditions/',
			privacy: 'https://atlasaidev.com/privacy-policy/',
			dashboard: 'https://app.atlasvoice.cloud/',
		},
	},
	where: {
		post_types: [ 'post' ],
		choices: {
			post_types: [
				{ id: 'post', name: 'Posts' },
				{ id: 'page', name: 'Pages' },
			],
		},
	},
	look: { background: '#ffffff', text: '#000000', radius: 10, height: 50 },
	tracking: { count_plays: false, listener_location: false, posts: [] },
};

/**
 * A stand-in for the site. A POST merges what was sent into the route's
 * answer; finishing sets the mode that was asked for.
 *
 * @param {Object} overrides        Answers to replace, by route name.
 * @param {Object} options
 * @param {string} options.failPost Name of a route whose save is refused.
 * @param {string} options.failGet  Name of a route whose load is refused.
 * @return {Object} { sent }: every POST as [ route, body ].
 */
function fakeSite( overrides = {}, { failPost, failGet } = {} ) {
	const site = { sent: [], state: { ...SITE, ...overrides } };
	const reply = ( body, ok = true, status = 200 ) =>
		Promise.resolve( { ok, status, json: async () => body } );

	window.fetch = jest.fn( ( url, options = {} ) => {
		const path = String( url ).split( 'tta/v1/' )[ 1 ].split( '?' )[ 0 ];
		let name = path.split( '/' )[ 0 ];
		if ( path === 'cloud/connection' ) {
			name = 'connection';
		}

		if ( options.method === 'POST' ) {
			const body = options.body ? JSON.parse( options.body ) : {};
			if ( failPost === name ) {
				return reply(
					{ message: 'The database is away.' },
					false,
					500
				);
			}
			site.sent.push( [ path, body ] );
			if ( path === 'setup/atlasmcp' ) {
				if ( failPost === 'atlasmcp' ) {
					site.sent.pop();

					return reply(
						{ message: 'WordPress.org is away.' },
						false,
						500
					);
				}
				site.state.setup = {
					...site.state.setup,
					atlasmcp: {
						...site.state.setup.atlasmcp,
						status: 'active',
					},
				};

				return reply( site.state.setup.atlasmcp );
			}
			if ( path === 'setup/finish' ) {
				site.state.setup = {
					...site.state.setup,
					finished: true,
					mode: body.go_live ? 'production' : 'staging',
				};

				return reply( site.state.setup );
			}
			site.state[ name ] = { ...site.state[ name ], ...body };

			return reply( site.state[ name ] );
		}

		if ( failGet === name ) {
			return reply( { message: 'Not now.' }, false, 500 );
		}

		return reply( site.state[ name ] );
	} );

	return site;
}

/** A stand-in for the browser's own voice. */
function fakeVoice() {
	const voice = { spoken: [], cancel: jest.fn() };
	voice.speak = jest.fn( ( words ) => voice.spoken.push( words ) );
	window.speechSynthesis = voice;
	window.SpeechSynthesisUtterance = function Utterance( text ) {
		this.text = text;
	};

	return voice;
}

const next = () => screen.getByRole( 'button', { name: 'Continue' } );

/** A site with AtlasVoice Pro: several content types, no Pro prompts. */
const PRO = { boot: { isPro: true } };
const stepTitle = ( name ) => screen.findByRole( 'heading', { name } );

/**
 * Presses Continue until a step is open.
 *
 * @param {string}  name     The heading of the step to reach.
 * @param {Object}  opts
 * @param {boolean} opts.pro The site has Pro: no "Hear the difference" step.
 */
async function goTo( name, { pro = false } = {} ) {
	const order = [
		'Here is your newest post, read aloud',
		'Where should people be able to listen?',
		'How should your posts sound?',
		...( pro ? [] : [ 'Hear the difference' ] ),
		'Make it look like your site',
		'Check it, then go live',
	];
	await stepTitle( order[ 0 ] );
	for ( let i = 0; i < order.indexOf( name ); i++ ) {
		await waitFor( () => expect( next() ).toBeEnabled() );
		fireEvent.click( next() );
		await stepTitle( order[ i + 1 ] );
	}
	await waitFor( () =>
		expect( screen.queryByText( 'Loading…' ) ).not.toBeInTheDocument()
	);
}

describe( 'Setup', () => {
	afterEach( () => {
		delete window.speechSynthesis;
		delete window.SpeechSynthesisUtterance;
	} );

	it( 'is the screen of the route setup', () => {
		expect( getScreenComponent( 'setup' ) ).toBeTruthy();
	} );

	it( 'opens on the first step and lists every step', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );

		await stepTitle( 'Here is your newest post, read aloud' );
		expect( screen.getByText( 'Step 1 of 7' ) ).toBeInTheDocument();

		const steps = screen.getByRole( 'navigation', {
			name: 'Setup steps',
		} );
		expect(
			within( steps )
				.getAllByRole( 'button' )
				.map( ( button ) => button.textContent )
		).toEqual( [
			'1Hear it',
			'2Where',
			'3Voice',
			'4Hear the difference',
			'5Look',
			'6Check and go live',
			'7Done',
		] );
		expect(
			within( steps ).getByRole( 'button', { name: /Hear it/ } )
		).toHaveAttribute( 'aria-current', 'step' );
		// A later step opens with Continue only, never by a jump.
		expect(
			within( steps ).getByRole( 'button', { name: /Look/ } )
		).toBeDisabled();
	} );

	it( 'reads the newest post with the browser’s own voice, in the site’s language', async () => {
		const site = fakeSite();
		const voice = fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Play my newest post' } )
		);

		expect( voice.spoken ).toHaveLength( 1 );
		expect( voice.spoken[ 0 ].text ).toBe( SAMPLE.text );
		expect( voice.spoken[ 0 ].lang ).toBe( 'en-GB' );
		expect(
			screen.getByRole( 'button', { name: 'Stop' } )
		).toBeInTheDocument();

		act( () => voice.spoken[ 0 ].onend() );
		expect(
			screen.getByRole( 'button', { name: 'Play it again' } )
		).toBeInTheDocument();
		// Nothing left the site.
		expect( site.sent ).toEqual( [] );
	} );

	it( 'stops the voice when the step is left', async () => {
		fakeSite();
		const voice = fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Play my newest post' } )
		);
		voice.cancel.mockClear();
		fireEvent.click( next() );

		await stepTitle( 'Where should people be able to listen?' );
		expect( voice.cancel ).toHaveBeenCalled();
	} );

	it( 'lets a browser without a voice continue', async () => {
		fakeSite();
		const { container } = renderWithApp( <Setup />, { hash: '#/setup' } );

		await stepTitle( 'Here is your newest post, read aloud' );
		// A notice is also read out, so look inside the screen only.
		expect( container ).toHaveTextContent(
			'This browser has no built-in voice'
		);
		expect(
			screen.queryByRole( 'button', { name: 'Play my newest post' } )
		).not.toBeInTheDocument();
		expect( next() ).toBeEnabled();
	} );

	it( 'says so when the site has no post yet, and continues', async () => {
		fakeSite( { setup: { ...SITE.setup, sample: null } } );
		fakeVoice();
		const { container } = renderWithApp( <Setup />, { hash: '#/setup' } );

		await stepTitle( 'Here is your newest post, read aloud' );
		expect( container ).toHaveTextContent(
			'There is no published post to read yet.'
		);
		expect( next() ).toBeEnabled();
	} );

	it( 'with Pro: saves the chosen content types when Continue is pressed, not before', async () => {
		const site = fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup', ...PRO } );
		await goTo( 'Where should people be able to listen?', {
			pro: true,
		} );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Pages' } ) );
		expect( site.sent ).toEqual( [] );

		fireEvent.click( next() );
		await stepTitle( 'How should your posts sound?' );

		expect( site.sent ).toEqual( [
			[ 'where', { post_types: [ 'post', 'page' ] } ],
		] );
	} );

	it( 'sends nothing for a step that was not changed', async () => {
		const site = fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );

		await goTo( 'Make it look like your site' );

		expect( site.sent ).toEqual( [] );
	} );

	it( 'with Pro: does not continue without a content type, and says why', async () => {
		const site = fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup', ...PRO } );
		await goTo( 'Where should people be able to listen?', {
			pro: true,
		} );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Posts' } ) );

		expect( next() ).toBeDisabled();
		expect(
			screen.getByText( 'Choose at least one content type' )
		).toBeInTheDocument();
		expect( site.sent ).toEqual( [] );
	} );

	// Owner 2026-12-15: the voice is chosen inside the setup, as in the
	// classic wizard, not on the Voice screen.
	it( 'chooses the voice in the setup and saves it when Continue is pressed', async () => {
		const site = fakeSite();
		const browser = fakeVoice();
		browser.getVoices = () => [
			{ name: 'Daniel', lang: 'en-GB' },
			{ name: 'Samantha', lang: 'en-US' },
		];
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'How should your posts sound?' );

		const engines = await screen.findByRole( 'group', {
			name: 'What makes the sound',
		} );
		expect(
			within( engines ).getByText( 'Browser voice' )
		).toBeInTheDocument();
		expect(
			within( engines ).getByText( 'AtlasVoice TTS' )
		).toBeInTheDocument();
		// The browser voice needs no connection, so no card asks for one.
		expect(
			screen.queryByRole( 'textbox', { name: 'Email for usage notices' } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Choose another voice' } )
		).not.toBeInTheDocument();

		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Language' } ),
			{
				target: { value: 'en-US' },
			}
		);
		expect( site.sent ).toEqual( [] );

		fireEvent.click( next() );
		await stepTitle( 'Hear the difference' );
		expect( site.sent ).toEqual( [
			[ 'voice', expect.objectContaining( { language: 'en-US' } ) ],
		] );
	} );

	it( 'shows the Pro voices on the voice step without Pro, with the demo page', async () => {
		fakeSite();
		fakeVoice();
		const { context } = renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'How should your posts sound?' );

		expect(
			screen.getByRole( 'heading', { name: 'More voices with Pro' } )
		).toBeInTheDocument();
		const demo = screen.getAllByRole( 'link', {
			name: /Hear them on the demo page/,
		} );
		expect( demo[ 0 ] ).toHaveAttribute( 'href', SITE.setup.links.demo );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'See Pro plans' } )
		);
		expect( context.go ).toHaveBeenCalledWith( 'account:plans' );
		expect( window.sessionStorage.getItem( 'atlasvoice_pro_from' ) ).toBe(
			'setup_voice'
		);
	} );

	it( 'with Pro: no Pro voices card and no "Hear the difference" step', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup', ...PRO } );
		await goTo( 'How should your posts sound?', { pro: true } );

		expect(
			screen.queryByRole( 'heading', { name: 'More voices with Pro' } )
		).not.toBeInTheDocument();
		fireEvent.click( next() );
		await stepTitle( 'Make it look like your site' );
		expect(
			screen.queryByText( /More player designs/ )
		).not.toBeInTheDocument();
	} );

	it( 'lets a site without Pro hear the Pro voices on the demo page', async () => {
		const site = fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Hear the difference' );

		for ( const name of [
			'AtlasVoice Cloud',
			'Google Cloud',
			'ElevenLabs',
		] ) {
			expect(
				screen.getByRole( 'link', {
					name: new RegExp( 'Hear ' + name + ' on the demo page' ),
				} )
			).toHaveAttribute( 'href', SITE.setup.links.demo );
		}
		expect(
			screen.getByRole( 'link', { name: 'Listen on your newest post' } )
		).toHaveAttribute( 'href', SAMPLE.url );

		fireEvent.click( next() );
		await stepTitle( 'Make it look like your site' );
		expect( site.sent ).toEqual( [] );
	} );

	// A Free site that was set to several content types keeps them all when
	// its owner only presses Continue (nothing is picked, nothing is saved).
	it( 'without Pro: keeps several saved content types when nothing is picked', async () => {
		const site = fakeSite( {
			where: {
				...SITE.where,
				post_types: [ 'post', 'page' ],
			},
		} );
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Where should people be able to listen?' );

		expect(
			screen.getByRole( 'combobox', { name: 'Content type' } )
		).toHaveDisplayValue( 'Saved: Posts, Pages' );
		fireEvent.click( next() );
		await stepTitle( 'How should your posts sound?' );
		fireEvent.click( next() );
		await stepTitle( 'Hear the difference' );
		expect( site.sent.filter( ( [ path ] ) => path === 'where' ) ).toEqual(
			[]
		);
	} );

	it( 'without Pro: one content type from a dropdown, with a Pro line', async () => {
		const site = fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Where should people be able to listen?' );

		expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Content type' } ),
			{ target: { value: 'page' } }
		);
		expect(
			screen.getByText(
				'Add the player to several content types at once.'
			)
		).toBeInTheDocument();

		fireEvent.click( next() );
		await stepTitle( 'How should your posts sound?' );
		expect( site.sent ).toEqual( [
			[ 'where', { post_types: [ 'page' ] } ],
		] );
	} );

	it( 'without Pro: the look shows the Pro designs and the last step the Pro reports', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Make it look like your site' );

		expect(
			screen.getByText( /More player designs, a floating player/ )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: /See the designs/ } )
		).toHaveAttribute( 'href', SITE.setup.links.designs );

		fireEvent.click( next() );
		await stepTitle( 'Check it, then go live' );
		await waitFor( () =>
			expect(
				screen.getByText( /Pro counts plays on every post/ )
			).toBeInTheDocument()
		);
	} );

	it( 'saves the style and the shape, and nothing else of the look', async () => {
		const site = fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Make it look like your site' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Indigo' } ) );
		expect(
			screen.getByRole( 'button', { name: 'Indigo' } )
		).toHaveAttribute( 'aria-pressed', 'true' );
		fireEvent.click( screen.getByRole( 'radio', { name: 'Pill' } ) );
		fireEvent.click( next() );
		await stepTitle( 'Check it, then go live' );

		expect( site.sent ).toEqual( [
			[ 'look', { background: '#5646e5', text: '#ffffff', radius: 100 } ],
		] );
	} );

	it( 'with Pro: goes back without saving and keeps what was chosen', async () => {
		const site = fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup', ...PRO } );
		await goTo( 'Where should people be able to listen?', {
			pro: true,
		} );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Pages' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Back' } ) );
		await stepTitle( 'Here is your newest post, read aloud' );
		expect( site.sent ).toEqual( [] );

		fireEvent.click( next() );
		await stepTitle( 'Where should people be able to listen?' );
		expect(
			screen.getByRole( 'checkbox', { name: 'Pages' } )
		).toBeChecked();
	} );

	it( 'stays in staging unless going live is chosen', async () => {
		const site = fakeSite();
		fakeVoice();
		const { context } = renderWithApp( <Setup />, {
			hash: '#/setup',
			setSetupFinished: jest.fn(),
		} );
		await goTo( 'Check it, then go live' );

		expect(
			screen.getByRole( 'radio', { name: /Stay in staging/ } )
		).toBeChecked();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);

		await stepTitle( 'You are set up, still in staging' );
		expect( site.sent ).toEqual( [
			[ 'setup/finish', { go_live: false } ],
		] );
		expect( context.setMode ).toHaveBeenCalledWith( 'staging' );
		expect( context.setSetupFinished ).toHaveBeenCalledWith( true );
	} );

	// TTS-347 gap 10: the finished setup shows what Pro adds, on a Free site:
	// the mockup's "Hear the live demo" tile (every Pro voice and player).
	it( 'shows what Pro adds once setup is done, only without Pro', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, {
			hash: '#/setup',
			setSetupFinished: jest.fn(),
		} );
		await goTo( 'Check it, then go live' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);
		await stepTitle( 'You are set up, still in staging' );

		expect(
			screen.getByRole( 'link', {
				name: /Hear the live demo.*Every Pro voice and player/,
			} )
		).toHaveAttribute( 'target', '_blank' );
		cleanup();

		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, {
			...PRO,
			hash: '#/setup',
			setSetupFinished: jest.fn(),
		} );
		await goTo( 'Check it, then go live', { pro: true } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);
		await stepTitle( 'You are set up, still in staging' );
		expect(
			screen.queryByRole( 'link', { name: /Hear the live demo/ } )
		).not.toBeInTheDocument();
	} );

	// The mockup: Done is the last step of the rail, with a summary of the setup.
	it( 'shows Done as the last step, with what the setup chose', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, {
			hash: '#/setup',
			setSetupFinished: jest.fn(),
		} );
		await goTo( 'Check it, then go live' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);
		await stepTitle( 'You are set up, still in staging' );

		expect( screen.getByText( 'Step 7 of 7' ) ).toBeInTheDocument();
		const steps = screen.getByRole( 'navigation', {
			name: 'Setup steps',
		} );
		expect(
			within( steps ).getByRole( 'button', { name: /Done/ } )
		).toHaveAttribute( 'aria-current', 'step' );
		expect(
			within( steps ).getByRole( 'button', { name: /Check and go live/ } )
				.textContent
		).toBe( '✓Check and go live' );

		const facts = Object.fromEntries(
			[ ...document.querySelectorAll( '.atlasvoice-fact' ) ].map(
				( row ) => [
					row.querySelector( 'dt' ).textContent,
					row.querySelector( 'dd' ).textContent,
				]
			)
		);
		expect( facts.Where ).toBe( 'Posts' );
		expect( facts.Voice ).toBe( SITE.setup.voice );
		expect( facts.Style ).toBeTruthy();
		expect( facts[ 'Counting plays' ] ).toBe( 'Off' );

		expect(
			screen.getByRole( 'link', { name: /Leave a review/ } )
		).toHaveAttribute(
			'href',
			'https://wordpress.org/support/plugin/text-to-audio/reviews/#new-post'
		);
		expect(
			screen.getByRole( 'link', {
				name: /See the player on your site/,
			} )
		).toHaveAttribute( 'href', SITE.setup.sample.url );
	} );

	it( 'goes back from Done to the last step', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, {
			hash: '#/setup',
			setSetupFinished: jest.fn(),
		} );
		await goTo( 'Check it, then go live' );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);
		await stepTitle( 'You are set up, still in staging' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Back' } ) );
		await stepTitle( 'Check it, then go live' );
		expect( screen.getByText( 'Step 6 of 7' ) ).toBeInTheDocument();
	} );

	it( 'goes live and turns counting on when that is chosen', async () => {
		const site = fakeSite();
		fakeVoice();
		const { context } = renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Check it, then go live' );

		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Count plays' } )
		);
		fireEvent.click( screen.getByRole( 'radio', { name: /Go live/ } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);

		await stepTitle( 'You are live' );
		expect( site.sent ).toEqual( [
			[ 'tracking', { count_plays: true } ],
			[ 'setup/finish', { go_live: true } ],
		] );
		expect( context.setMode ).toHaveBeenCalledWith( 'production' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Go to Home' } ) );
		expect( context.go ).toHaveBeenCalledWith( 'overview' );
	} );

	it( 'opens the newest post in a new tab to check it', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Check it, then go live' );

		const link = screen.getByRole( 'link', { name: 'Open and listen' } );
		expect( link ).toHaveAttribute( 'href', SAMPLE.url );
		expect( link ).toHaveAttribute( 'target', '_blank' );
		expect( link ).toHaveAttribute( 'rel', 'noreferrer' );
	} );

	it( 'with Pro: stays on the step and shows the site’s message when a save fails', async () => {
		const site = fakeSite( {}, { failPost: 'where' } );
		fakeVoice();
		const { context } = renderWithApp( <Setup />, {
			hash: '#/setup',
			...PRO,
		} );
		await goTo( 'Where should people be able to listen?', {
			pro: true,
		} );

		fireEvent.click( screen.getByRole( 'checkbox', { name: 'Pages' } ) );
		fireEvent.click( next() );

		await waitFor( () =>
			expect( context.notify ).toHaveBeenCalledWith(
				'This step was not saved: The database is away.',
				'error'
			)
		);
		expect(
			screen.getByRole( 'heading', {
				name: 'Where should people be able to listen?',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'checkbox', { name: 'Pages' } )
		).toBeChecked();
		expect( site.sent ).toEqual( [] );
	} );

	it( 'does not finish when ending the setup fails', async () => {
		fakeSite( {}, { failPost: 'setup' } );
		fakeVoice();
		const { context } = renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Check it, then go live' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);

		await waitFor( () => expect( context.notify ).toHaveBeenCalled() );
		expect( context.setMode ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'heading', { name: 'Check it, then go live' } )
		).toBeInTheDocument();
	} );

	it( 'lets a step that cannot be loaded be skipped', async () => {
		const site = fakeSite( {}, { failGet: 'look' } );
		fakeVoice();
		const { container } = renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Make it look like your site' );

		expect( container ).toHaveTextContent(
			'This step could not be loaded: Not now.'
		);
		fireEvent.click( next() );

		await stepTitle( 'Check it, then go live' );
		expect( site.sent ).toEqual( [] );
	} );

	it( 'shows the site’s message when the setup cannot be loaded, and tries again', async () => {
		fakeSite( {}, { failGet: 'setup' } );
		fakeVoice();
		const { container } = renderWithApp( <Setup />, { hash: '#/setup' } );

		await waitFor( () =>
			expect( container ).toHaveTextContent(
				'The setup could not be loaded: Not now.'
			)
		);

		fakeSite();
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		await stepTitle( 'Here is your newest post, read aloud' );
	} );

	it( 'shows a step an extension brought, and leaves out one nobody draws', () => {
		expect( shownSteps( [ 'hear', 'mp3', 'live' ] ) ).toEqual( [
			'hear',
			'live',
		] );

		addFilter(
			'atlasvoice.slot.setup.step.mp3',
			'test/setup',
			( fills ) => [ ...fills, () => null ]
		);
		expect( shownSteps( [ 'hear', 'mp3', 'live' ] ) ).toEqual( [
			'hear',
			'mp3',
			'live',
		] );
		removeFilter( 'atlasvoice.slot.setup.step.mp3', 'test/setup' );

		expect( shownSteps( null ) ).toEqual( [] );
		expect( Object.keys( stepNames() ) ).toEqual( [
			'hear',
			'where',
			'voice',
			'compare',
			'look',
			'live',
			'done',
		] );
	} );

	it( 'runs a step an extension brought: its name, its reason to wait and its save', async () => {
		const site = fakeSite( {
			setup: { ...SITE.setup, steps: [ 'hear', 'extra', 'live' ] },
		} );
		fakeVoice();
		const saved = jest.fn( () => Promise.resolve() );
		const Extra = ( { setup, onSave, setBlocked } ) => (
			<div>
				<p>Extra part for { setup.voice }</p>
				<button onClick={ () => setBlocked( 'Fill the extra box' ) }>
					Block
				</button>
				<button
					onClick={ () => {
						setBlocked( '' );
						onSave( saved );
					} }
				>
					Ready
				</button>
			</div>
		);
		addFilter(
			'atlasvoice.slot.setup.step.extra',
			'test/extra',
			( fills ) => [ ...fills, Extra ]
		);
		addFilter( 'atlasvoice.setupStepNames', 'test/extra', ( names ) => ( {
			...names,
			extra: 'Extra step',
			hear: 'Renamed by an extension',
		} ) );

		const { unmount } = renderWithApp( <Setup />, { hash: '#/setup' } );
		await stepTitle( 'Here is your newest post, read aloud' );
		// A built-in step keeps its own name.
		expect(
			screen.getByRole( 'button', { name: /Hear it/ } )
		).toBeInTheDocument();
		fireEvent.click( next() );

		await stepTitle( 'Extra step' );
		expect(
			screen.getByText( 'Extra part for Default' )
		).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Block' } ) );
		expect( next() ).toBeDisabled();
		expect( screen.getByText( 'Fill the extra box' ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Ready' } ) );
		fireEvent.click( next() );

		await stepTitle( 'Check it, then go live' );
		expect( saved ).toHaveBeenCalledTimes( 1 );

		// What that step asked for does not reach the next step.
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Finish setup' } )
			).toBeEnabled()
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);
		await stepTitle( 'You are set up, still in staging' );
		expect( saved ).toHaveBeenCalledTimes( 1 );
		expect( site.sent ).toEqual( [
			[ 'setup/finish', { go_live: false } ],
		] );

		// The screen goes first: a slot redraws when its filter is removed.
		unmount();
		removeFilter( 'atlasvoice.slot.setup.step.extra', 'test/extra' );
		removeFilter( 'atlasvoice.setupStepNames', 'test/extra' );
	} );

	it( 'stays on the step of an extension when its save fails', async () => {
		fakeSite( {
			setup: { ...SITE.setup, steps: [ 'hear', 'extra', 'live' ] },
		} );
		fakeVoice();
		const Extra = ( { onSave } ) => (
			<button
				onClick={ () =>
					onSave( () => Promise.reject( new Error( 'No email.' ) ) )
				}
			>
				Ready
			</button>
		);
		addFilter(
			'atlasvoice.slot.setup.step.extra',
			'test/fail',
			( fills ) => [ ...fills, Extra ]
		);

		const { context, unmount } = renderWithApp( <Setup />, {
			hash: '#/setup',
		} );
		await stepTitle( 'Here is your newest post, read aloud' );
		fireEvent.click( next() );
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Ready' } )
		);
		fireEvent.click( next() );

		await waitFor( () =>
			expect( context.notify ).toHaveBeenCalledWith(
				'This step was not saved: No email.',
				'error'
			)
		);
		expect(
			screen.getByRole( 'button', { name: 'Ready' } )
		).toBeInTheDocument();

		unmount();
		removeFilter( 'atlasvoice.slot.setup.step.extra', 'test/fail' );
	} );

	it( 'gives a step of an extension the heading the extension gives it', async () => {
		fakeSite( {
			setup: { ...SITE.setup, steps: [ 'hear', 'extra', 'live' ] },
		} );
		fakeVoice();
		const Extra = () => <p>Extra part</p>;
		addFilter(
			'atlasvoice.slot.setup.step.extra',
			'test/head',
			( fills ) => [ ...fills, Extra ]
		);
		addFilter( 'atlasvoice.setupStepNames', 'test/head', ( names ) => ( {
			...names,
			extra: 'Audio files',
		} ) );
		addFilter( 'atlasvoice.setupStepHeads', 'test/head', ( heads ) => ( {
			...heads,
			extra: {
				title: 'Who can download the audio?',
				description: 'Choose who can download it.',
			},
		} ) );

		const { unmount } = renderWithApp( <Setup />, { hash: '#/setup' } );
		await stepTitle( 'Here is your newest post, read aloud' );
		fireEvent.click( next() );

		await stepTitle( 'Who can download the audio?' );
		expect(
			screen.getByText( 'Choose who can download it.' )
		).toBeInTheDocument();
		// The list of steps keeps the short name.
		expect(
			screen.getByRole( 'button', { name: /Audio files/ } )
		).toBeInTheDocument();

		unmount();
		removeFilter( 'atlasvoice.slot.setup.step.extra', 'test/head' );
		removeFilter( 'atlasvoice.setupStepNames', 'test/head' );
		removeFilter( 'atlasvoice.setupStepHeads', 'test/head' );
	} );

	describe( 'the voice step with Pro', () => {
		const PRO_VOICE = {
			...SITE.voice,
			players: [
				{ id: 1, name: 'Default', pro: false, stores_audio: false },
				{
					id: 3,
					name: 'AtlasVoice TTS',
					pro: false,
					stores_audio: true,
				},
				{ id: 2, name: 'Default Pro', pro: true, stores_audio: false },
				{
					id: 4,
					name: 'Google Cloud TTS',
					pro: true,
					stores_audio: true,
					kind: 'own',
				},
				{
					id: 5,
					name: 'ChatGPT TTS',
					pro: true,
					stores_audio: true,
					kind: 'own',
				},
				{
					id: 6,
					name: 'ElevenLabs TTS',
					pro: true,
					stores_audio: true,
					kind: 'own',
				},
				{
					id: 7,
					name: 'AtlasVoice Cloud',
					pro: true,
					stores_audio: true,
					kind: 'cloud',
				},
			],
		};

		it( 'shows every player with its status: AtlasVoice Cloud, AtlasVoice TTS, Default, Default Pro and your own provider', async () => {
			fakeSite( { voice: PRO_VOICE } );
			fakeVoice();
			renderWithApp( <Setup />, { ...PRO, hash: '#/setup' } );
			await goTo( 'How should your posts sound?', { pro: true } );

			const engines = await screen.findByRole( 'group', {
				name: 'What makes the sound',
			} );
			const names = within( engines )
				.getAllByRole( 'radio' )
				.map( ( radio ) => radio.labels[ 0 ].textContent );
			expect( names ).toEqual( [
				'AtlasVoice CloudIn your licence',
				'AtlasVoice TTSNot connected',
				'Default · Browser voiceNo account needed',
				'Default Pro · Browser voiceNo account needed',
				'Your own provider0 of 3 connected',
			] );
			expect(
				within( engines ).queryByText( 'Google Cloud TTS' )
			).toBeNull();
			expect(
				within( engines ).getByText(
					'Saved as MP3. Unlimited with Pro.'
				)
			).toBeInTheDocument();
		} );

		it( 'picks one of your own providers in a list and saves that engine', async () => {
			const site = fakeSite( { voice: PRO_VOICE } );
			fakeVoice();
			renderWithApp( <Setup />, { ...PRO, hash: '#/setup' } );
			await goTo( 'How should your posts sound?', { pro: true } );

			expect(
				screen.queryByRole( 'combobox', { name: 'Provider' } )
			).toBeNull();
			fireEvent.click(
				await screen.findByRole( 'radio', {
					name: /Your own provider/,
				} )
			);
			const provider = screen.getByRole( 'combobox', {
				name: 'Provider',
			} );
			expect(
				within( provider )
					.getAllByRole( 'option' )
					.map( ( option ) => option.textContent )
			).toEqual( [
				'Google Cloud TTS',
				'ChatGPT TTS',
				'ElevenLabs TTS',
			] );
			fireEvent.change( provider, { target: { value: '6' } } );
			expect(
				screen.getByRole( 'radio', { name: /Your own provider/ } )
			).toBeChecked();

			await waitFor( () => expect( next() ).toBeEnabled() );
			fireEvent.click( next() );
			await stepTitle( 'Make it look like your site' );
			const voiceSave = site.sent.find(
				( [ path ] ) => path === 'voice'
			);
			expect( voiceSave[ 1 ].player_id ).toBe( 6 );
		} );

		it( 'lists every engine one by one when no plugin says what kind they are', async () => {
			fakeSite( {
				voice: {
					...PRO_VOICE,
					players: PRO_VOICE.players.map(
						( { kind, ...player } ) => player
					),
				},
			} );
			fakeVoice();
			renderWithApp( <Setup />, { ...PRO, hash: '#/setup' } );
			await goTo( 'How should your posts sound?', { pro: true } );

			const engines = await screen.findByRole( 'group', {
				name: 'What makes the sound',
			} );
			expect(
				within( engines ).queryByText( 'Your own provider' )
			).toBeNull();
		} );
	} );

	it( 'ignores step names that are not a map', () => {
		addFilter( 'atlasvoice.setupStepNames', 'test/bad', () => 'broken' );

		expect( stepNames().hear ).toBe( 'Hear it' );

		removeFilter( 'atlasvoice.setupStepNames', 'test/bad' );
	} );

	it( 'has no accessibility violations on a form step and at the end', async () => {
		fakeSite();
		fakeVoice();
		const { container } = renderWithApp( <Setup />, { hash: '#/setup' } );
		await goTo( 'Make it look like your site' );
		expect( await axe( container ) ).toHaveNoViolations();

		fireEvent.click( next() );
		await stepTitle( 'Check it, then go live' );
		await waitFor( () =>
			expect( screen.queryByText( 'Loading…' ) ).not.toBeInTheDocument()
		);
		expect( await axe( container ) ).toHaveNoViolations();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Finish setup' } )
		);
		await stepTitle( 'You are set up, still in staging' );
		expect( await axe( container ) ).toHaveNoViolations();
	} );

	describe( 'the last step offers AtlasMCP', () => {
		const MISSING = {
			status: 'missing',
			can_add: true,
			wporg_url:
				'https://wordpress.org/plugins/ai-workflow-automation-ai-agent-hub/',
		};

		/**
		 * Opens the setup and finishes it.
		 *
		 * @param {Object} atlasmcp The AtlasMCP state the site gives.
		 * @param {Object} options  Passed to fakeSite.
		 * @return {Object} { site, context }.
		 */
		async function finish( atlasmcp, options = {} ) {
			const site = fakeSite(
				{ setup: { ...SITE.setup, atlasmcp } },
				options
			);
			fakeVoice();
			const { context } = renderWithApp( <Setup />, {
				hash: '#/setup',
				setSetupFinished: jest.fn(),
			} );
			await goTo( 'Check it, then go live' );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Finish setup' } )
			);
			await stepTitle( 'You are set up, still in staging' );

			return { site, context };
		}

		it( 'ticks the box from the start and installs it on the way to Home', async () => {
			const { site, context } = await finish( MISSING );

			expect(
				screen.getByRole( 'checkbox', {
					name: /^Install AtlasMCP/,
				} )
			).toBeChecked();
			expect(
				screen.getByRole( 'link', {
					name: /Learn more on WordPress.org/,
				} )
			).toHaveAttribute( 'href', MISSING.wporg_url );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Install and go to Home' } )
			);

			await waitFor( () =>
				expect( context.go ).toHaveBeenCalledWith( 'overview' )
			);
			expect( site.sent ).toContainEqual( [ 'setup/atlasmcp', {} ] );
			expect( context.notify ).toHaveBeenCalledWith(
				'AtlasMCP is installed and active.'
			);
		} );

		it( 'only goes to Home when the box is unticked', async () => {
			const { site, context } = await finish( MISSING );

			fireEvent.click(
				screen.getByRole( 'checkbox', {
					name: /^Install AtlasMCP/,
				} )
			);
			expect(
				screen.queryByRole( 'button', {
					name: 'Install and go to Home',
				} )
			).not.toBeInTheDocument();
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Go to Home' } )
			);

			expect( context.go ).toHaveBeenCalledWith( 'overview' );
			expect(
				site.sent.filter( ( [ path ] ) => path === 'setup/atlasmcp' )
			).toEqual( [] );
		} );

		it( 'stays and says why when AtlasMCP cannot be added', async () => {
			const { context } = await finish( MISSING, {
				failPost: 'atlasmcp',
			} );

			fireEvent.click(
				screen.getByRole( 'button', { name: 'Install and go to Home' } )
			);

			await waitFor( () =>
				expect( context.notify ).toHaveBeenCalledWith(
					'AtlasMCP was not added: WordPress.org is away. Untick it to go on without it.',
					'error'
				)
			);
			expect( context.go ).not.toHaveBeenCalledWith( 'overview' );
		} );

		it( 'offers to activate AtlasMCP when it is installed but off', async () => {
			await finish( { ...MISSING, status: 'installed' } );

			expect(
				screen.getByRole( 'checkbox', {
					name: /^Activate AtlasMCP/,
				} )
			).toBeChecked();
			expect(
				screen.getByRole( 'button', {
					name: 'Activate and go to Home',
				} )
			).toBeInTheDocument();
		} );

		it( 'offers nothing to a user who may not add plugins, or when it is active', async () => {
			await finish( { ...MISSING, can_add: false } );

			expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
			expect(
				screen.getByRole( 'button', { name: 'Go to Home' } )
			).toBeInTheDocument();
			cleanup();

			await finish( SITE.setup.atlasmcp );
			expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
		} );

		it( 'links the live demo and all AtlasAiDev plugins without Pro', async () => {
			const { context } = await finish( SITE.setup.atlasmcp );

			expect(
				screen.getByRole( 'link', { name: /Hear the live demo/ } )
			).toHaveAttribute( 'href', SITE.setup.links.demo );
			fireEvent.click(
				screen.getByRole( 'button', {
					name: /^Explore all AtlasAiDev plugins/,
				} )
			);
			expect( context.go ).toHaveBeenCalledWith( 'help:more' );
		} );
	} );
} );

/**
 * TTS-347 (phone width, 2026-12-17): the step rail scrolls sideways at phone
 * width and stayed at its start, so Done and the later steps were off the
 * edge. The current step is scrolled into view.
 */
describe( 'Setup step rail at phone width', () => {
	const proto = window.HTMLOListElement.prototype;
	const saved = {};

	beforeEach( () => {
		saved.rect = window.Element.prototype.getBoundingClientRect;
		// A 300 px wide rail of 800 px, with the current step at 500..580.
		Object.defineProperty( proto, 'scrollWidth', {
			configurable: true,
			get: () => 800,
		} );
		Object.defineProperty( proto, 'clientWidth', {
			configurable: true,
			get: () => 300,
		} );
		Object.defineProperty( proto, 'scrollLeft', {
			configurable: true,
			get() {
				return this._left || 0;
			},
			set( value ) {
				this._left = value;
			},
		} );
		window.Element.prototype.getBoundingClientRect = function () {
			if ( this.tagName === 'OL' ) {
				return {
					left: 0,
					right: 300,
					width: 300,
					top: 0,
					bottom: 40,
					height: 40,
				};
			}
			if ( this.getAttribute( 'aria-current' ) === 'step' ) {
				return {
					left: 500,
					right: 580,
					width: 80,
					top: 0,
					bottom: 40,
					height: 40,
				};
			}
			return saved.rect.call( this );
		};
	} );

	afterEach( () => {
		delete proto.scrollWidth;
		delete proto.clientWidth;
		delete proto.scrollLeft;
		window.Element.prototype.getBoundingClientRect = saved.rect;
		delete window.speechSynthesis;
		delete window.SpeechSynthesisUtterance;
	} );

	it( 'scrolls the current step into the middle of the rail', async () => {
		fakeSite();
		fakeVoice();
		renderWithApp( <Setup />, { hash: '#/setup' } );
		await stepTitle( 'Here is your newest post, read aloud' );

		const list = screen
			.getByRole( 'navigation', { name: 'Setup steps' } )
			.querySelector( 'ol' );
		// 500 - 0 - ( 300 - 80 ) / 2
		expect( list.scrollLeft ).toBe( 390 );
	} );
} );
