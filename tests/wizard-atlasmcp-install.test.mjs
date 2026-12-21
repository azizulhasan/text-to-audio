/**
 * Setup wizard step 6 (owner request 2026-12-21): analytics starts off, and an
 * "Install AtlasMCP" box (ticked by default) installs our free plugin from
 * WordPress.org through core's wp/v2/plugins route when setup finishes.
 * Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );
const source = ( path ) => readFileSync( join( root, path ), 'utf8' );
const helperPath = join( root, 'src/dashboard/welcome/atlasMcpInstall.js' );
const helper = existsSync( helperPath ) ? await import( pathToFileURL( helperPath ).href ) : {};
const __ = ( text ) => text;

const PROMO = {
    status: 'missing',
    slug: 'ai-workflow-automation-ai-agent-hub',
    plugin: 'ai-workflow-automation-ai-agent-hub/ai-workflow-automation-ai-agent-hub',
    inline_action: 'install',
};

const fakeFetch = ( responses, calls ) => async ( url, options ) => {
    calls.push( { url, options } );
    const next = responses.shift();
    if ( next instanceof Error ) throw next;
    return { ok: next.status < 300, status: next.status, json: async () => next.body || {} };
};

test( 'the box is offered only for install or activate', () => {
    assert.equal( typeof helper.atlasMcpWizardAction, 'function', 'atlasMcpInstall.js exports atlasMcpWizardAction' );
    assert.equal( helper.atlasMcpWizardAction( PROMO ), 'install' );
    assert.equal( helper.atlasMcpWizardAction( { ...PROMO, inline_action: 'activate' } ), 'activate' );
    assert.equal( helper.atlasMcpWizardAction( { ...PROMO, inline_action: '' } ), '' );
    assert.equal( helper.atlasMcpWizardAction( { status: 'missing' } ), '', 'an older promo without the field shows no box' );
    assert.equal( helper.atlasMcpWizardAction( undefined ), '' );
} );

test( 'button text follows the box', () => {
    assert.equal( helper.finishButtonLabel( 'install', true, __ ), 'Install and finish setup' );
    assert.equal( helper.finishButtonLabel( 'install', false, __ ), 'Finish setup' );
    assert.equal( helper.finishButtonLabel( 'activate', true, __ ), 'Activate and finish setup' );
    assert.equal( helper.finishButtonLabel( '', true, __ ), 'Finish setup', 'no box, plain finish' );
} );

test( 'install posts slug + active status to core wp/v2/plugins with the REST nonce', async () => {
    const calls = [];
    const result = await helper.installAtlasMcp( PROMO, 'https://site.test/wp-json/', 'n0nce', fakeFetch( [ { status: 201 } ], calls ) );
    assert.deepEqual( result, { ok: true, code: 'installed' } );
    assert.equal( calls.length, 1 );
    assert.equal( calls[ 0 ].url, 'https://site.test/wp-json/wp/v2/plugins' );
    assert.equal( calls[ 0 ].options.method, 'POST' );
    assert.equal( calls[ 0 ].options.headers[ 'X-WP-Nonce' ], 'n0nce' );
    assert.deepEqual( JSON.parse( calls[ 0 ].options.body ), { slug: PROMO.slug, status: 'active' } );
} );

test( 'an installed but inactive AtlasMCP is only activated', async () => {
    const calls = [];
    const result = await helper.installAtlasMcp( { ...PROMO, status: 'installed', inline_action: 'activate' }, 'https://site.test/wp-json/', 'n', fakeFetch( [ { status: 200 } ], calls ) );
    assert.deepEqual( result, { ok: true, code: 'activated' } );
    assert.equal( calls[ 0 ].url, 'https://site.test/wp-json/wp/v2/plugins/' + PROMO.plugin );
    assert.deepEqual( JSON.parse( calls[ 0 ].options.body ), { status: 'active' } );
} );

test( 'folder already there: falls back to activate', async () => {
    const calls = [];
    const result = await helper.installAtlasMcp( PROMO, 'https://s/wp-json/', 'n', fakeFetch( [ { status: 500, body: { code: 'folder_exists' } }, { status: 200 } ], calls ) );
    assert.deepEqual( result, { ok: true, code: 'activated' } );
    assert.equal( calls.length, 2 );
} );

test( 'failures never throw, so setup still finishes', async () => {
    const denied = await helper.installAtlasMcp( PROMO, 'https://s/wp-json/', 'n', fakeFetch( [ { status: 403, body: { code: 'rest_cannot_install_plugin' } } ], [] ) );
    assert.deepEqual( denied, { ok: false, code: 'rest_cannot_install_plugin' } );
    const offline = await helper.installAtlasMcp( PROMO, 'https://s/wp-json/', 'n', fakeFetch( [ new Error( 'offline' ) ], [] ) );
    assert.deepEqual( offline, { ok: false, code: 'network_error' } );
    const calls = [];
    const none = await helper.installAtlasMcp( { ...PROMO, inline_action: '' }, 'https://s/wp-json/', 'n', fakeFetch( [], calls ) );
    assert.equal( none.ok, false );
    assert.equal( calls.length, 0, 'nothing is requested when the box is not offered' );
} );

test( 'wizard: analytics starts off, box ticked, label and install wired', () => {
    const wizard = source( 'src/dashboard/welcome/WelcomeWizard.js' );
    assert.match( wizard, /enableAnalytics:\s*false/, 'analytics is off by default' );
    assert.match( wizard, /useState\(\s*true\s*\)/, 'the AtlasMCP box starts ticked' );
    assert.match( wizard, /finishButtonLabel\(\s*atlasMcpAction,\s*installAtlasMcpChecked/ );
    assert.match( wizard, /installAtlasMcp\(\s*wizardData\.atlasmcp/ );
    const step = source( 'src/dashboard/welcome/steps/StepAnalytics.js' );
    assert.match( step, /id="tts-install-atlasmcp"/ );
    assert.match( step, /Also install AtlasMCP \(free\)/ );
} );

test( 'PHP: promo offers inline install only on single sites to capable users', () => {
    const php = source( 'includes/TTA_Helper.php' );
    assert.match( php, /'inline_action'\s*=>\s*\$inline/ );
    assert.match( php, /! is_multisite\(\)/ );
    assert.match( php, /current_user_can\( 'install_plugins' \) && current_user_can\( 'activate_plugins' \)/ );
    assert.match( source( 'admin/TTA_Admin.php' ), /'rest_root'\s*=>\s*esc_url_raw\( rest_url\(\) \)/ );
} );

test( 'built wizard bundle carries the new button text', () => {
    const dir = join( root, 'admin/js/build' );
    const bundle = readdirSync( dir ).filter( ( f ) => /^tts-welcome-wizard/.test( f ) && f.endsWith( '.js' ) )
        .map( ( f ) => readFileSync( join( dir, f ), 'utf8' ) ).join( '\n' );
    assert.match( bundle, /Install and finish setup/, 'run npm run production' );
} );

test( 'finish screen does not offer AtlasMCP a second time', () => {
    const finish = source( 'src/dashboard/welcome/steps/StepFinish.js' );
    assert.doesNotMatch( finish, /AtlasMcpWizardCard/, 'no AtlasMCP card on the finish screen' );
    assert.doesNotMatch( finish, /Run your site from Claude/, 'no AtlasMCP pitch on the finish screen' );
    assert.ok( ! existsSync( join( root, 'src/dashboard/welcome/AtlasMcpWizardCard.js' ) ), 'the old card component is gone' );
} );

test( 'box: install when missing, activate when inactive, hidden when active', () => {
    const php = source( 'includes/TTA_Helper.php' );
    assert.match( php, /'missing' === \$status && current_user_can\( 'install_plugins' \)[^\n]*\n\s*\$inline = 'install';/ );
    assert.match( php, /'installed' === \$status && current_user_can\( 'activate_plugins' \)[^\n]*\n\s*\$inline = 'activate';/ );
    assert.equal( helper.atlasMcpWizardAction( { status: 'active', inline_action: '' } ), '', 'active plugin: no box' );
} );
