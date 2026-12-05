/**
 * TTS-266 (2.4.0 release): the dashboard sidebar must not invite anyone to
 * the 2.4 / Pro 3.5 beta once 2.4.0 is released. The beta card hid itself by
 * version only, and with Pro active it compared the Pro version, so a site on
 * Free 2.4.0 with Pro 3.4.18 (every Pro site between the wp.org and Freemius
 * updates) was shown "New · Pro 3.5 beta / Join the beta". Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );

const files = ( dir, ext ) => readdirSync( join( root, dir ) ).flatMap( ( name ) => {
    const path = join( dir, name );
    return statSync( join( root, path ) ).isDirectory() ? files( path, ext ) : ( name.endsWith( ext ) ? [ path ] : [] );
} );

// What a user can see: the built dashboard bundles and their chunks.
const built = files( 'admin/js/build', '.js' );

const betaInvite = [ 'tta-beta-card', 'Join the beta', 'Try the beta', '2.4 beta', 'Pro 3.5 beta', 'atlasvoice.cloud/atlasvoice-beta' ];

test( 'the built dashboard is scanned (the scan works)', () => {
    assert.ok( built.some( ( file ) => file.includes( 'chunks' ) ), 'dashboard chunks found' );
} );

test( 'no built dashboard file invites users to the beta', () => {
    const found = built.flatMap( ( file ) => {
        const text = readFileSync( join( root, file ), 'utf8' );
        return betaInvite.filter( ( phrase ) => text.includes( phrase ) ).map( ( phrase ) => `${ file }: ${ phrase }` );
    } );
    assert.deepEqual( found, [] );
} );

test( 'the dashboard source no longer renders a beta invitation', () => {
    const found = files( 'src', '.js' ).filter( ( file ) => /BetaInviteCard|betaUrl\(/.test( readFileSync( join( root, file ), 'utf8' ) ) );
    assert.deepEqual( found, [] );
} );
