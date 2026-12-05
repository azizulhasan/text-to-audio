/**
 * TTS-266 (beta.16): the AtlasVoice TTS Connect / Move-site buttons sit inside
 * their card. `.tta_btn` is built for the page's Save bar (sticky, full width),
 * so on a phone the Connect button floated over the card text; its disabled
 * state fell back to Bootstrap blue; and it had no visible keyboard focus
 * (WCAG 2.4.7). The fix is scoped to the card, not to `.tta_btn` globally.
 * Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );
const read = ( path ) => readFileSync( join( root, path ), 'utf8' );

const card = read( 'src/dashboard/components/dashboard/listening/tts-providers/AtlasVoiceTTSSettings.js' );
const css = read( 'admin/css/text-to-audio-dashboard.css' );
const shipped = read( 'admin/css/minify/text-to-audio-dashboard.min.css' );

// The bodies of every rule whose selector list names exactly `selector`.
const rule = ( source, selector ) => source
    .replace( /\/\*[\s\S]*?\*\//g, '' )
    .split( '}' )
    .map( ( chunk ) => {
        const open = chunk.lastIndexOf( '{' );
        const selectors = chunk.slice( 0, open ).split( '{' ).pop();
        return { selectors: selectors.split( ',' ).map( ( s ) => s.trim().replace( /\s+/g, ' ' ) ), body: chunk.slice( open + 1 ) };
    } )
    .filter( ( r ) => r.selectors.includes( selector ) )
    .map( ( r ) => r.body )
    .join( ';' );

test( 'both card buttons carry the card-scoped class', () => {
    const buttons = card.match( /<Button className="tta_btn[^"]*"[^>]*onClick=\{(connect|moveSite)\}/g ) || [];
    assert.equal( buttons.length, 2, 'Connect and Move-site buttons found' );
    for ( const button of buttons ) {
        assert.match( button, /atlasvoice-connect-btn/ );
    }
} );

for ( const [ name, source ] of [ [ 'source', css ], [ 'shipped .min.css', shipped ] ] ) {
    test( `${ name }: the card buttons do not stick over the card text`, () => {
        assert.match( rule( source, '.tta_voice_card .atlasvoice-connect-btn' ), /position:\s*static/ );
    } );

    test( `${ name }: disabled card buttons stay AtlasVoice orange`, () => {
        const body = rule( source, '.tta_voice_card .atlasvoice-connect-btn:disabled' );
        assert.match( body, /background-color:\s*(#ff7853|rgba?\(\s*255,\s*120,\s*83)/i );
    } );

    test( `${ name }: keyboard focus on the card buttons is visible`, () => {
        const body = rule( source, '.tta_voice_card .atlasvoice-connect-btn:focus-visible' );
        assert.match( body, /outline:\s*(3px|2px)\s+solid/ );
    } );
}

test( '.tta_btn itself is unchanged (still sticky for the Save bar)', () => {
    assert.match( rule( css, '.tta_btn' ), /position:\s*sticky/ );
} );
