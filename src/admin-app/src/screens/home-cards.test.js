/**
 * TTS-347 gap 8: the cards Home adds after setup: the numbers of the last
 * 7 days, what needs attention, the player, what is new and a phone test.
 */
import '@testing-library/jest-dom';
import {
	act,
	cleanup,
	fireEvent,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { addFilter, removeAllFilters } from '@wordpress/hooks';
import { axe, toHaveNoViolations } from 'jest-axe';

import { renderWithApp } from '../test-utils';
import {
	AttentionCard,
	HomeStats,
	PhoneTest,
	PlayerCard,
	TrendOrNext,
	WhatsNew,
} from './HomeCards';

expect.extend( toHaveNoViolations );

const REPORT = {
	range: '7',
	counting: true,
	totals: {
		plays: 1284,
		seconds: 147600,
		finished: 488,
		downloads: 3,
		listeners: 410,
	},
};

const HEALTH = {
	checked_at: 1765700000,
	needs_attention: 1,
	checks: [
		{
			id: 'mode',
			title: 'Visitors cannot hear it yet',
			status: 'warn',
			detail: 'AtlasVoice is in staging.',
			route: 'overview',
		},
		{
			id: 'voice',
			title: 'The voice works',
			status: 'ok',
			detail: '',
			route: 'voice',
		},
	],
	plugins: [],
};

const LOOK = {
	background: '#184c8c',
	text: '#ffffff',
	hover_background: '#0f3a6d',
	hover_text: '#ffffff',
	width: 100,
	height: 44,
	font_size: 16,
	border: 0,
	border_color: '#000000',
	radius: 10,
	margin_top: 0,
	margin_bottom: 0,
	margin_left: 0,
	margin_right: 0,
};

/**
 * A stand-in for the site.
 *
 * @param {Object} answers Body per route end, e.g. { 'tta/v1/report': {...} }.
 * @return {Object} { calls }.
 */
function fakeSite( answers ) {
	const site = { calls: [] };
	window.fetch = jest.fn( ( url, options = {} ) => {
		const path = String( url ).split( 'wp-json/' )[ 1 ] || String( url );
		site.calls.push( { path, method: options.method || 'GET' } );
		const key = Object.keys( answers ).find( ( end ) =>
			path.startsWith( end )
		);
		const body = key ? answers[ key ] : { message: 'Not found' };
		const ok = ! ( body && body.__fail );
		return Promise.resolve( {
			ok,
			status: ok ? 200 : 500,
			json: async () => ( ok ? body : { message: body.__fail } ),
		} );
	} );

	return site;
}

afterEach( () => {
	cleanup();
	removeAllFilters( 'atlasvoice.slot.home.trend' );
	delete window.fetch;
} );

describe( 'HomeStats', () => {
	it( 'shows the plays, listening time, finished share and listeners of 7 days', async () => {
		const site = fakeSite( { 'tta/v1/report': REPORT } );
		renderWithApp( <HomeStats /> );

		const strip = await screen.findByRole( 'region', {
			name: 'The last 7 days',
		} );
		expect( within( strip ).getByText( '1,284' ) ).toBeVisible();
		expect( within( strip ).getByText( '41 h 0 min' ) ).toBeVisible();
		expect( within( strip ).getByText( '38%' ) ).toBeVisible();
		expect( within( strip ).getByText( '410' ) ).toBeVisible();
		expect( site.calls[ 0 ].path ).toBe( 'tta/v1/report?range=7' );
	} );

	it( 'says plays are not counted, with the way to turn it on', async () => {
		fakeSite( { 'tta/v1/report': { ...REPORT, counting: false } } );
		const {
			context: { go },
		} = renderWithApp( <HomeStats /> );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Turn on counting' } )
		);
		expect( go ).toHaveBeenCalledWith( 'insights:tracking' );
		expect( screen.queryByText( '1,284' ) ).toBeNull();
	} );

	it( 'shows nothing when the numbers cannot be read', async () => {
		const site = fakeSite( { 'tta/v1/report': { __fail: 'Down' } } );
		const { container } = renderWithApp( <HomeStats /> );

		await waitFor( () => expect( site.calls ).toHaveLength( 1 ) );
		await act( () => Promise.resolve() );
		expect( container ).toBeEmptyDOMElement();
	} );
} );

describe( 'AttentionCard', () => {
	it( 'lists what needs attention, each with a way to fix it', async () => {
		fakeSite( { 'tta/v1/health': HEALTH } );
		const {
			context: { go },
		} = renderWithApp( <AttentionCard /> );

		expect(
			await screen.findByRole( 'heading', {
				name: 'Needs your attention',
			} )
		).toBeVisible();
		expect(
			screen.getByText( 'Visitors cannot hear it yet' )
		).toBeVisible();
		expect( screen.queryByText( 'The voice works' ) ).toBeNull();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Fix: Visitors cannot hear it yet',
			} )
		);
		expect( go ).toHaveBeenCalledWith( 'overview' );
	} );

	it( 'says everything works when no check warns', async () => {
		fakeSite( {
			'tta/v1/health': {
				...HEALTH,
				needs_attention: 0,
				checks: [ HEALTH.checks[ 1 ] ],
			},
		} );
		const {
			context: { go },
		} = renderWithApp( <AttentionCard /> );

		expect(
			await screen.findByRole( 'heading', {
				name: 'Everything is working',
			} )
		).toBeVisible();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Open Health' } )
		);
		expect( go ).toHaveBeenCalledWith( 'site:health' );
	} );
} );

