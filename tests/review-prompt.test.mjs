/**
 * Smart review request (owner request 2026-12-21): ask on WordPress.org only on
 * a live site where AtlasVoice clearly works, right after a success, never after
 * an error. The rules are PHP (TTA_Review_Prompt::evaluate), run here through a
 * small harness; the wiring is checked in the source.
 * Run with: npm test   (PHP is found via PHP_BIN, then PATH, then Laragon).
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';

const root = fileURLToPath( new URL( '..', import.meta.url ) );
const source = ( path ) => readFileSync( join( root, path ), 'utf8' );
const harness = join( root, 'tests/php/review-prompt-harness.php' );

const phpBin = [ process.env.PHP_BIN, 'php', 'D:/laragon/bin/php/php-8.4.24-Win32-vs17-x64/php.exe' ]
    .filter( Boolean )
    .find( ( bin ) => {
        try {
            execFileSync( bin, [ '-v' ], { stdio: 'ignore' } );
            return true;
        } catch ( e ) {
            return false;
        }
    } );
const php = ( input ) => JSON.parse( execFileSync( phpBin, [ harness, JSON.stringify( input ) ] ).toString() );
const needPhp = { skip: phpBin ? false : 'no PHP binary' };

// A healthy free site: live for a week, audio made for 4 posts.
const OK = {
    days_active: 20, live_days: 8, analytics_on: false, plays: 0, audio_posts: 4, play_days: 0,
    failed_recently: false, usage_out: false, paused: false, pro: false, wizard_done: true,
    asks: 0, done: false, snoozed: false,
};
const evaluate = ( cases ) => php( { run: 'evaluate', cases } );

test( 'a healthy live site with audio on 3+ posts is asked, quoting the count', needPhp, () => {
    const r = evaluate( { ok: OK } ).ok;
    assert.equal( r.due, true );
    assert.equal( r.proof, 'audio' );
    assert.equal( r.count, 4 );
} );

test( 'each condition on its own stops the ask', needPhp, () => {
    const breaks = {
        days_active: { days_active: 6.9 },
        live_mode: { live_days: 2.9 },
        live_mode_staging: { live_days: 0 },
        proof_of_use: { audio_posts: 2 },
        no_recent_fail: { failed_recently: true },
        allowance_left: { usage_out: true },
        service_ok: { paused: true },
        free_site: { pro: true },
        setup_done: { wizard_done: false, days_active: 10 },
        not_answered: { done: true },
        asks_left: { asks: 3 },
        not_snoozed: { snoozed: true },
    };
    const cases = Object.fromEntries( Object.entries( breaks ).map( ( [ k, v ] ) => [ k, { ...OK, ...v } ] ) );
    const out = evaluate( cases );
    for ( const name of Object.keys( breaks ) ) {
        const check = name.replace( /_staging$/, '' );
        assert.equal( out[ name ].due, false, `${ name } must stop the ask` );
        assert.equal( out[ name ].checks[ check ], false, `${ name } must fail check ${ check }` );
    }
} );

test( 'an unfinished wizard is fine after 14 days', needPhp, () => {
    assert.equal( evaluate( { c: { ...OK, wizard_done: false, days_active: 14 } } ).c.due, true );
} );

test( 'plays count only when analytics is on (analytics now starts off)', needPhp, () => {
    const out = evaluate( {
        off: { ...OK, audio_posts: 0, plays: 500, analytics_on: false },
        on: { ...OK, audio_posts: 0, plays: 60, analytics_on: true },
    } );
    assert.equal( out.off.due, false );
    assert.equal( out.on.due, true );
    assert.equal( out.on.proof, 'plays' );
} );

test( 'admin full plays on 2 different days are proof without analytics or MP3', needPhp, () => {
    const out = evaluate( {
        one: { ...OK, audio_posts: 0, play_days: 1 },
        two: { ...OK, audio_posts: 0, play_days: 2 },
    } );
    assert.equal( out.one.due, false );
    assert.equal( out.two.due, true );
    assert.equal( out.two.proof, 'admin_play' );
} );

test( 'each later ask needs a bigger milestone', needPhp, () => {
    const out = evaluate( {
        second_low: { ...OK, asks: 1, audio_posts: 14 },
        second_ok: { ...OK, asks: 1, audio_posts: 15 },
        third_low: { ...OK, asks: 2, audio_posts: 49 },
        third_ok: { ...OK, asks: 2, audio_posts: 50 },
    } );
    assert.equal( out.second_low.due, false );
    assert.equal( out.second_ok.due, true );
    assert.equal( out.third_low.due, false );
    assert.equal( out.third_ok.due, true );
} );

test( 'forced test values work only when ATLASVOICE_TEST_MODE is defined', needPhp, () => {
    const stored = { review: { live_days: 9 }, atlasmcp: { status: 'missing' } };
    assert.deepEqual( php( { run: 'overrides', group: 'review', stored, constant: false } ), [] );
    assert.deepEqual( php( { run: 'overrides', group: 'review', stored, constant: true } ), { live_days: 9 } );
    assert.deepEqual( php( { run: 'overrides', group: 'atlasmcp', stored, constant: true } ), { status: 'missing' } );
} );

test( 'notice wiring: solo, AtlasVoice screens only, not in the wizard, real review link', () => {
    const notices = source( 'includes/TTA_Notices.php' );
    assert.match( notices, /TTA_Review_Prompt::evaluate\( TTA_Review_Prompt::signals\(/ );
    assert.match( notices, /'solo'\s+=> true,/ );
    assert.match( notices, /! isset\( \$_GET\['welcome'\] \)/ );
    assert.match( notices, /'url'\s+=> 'https:\/\/wordpress\.org\/support\/plugin\/text-to-audio\/reviews\/\?rate=5#new-post',\s*\n\s*'new_tab' => true/ );
    assert.match( notices, /'action'\s+=> 'help'/ );
    // Notices are not registered during AJAX; the review buttons are answered anyway.
    assert.match( notices, /\$handlers = array\( 'review' => array\( \$this, 'handle_review_action' \) \);/ );
    assert.match( notices, /if \( ! empty\( \$notice\['solo'\] \) && 0 === \$shown/ );
    const js = source( 'admin/js/tta-admin-notice.js' );
    assert.match( js, /\$button\.attr\('target'\) === '_blank'/ );
} );

test( 'events: live date, audio made, real failures, admin-only play signal', () => {
    const cls = source( 'includes/TTA_Review_Prompt.php' );
    assert.match( cls, /add_action\( 'atlasvoice_mode_changed'/ );
    assert.match( cls, /add_action\( 'atlasvoice_final_mp3_written'/ );
    assert.match( cls, /add_action\( 'atlasvoice_audio_failed'/ );
    const gen = source( 'includes/TTA_GTTS_Generation.php' );
    for ( const code of [ "'not_connected'", "\\$result\\['code'\\]", "'not_writable'", "'merge_failed'" ] ) {
        assert.match( gen, new RegExp( `return self::failed\\( ${ code } \\);` ), `${ code } counts as a failure` );
    }
    // Bad requests from visitors are not site failures.
    assert.match( gen, /return self::fail\( 'invalid_body' \);/ );
    const routes = source( 'api/TTA_Api_Routes.php' );
    assert.match( routes, /'\/tta\/v1\/review-signal',/ );
    assert.match( routes, /'\/review-signal',/ );
    const analytics = source( 'admin/js/AtlasVoiceAnalytics.js' );
    assert.match( analytics, /if \(!window\?\.ttsObj\?\.review_signal\)/ );
    assert.match( source( 'admin/TTA_Admin.php' ), /'review_signal' => \\TTA\\TTA_Review_Prompt::wants_play_signal\(\)/ );
} );

test( 'a notice that prints nothing does not hide the review request', () => {
    // Found on the test site: the browser-support notice renders an empty stub,
    // which used to count as "another notice on the page".
    const notices = source( 'includes/TTA_Notices.php' );
    assert.match( notices, /private function print_notice\( \$notice_id, \$notice \)/ );
    assert.match( notices, /return '' !== trim\( \$html \);/ );
    assert.match( notices, /0 === \$shown && \$this->print_notice\(/ );
} );
