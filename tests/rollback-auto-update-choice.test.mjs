/**
 * TTS-266 regression test (Plugin Check on 2.4.0-beta.14). Run with: npm test
 *
 * Plugin Check warns when a plugin changes WordPress's auto-update setting.
 * The Versions screen may do so only when the admin ticks the box (it started
 * ticked in beta.14), and the server writes the setting only when that tick
 * actually changes something.
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';

const screen = readFileSync( new URL( '../src/dashboard/components/dashboard/versions/Versions.js', import.meta.url ), 'utf8' );
const server = readFileSync( new URL( '../includes/TTA_Rollback.php', import.meta.url ), 'utf8' );

test( 'the "turn off auto-updates" box starts unticked', () => {
    assert.match( screen, /\[pauseAuto, setPauseAuto\] = useState\(false\)/ );
} );

test( 'a rollback changes the auto-update setting only when the admin ticked it and it is on', () => {
    assert.match( server, /if \( \$pause_auto && self::auto_update_on\( \$source->plugin_file\(\) \) \) \{/ );
} );
