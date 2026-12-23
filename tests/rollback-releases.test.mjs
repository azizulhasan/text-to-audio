/**
 * TTS-266 release guard. Run with: npm test
 *
 * The Versions screen pairs each older AtlasVoice with the Pro released with
 * it (TTA_Rollback_Source_WordPress_Org::RELEASES). The table stopped at 2.3.16
 * for thirteen releases. Every released 2.3.x and 2.4.x tag (from 2.3.9, where
 * the table starts) must have a line, so the release commit fails here until it is added.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { execFileSync } from 'node:child_process';

const root   = new URL( '..', import.meta.url );
const source = readFileSync( new URL( 'includes/TTA_Rollback_Source_WordPress_Org.php', root ), 'utf8' );
const table  = source.slice( source.indexOf( 'const RELEASES' ), source.indexOf( ');', source.indexOf( 'const RELEASES' ) ) );
const listed = new Set( [ ...table.matchAll( /'(\d+\.\d+\.\d+)'\s*=>/g ) ].map( ( m ) => m[ 1 ] ) );

const newer = ( a, b ) => {
    const x = a.split( '.' ).map( Number );
    const y = b.split( '.' ).map( Number );
    for ( let i = 0; i < 3; i++ ) {
        if ( x[ i ] !== y[ i ] ) {
            return x[ i ] > y[ i ];
        }
    }
    return false;
};

let tags = null;
try {
    tags = execFileSync( 'git', [ 'tag', '--list', '2.3.*', '2.4.*' ], { cwd: root, encoding: 'utf8' } )
        .split( /\r?\n/ )
        .filter( ( t ) => /^2\.[34]\.\d+$/.test( t ) );
} catch ( e ) {
    tags = null; // Not a git checkout (e.g. an unpacked ZIP): nothing to compare.
}

test( 'every released 2.3.x and 2.4.x version has a line in the rollback release table', { skip: ! tags || ! tags.length }, () => {
    const missing = tags.filter( ( t ) => ! newer( '2.3.9', t ) && ! listed.has( t ) );
    assert.deepEqual( missing, [], `Add these to TTA_Rollback_Source_WordPress_Org::RELEASES with the Pro released with them: ${ missing.join( ', ' ) }` );
} );

test( 'every line names a Pro partner', () => {
    const lines = [ ...table.matchAll( /'(\d+\.\d+\.\d+)'\s*=>\s*array\(([^)]*)\)/g ) ];
    assert.ok( lines.length > 0 );
    for ( const [ , version, body ] of lines ) {
        assert.match( body, /'partner'\s*=>\s*'3\.\d+\.\d+'/, `${ version } has no Pro partner` );
    }
} );
