<?php
/**
 * TTS-423: "Visitors" in "Who Can Generate MP3 File", in Free with player 3.
 *
 * Integration test on a real WordPress with this Free plugin active and Pro NOT
 * active. It never calls the voice service. It changes the plugin's settings, so
 * it only runs on a throwaway site: set THROWAWAY=1 to say it is one.
 *
 *   THROWAWAY=1 WP_LOAD=/path/to/wp-load.php php tests/visitor-start-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

if ( ! getenv( 'THROWAWAY' ) ) {
	exit( "Skipped: set THROWAWAY=1 and WP_LOAD to a throwaway site.\n" );
}
$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'site.test';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = $argv[2] ?? '203.0.113.5';
require getenv( 'WP_LOAD' );
require_once ABSPATH . 'wp-admin/includes/user.php';

use TTA\Audio\Audio_Makers;
use TTA\Audio\Post_Text;
use TTA\Audio\Visitor_Run;
use TTA\Audio\Visitor_Start;
use TTA\TTA_AtlasVoice_Service;
use TTA\TTA_Helper;

$passed = 0;
$failed = 0;
function check( $name, $expected, $actual ) {
	global $passed, $failed;
	if ( $expected === $actual ) {
		$passed++;
		return;
	}
	$failed++;
	echo "FAIL: {$name}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
}

// ---- the voice service, answered here -----------------------------------------
$spoken = array();
$asked  = array();
$broken = false;
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$spoken, &$asked, &$broken ) {
	$asked[] = $url;
	if ( false === strpos( $url, '/v1/synthesize' ) ) {
		return new WP_Error( 'test_offline', 'No network in this test.' );
	}
	getenv( 'SLOW' ) && usleep( 400000 );
	$body     = json_decode( $args['body'], true );
	$spoken[] = $body;
	if ( $broken ) {
		return array( 'response' => array( 'code' => 500, 'message' => '' ), 'headers' => array(), 'cookies' => array(), 'body' => '{}' );
	}
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'audio/mpeg' ), 'cookies' => array(), 'body' => str_repeat( "\xFF", 400 ) );
}, 1, 3 );

// ---- helpers --------------------------------------------------------------------
function settings( $choice, $more = array() ) {
	$button = array( 'id' => 3 );
	if ( null !== $choice ) {
		$button['who_can_generate_mp3_file'] = $choice;
	}
	update_option( 'tta_customize_settings', (object) array( 'buttonSettings' => (object) $button ) );
	update_option( 'tta_settings_data', $more + array( 'tta__settings_atlasvoice_mode' => 'production', 'tta__settings_enable_button_add' => true, 'tta__settings_allow_listening_for_post_types' => array( 'post' ), 'tta__settings_exclude_tags' => 'figure|script|style' ) );
	forget();
}
function forget() {
	\TTA\TTA_Cache::flush();
	wp_cache_flush();
}
function connect( $on = true ) {
	update_option( TTA_AtlasVoice_Service::OPTION, array( 'consent' => $on, 'api_key' => $on ? 'av_test' : '', 'key_prefix' => 'av', 'exhausted_until' => 0, 'pending_approval' => false ), false );
}
function reset_site() {
	global $wpdb, $spoken, $asked, $broken;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%atlasvoice\\_visitor%' OR option_name LIKE '\\_atlasvoice\\_claim%' OR option_name LIKE '%mp3\\_generation\\_lock%'" );
	$spoken = $asked = array();
	$broken = false;
	connect();
	settings( array( 'administrator', Audio_Makers::VISITORS ) );
	wp_set_current_user( 0 );
	$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
	new_request();
}
/** PHP forgets this at the end of every request; one test process must do it itself. */
function new_request() {
	$approved = new ReflectionProperty( Visitor_Start::class, 'approved' );
	$approved->setAccessible( true );
	$approved->setValue( null, null );
}
function make_post( $content, $more = array() ) {
	static $n = 0;
	$n++;
	return get_post( wp_insert_post( wp_slash( $more + array( 'post_title' => "Visitor post {$n} " . uniqid(), 'post_content' => $content, 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1 ) ) ) );
}
/** What the post's page prints for its player, as this visitor gets it. */
function page( $post, $shortcode = null ) {
	global $wp_query, $wp_the_query;
	$wp_query = $wp_the_query = new WP_Query( array( 'p' => $post->ID, 'post_type' => $post->post_type ) );
	remove_all_actions( 'wp_print_footer_scripts', 5 );
	ob_start();
	while ( have_posts() ) {
		the_post();
		echo null === $shortcode ? apply_filters( 'the_content', get_the_content() ) : do_shortcode( $shortcode );
	}
	do_action( 'wp_print_footer_scripts' );
	$html = ob_get_clean();
	preg_match( '#class="atlasvoice-payload"[^>]*>(.*?)</script>#s', $html, $found );
	return $found ? json_decode( $found[1], true ) : null;
}
/** One request of the player, with the page's nonce. */
function ask( $body ) {
	new_request();
	$_SERVER['HTTP_X_WP_NONCE'] = wp_create_nonce( 'wp_rest' );
	$request                    = new WP_REST_Request( 'POST', '/tta/v1/gtts' );
	$request->set_header( 'content-type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request )->get_data();
}
/** Everything the server decides sent wrong, to see that none of it counts. */
function forged() {
	return array( 'content' => 'FORGED TEXT', 'title' => 'forged', 'temp_title' => 'forged-1', 'is_last_batch' => true, 'path' => '../../evil', 'user_id' => 'x', 'batch_no' => 9, 'total_chars' => 1, 'settings' => array( 'language' => 'xx', 'voice' => 'Forged', 'file_url_key' => 'forged' ), 'is_regenerate_file' => true, 'regenerate_file' => true );
}
/** A whole play. Returns the last answer. */
function play( $post, $token, $extra = array() ) {
	$part = 1;
	do {
		$answer = ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => $part ) + $extra );
		$parts  = $answer['data']['parts'] ?? 0;
	} while ( ! empty( $answer['status'] ) && 'locked' !== $answer['data']['message'] && empty( $answer['data']['file_already_exists'] ) && ++$part <= $parts );
	return $answer;
}
function code( $answer ) {
	return (string) ( $answer['data']['message'] ?? '' );
}
function spoken_text() {
	global $spoken;
	return implode( ' ', array_column( $spoken, 'text' ) );
}
function rows( $like ) {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", '%' . $wpdb->esc_like( $like ) . '%' ) );
}

