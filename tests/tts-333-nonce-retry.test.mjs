/**
 * TTS-333: the dashboard's REST helpers retry once, with a fresh nonce, when
 * WordPress answers 403 rest_cookie_invalid_nonce. Nothing else is retried.
 *   npm test
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */
import { test, beforeEach } from 'node:test';
import assert from 'node:assert/strict';

globalThis.window = globalThis;
globalThis.location = { pathname: '/', search: '', href: 'https://site.test/' };
globalThis.document = {};
globalThis.MutationObserver = class { observe() {} };
const api = await import( new URL( '../src/dashboard/components/context/utilities.js', import.meta.url ).href );

const SAVE = 'https://site.test/wp-json/tta/v1/settings-data';
const RENEW = 'https://site.test/wp-admin/admin-ajax.php?action=rest-nonce';
const refused = () => Response.json( { code: 'rest_cookie_invalid_nonce', message: 'Cookie check failed', data: { status: 403 } }, { status: 403 } );

let calls;
const answer = ( ...responses ) => {
    calls = [];
    globalThis.fetch = async ( url, options = {} ) => {
        calls.push( { url, options, nonce: options.headers?.[ 'X-WP-Nonce' ] } );
        const next = responses.shift();
        if ( next instanceof Error ) throw next;
        return next;
    };
};

beforeEach( () => {
    globalThis.ttsObj = { rest_nonce: 'aaaaaaaaaa', admin_url: 'https://site.test/wp-admin/' };
    globalThis.ttsObjPro = { rest_nonce: 'aaaaaaaaaa' };
    globalThis.tta_obj = { rest_nonce: 'aaaaaaaaaa' };
} );

test( 'a refused nonce is renewed through WordPress and the same request is sent once more', async () => {
    answer( refused(), new Response( 'bbbbbbbbbb' ), Response.json( { status: true } ) );
    const body = new FormData();
    body.append( 'fields', '{}' );
    assert.deepEqual( await api.postData( SAVE, body ), { status: true } );
    assert.deepEqual( calls.map( ( c ) => c.url ), [ SAVE, RENEW, SAVE ] );
    assert.deepEqual( [ calls[ 0 ].nonce, calls[ 2 ].nonce ], [ 'aaaaaaaaaa', 'bbbbbbbbbb' ] );
    assert.equal( calls[ 2 ].options.method, 'POST' );
    assert.equal( calls[ 2 ].options.body, body );
} );

test( 'the fresh nonce is stored for every later request', async () => {
    answer( refused(), new Response( 'bbbbbbbbbb' ), Response.json( {} ), Response.json( {} ) );
    await api.postData( SAVE, {} );
    assert.deepEqual( [ ttsObj, ttsObjPro, tta_obj ].map( ( o ) => o.rest_nonce ), Array( 3 ).fill( 'bbbbbbbbbb' ) );
    await api.getData( SAVE );
    assert.equal( calls.length, 4 );
    assert.equal( calls[ 3 ].nonce, 'bbbbbbbbbb' );
} );

test( 'all three helpers retry', async () => {
    for ( const send of [ () => api.postData( SAVE, {}, 'GET' ), () => api.postWithoutImage( SAVE, {} ), () => api.getData( SAVE ) ] ) {
        answer( refused(), new Response( 'cccccccccc' ), Response.json( { ok: 1 } ) );
        assert.deepEqual( await send(), { ok: 1 } );
        assert.equal( calls.length, 3 );
    }
} );

test( 'a second refusal reaches the screen; there is no third try', async () => {
    answer( refused(), new Response( 'bbbbbbbbbb' ), refused() );
    assert.equal( ( await api.postData( SAVE, {} ) ).code, 'rest_cookie_invalid_nonce' );
    assert.equal( calls.length, 3 );
} );

test( 'another 403, another error with that code, and a good answer are sent once', async () => {
    for ( const response of [
        Response.json( { code: 'rest_forbidden' }, { status: 403 } ),
        new Response( '<h1>Blocked</h1>', { status: 403 } ),
        Response.json( { code: 'rest_cookie_invalid_nonce' }, { status: 500 } ),
        Response.json( { status: true } ),
    ] ) {
        answer( response.clone() );
        await api.postData( SAVE, {} ).catch( () => {} );
        assert.equal( calls.length, 1 );
        assert.equal( ttsObj.rest_nonce, 'aaaaaaaaaa' );
    }
} );

test( 'no usable fresh nonce (logged out, or no connection): the first answer is shown', async () => {
    for ( const renewal of [ new Response( '0' ), new Response( 'x', { status: 400 } ), new Error( 'offline' ) ] ) {
        answer( refused(), renewal );
        assert.equal( ( await api.postData( SAVE, {} ) ).code, 'rest_cookie_invalid_nonce' );
        assert.equal( calls.length, 2 );
        assert.equal( ttsObj.rest_nonce, 'aaaaaaaaaa' );
    }
} );

