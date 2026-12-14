import { fireEvent, render, screen } from '@testing-library/react';

import { KIND_BLOCKED, KIND_NOT_JSON, KIND_SIGNED_OUT } from '../api';
import { AppContext } from '../app-context';
import ApiError, { explain } from './ApiError';

const boot = {
	version: '2.4.2',
	restUrl: 'https://a.test/wp-json/',
	classicUrl:
		'https://a.test/wp-admin/admin.php?page=text-to-audio&atlasvoice_ui=classic',
	loginUrl: 'https://a.test/wp-login.php',
	supportUrl: 'https://atlasaidev.com/contact-us/',
};

const show = ( failure, onRetry = () => {} ) =>
	render(
		<AppContext.Provider value={ { boot } }>
			<ApiError failure={ failure } onRetry={ onRetry } />
		</AppContext.Provider>
	);

const failure = ( kind ) =>
	Object.assign( new Error( 'x' ), {
		kind,
		status: 401,
		method: 'GET',
		path: 'tta/v1/overview',
	} );

describe( 'ApiError', () => {
	it( 'explains a blocked API with a fix, retry and the classic screens', () => {
		const retry = jest.fn();
		show( failure( KIND_BLOCKED ), retry );

		expect( screen.getByRole( 'alert' ) ).toBeTruthy();
		expect(
			screen.getByText( explain( KIND_BLOCKED ).title )
		).toBeTruthy();
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect( retry ).toHaveBeenCalledTimes( 1 );
		expect(
			screen
				.getByRole( 'link', { name: 'Use the classic screens' } )
				.getAttribute( 'href' )
		).toBe( boot.classicUrl );
		expect(
			screen.queryByRole( 'link', { name: 'Log in again' } )
		).toBeNull();
	} );

	it( 'offers to log in again only when signed out', () => {
		show( failure( KIND_SIGNED_OUT ) );
		expect(
			screen
				.getByRole( 'link', { name: 'Log in again' } )
				.getAttribute( 'href' )
		).toBe( boot.loginUrl );
	} );

	it( 'shows a support line with the route and kind', () => {
		show( failure( KIND_NOT_JSON ) );
		expect(
			screen.getByText(
				/AtlasVoice 2\.4\.2 \| GET tta\/v1\/overview \| 401/
			)
		).toBeTruthy();
	} );

	it( 'gives every kind its own title', () => {
		const titles = [
			'no_answer',
			'signed_out',
			'blocked',
			'route_missing',
			'not_json',
		].map( ( k ) => explain( k ).title );
		expect( new Set( titles ).size ).toBe( 5 );
	} );
} );