// A second process of the "two visitors at once" check below.
if ( 'child' === ( $argv[1] ?? '' ) ) {
	wp_set_current_user( 0 );
	while ( microtime( true ) < (float) $argv[4] ) { usleep( 200 ); }
	$answer = play( get_post( (int) $argv[3] ), $argv[5] );
	echo wp_json_encode( array( 'code' => code( $answer ), 'spoken' => count( $spoken ) ) );
	exit;
}

$long = str_repeat( "<!-- wp:paragraph --><p>The quick brown fox jumps over the lazy dog, and nobody minds it at all today.</p><!-- /wp:paragraph -->\n\n", 30 );

// ---- the setting ------------------------------------------------------------------
reset_site();
delete_option( 'tta_customize_settings' );
forget();
check( 'never saved: off', false, Audio_Makers::visitors_may_start() );
check( 'not in the defaults', false, in_array( Audio_Makers::VISITORS, Audio_Makers::default_roles(), true ) );
check( 'offered last, as Visitors', array( Audio_Makers::VISITORS => 'Visitors' ), array_slice( Audio_Makers::choices(), -1, 1, true ) );
check( 'not a writing role', false, isset( Audio_Makers::writing_roles()[ Audio_Makers::VISITORS ] ) );
$saved = Audio_Makers::clean_settings( (object) array( 'buttonSettings' => (object) array( 'id' => 3, 'who_can_generate_mp3_file' => array( 'all', 'subscriber', Audio_Makers::VISITORS ) ) ) );
check( 'saving keeps it, and only it', array( 'administrator', Audio_Makers::VISITORS ), $saved->buttonSettings->who_can_generate_mp3_file );
settings( array( 'administrator', 'author', Audio_Makers::VISITORS ) );
$saved = Audio_Makers::clean_settings( (object) array( 'buttonSettings' => (object) array( 'id' => 3 ) ) );
check( 'a screen that does not know it keeps it', array( 'administrator', 'author', Audio_Makers::VISITORS ), $saved->buttonSettings->who_can_generate_mp3_file );
check( 'it is never one of the roles', array( 'administrator', 'author' ), Audio_Makers::chosen_roles() );
$post = make_post( $long );
check( 'a visitor still may not make audio', false, Audio_Makers::may_make( $post ) );
add_filter( 'tts_is_atlasvoice_addon_functional', '__return_true' );
check( 'an add-on that does not know it: not offered', false, isset( Audio_Makers::choices()[ Audio_Makers::VISITORS ] ) );
check( 'an add-on that does not know it: no start', false, Visitor_Start::is_available( $post ) );
remove_filter( 'tts_is_atlasvoice_addon_functional', '__return_true' );

// ---- off: as before -----------------------------------------------------------------
foreach ( array( 'never saved' => null, 'roles only' => array( 'administrator', 'editor' ) ) as $name => $choice ) {
	reset_site();
	$token = page( $post )['extra']['visitor_start'];
	settings( $choice );
	check( "off, {$name}: the page gives nothing", '', page( $post )['extra']['visitor_start'] );
	check( "off, {$name}: refused", 'audio_not_allowed', code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) + forged() ) ) );
	check( "off, {$name}: nothing asked, counted or kept", array( 0, 0 ), array( count( $spoken ), rows( 'atlasvoice_visitor' ) ) );
}

// ---- a visitor's play ------------------------------------------------------------------
reset_site();
$extra = page( $post )['extra'];
check( 'on: the page still says the visitor may not make audio', false, $extra['can_generate'] );
check( 'on: the page lets the play start', true, '' !== $extra['visitor_start'] );
$answer = play( $post, $extra['visitor_start'], forged() );
$whole  = page( $post )['content'];
check( 'the audio is finished', 'completed', code( $answer ) );
check( 'it has several parts', true, count( $spoken ) > 1 );
check( 'the text is the page\'s own', $whole, spoken_text() );
check( 'every part is asked for in the page\'s language', array( $extra['language'] ), array_values( array_unique( array_column( $spoken, 'lang' ) ) ) );
check( 'saved under the page\'s own key and name', $extra['file_name'] . '.mp3', basename( (string) strtok( TTA_Helper::atlasvoice_stored_audio_url( $post->ID, $extra['file_url_key'] ), '?' ) ) );
check( 'only one key', 1, count( (array) get_post_meta( $post->ID, 'tts_mp3_file_urls', true ) ) );
check( 'no counter is kept', 0, rows( 'atlasvoice_visitor_day' ) );
$parts = count( $spoken );
$spoken = array();
$again  = ask( array( 'post_id' => $post->ID, 'visitor_start' => $extra['visitor_start'], 'part' => 1 ) + forged() );
check( 'a second play uses the saved audio', array( true, 0 ), array( $again['data']['file_already_exists'], count( $spoken ) ) );
check( 'a page opened now needs no start', '', page( $post )['extra']['visitor_start'] );

