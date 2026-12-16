import { fireEvent, render, screen } from '@testing-library/react';

import { AppContext } from '../app-context';
import { UsageMeter, UsageNotice, usageFromBoot } from './Usage';

// TTS-347 gap 5: the natural-voice allowance is visible before it runs out.
const boot = ( band, used, limit = 50000 ) => ( {
	usage: { band, used, limit, left: limit - used, resets_at: 1798761600 },
	upgrade: {
		text: 'Go unlimited with Pro',
		url: 'https://atlasaidev.com/pricing/?utm_campaign=atlasvoice_tts_allowance&utm_content=pricing',
	},
} );

const show = ( node, value ) =>
	render(
		<AppContext.Provider value={ { go: jest.fn(), ...value } }>
			{ node }
		</AppContext.Provider>
	);

describe( 'usageFromBoot', () => {
	it( 'gives the share used and the tone of each band', () => {
		expect( usageFromBoot( boot( 'ok', 10000 ) ) ).toMatchObject( {
			percent: 20,
			tone: 'ok',
		} );
		expect( usageFromBoot( boot( 'heads', 41000 ) ) ).toMatchObject( {
			percent: 82,
			tone: 'warn',
		} );
		expect( usageFromBoot( boot( 'low', 48000 ) ) ).toMatchObject( {
			percent: 96,
			tone: 'err',
		} );
		expect( usageFromBoot( boot( 'out', 50000 ) ) ).toMatchObject( {
			percent: 100,
			tone: 'err',
		} );
	} );

	it( 'is empty without a monthly limit (Pro, or not connected)', () => {
		expect( usageFromBoot( boot( 'covered', 10, null ) ) ).toBeNull();
		expect( usageFromBoot( boot( 'none', 0 ) ) ).toBeNull();
		expect( usageFromBoot( {} ) ).toBeNull();
	} );
} );

describe( 'UsageMeter', () => {
	it( 'shows the share and opens the usage tab', () => {
		const go = jest.fn();
		show( <UsageMeter />, { boot: boot( 'ok', 10000 ), go } );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: /20% of the free AtlasVoice TTS characters used/,
			} )
		);
		expect( go ).toHaveBeenCalledWith( 'account:usage' );
		expect(
			screen.queryByRole( 'button', { name: 'See plans' } )
		).toBeNull();
	} );

	it( 'offers the plans from 80%', () => {
		const go = jest.fn();
		show( <UsageMeter />, { boot: boot( 'heads', 41000 ), go } );
		fireEvent.click( screen.getByRole( 'button', { name: 'See plans' } ) );
		expect( go ).toHaveBeenCalledWith( 'account:plans' );
		expect( window.sessionStorage.getItem( 'atlasvoice_pro_from' ) ).toBe(
			'status_usage'
		);
	} );

	it( 'shows nothing without a limit', () => {
		const { container } = show( <UsageMeter />, {
			boot: boot( 'covered', 1, null ),
		} );
		expect( container.innerHTML ).toBe( '' );
	} );
} );

describe( 'UsageNotice', () => {
	it( 'stays quiet below 95%', () => {
		const { container } = show( <UsageNotice place="voice" />, {
			boot: boot( 'heads', 41000 ),
		} );
		expect( container.innerHTML ).toBe( '' );
	} );

	it( 'warns at 95% with an upgrade link that names the place', () => {
		show( <UsageNotice place="voice" />, { boot: boot( 'low', 48000 ) } );
		expect(
			document.querySelector( '.components-notice' ).textContent
		).toMatch( /96% of this month’s natural-voice characters are used/ );
		const link = screen.getByRole( 'link', {
			name: 'Go unlimited with Pro',
		} );
		expect( link.getAttribute( 'href' ) ).toContain(
			'utm_content=voice_usage_low'
		);
	} );

	it( 'says what happens once used up', () => {
		show( <UsageNotice place="voice" />, { boot: boot( 'out', 50000 ) } );
		expect(
			document.querySelector( '.components-notice' ).textContent
		).toMatch( /New audio uses the device voice/ );
		expect(
			screen
				.getByRole( 'link', { name: 'Go unlimited with Pro' } )
				.getAttribute( 'href' )
		).toContain( 'utm_content=voice_usage_out' );
	} );
} );
