import '@testing-library/jest-dom';
import { act, screen } from '@testing-library/react';

import { renderWithApp } from '../test-utils';
import useSettingsForm from './use-settings-form';

/** The site's answer for the route. */
const STORED = { language: 'en-us', voice: 'Old browser voice', rate: 1 };

let form;

/** Shows the form's state, and hands the form to the test. */
function Probe() {
	form = useSettingsForm( 'tta/v1/voice', 'Saved.' );

	return form.values ? (
		<p>
			{ form.values.language +
				' / ' +
				( form.dirty ? 'dirty' : 'clean' ) }
		</p>
	) : null;
}

beforeEach( () => {
	window.fetch = jest.fn( ( url, options = {} ) =>
		Promise.resolve( {
			ok: true,
			status: 200,
			json: async () =>
				options.method === 'POST'
					? { ...STORED, ...JSON.parse( options.body ) }
					: STORED,
		} )
	);
} );

afterEach( () => {
	delete window.fetch;
} );

describe( 'useSettingsForm', () => {
	it( 'counts a value set on screen as an unsaved change', async () => {
		renderWithApp( <Probe /> );
		await screen.findByText( 'en-us / clean' );

		act( () => form.set( 'language', 'en-US' ) );

		expect( screen.getByText( 'en-US / dirty' ) ).toBeInTheDocument();
	} );

	// A screen that tidies a stored value the way the site already reads it
	// (an extension's engine, for example) must not open as "Unsaved changes".
	it( 'does not count a settled value as an unsaved change', async () => {
		renderWithApp( <Probe /> );
		await screen.findByText( 'en-us / clean' );

		act( () => form.settle( 'language', 'en-US' ) );

		expect( screen.getByText( 'en-US / clean' ) ).toBeInTheDocument();
		expect( form.saved.language ).toBe( 'en-US' );
	} );

	it( 'still saves a change made after a value was settled', async () => {
		renderWithApp( <Probe /> );
		await screen.findByText( 'en-us / clean' );

		act( () => form.settle( 'language', 'en-US' ) );
		act( () => form.set( 'rate', 1.5 ) );
		await act( async () => form.save() );

		const posts = window.fetch.mock.calls.filter(
			( [ , options = {} ] ) => options.method === 'POST'
		);
		expect( posts ).toHaveLength( 1 );
		expect( JSON.parse( posts[ 0 ][ 1 ].body ) ).toEqual( { rate: 1.5 } );
	} );
} );