// The answers tell the player the parts.
reset_site();
$post   = make_post( $long );
$token  = page( $post )['extra']['visitor_start'];
$answer = ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
check( 'the answer has the number of parts and their sizes', array( $parts, mb_strlen( $spoken[0]['text'] ) ), array( $answer['data']['parts'], $answer['data']['chars'] ) );
check( 'first part short', true, $answer['data']['chars'] <= 400 );

// Only this very text is approved.
$made               = array( 'post_id' => (string) $post->ID, 'content' => $spoken[0]['text'] );
$made['title']      = page( $post )['extra']['file_name'];
$made['temp_title'] = $made['title'] . '-1';
check( 'the approved text is approved', true, Visitor_Start::is_approved( $made ) );
foreach ( array( 'post_id' => '1', 'title' => 'other', 'temp_title' => $made['title'] . '-2', 'content' => 'FORGED TEXT' ) as $field => $other ) {
	check( "another {$field} is not approved", false, Visitor_Start::is_approved( array( $field => $other ) + $made ) );
}

// Later parts.
check( 'another visitor cannot go on with this run', 'run_not_open', ( function () use ( $post, $token ) { $_SERVER['REMOTE_ADDR'] = '203.0.113.6'; $r = code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 2 ) ) ); $_SERVER['REMOTE_ADDR'] = '203.0.113.5'; return $r; } )() );
check( 'another visitor waits', 'locked', ( function () use ( $post, $token ) { $_SERVER['REMOTE_ADDR'] = '203.0.113.6'; $r = code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) ) ); $_SERVER['REMOTE_ADDR'] = '203.0.113.5'; return $r; } )() );
check( 'waiting makes nothing', 1, count( $spoken ) );
check( 'a part that does not exist', 'invalid_request', code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 99 ) ) ) );
$spoken = array();
for ( $i = 0; $i < 20; $i++ ) {
	ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 2 ) );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_atlasvoice\\_claim%'" );
}
check( 'one part cannot be asked for without end', true, count( $spoken ) < 2 * $parts );

// Edited in the middle of a run.
reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
wp_update_post( array( 'ID' => $post->ID, 'post_content' => $long . 'New end.' ) );
$spoken = array();
check( 'edited during a run: the old text stops', array( 'page_changed', 0 ), array( code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 2 ) ) ), count( $spoken ) ) );

// ---- requests that must not start anything ------------------------------------------------
reset_site();
$post  = make_post( $long );
$extra = page( $post )['extra'];
$name  = $extra['file_name'];
$old   = array( 'post_id' => $post->ID, 'user_id' => 'v', 'title' => $name, 'temp_title' => $name . '-1', 'content' => 'Visitor text.', 'is_last_batch' => true, 'settings' => array( 'language' => $extra['language'], 'file_url_key' => $extra['file_url_key'] ) );
$tries = array(
	'an old script, without the page\'s value' => array( $old, 'audio_not_allowed' ),
	'a made-up value'                          => array( array( 'post_id' => $post->ID, 'visitor_start' => 'x', 'part' => 1 ), 'page_changed' ),
	'a value that is not text'                 => array( array( 'post_id' => $post->ID, 'visitor_start' => true, 'part' => 1 ), 'page_changed' ),
	'another post\'s value'                    => array( array( 'post_id' => make_post( $long )->ID, 'visitor_start' => $extra['visitor_start'], 'part' => 1 ), 'page_changed' ),
	'no part'                                  => array( array( 'post_id' => $post->ID, 'visitor_start' => $extra['visitor_start'] ), 'invalid_request' ),
	'no post'                                  => array( array( 'visitor_start' => $extra['visitor_start'], 'part' => 1 ), 'invalid_post' ),
);
foreach ( $tries as $what => $try ) {
	check( "{$what}: refused", array( $try[1], 0, 0 ), array( code( ask( $try[0] ) ), count( $spoken ), rows( Visitor_Run::PREFIX ) ) );
}
$states = array(
	'draft'            => array( 'post_status' => 'draft' ),
	'private'          => array( 'post_status' => 'private' ),
	'with a password'  => array( 'post_password' => 'secret' ),
	'planned'          => array( 'post_status' => 'future', 'post_date' => '2099-01-01 00:00:00', 'post_date_gmt' => '2099-01-01 00:00:00' ),
	'not a public type' => array( 'post_type' => 'nav_menu_item' ),
);
foreach ( $states as $state => $change ) {
	$hidden = make_post( $long, $change );
	check( "{$state}: not available", false, Visitor_Start::is_available( $hidden ) );
	check( "{$state}: refused", array( 'invalid_post', 0 ), array( code( ask( array( 'post_id' => $hidden->ID, 'visitor_start' => $extra['visitor_start'], 'part' => 1 ) ) ), count( $spoken ) ) );
	wp_set_current_user( 0 );
	check( "{$state}: no text is built", 'text_not_available', Post_Text::build( $hidden, 3 ) instanceof WP_Error ? Post_Text::build( $hidden, 3 )->get_error_code() : 'text' );
}
settings( array( Audio_Makers::VISITORS ), array( 'tta__settings_atlasvoice_mode' => 'staging' ) );
check( 'staging: refused', array( 'invalid_post', 0 ), array( code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $extra['visitor_start'], 'part' => 1 ) ) ), count( $spoken ) ) );

