import {
	buildUrl,
	isSiteWide,
	KIND_BLOCKED,
	KIND_NO_ANSWER,
	KIND_NOT_JSON,
	KIND_ROUTE_MISSING,
	KIND_SIGNED_OUT,
	onSiteWideFailure,
	request,
	supportLine,
} from './api';

describe( 'buildUrl', () => {
	it( 'joins the root and the route', () => {
		expect( buildUrl( 'https://a.test/wp-json/', 'tta/v1/mode' ) ).toBe(
			'https://a.test/wp-json/tta/v1/mode'
		);
		expect( buildUrl( 'https://a.test/wp-json/', '/tta/v1/mode' ) ).toBe(
			'https://a.test/wp-json/tta/v1/mode'
		);
	} );

	it( 'adds query arguments with "?" on pretty permalinks', () => {
		expect(
			buildUrl( 'https://a.test/wp-json/', 'tta/v1/x', { page: 2 } )
		).toBe( 'https://a.test/wp-json/tta/v1/x?page=2' );
	} );

	it( 'adds query arguments with "&" on plain permalinks', () => {
		expect(
			buildUrl( 'https://a.test/index.php?rest_route=/', 'tta/v1/x', {
				page: 2,
			} )
		).toBe( 'https://a.test/index.php?rest_route=/tta/v1/x&page=2' );
	} );
} );

describe( 'buildUrl with a query inside the route', () => {
	// TTS-347: "route?range=7" on plain permalinks gave "?rest_route=/route?range=7", a 404.
	it( 'moves the query out of the route on plain permalinks', () => {
		expect(
			buildUrl(
				'https://a.test/index.php?rest_route=/',
				'tta/v1/x?range=7&b=1',
				{ c: 2 }
			)
		).toBe(
			'https://a.test/index.php?rest_route=/tta/v1/x&range=7&b=1&c=2'
		);
	} );

	it( 'keeps it working on pretty permalinks', () => {
		expect(
			buildUrl( 'https://a.test/wp-json/', 'tta/v1/x?range=7' )
		).toBe( 'https://a.test/wp-json/tta/v1/x?range=7' );
	} );
} );

describe( 'request', () => {
	const boot = { restUrl: 'https://a.test/wp-json/', restNonce: 'n0nce' };

	afterEach( () => {
		delete window.fetch;
	} );

	it( 'sends the nonce and the JSON body', async () => {
		window.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			json: async () => ( { status: true } ),
		} );

		const result = await request( boot, 'tta/v1/mode', {
			method: 'POST',
			data: { action: 'revert' },
		} );

		expect( result ).toEqual( { status: true } );
		const [ url, options ] = window.fetch.mock.calls[ 0 ];
		expect( url ).toBe( 'https://a.test/wp-json/tta/v1/mode' );
		expect( options.headers[ 'X-WP-Nonce' ] ).toBe( 'n0nce' );
		expect( options.body ).toBe( '{"action":"revert"}' );
		expect( options.credentials ).toBe( 'same-origin' );
	} );

	it( 'rejects with the server message and status', async () => {
		window.fetch = jest.fn().mockResolvedValue( {
			ok: false,
			status: 403,
			json: async () => ( { code: 'rest_forbidden', message: 'No.' } ),
		} );

		await expect( request( boot, 'tta/v1/mode' ) ).rejects.toMatchObject( {
			message: 'No.',
			status: 403,
			code: 'rest_forbidden',
		} );
	} );

	it( 'rejects with the status when the answer is not JSON', async () => {
		window.fetch = jest.fn().mockResolvedValue( {
			ok: false,
			status: 502,
			json: async () => {
				throw new Error( 'not json' );
			},
		} );

		await expect( request( boot, 'tta/v1/mode' ) ).rejects.toMatchObject( {
			message: 'HTTP 502',
			status: 502,
		} );
	} );
} );