test( 'without the admin address (front-end pages) nothing is renewed', async () => {
    delete ttsObj.admin_url;
    answer( refused() );
    assert.equal( ( await api.postData( SAVE, {} ) ).code, 'rest_cookie_invalid_nonce' );
    assert.equal( calls.length, 1 );
} );

const form = ( method ) => {
    const body = new FormData();
    body.append( 'method', method );
    return body;
};

test( 'a save refused twice fails, so the error is never kept as settings', async () => {
    answer( refused(), new Response( '0' ) );
    await assert.rejects( api.postWithoutImage( SAVE, form( 'post' ) ), /Cookie check failed/ );
    answer( Response.json( { code: 'internal_server_error', message: 'Broken', data: { status: 500 } }, { status: 500 } ) );
    await assert.rejects( api.postWithoutImage( SAVE, form( 'post' ) ), /Broken/ );
} );

test( 'a refused load and the plugin\'s own answers reach the screen as before', async () => {
    answer( refused(), new Response( '0' ) );
    const load = await api.postWithoutImage( SAVE, form( 'get' ) );
    assert.equal( api.isRestError( load ), true );
    for ( const own of [ { status: true, data: { a: 1 } }, { status: false, code: 'project_exists', message: 'x' }, { status: true, data: { status: 403 } } ] ) {
        answer( Response.json( own ) );
        assert.deepEqual( await api.postWithoutImage( SAVE + '-own', form( 'post' ) ), own );
        assert.equal( api.isRestError( own ), false );
    }
} );

test( 'the Settings screen refuses an error as its settings', async () => {
    const { readFileSync } = await import( 'node:fs' );
    const source = readFileSync( new URL( '../src/dashboard/components/dashboard/settings/Settings.js', import.meta.url ), 'utf8' );
    assert.match( source, /if \(isRestError\(res\)\) throw[^\n]*\r?\n\s*setSettings\(\{\.\.\.settings, \.\.\.res\.data\}\)/ );
} );

test( 'after a failed load the screen shows defaults, so its save is not sent until a load works', async () => {
    const failures = [
        () => refused(),
        () => Response.json( { code: 'internal_server_error', data: { status: 500 } }, { status: 500 } ),
        () => new Response( '<h1>Blocked</h1>', { status: 403 } ),
        () => new Error( 'offline' ),
    ];
    for ( const failure of failures ) {
        answer( failure(), new Response( '0' ) );
        await api.postWithoutImage( SAVE, form( 'get' ) ).catch( () => {} );

        answer( Response.json( { status: true } ) );
        await assert.rejects( api.postWithoutImage( SAVE, form( 'post' ) ), ( error ) => true === error.notLoaded );
        assert.equal( calls.length, 0 );
        // Another screen's settings were loaded, so they can be saved.
        assert.deepEqual( await api.postWithoutImage( SAVE + '-other', form( 'post' ) ), { status: true } );

        answer( Response.json( { status: true, data: {} } ), Response.json( { status: true } ) );
        await api.postWithoutImage( SAVE, form( 'get' ) );
        assert.deepEqual( await api.postWithoutImage( SAVE, form( 'post' ) ), { status: true } );
    }
} );

test( 'a refused save does not stop the next save', async () => {
    answer( refused(), new Response( '0' ), Response.json( { status: true } ) );
    await assert.rejects( api.postWithoutImage( SAVE, form( 'post' ) ) );
    assert.deepEqual( await api.postWithoutImage( SAVE, form( 'post' ) ), { status: true } );
} );

test( 'every settings screen says to reload the page when its settings were not loaded', async () => {
    const { readFileSync } = await import( 'node:fs' );
    const read = ( path ) => readFileSync( new URL( '../src/dashboard/' + path, import.meta.url ), 'utf8' );
    const { saveErrorText } = await import( new URL( '../src/dashboard/components/context/saveErrorText.js', import.meta.url ).href );
    assert.match( saveErrorText( Object.assign( new Error(), { notLoaded: true } ) ), /reload the page/ );
    assert.match( saveErrorText( new Error( 'x' ) ), /error saving your settings/ );
    for ( const screen of [ 'aliases/Aliases', 'analitics/Analitics', 'compatibility/Compatibility', 'customize/Customize', 'highlight/Highlight', 'listening/Listening', 'settings/Settings' ] ) {
        assert.match( read( `components/dashboard/${ screen }.js` ), /toast\(\s*saveErrorText\(err\)/, screen );
    }
    assert.match( read( 'css-selectors/CSSSelectorsForPosts.js' ), /toast\(\s*saveErrorText\(err\)/ );
    // Analytics loads and saves at two addresses, so it refuses the error itself.
    assert.match( read( 'components/dashboard/analitics/Analitics.js' ), /if \(isRestError\(res\)\) throw[^\n]*\r?\n\s*setAnalytics\(/ );
} );