check( 'staging: not available, also with a preview link', false, Visitor_Start::is_available( $post ) );

// The site is not connected: a play never connects it.
reset_site();
$token = page( $post )['extra']['visitor_start'];
connect( false );
add_filter( 'atlasvoice_service_auto_connect', '__return_true' );
check( 'not connected: the page gives nothing', '', page( $post )['extra']['visitor_start'] );
$asked = array();
check( 'not connected: refused', 'audio_not_allowed', code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) ) ) );
connect();
$cut = function ( $url ) { connect( false ); return $url; };
add_filter( 'atlasvoice_visitor_part_sizes', $cut ); // Disconnected between the check and the call.
check( 'disconnected at the last moment: no new connection', array( 'not_connected', array() ), array( code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) ) ), $asked ) );
remove_filter( 'atlasvoice_visitor_part_sizes', $cut );
remove_filter( 'atlasvoice_service_auto_connect', '__return_true' );

// ---- people with an account ------------------------------------------------------------------
foreach ( array( 'subscriber' => true, 'contributor' => true, 'editor' => true ) as $role => $starts ) {
	reset_site();
	$user = wp_insert_user( array( 'user_login' => $role . uniqid(), 'user_pass' => wp_generate_password(), 'role' => $role ) );
	$post  = make_post( $long );
	$token = page( $post )['extra']['visitor_start'];
	wp_set_current_user( $user );
	check( "{$role}, not chosen: only a public page lets a play start", '', page( $post )['extra']['visitor_start'] );
	check( "{$role}, not chosen: the same rules", array( 'page_changed', 0 ), array( code( ask( array( 'post_id' => $post->ID, 'visitor_start' => 'x', 'part' => 1 ) ) ), count( $spoken ) ) );
	check( "{$role}, not chosen: starts as a visitor", 'completed', code( play( $post, $token, forged() ) ) );
	check( "{$role}, not chosen: the page's own text", false, strpos( spoken_text(), 'FORGED' ) );
	$draft = make_post( $long, array( 'post_status' => 'draft' ) );
	check( "{$role}, not chosen: no drafts", false, Visitor_Start::is_available( $draft ) );
	wp_delete_user( $user );
}

// ---- no daily limits (owner, 2026-12-29: the settings screen warns instead) --------------------
reset_site();
$make = function () { $p = make_post( 'One short sentence.' ); return code( play( $p, page( $p )['extra']['visitor_start'] ) ); };
$got  = array();
for ( $i = 0; $i < 60; $i++ ) { $got[] = $make(); }
check( 'one visitor starts as many as there are posts: 60 of 60', array( 'completed' => 60 ), array_count_values( $got ) );
check( 'more than 300,000 characters in one post are made', 'completed', ( function () { $p = make_post( str_repeat( 'Nobody counts these words today. ', 10000 ) ); return code( play( $p, page( $p )['extra']['visitor_start'] ) ); } )() );
check( 'no counters are kept', 0, rows( 'atlasvoice_visitor_day' ) );

// Who plays: a run belongs to one visitor.
$_SERVER['REMOTE_ADDR']          = '203.0.113.5';
$one                             = Visitor_Run::visitor();
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.9';
check( 'a header does not make a new visitor', $one, Visitor_Run::visitor() );
unset( $_SERVER['HTTP_X_FORWARDED_FOR'] );
$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
check( 'another address is another visitor', false, $one === Visitor_Run::visitor() );
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::1';
$one                    = Visitor_Run::visitor();
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:ffff::9';
check( 'one IPv6 network is one visitor', $one, Visitor_Run::visitor() );
$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
check( 'another IPv6 network is another', false, $one === Visitor_Run::visitor() );
check( 'no address is stored', 0, rows( '203.0.113' ) );

reset_site();
wp_cache_flush();
$wpdb->query( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES ('" . Visitor_Run::PREFIX . "999999', '{\"until\":5}', 'no'), ('" . Visitor_Run::PREFIX . "999998', '{\"until\":9999999999}', 'no')" );
$make();
check( 'old runs are removed, running ones stay', array( 0, 1 ), array( rows( Visitor_Run::PREFIX . '999999' ), rows( Visitor_Run::PREFIX . '999998' ) ) );

// The token comes before the work.
reset_site();
$post     = make_post( $long );
$token    = page( $post )['extra']['visitor_start'];
$rendered = 0;
$count    = function ( $html ) use ( &$rendered ) { $rendered++; return $html; };
add_filter( 'the_content', $count );
ask( array( 'post_id' => $post->ID, 'visitor_start' => 'x', 'part' => 1 ) );
check( 'a made-up token: nothing is rendered', 0, $rendered );
play( $post, $token );
check( 'a whole run renders the post once', 1, $rendered );
remove_filter( 'the_content', $count );

// A run that was left.
reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
check( 'a run in progress keeps the post', 'locked', code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) ) ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s", '{"until":5,"visitor":"v1","version":"x","parts":3,"asked":1}', Visitor_Run::PREFIX . $post->ID ) );
\TTA\TTA_Generation_Lock::release( $post->ID ); // Older than its 90 seconds too.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_atlasvoice\\_claim%'" ); // Ends with the request.
check( 'a run that was left is taken over', 'completed', code( play( $post, $token ) ) );