// TTS-347 gap 1: a broken REST answer must never leave a screen on its spinner.
describe( 'request failure kinds', () => {
	const boot = {
		restUrl: 'https://a.test/wp-json/',
		restNonce: 'old',
		ajaxUrl: 'https://a.test/wp-admin/admin-ajax.php',
		version: '2.4.2',
	};

	const answer = ( status, json, text = '' ) => ( {
		ok: status >= 200 && status < 300,
		status,
		headers: { get: () => ( json ? 'application/json' : 'text/html' ) },
		json: async () => {
			if ( ! json ) {
				throw new Error( 'not json' );
			}
			return json;
		},
		text: async () => text,
	} );

	afterEach( () => {
		delete window.fetch;
		boot.restNonce = 'old';
	} );

	it( 'rejects a 200 answer that is not JSON (a PHP notice) instead of returning null', async () => {
		window.fetch = jest.fn().mockResolvedValue( answer( 200, null ) );

		await expect( request( boot, 'tta/v1/mode' ) ).rejects.toMatchObject( {
			kind: KIND_NOT_JSON,
			status: 200,
		} );
	} );

	it( 'marks a request that got no answer at all', async () => {
		window.fetch = jest
			.fn()
			.mockRejectedValue( new TypeError( 'Failed to fetch' ) );

		await expect( request( boot, 'tta/v1/mode' ) ).rejects.toMatchObject( {
			kind: KIND_NO_ANSWER,
			status: 0,
		} );
	} );

	it( 'renews an expired nonce once and retries the request', async () => {
		window.fetch = jest
			.fn()
			.mockResolvedValueOnce(
				answer( 403, {
					code: 'rest_cookie_invalid_nonce',
					message: 'Cookie check failed',
				} )
			)
			.mockResolvedValueOnce( answer( 200, null, 'a1b2c3d4e5' ) )
			.mockResolvedValueOnce( answer( 200, { ok: 1 } ) );

		await expect( request( boot, 'tta/v1/mode' ) ).resolves.toEqual( {
			ok: 1,
		} );
		expect( window.fetch.mock.calls[ 1 ][ 0 ] ).toBe(
			'https://a.test/wp-admin/admin-ajax.php?action=rest-nonce'
		);
		expect(
			window.fetch.mock.calls[ 2 ][ 1 ].headers[ 'X-WP-Nonce' ]
		).toBe( 'a1b2c3d4e5' );
		expect( boot.restNonce ).toBe( 'a1b2c3d4e5' );
	} );

	it( 'says the admin is signed out when WordPress gives no new nonce', async () => {
		window.fetch = jest
			.fn()
			.mockResolvedValueOnce(
				answer( 403, {
					code: 'rest_cookie_invalid_nonce',
					message: 'Cookie check failed',
				} )
			)
			.mockResolvedValueOnce( answer( 200, null, '0' ) );

		await expect( request( boot, 'tta/v1/mode' ) ).rejects.toMatchObject( {
			kind: KIND_SIGNED_OUT,
		} );
	} );

	it( 'sorts refusals and missing routes', async () => {
		window.fetch = jest
			.fn()
			.mockResolvedValue(
				answer( 401, { code: 'rest_cannot_access', message: 'No.' } )
			);
		await expect( request( boot, 'tta/v1/mode' ) ).rejects.toMatchObject( {
			kind: KIND_BLOCKED,
			message: 'No.',
		} );

		window.fetch = jest
			.fn()
			.mockResolvedValue(
				answer( 404, { code: 'rest_no_route', message: 'No route' } )
			);
		await expect( request( boot, 'tta/v1/mode' ) ).rejects.toMatchObject( {
			kind: KIND_ROUTE_MISSING,
		} );
	} );

	it( 'leaves an ordinary refusal (a bad value) to the screen', async () => {
		window.fetch = jest
			.fn()
			.mockResolvedValue(
				answer( 400, { code: 'rest_invalid_param', message: 'Bad.' } )
			);

		const failure = await request( boot, 'tta/v1/mode' ).catch(
			( error ) => error
		);
		expect( failure.kind ).toBe( '' );
		expect( isSiteWide( failure ) ).toBe( false );
	} );

	it( 'tells listeners about a site-wide failure of a read, not of a save', async () => {
		const heard = [];
		const stop = onSiteWideFailure( ( failure ) =>
			heard.push( failure.kind )
		);
		window.fetch = jest.fn().mockResolvedValue( answer( 200, null ) );

		await request( boot, 'tta/v1/mode' ).catch( () => {} );
		await request( boot, 'tta/v1/mode', {
			method: 'POST',
			data: { a: 1 },
		} ).catch( () => {} );
		stop();
		await request( boot, 'tta/v1/mode' ).catch( () => {} );

		expect( heard ).toEqual( [ KIND_NOT_JSON ] );
	} );

	it( 'builds a support line without the nonce or any secret', () => {
		const failure = Object.assign( new Error( 'x' ), {
			kind: KIND_NOT_JSON,
			status: 200,
			code: '',
			method: 'GET',
			path: 'tta/v1/mode',
			html: true,
		} );

		const line = supportLine( boot, failure, 'https:' );
		expect( line ).toBe(
			'AtlasVoice 2.4.2 | GET tta/v1/mode | 200 | not_json | html | pretty permalinks | page https, api https'
		);
		expect( line ).not.toContain( 'old' );
	} );
} );
