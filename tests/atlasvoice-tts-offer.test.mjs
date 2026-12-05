/**
 * TTS-266 (2.4.0 release): the "NEW · FREE AtlasVoice TTS" card in Listening.
 * Run with: npm test
 *
 * 1. "Switch to AtlasVoice TTS" did nothing on a site that was already
 *    connected: the player was only switched after a new connect, so the
 *    panel showed "Connected" and the browser voice stayed.
 * 2. "Hear it first" went to Settings, whose sample shows only on sites that
 *    are not connected, so there was nothing to hear. It now opens the live
 *    demo page on our site.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );
const offerSource = readFileSync( join( root, 'src/dashboard/components/dashboard/atlasvoice/AtlasVoiceTtsOffer.js' ), 'utf8' );

const files = ( dir ) => readdirSync( join( root, dir ) ).flatMap( ( name ) => {
    const path = join( dir, name );
    return statSync( join( root, path ) ).isDirectory() ? files( path ) : ( name.endsWith( '.js' ) ? [ path ] : [] );
} );

const loadAction = async () => {
    const mod = await import( pathToFileURL( join( root, 'src/dashboard/components/dashboard/atlasvoice/atlasvoiceTtsOfferAction.js' ) ).href );
    return mod.atlasVoiceTtsOfferAction;
};

test( 'a connected site is switched straight away', async () => {
    const action = await loadAction();
    assert.equal( action( { connected: true, pendingApproval: false, plan: 'premium' } ), 'switch' );
    assert.equal( action( { connected: true, pendingApproval: false, plan: 'free' } ), 'switch' );
} );

test( 'a site waiting for email approval is switched too (visitors keep the browser voice until approved)', async () => {
    const action = await loadAction();
    assert.equal( action( { connected: true, pendingApproval: true } ), 'switch' );
} );

test( 'a site that is not connected, or whose key was revoked, is asked to connect', async () => {
    const action = await loadAction();
    assert.equal( action( { connected: false } ), 'connect' );
    assert.equal( action( { connected: false, keyRevoked: true } ), 'connect' );
    assert.equal( action( null ), 'connect' );
    assert.equal( action( undefined ), 'connect' );
} );

test( 'the card switches the player outside a new connect, too', () => {
    assert.match( offerSource, /atlasVoiceTtsOfferAction\(/, 'the card decides with the shared rule' );
    const calls = offerSource.match( /switchPlayer\b/g ) || [];
    // Definition + onConnected + at least one direct call for connected sites.
    assert.ok( calls.length >= 3, `switchPlayer is used ${ calls.length } times` );
} );

test( '"Hear it first" opens the demo page in a new tab, not Settings', () => {
    assert.doesNotMatch( offerSource, /hear=atlasvoice-tts/ );
    assert.match( offerSource, /proUrl\(\s*"listening_atlasvoice_tts_offer",\s*"demo"\s*\)/ );
    assert.match( offerSource, /target="_blank"/ );
    assert.match( offerSource, /rel="noopener noreferrer"/ );
} );

test( 'no built dashboard file links the offer to the empty Settings sample', () => {
    const found = files( 'admin/js/build' ).filter( ( file ) => readFileSync( join( root, file ), 'utf8' ).includes( '#/?hear=atlasvoice-tts' ) );
    assert.deepEqual( found, [] );
} );