/** The visitor closes the page: the run, the lock and the claims are over. */
function leave( $post ) {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = REPLACE( option_value, '\"until\":', '\"until\":5,\"was\":' ) WHERE option_name = %s", Visitor_Run::PREFIX . $post->ID ) );
	\TTA\TTA_Generation_Lock::release( $post->ID );
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_atlasvoice\\_claim%'" );
	wp_cache_flush();
}
/** Names of the part files of a post. */
function part_files( $post ) {
	$dir   = TTA_Helper::atlasvoice_player_audio_dir( 3 ) . TTA_Helper::get_post_date( $post ) . '/';
	$found = preg_grep( '/^' . preg_quote( page( $post )['extra']['file_name'], '/' ) . '-\d+\./', scandir( $dir ) );
	return array_values( $found );
}

// Left in the middle, then played again: only the missing parts are made.
reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 2 ) );
leave( $post );
check( 'left and played again: finished', 'completed', code( play( $post, $token ) ) );
check( 'left and played again: every part is paid for once', $parts, count( $spoken ) );

// Left in the middle, then the post is edited: nothing of the old text comes back.
reset_site();
$post  = make_post( str_replace( 'quick brown', 'secret', $long ) );
$token = page( $post )['extra']['visitor_start'];
for ( $i = 1; $i < $parts; $i++ ) {
	ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => $i ) );
}
leave( $post );
wp_update_post( array( 'ID' => $post->ID, 'post_content' => wp_slash( $long ) ) );
$post  = get_post( $post->ID );
$token = page( $post )['extra']['visitor_start'];
$first = ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
check( 'edited: only the new first part is there', 1, count( part_files( $post ) ) );
check( 'edited: the last part alone makes no audio', array( false, '' ), array( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => $first['data']['parts'] ) )['status'], TTA_Helper::atlasvoice_stored_audio_url( $post->ID, page( $post )['extra']['file_url_key'] ) ) );

// Left in the middle, then an administrator makes the audio.
reset_site();
$post  = make_post( $long );
$extra = page( $post )['extra'];
ask( array( 'post_id' => $post->ID, 'visitor_start' => $extra['visitor_start'], 'part' => 1 ) );
ask( array( 'post_id' => $post->ID, 'visitor_start' => $extra['visitor_start'], 'part' => 2 ) );
$mine = array( 'post_id' => $post->ID, 'user_id' => 'admin', 'title' => $extra['file_name'], 'temp_title' => $extra['file_name'] . '-1', 'content' => 'Cut by the browser.', 'is_last_batch' => false, 'path' => $extra['date'], 'settings' => array( 'language' => $extra['language'], 'file_url_key' => $extra['file_url_key'] ) );
wp_set_current_user( 1 );
check( 'an administrator waits for a run in progress', array( 'locked', 2 ), array( code( ask( $mine ) ), count( part_files( $post ) ) ) );
leave( $post );
check( 'an administrator starts: the visitor\'s parts are gone', array( 'batch_stored', 1 ), array( code( ask( $mine ) ), count( part_files( $post ) ) ) );
wp_set_current_user( 0 );
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
check( 'a visitor waits for the administrator\'s run, and leaves its parts', array( 'locked', 1 ), array( code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $extra['visitor_start'], 'part' => 1 ) ) ), count( part_files( $post ) ) ) );

// The service fails: the player gave up, so the next visitor does not wait for it.
reset_site();
$post   = make_post( $long );
$token  = page( $post )['extra']['visitor_start'];
ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
$broken = true;
$answer = ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 2 ) );
Visitor_Start::close( $post->ID, page( $post )['extra']['file_url_key'], false ); // Runs when the request ends.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_atlasvoice\\_claim%'" );
$broken                 = false;
$spoken                 = array();
$_SERVER['REMOTE_ADDR'] = '203.0.113.6';
check( 'a failed part ends the run: the next visitor does not wait', array( false, 'completed' ), array( $answer['status'], code( play( $post, $token ) ) ) );
check( 'a failed part: the first part is not paid for again', $parts - 1, count( $spoken ) );

// The parts of another post stay.
$dir = trailingslashit( get_temp_dir() ) . 'av-parts-' . uniqid() . '/';
mkdir( $dir );
foreach ( array( 'a-1.mp3', 'a-12.skip', 'a-2.txt.json', 'a-2.avtim.json', 'a.mp3', 'a-b-1.mp3', 'ba-1.mp3', 'a-1.mp3.tmp', 'a-1234.mp3' ) as $file ) { touch( $dir . $file ); }
\TTA\Audio\Batch_Merger::delete_parts( $dir, 'a' );
check( 'only this name\'s parts are removed', array( 'a-1.mp3.tmp', 'a-1234.mp3', 'a-b-1.mp3', 'a.mp3', 'ba-1.mp3' ), array_values( array_diff( scandir( $dir ), array( '.', '..' ) ) ) );
array_map( 'unlink', glob( $dir . '*' ) );
rmdir( $dir );

// Saving another post changes a list inside the settings; an open page still works.
reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
update_option( 'tta_settings_data', array( 'tta__settings_clear_cache' => array( 5, 6 ) ) + (array) get_option( 'tta_settings_data' ) );
forget();
check( 'another post saved: the open page can still start', 'completed', code( play( $post, $token ) ) );
check( 'saved audio is not told to a made-up token', 'page_changed', code( ask( array( 'post_id' => $post->ID, 'visitor_start' => 'x', 'part' => 1 ) ) ) );

