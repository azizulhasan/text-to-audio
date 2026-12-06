/**
 * TTS-349 regression test. Run with: npm test
 *
 * The bundled AtlasAiDev library may send usage data at most once a week.
 * A "-1 minute" default made the once-a-week guard useless, so every extra
 * run of the tracker event (duplicate cron events, re-activation) sent again.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const source = readFileSync( new URL( '../libs/AtlasAiDev/Insights.php', import.meta.url ), 'utf8' );

test( 'default tracking interval is one week', () => {
    assert.match( source, /_tracking_interval',\s*'-1 week'\s*\)/ );
} );

test( 'fallback interval is one week', () => {
    assert.match( source, /\$intervalCheck = strtotime\(\s*'-1 week'\s*\)/ );
} );

test( 'no minute-based interval is left in the tracker', () => {
    assert.doesNotMatch( source, /'-1 minute'/ );
} );