describe( 'PlayerCard', () => {
	it( 'draws the player with the saved look and opens Look', async () => {
		fakeSite( { 'tta/v1/look': LOOK } );
		const {
			context: { go },
		} = renderWithApp( <PlayerCard /> );

		const player = await screen.findByRole( 'img', {
			name: 'Your player with its saved look',
		} );
		expect( player ).toHaveStyle( { background: '#184c8c' } );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Change look' } )
		);
		expect( go ).toHaveBeenCalledWith( 'player:look' );
	} );
} );

describe( 'TrendOrNext', () => {
	it( 'shows the next steps when nothing fills the plays per day', () => {
		renderWithApp(
			<TrendOrNext summary={ {} } next={ <p>Next steps</p> } />
		);
		expect( screen.getByText( 'Next steps' ) ).toBeVisible();
	} );

	it( 'gives the place to an extension that fills it', () => {
		addFilter( 'atlasvoice.slot.home.trend', 'test', ( fills ) => [
			...fills,
			() => <p>Plays per day chart</p>,
		] );
		renderWithApp(
			<TrendOrNext summary={ {} } next={ <p>Next steps</p> } />
		);

		expect( screen.getByText( 'Plays per day chart' ) ).toBeVisible();
		expect( screen.queryByText( 'Next steps' ) ).toBeNull();
	} );
} );

describe( 'WhatsNew', () => {
	const boot = {
		whatsNew: [
			{
				title: 'Undo an update',
				help: 'Go back to an earlier version.',
				route: 'site:versions',
			},
			{
				title: 'Help where you are',
				help: 'How to follows you.',
				route: '',
			},
		],
		changelogUrl: 'https://wordpress.org/plugins/text-to-audio/#developers',
	};

	it( 'lists what is new, with Open where it has a place', () => {
		const {
			context: { go },
		} = renderWithApp( <WhatsNew />, { boot } );

		expect( screen.getByText( 'Undo an update' ) ).toBeVisible();
		expect( screen.getByText( 'Help where you are' ) ).toBeVisible();
		const opens = screen.getAllByRole( 'button', { name: /^Open/ } );
		expect( opens ).toHaveLength( 1 );
		fireEvent.click( opens[ 0 ] );
		expect( go ).toHaveBeenCalledWith( 'site:versions' );
		expect(
			screen.getByRole( 'link', { name: /Full changelog/ } )
		).toHaveAttribute( 'href', boot.changelogUrl );
	} );

	it( 'shows nothing without items', () => {
		const { container } = renderWithApp( <WhatsNew />, {
			boot: { whatsNew: [] },
		} );
		expect( container ).toBeEmptyDOMElement();
	} );
} );

describe( 'PhoneTest', () => {
	it( 'shows a QR code of the newest post when visitors already hear it', () => {
		const site = fakeSite( {} );
		renderWithApp(
			<PhoneTest
				summary={ {
					live: true,
					links: { visitor: 'https://site.test/the-old-mill/' },
				} }
			/>
		);

		expect(
			screen.getByRole( 'img', { name: /QR code/ } ).getAttribute( 'src' )
		).toMatch( /^data:image\// );
		expect( site.calls ).toHaveLength( 0 );
	} );

	it( 'asks for a private 24-hour link while in staging', async () => {
		const site = fakeSite( {
			'tta/v1/preview-link': {
				status: true,
				url: 'https://site.test/the-old-mill/?atlasvoice_preview=abc',
				expires: 1765790000,
			},
		} );
		renderWithApp(
			<PhoneTest
				summary={ {
					live: false,
					links: { visitor: 'https://site.test/the-old-mill/' },
				} }
			/>
		);

		expect( screen.queryByRole( 'img', { name: /QR code/ } ) ).toBeNull();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Show a QR code' } )
		);

		expect(
			await screen.findByRole( 'img', { name: /QR code/ } )
		).toBeVisible();
		expect( site.calls[ 0 ] ).toEqual( {
			path: 'tta/v1/preview-link',
			method: 'POST',
		} );
		expect( screen.getByText( /works for 24 hours/ ) ).toBeVisible();
	} );

	it( 'says so when the link cannot be made', async () => {
		fakeSite( { 'tta/v1/preview-link': { __fail: 'No post yet' } } );
		renderWithApp( <PhoneTest summary={ { live: false, links: {} } } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Show a QR code' } )
		);
		expect(
			await screen.findByText( /could not be made: No post yet/, {
				selector: '.components-notice__content',
			} )
		).toBeVisible();
	} );

	it( 'is accessible', async () => {
		fakeSite( {} );
		const { container } = renderWithApp(
			<PhoneTest
				summary={ {
					live: true,
					links: { visitor: 'https://site.test/the-old-mill/' },
				} }
			/>
		);
		expect( await axe( container ) ).toHaveNoViolations();
	} );
} );