// Without a daily limit, nothing may be paid for twice.
reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
$last  = ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) )['data']['parts'];
$codes = array();
for ( $i = 0; $i < 3; $i++ ) { $codes[] = code( ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => $last ) ) ); }
check( 'the last part before the others: refused, nothing is made', array( array_fill( 0, 3, 'run_not_open' ), 1 ), array( $codes, count( $spoken ) ) );
leave( $post );
check( 'then in order: finished, every part once', array( 'completed', $parts ), array( code( play( $post, $token ) ), count( $spoken ) ) );

reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
for ( $i = 0; $i < 3; $i++ ) {
	ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
	ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 2 ) );
	leave( $post );
	delete_transient( Visitor_Start::TEXT . $post->ID ); // An hour later.
}
check( 'left three times, hours apart: paid for once', 2, count( $spoken ) );
$other = get_post_meta( $post->ID, Visitor_Start::PARTS, true );
update_post_meta( $post->ID, Visitor_Start::PARTS, $other + array( 'other__lang__fr' => array( 'dir' => reset( $other )['dir'], 'text' => 'x' ) ) );
play( $post, $token );
Visitor_Start::close( $post->ID, page( $post )['extra']['file_url_key'], true );
check( 'finished: the parts of another language are still known', array( 'other__lang__fr' ), array_keys( (array) get_post_meta( $post->ID, Visitor_Start::PARTS, true ) ) );

reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
$dir   = TTA_Helper::atlasvoice_player_audio_dir( 3 ) . TTA_Helper::get_post_date( $post ) . '/';
$name  = page( $post )['extra']['file_name'];
ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
unlink( $dir . $name . '-1.mp3' );
\TTA\Audio\Batch_Merger::mark_skipped( $dir, $name . '-1' );
check( 'a first part with nothing to say does not stop the next', true, ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 2 ) )['status'] );

reset_site();
$post  = make_post( $long, array( 'post_date' => '2019-03-04 05:06:07' ) );
$token = page( $post )['extra']['visitor_start'];
$dir   = untrailingslashit( TTA_Helper::atlasvoice_player_audio_dir( 3 ) . TTA_Helper::get_post_date( $post ) );
wp_mkdir_p( dirname( $dir ) );
file_put_contents( $dir, 'x' ); // A file where the folder should be: nothing can be saved.
$answer = ask( array( 'post_id' => $post->ID, 'visitor_start' => $token, 'part' => 1 ) );
check( 'a folder that cannot be written: nothing is paid for', array( 'not_writable', 0 ), array( code( $answer ), count( $spoken ) ) );
unlink( $dir );

// IPv4 addresses some servers write as IPv6.
$_SERVER['REMOTE_ADDR'] = '203.0.113.5';
$four                   = Visitor_Run::visitor();
$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.5';
check( 'the same address written as IPv6', $four, Visitor_Run::visitor() );
$_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.6';
check( 'another address written as IPv6', false, $four === Visitor_Run::visitor() );

// What this visitor's browser says about itself is not on everybody's page.
$_SERVER['HTTP_REFERER'] = 'https://visitor.test/';
$seen                    = null;
$look                    = function ( $html ) use ( &$seen ) { $seen = $_SERVER['HTTP_REFERER'] ?? ''; return $html; };
add_filter( 'the_content', $look );
Post_Text::build( make_post( 'One short sentence.' ), 3 );
remove_filter( 'the_content', $look );
check( 'the visitor\'s own headers are set aside and put back', array( '', 'https://visitor.test/' ), array( $seen, $_SERVER['HTTP_REFERER'] ) );
unset( $_SERVER['HTTP_REFERER'] );

// Another server starts the same post between this one's look and its insert.
reset_site();
$other = function ( $sql ) use ( $post, &$other ) {
	global $wpdb;
	if ( 0 === strpos( $sql, 'INSERT IGNORE' ) && strpos( $sql, Visitor_Run::PREFIX ) ) {
		remove_filter( 'query', $other );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", Visitor_Run::PREFIX . '777', '{"until":9999999999,"visitor":"v2"}' ) );
	}
	return $sql;
};
add_filter( 'query', $other );
check( 'two servers at once: the second does not start', false, Visitor_Run::start( 777, 'v1', 'x' ) );
remove_filter( 'query', $other );

// Two visitors press play at the same moment.
reset_site();
$post  = make_post( $long );
$token = page( $post )['extra']['visitor_start'];
$kids  = array();
$start = microtime( true ) + 2.5;
putenv( 'SLOW=1' );
foreach ( array( '203.0.113.41', '203.0.113.42', '203.0.113.43' ) as $address ) {
	$kids[] = popen( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . " child {$address} {$post->ID} {$start} {$token}", 'r' );
}
$out = array_map( function ( $kid ) { $text = stream_get_contents( $kid ); pclose( $kid ); return json_decode( substr( $text, (int) strpos( $text, '{' ) ), true ); }, $kids );
putenv( 'SLOW' );
$codes = array_column( $out, 'code' );
sort( $codes );
check( 'three at once: one run', array( 'completed', 'locked', 'locked' ), $codes );
check( 'three at once: every part made once', $parts, array_sum( array_column( $out, 'spoken' ) ) );

