<?php
/**
 * TTS-333: the nonces in ttsObj / tta_obj belong to the user known when the
 * scripts are printed, not to the user known when the plugin was loaded. Some
 * servers log the user in after plugins_loaded; WordPress then refused every
 * save. Logged-out visitors must get exactly the page they got before.
 *
 * Integration test: needs a local WordPress with Free active. Every database
 * change is rolled back at the end.
 *
 * Run: WP_LOAD=/path/to/wp-load.php php tests/tts-333-nonce-at-print-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
require getenv( 'WP_LOAD' ) ?: __DIR__ . '/../../../../wp-load.php';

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

/** The object a script would print, or null. */
function printed( $handle, $object ) {
	$data = (string) wp_scripts()->get_data( $handle, 'data' );
	if ( ! preg_match_all( '/var ' . $object . ' = (\{.*?\});$/m', $data, $m ) ) {
		return null;
	}
	return json_decode( end( $m[1] ), true );
}

$GLOBALS['wpdb']->query( 'START TRANSACTION' );
$admin = (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 );
check( 'there is an administrator', true, $admin > 0 );

// ---- dashboard: the user is known only after the plugin was loaded ---------------
require_once ABSPATH . 'wp-admin/includes/admin.php';
wp_set_current_user( 0 );
$plugin = new \TTA_Admin\TTA_Admin( 'text-to-audio', TEXT_TO_AUDIO_VERSION );
$early  = $plugin->localize_data['rest_nonce'];
wp_set_current_user( $admin );
set_current_screen( 'toplevel_page_text-to-audio' );
$_REQUEST['page'] = 'text-to-audio';
$plugin->enqueue_scripts();

check( 'the early nonce is not the administrator\'s', false, wp_verify_nonce( $early, 'wp_rest' ) );
foreach ( array( array( 'TextToSpeech', 'ttsObj' ), array( 'TextToSpeech', 'ttsObjPro' ), array( 'text-to-audio-dashboard-ui', 'tta_obj' ), array( 'AtlasVoicePlayerInsights', 'ttsObj' ) ) as $case ) {
	$data = printed( $case[0], $case[1] );
	check( "{$case[0]}: {$case[1]}.rest_nonce is accepted", 1, wp_verify_nonce( $data['rest_nonce'] ?? '', 'wp_rest' ) );
	check( "{$case[0]}: {$case[1]}.nonce is accepted", 1, wp_verify_nonce( $data['nonce'] ?? '', TEXT_TO_AUDIO_NONCE ) );
}
unset( $_REQUEST['page'], $GLOBALS['current_screen'] );

// ---- front end ------------------------------------------------------------------
$post_id = wp_insert_post( array( 'post_title' => 'TTS-333 nonce check', 'post_content' => 'A short post.', 'post_status' => 'publish', 'post_author' => $admin ) );
$front   = function ( $early_user, $late_user ) use ( $post_id ) {
	$GLOBALS['wp_scripts']   = null;
	$GLOBALS['wp_query']     = new WP_Query( array( 'p' => $post_id ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	$GLOBALS['post']         = get_post( $post_id );
	add_filter( 'tta_should_load_button', '__return_true', 999 );
	wp_set_current_user( $early_user );
	$plugin = new \TTA_Admin\TTA_Admin( 'text-to-audio', TEXT_TO_AUDIO_VERSION );
	$early  = array( $plugin->localize_data['rest_nonce'], $plugin->localize_data['nonce'] );
	wp_set_current_user( $late_user );
	$plugin->enqueue_TTA();
	$data = printed( 'TextToSpeech', 'ttsObj' ) ?? printed( 'text-to-audio-button', 'ttsObj' );

	return array( $early, array( $data['rest_nonce'] ?? null, $data['nonce'] ?? null ), $data );
};

list( $early, $late, $data ) = $front( 0, 0 );
check( 'the player data is on the page', true, is_array( $data ) );
check( 'logged-out visitor: the same nonces as before', $early, $late );
check( 'logged-out visitor: the admin address is still not printed', false, isset( $data['admin_url'] ) );
list( , $late ) = $front( 0, $admin );
check( 'a user logged in late gets an accepted nonce', 1, wp_verify_nonce( (string) $late[0], 'wp_rest' ) );

$GLOBALS['wpdb']->query( 'ROLLBACK' );
wp_cache_flush();
echo "{$passed} passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
