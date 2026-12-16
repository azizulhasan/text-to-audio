/**
 * TTS-347: the setup's Look step scrolled sideways on a phone (444 px page in
 * a 390 px screen). The preview box is a grid item, and a grid item's default
 * min-width (auto) let the audio player's one-line title set its width.
 * Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );
const css = readFileSync( join( root, 'src/admin-app/src/styles/app.css' ), 'utf8' ).replace( /\r\n/g, '\n' );

/**
 * The declarations of the first rule with exactly this selector.
 *
 * @param {string} selector The rule's selector.
 * @return {string} What is between its braces.
 */
function rule( selector ) {
	const start = css.indexOf( selector + ' {' );
	assert.notEqual( start, -1, `${ selector } has a rule` );
	return css.slice( start, css.indexOf( '}', start ) );
}

test( 'the setup preview box may shrink below the audio player title, so a phone does not scroll sideways', () => {
	assert.match( rule( '.atlasvoice-root .atlasvoice-setup-preview' ), /min-width:\s*0/ );
} );

test( 'every picture of the player shows the pointer cursor, the MP3 player too (owner review 2026-12-16)', () => {
	const rules = css.split( '}' ).filter( ( r ) => /cursor:\s*pointer/.test( r ) ).join( '}' );
	assert.match( rules, /\.atlasvoice-audio-player[\s,{]/ );
	assert.match( rules, /\.atlasvoice-look-player[\s,{]/ );
} );