// ---- the text ----------------------------------------------------------------------------------
reset_site();
add_shortcode( 'members', function ( $a, $inner = '' ) { return is_user_logged_in() ? $inner : 'Please log in.'; } );
add_shortcode( 'price', function () { return '19 euro'; } );
add_shortcode( 'gallerylike', function () { return '<div>Photo one</div>'; } );
$texts = array(
	'plain paragraphs'                => array( "First line.\n\nSecond \"line\" – with 2x4 & more.", true ),
	'headings, lists and links'       => array( '<!-- wp:heading --><h2>A heading</h2><!-- /wp:heading --><!-- wp:list --><ul><li>One</li><li>Two <a href="https://x.test">link</a></li></ul><!-- /wp:list -->', true ),
	'Bangla, Chinese and Arabic'      => array( "আমি বাংলায় গান গাই।\n\n我喜欢学习。你呢？\n\nمرحبا بالعالم؟", true ),
	'a shortcode on its own line'     => array( "Before it.\n\n[gallerylike]\n\nAfter it.", true ),
	'text for members in a shortcode' => array( "Open text.\n\n[members]The secret recipe.[/members]\n\nMore.", false ),
	'a value put in a sentence'       => array( 'It costs [price] today.', false ),
	'several pages'                   => array( "One.\n\n<!--nextpage-->\n\nTwo.", false ),
	'nothing to read'                 => array( '<!-- wp:image --><figure><img src="x.png"/></figure><!-- /wp:image -->', null ),
);
foreach ( $texts as $what => $case ) {
	$p    = make_post( $case[0] );
	$text = Post_Text::build( $p, 3 );
	if ( $case[1] || null === $case[1] ) {
		check( "{$what}: the page's own text", page( $p )['content'], $text );
	} else {
		check( "{$what}: not sure, so none", true, is_wp_error( $text ) );
	}
}
$p     = make_post( "Open text.\n\n[members]The secret recipe.[/members]" );
$token = page( $p )['extra']['visitor_start'];
wp_set_current_user( 1 );
wp_set_current_user( 0 );
check( 'members-only text: browser voice', array( 'text_not_available', 0 ), array( code( ask( array( 'post_id' => $p->ID, 'visitor_start' => $token, 'part' => 1 ) ) ), count( $spoken ) ) );
check( 'members-only text: nobody has to wait for the post', 0, rows( Visitor_Run::PREFIX . $p->ID ) );
check( 'members-only text: the next page does not ask', '', page( $p )['extra']['visitor_start'] );
$rendered = 0;
add_filter( 'the_content', $count );
check( 'members-only text: asking again renders nothing', array( 'text_not_available', 0 ), array( code( ask( array( 'post_id' => $p->ID, 'visitor_start' => $token, 'part' => 1 ) ) ), $rendered ) );
remove_filter( 'the_content', $count );

// A plugin that hides the article by the usual question about the main query.
$paywall = function ( $html ) { return is_singular() && is_main_query() && ! is_user_logged_in() && empty( $_COOKIE['paid'] ) && empty( $_GET['unlock'] ) ? 'Subscribe to read.' : $html; };
add_filter( 'the_content', $paywall );
$p                 = make_post( 'Paid article text.' );
$_COOKIE['paid']   = $_GET['unlock'] = '1';
$user              = wp_insert_user( array( 'user_login' => 'payer' . uniqid(), 'user_pass' => wp_generate_password(), 'role' => 'subscriber' ) );
wp_set_current_user( $user );
check( 'a paywall: a paying member\'s play cannot free the text', true, is_wp_error( Post_Text::build( $p, 3 ) ) );
check( 'the member is still signed in, with cookies', array( $user, '1', '1' ), array( get_current_user_id(), $_COOKIE['paid'], $_GET['unlock'] ) );
unset( $_COOKIE['paid'], $_GET['unlock'] );
wp_delete_user( $user );
remove_filter( 'the_content', $paywall );
wp_set_current_user( 0 );

// A plugin that breaks.
$break = function () { throw new Error( 'broken plugin' ); };
wp_set_current_user( 1 );
$other = make_post( 'Another post.' );
$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] = new WP_Query( array( 'p' => $other->ID ) );
the_post();
$before = array( get_current_user_id(), get_the_ID(), spl_object_id( $GLOBALS['wp_query'] ), spl_object_id( $GLOBALS['wp_the_query'] ), $GLOBALS['pages'], ob_get_level(), has_filter( 'tta_should_load_button', '__return_false' ) );
add_filter( 'the_content', $break );
check( 'a breaking filter: no text', true, is_wp_error( Post_Text::build( $p, 3 ) ) );
remove_filter( 'the_content', $break );
check( 'a breaking filter: user, post and query are back', $before, array( get_current_user_id(), get_the_ID(), spl_object_id( $GLOBALS['wp_query'] ), spl_object_id( $GLOBALS['wp_the_query'] ), $GLOBALS['pages'], ob_get_level(), has_filter( 'tta_should_load_button', '__return_false' ) ) );
wp_set_current_user( 0 );

