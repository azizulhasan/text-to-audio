/**
 * TTS-266 (owner decision 2026-12-04): AtlasVoice TTS's free plan is 50,000
 * characters a month per AtlasVoice account. Run with: npm test
 *
 * The number has one source, TTA_AtlasVoice_Service::free_monthly_chars().
 * beta.14 had "100,000" written into six shipped places; these tests fail if a
 * written-in allowance comes back.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, readdirSync, statSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );

const files = ( path, ext ) => {
    const full = join( root, path );
    if ( ! existsSync( full ) ) {
        return [];
    }
    if ( statSync( full ).isFile() ) {
        return ext.some( ( e ) => full.endsWith( e ) ) ? [ full ] : [];
    }
    return readdirSync( full ).flatMap( ( name ) => ( 'node_modules' === name ? [] : files( join( path, name ), ext ) ) );
};

// What ships (gulpfile.js productionSrc) plus the React sources it is built from.
// Jest files are never built or shipped; their usage fixtures are not claims.
const notTest = ( file ) => ! /.test.js$/.test( file );

const shipped = [
    ...files( 'src', [ '.js' ] ).filter( notTest ),
    ...files( 'includes', [ '.php' ] ),
    ...files( 'api', [ '.php' ] ),
    ...files( 'admin', [ '.php', '.js' ] ),
    ...files( 'readme.txt', [ '.txt' ] ),
    ...files( 'text-to-audio.php', [ '.php' ] ),
];

const allowance = /\b100[,.\s]?000\s*(characters|chars)|(characters|chars)[^.\n]{0,20}\b100[,.\s]?000\b/i;

test( 'no shipped file says the free plan is 100,000 characters', () => {
    const found = [];
    for ( const file of shipped ) {
        readFileSync( file, 'utf8' ).split( /\r?\n/ ).forEach( ( line, i ) => {
            if ( allowance.test( line ) ) {
                found.push( `${ file.slice( root.length ) }:${ i + 1 }` );
            }
        } );
    }
    assert.deepEqual( found, [] );
} );

test( 'the free allowance is written down once, in TTA_AtlasVoice_Service', () => {
    const owners = [];
    for ( const file of [ ...files( 'src', [ '.js' ] ).filter( notTest ), ...files( 'includes', [ '.php' ] ), ...files( 'api', [ '.php' ] ) ] ) {
        if ( /\b50[,.]?000\b/.test( readFileSync( file, 'utf8' ) ) ) {
            owners.push( file.slice( root.length ).replace( /\\/g, '/' ) );
        }
    }
    assert.deepEqual( owners, [ 'includes/TTA_AtlasVoice_Service.php' ] );
    assert.match( readFileSync( join( root, 'includes/TTA_AtlasVoice_Service.php' ), 'utf8' ), /const FREE_MONTHLY_CHARS = 50000;/ );
} );

test( 'the screens read the allowance the page was given, and say it is per account', () => {
    const helper = readFileSync( join( root, 'src/dashboard/components/dashboard/atlasvoice/freeAllowance.js' ), 'utf8' );
    assert.match( helper, /source\?\.freeChars/ );
    const service = readFileSync( join( root, 'includes/TTA_AtlasVoice_Service.php' ), 'utf8' );
    assert.match( service, /'freeChars'\s*=>\s*self::free_monthly_chars\(\)/ );
    assert.match( service, /apply_filters\( 'atlasvoice_free_monthly_chars'/ );
    for ( const file of [ 'AtlasVoiceSettingsCard.js', 'AtlasVoiceTtsOffer.js', 'WhatsNew.js' ] ) {
        const source = readFileSync( join( root, 'src/dashboard/components/dashboard/atlasvoice', file ), 'utf8' );
        assert.match( source, /freeMonthlyCharsText\(/, file );
        assert.match( source, /per account/, file );
    }
    assert.match( readFileSync( join( root, 'includes/TTA_Notices.php' ), 'utf8' ), /free_monthly_chars\(\)/ );
} );

test( 'the new admin app gets the allowance from the page, not a string (TTS-347)', () => {
    const app = readFileSync( join( root, 'admin/Admin_App.php' ), 'utf8' );
    const line = app.split( '\n' ).find( ( l ) => l.includes( "'freeChars'" ) ) || '';
    assert.ok( line.includes( 'TTA_AtlasVoice_Service::free_monthly_chars()' ), line );
    const helper = readFileSync( join( root, 'src/admin-app/src/util/free-allowance.js' ), 'utf8' );
    assert.ok( helper.includes( 'atlasvoiceBoot?.freeChars' ) );
} );
