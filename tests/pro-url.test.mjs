/**
 * TTS-405: the JS link builder (src/dashboard/proUrl.js) follows the config
 * PHP localizes, names a known plan, leaves an unknown one out, and is shared
 * with Pro through the 'atlasvoice_pro_url' WordPress hook.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, writeFileSync, mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const SITE = 'https://staging.atlasaidev.com';
const filters = {};

globalThis.window = {
	tta_obj: {
		pro: {
			source: 'text-to-audio',
			medium: 'plugin_admin',
			campaign: 'free_to_pro',
			bases: {
				pricing: SITE + '/plugins/text-to-speech-pro/pricing/',
				product: SITE + '/plugins/text-to-speech-pro/',
				demo: SITE + '/plugins/text-to-speech-pro/demo/',
				refund: SITE + '/refund-policy/',
			},
			plans: [ '1-yearly', '1-lifetime', '5-yearly', '5-lifetime', '10-yearly', '10-lifetime' ],
		},
	},
	wp: {
		hooks: {
			addFilter: ( name, ns, fn ) => {
				filters[ name ] = fn;
			},
		},
	},
};

// proUrl.js is an ES module without a package type; load a copy as .mjs.
const source = readFileSync( new URL( '../src/dashboard/proUrl.js', import.meta.url ), 'utf8' );
const copy = join( mkdtempSync( join( tmpdir(), 'pro-url-' ) ), 'proUrl.mjs' );
writeFileSync( copy, source );
const { proUrl } = await import( pathToFileURL( copy ).href );

test( 'a link starts at the localized site address and carries the UTM tags', () => {
	const url = new URL( proUrl( 'home_card' ) );
	assert.equal( url.origin + url.pathname, SITE + '/plugins/text-to-speech-pro/pricing/' );
	assert.equal( url.searchParams.get( 'utm_source' ), 'text-to-audio' );
	assert.equal( url.searchParams.get( 'utm_medium' ), 'plugin_admin' );
	assert.equal( url.searchParams.get( 'utm_campaign' ), 'free_to_pro' );
	assert.equal( url.searchParams.get( 'utm_content' ), 'home_card' );
	assert.equal( url.searchParams.get( 'plan' ), null );
} );

test( 'a known plan is named, an unknown one is left out', () => {
	assert.equal( new URL( proUrl( 'x', 'pricing', '5-lifetime' ) ).searchParams.get( 'plan' ), '5-lifetime' );
	for ( const bad of [ '3-yearly', '5-monthly', '<script>' ] ) {
		assert.equal( new URL( proUrl( 'x', 'pricing', bad ) ).searchParams.get( 'plan' ), null, bad );
	}
} );

test( 'the refund page follows the same site address', () => {
	assert.ok( proUrl( '', 'refund' ).startsWith( SITE + '/refund-policy/?' ) );
} );

test( 'Pro reaches the same builder through the atlasvoice_pro_url hook', () => {
	assert.equal( typeof filters.atlasvoice_pro_url, 'function' );
	assert.equal(
		filters.atlasvoice_pro_url( 'fallback', 'chatgpt_toast', 'pricing', '1-yearly' ),
		proUrl( 'chatgpt_toast', 'pricing', '1-yearly' )
	);
} );