// The site's own reading settings come before the cut.
settings( array( Audio_Makers::VISITORS ), array( 'tta__settings_exclude_tags' => 'blockquote|script|style', 'tta__settings_exclude_content_by_css_selectors' => '.skipme', 'tta__settings_text_before_content' => 'Welcome', 'tta__settings_text_after_content' => 'Goodbye', 'tta__settings_add_post_excerpt_to_read' => true ) );
update_option( 'tts_text_aliases', array( array( 'actual_text' => 'WP', 'to_read' => 'WordPress' ) ) );
forget();
$p    = make_post( '<p>We use WP here.</p><blockquote>Not read.</blockquote><p class="skipme">Skipped.</p><p>End.</p>', array( 'post_excerpt' => 'The short version' ) );
$text = Post_Text::build( $p, 3 );
check( 'reading settings: the page\'s own text', page( $p )['content'], $text );
check( 'reading settings: applied', array( true, true, false, false ), array( 0 === strpos( $text, 'Welcome' ), false !== strpos( $text, 'use WordPress here' ), strpos( $text, 'Not read' ), strpos( $text, 'Skipped' ) ) );
check( 'an alias minds capitals, as before', 'WP here', TTA_Helper::replace_alias( 'WP here', 'wp', 'WordPress' ) );
check( 'an alias that does not, for add-ons', 'WordPress here, wpx', TTA_Helper::replace_alias( 'WP here, wpx', 'wp', 'WordPress', false, true ) );
delete_option( 'tts_text_aliases' );
settings( array( Audio_Makers::VISITORS ) );

// A shortcode's own text, language or voice.
$p = make_post( 'The article.' );
check( 'a shortcode with its own text: browser voice', '', page( $p, '[atlasvoice text_to_read="Something else"]' )['extra']['visitor_start'] );
check( 'a shortcode around its own text: browser voice', '', page( $p, '[atlasvoice]Other text[/atlasvoice]' )['extra']['visitor_start'] );
check( 'a shortcode with its own language: browser voice', '', page( $p, '[atlasvoice lang="fr-FR"]' )['extra']['visitor_start'] );
check( 'a plain shortcode: can start', true, '' !== page( $p, '[atlasvoice]' )['extra']['visitor_start'] );

// The page is shown in another language than the server answers in.
$french = function () { return 'fr_FR'; };
add_filter( 'locale', $french );
$token = page( $p )['extra']['visitor_start'];
remove_filter( 'locale', $french );
check( 'a page in another language: refused', array( 'page_changed', 0 ), array( code( ask( array( 'post_id' => $p->ID, 'visitor_start' => $token, 'part' => 1 ) ) ), count( $spoken ) ) );

// GTranslate's paid versions fetch the page to translate it: no audio from there.
$_SERVER['HTTP_X_GT_LANG'] = 'fr';
check( 'a page GTranslate fetches: no token', '', page( $p )['extra']['visitor_start'] );
unset( $_SERVER['HTTP_X_GT_LANG'] );
check( 'the same page as it is: a token', true, '' !== page( $p )['extra']['visitor_start'] );
update_option( 'GTranslate', array( 'widget_look' => 'float', 'incl_langs' => array( 'en', 'fr' ), 'fincl_langs' => array( 'en', 'fr' ), 'default_language' => 'en', 'pro_version' => '1' ) );
$told = array();
$look = function ( $data ) use ( &$told ) { $told = $data; return $data; };
add_filter( 'tts_pro_plugins_data', $look );
TTA_Helper::get_compatible_plugins_data();
remove_filter( 'tts_pro_plugins_data', $look );
delete_option( 'GTranslate' );
check( 'the player is told which language GTranslate starts from', 'en', $told['gtranslate/gtranslate.php']['default_language'] );

// ---- parts --------------------------------------------------------------------------------------
$sentence = 'This sentence has exactly some words in it, no more. ';
$cut      = Post_Text::split( str_repeat( $sentence, 100 ), 400, 1500 );
check( 'parts: nothing lost', trim( str_repeat( $sentence, 100 ) ), implode( ' ', $cut ) );
check( 'parts: sizes kept', array( true, true ), array( mb_strlen( $cut[0] ) <= 400, max( array_map( 'mb_strlen', $cut ) ) <= 1500 ) );
check( 'parts: cut at a sentence', array( '.' ), array_values( array_unique( array_map( function ( $c ) { return substr( $c, -1 ); }, $cut ) ) ) );
check( 'parts: not inside a number', array( 'It is 3.5 metres' ), array_slice( Post_Text::split( 'It is 3.5 metres long and then more words follow here', 17, 100 ), 0, 1 ) );
$cjk = Post_Text::split( str_repeat( '我喜欢学习中文。', 100 ), 100, 200 );
check( 'parts: Chinese', array( str_repeat( '我喜欢学习中文。', 100 ), 96 ), array( implode( '', $cjk ), mb_strlen( $cjk[0] ) ) );
$pause = function () { return ' | '; };
add_filter( 'tts_sentence_delimiter', $pause );
check( 'parts: the site\'s own delimiter first', 'One two three. Four five |', Post_Text::split( 'One two three. Four five | six. Seven eight nine ten eleven', 32, 60 )[0] );
remove_filter( 'tts_sentence_delimiter', $pause );
check( 'parts: a text without any space ends', 10, count( Post_Text::split( str_repeat( 'a', 1000 ), 100, 100 ) ) );

// ---- the voice service fails -----------------------------------------------------------------------
reset_site();
$p      = make_post( $long );
$broken = true;
check( 'a failing service: no audio saved', array( false, '' ), array( play( $p, page( $p )['extra']['visitor_start'] )['status'], TTA_Helper::atlasvoice_stored_audio_url( $p->ID, page( $p )['extra']['file_url_key'] ) ) );

echo "{$passed} passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
