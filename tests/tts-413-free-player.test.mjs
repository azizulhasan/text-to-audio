/**
 * TTS-413: four problems of Free's AtlasVoice TTS player (player 3).
 *  1. The free plan showed 100,000: the server's plan is now 50,000, and the
 *     screens keep showing the server's own number.
 *  2. The "AtlasVoice audio" panel (Delete / Replace) sat last in the sidebar.
 *  3. A remade MP3 kept its address, so the browser's old copy made the host
 *     answer 412 and Play stayed silent until a reload.
 *  4. The player never highlighted the text being read.
 * Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync, existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = fileURLToPath( new URL( '..', import.meta.url ) );
const read = ( p ) => readFileSync( join( root, p ), 'utf8' );

const php = [ process.env.TTA_PHP, 'D:/laragon/bin/php/php-8.3.31-nts-Win32-vs16-x64/php.exe', 'php' ]
    .filter( Boolean )
    .find( ( bin ) => { try { execFileSync( bin, [ '-v' ], { stdio: 'ignore' } ); return true; } catch ( e ) { return false; } } );

const phpRun = () => JSON.parse( execFileSync( php, [ join( root, 'tests/tts-413/service-and-url.php' ) ], { encoding: 'utf8' } ) );

test( '1. the screens show the server\'s own limit: 50,000 free, more for an account given extra', { skip: php ? false : 'no php binary' }, () => {
    // The server's free plan is 50,000 for everyone since TTS-413 (it said
    // 100,000 before). A plugin-side 50,000 hid a per-account test limit of
    // 500,000 and called the site "used up", so the server stays the source.
    const r = phpRun();
    assert.equal( r.before_answer, 50000 );
    assert.equal( r.free_limit, 50000 );
    assert.equal( r.override_limit, 500000 );
    assert.equal( r.override_band, 'ok' );
    assert.equal( r.premium_limit, null );
    assert.equal( r.premium_band, 'covered' );
} );

test( '3. a just-made MP3 comes back as a new address (?v=file time)', { skip: php ? false : 'no php binary' }, () => {
    const r = phpRun();
    assert.equal( r.url, `https://site.test/wp-content/uploads/TTA/gtts/post.mp3?v=${ r.mtime }` );
    assert.equal( r.empty_url, '' );
} );

test( '2. the audio panel is the first box in the post sidebar', () => {
    const hooks = read( 'includes/TTA_Hooks.php' );
    const box = hooks.slice( hooks.indexOf( "'atlasvoice-audio'" ), hooks.indexOf( "'atlasvoice-audio'" ) + 400 );
    assert.match( box, /'side',\s*'high'/ );
    // Live test: another plugin's 'high' box registered first came above it.
    assert.match( hooks, /add_action\( 'add_meta_boxes', array\( \$this, 'add_custom_meta_box' \), 1 \);/ );
} );

// 4. The driver, with a stand-in for Free's painter.
const load = async () => import( pathToFileURL( join( root, 'admin/js/tts/AudioSentenceHighlighter.js' ) ).href );

class FakePainter {
    constructor() { this.cfg = { enabled: FakePainter.enabled, wantSentence: false, wantWord: true }; this.painted = []; this.stopped = 0; }
    static splitSentences( text ) { return text.split( /(?<=\.)\s+/ ); }
    syncSentence( s ) { this.painted.push( s ); }
    stop() { this.stopped++; }
}

test( '4. the free MP3 player paints each sentence as the audio reaches it', async () => {
    const { createAudioSentenceHighlighter } = await load();
    FakePainter.enabled = true;
    const text = 'One two three. Four five six. Seven eight nine.';
    const hl = createAudioSentenceHighlighter( 'b1', text, FakePainter );
    assert.ok( hl );
    assert.equal( hl.cfg.wantWord, false );
    [ 0, 0.1, 0.4, 0.5, 0.9, 1 ].forEach( ( f ) => hl.showAt( f ) );
    assert.deepEqual( hl.painted, [ 'One two three.', 'Four five six.', 'Seven eight nine.' ] );
    hl.reset( true );
    assert.equal( hl.stopped, 1 );
} );

test( '4. highlighting off, no painter or no text: no highlighter', async () => {
    const { createAudioSentenceHighlighter } = await load();
    FakePainter.enabled = false;
    assert.equal( createAudioSentenceHighlighter( 'b1', 'Some text.', FakePainter ), null );
    assert.equal( createAudioSentenceHighlighter( 'b1', 'Some text.', undefined ), null );
    FakePainter.enabled = true;
    assert.equal( createAudioSentenceHighlighter( 'b1', '  ', FakePainter ), null );
} );

test( '4. the player is wired to the driver, for the whole file and for parts', () => {
    const player = read( 'admin/js/AtlasVoiceMp3Player.js' );
    assert.match( player, /import \{ createAudioSentenceHighlighter \} from '\.\/tts\/AudioSentenceHighlighter'/ );
    assert.match( player, /this\.bindHighlighter\(\);/ );
    assert.match( player, /tta__highlight_enabled/ );
    assert.match( player, /onProgressiveTime\(fraction\) \{\s*this\.highlighter\?\.showAt\(fraction\);/ );
    // Local test: on the first play plyr.source swaps in a new <audio>, so
    // listeners on this.audio went quiet. They must go through Plyr.
    const bind = player.slice( player.indexOf( 'bindHighlighter() {' ), player.indexOf( 'onProgressiveTime(fraction)' ) );
    assert.match( bind, /plyr\.on\('timeupdate'/ );
    assert.doesNotMatch( bind, /this\.audio\.addEventListener/ );
    const built = join( root, 'admin/js/build/atlasvoice-mp3-player.min.js' );
    assert.ok( existsSync( built ) && /tta__highlight_enabled/.test( readFileSync( built, 'utf8' ) ), 'rebuild: npm run production' );
} );
