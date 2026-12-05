/**
 * TTS-266 regression test (Plugin Check on 2.4.0-beta.14). Run with: npm test
 *
 * WordPress.org's Plugin Check reports a raw unlink() as an error; shipped
 * code deletes files with WP_Filesystem or wp_delete_file(). beta.14 had one
 * left in api/TTA_Api_Routes.php (the word-timing sidecar).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );

// Shipped PHP (gulpfile.js productionSrc keeps these; vendor/ is third-party).
const shipped = [ 'api', 'includes', 'admin', 'libs', 'text-to-audio.php' ];

const phpFiles = ( path ) => {
    const full = join( root, path );
    if ( statSync( full ).isFile() ) {
        return full.endsWith( '.php' ) ? [ full ] : [];
    }
    return readdirSync( full ).flatMap( ( name ) => phpFiles( join( path, name ) ) );
};

test( 'shipped PHP never calls unlink() directly', () => {
    const found = [];
    for ( const file of shipped.flatMap( phpFiles ) ) {
        readFileSync( file, 'utf8' ).split( /\r?\n/ ).forEach( ( line, i ) => {
            // A bare unlink( call, not $fs->delete / wp_delete_file / a method named *unlink.
            if ( /(^|[^\w>:$])@?unlink\s*\(/.test( line ) && ! /^\s*(\*|\/\/)/.test( line ) ) {
                found.push( `${ file.slice( root.length ) }:${ i + 1 }` );
            }
        } );
    }
    assert.deepEqual( found, [], 'Use wp_delete_file() or WP_Filesystem instead' );
} );
