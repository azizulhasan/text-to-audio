/**
 * TTS-266 (beta.16): every stylesheet the plugin loads from admin/css must be
 * one the release ZIP contains. gulpfile.js leaves admin/css/*.css (the
 * unminified sources) out of the ZIP, and beta.14/beta.15 loaded the post
 * editor's audio panel from css/atlasvoice-audio-panel.css, so the released
 * panel had no styles. Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );

const phpFiles = ( dir ) => readdirSync( join( root, dir ) ).flatMap( ( name ) => {
    const path = join( dir, name );
    return statSync( join( root, path ) ).isDirectory() ? phpFiles( path ) : ( name.endsWith( '.php' ) ? [ path ] : [] );
} );

// Paths like 'css/foo.css' passed next to plugin_dir_url( __FILE__ ) in admin/.
const loaded = phpFiles( 'admin' ).flatMap( ( file ) =>
    [ ...readFileSync( join( root, file ), 'utf8' ).matchAll( /'(css\/[A-Za-z0-9_./-]+\.css)'/g ) ]
        .map( ( m ) => ( { file, css: 'admin/' + m[ 1 ] } ) )
);

const tracked = new Set( execFileSync( 'git', [ 'ls-files', 'admin/css' ], { cwd: root, encoding: 'utf8' } ).split( /\r?\n/ ) );

test( 'the plugin loads some admin stylesheets (the scan works)', () => {
    assert.ok( loaded.length >= 4 );
} );

test( 'no loaded stylesheet is one the release ZIP leaves out (admin/css/*.css)', () => {
    const left_out = loaded.filter( ( { css } ) => /^admin\/css\/[^/]+\.css$/.test( css ) );
    assert.deepEqual( left_out.map( ( { file, css } ) => `${ file }: ${ css }` ), [] );
} );

test( 'every loaded stylesheet is committed', () => {
    const missing = loaded.filter( ( { css } ) => ! tracked.has( css ) );
    assert.deepEqual( missing.map( ( { file, css } ) => `${ file }: ${ css }` ), [] );
} );
