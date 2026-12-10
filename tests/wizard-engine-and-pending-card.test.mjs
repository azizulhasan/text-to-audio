/**
 * TTS-394 (2.4.1): two things the owner saw on a fresh install (WordPress.org
 * Live Preview, 2.4.0). Run with: npm test
 *
 * 1. Setup wizard: after picking AtlasVoice TTS (MP3) in step 2, step 3 still
 *    said "Browser TTS" and played the browser voice, and step 5's preview did
 *    the same.
 * 2. Settings kept saying "Waiting for your email" after the email was
 *    confirmed, while Listening said connected: the card only read the
 *    page-load snapshot.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );
const source = ( path ) => readFileSync( join( root, path ), 'utf8' );
const load = async ( path, name ) => {
    const full = join( root, path );
    assert.ok( existsSync( full ), `${ path } exists` );
    return ( await import( pathToFileURL( full ).href ) )[ name ];
};

const PRO_OPTIONS = [
    { id: 'cloud', player_id: 7, title: 'AtlasVoice Cloud — Premium voices' },
    { id: 'own_account', player_id: 4, title: 'Your own provider account' },
];

test( 'the engine picked in step 2 is what later steps see', async () => {
    const chosenEngine = await load( 'src/dashboard/welcome/chosenEngine.js', 'chosenEngine' );

    assert.equal( chosenEngine( { engine: 'tts' }, [] ).kind, 'tts' );
    assert.equal( chosenEngine( { engine: 'browser' }, PRO_OPTIONS ).kind, 'browser' );
    assert.equal( chosenEngine( {}, PRO_OPTIONS ).kind, 'browser' );
    assert.equal( chosenEngine( null, null ).kind, 'browser' );

    const cloud = chosenEngine( { engine: 'cloud' }, PRO_OPTIONS );
    assert.equal( cloud.kind, 'pro' );
    assert.equal( cloud.option.player_id, 7 );

    // A Pro engine id without Pro installed falls back to the browser voice.
    assert.equal( chosenEngine( { engine: 'cloud' }, [] ).kind, 'browser' );
} );

test( 'step 3 labels and plays the chosen engine, not always the browser voice', () => {
    const step = source( 'src/dashboard/welcome/steps/StepHearDifference.js' );
    assert.match( step, /chosenEngine\(\s*listening/, 'step 3 reads the chosen engine' );
    assert.doesNotMatch( step, /\{voiceDisplayName\} &middot; \{__\('Browser TTS'/, '"Browser TTS" is not written into the card' );
    assert.doesNotMatch( step, /onClick=\{playBrowserVoice\}/, 'the card does not always speak the browser voice' );
} );

test( 'step 5 does not speak the browser voice for AtlasVoice TTS or Pro engines', () => {
    const step = source( 'src/dashboard/welcome/steps/StepCustomize.js' );
    assert.match( step, /chosenEngine\(\s*listening/, 'step 5 reads the chosen engine' );
    assert.match( step, /if \(!isBrowser\) \{\s*return;/, 'the preview only speaks for the browser voice' );
} );

test( 'a confirmed connection replaces "Waiting for your email"', async () => {
    const settingsCardState = await load( 'src/dashboard/components/dashboard/atlasvoice/settingsCardState.js', 'settingsCardState' );
    const pageLoad = { connected: true, pending: true, playerId: 3, usage: { band: 'none' }, cta: { text: 'x' } };

    const confirmed = settingsCardState( pageLoad, { connected: true, pendingApproval: false, usageSummary: { band: 'covered' } } );
    assert.equal( confirmed.pending, false );
    assert.equal( confirmed.usage.band, 'covered' );
    assert.equal( confirmed.playerId, 3, 'what the service does not report is kept' );

    assert.equal( settingsCardState( pageLoad, { connected: true, pendingApproval: true } ).pending, true, 'still waiting stays waiting' );
    assert.equal( settingsCardState( pageLoad, { connected: false, pendingApproval: true } ).pending, false, 'a revoked key is not "waiting"' );
    assert.equal( settingsCardState( pageLoad, null ), pageLoad, 'no answer keeps the page-load data' );
} );

test( 'the Settings card asks the service while it says "waiting"', () => {
    const card = source( 'src/dashboard/components/dashboard/atlasvoice/AtlasVoiceSettingsCard.js' );
    assert.match( card, /useState\(window\.tta_obj\?\.atlasvoiceTts/, 'the card keeps its data in state, so it can change' );
    assert.match( card, /callService\("GET"\)/, 'it asks tta/v1/atlasvoice_service' );
    assert.match( card, /settingsCardState\(/, 'and merges the answer' );
} );
