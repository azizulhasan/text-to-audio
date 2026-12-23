<?php
/**
 * A page that still asks for the post's password shows no player, so neither
 * the address of its audio nor its text is in the page.
 *
 * Integration test: needs a local WordPress whose plugins folder contains this
 * checkout. Only this plugin is loaded, no setting is saved, nothing goes over
 * the network. The post is written straight to the database (no hooks) and
 * removed at the end.
 *
 *   WP_LOAD=/path/to/wp-load.php php tests/locked-post-page-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

$wp_load = getenv( 'WP_LOAD' ) ?: __DIR__ . '/../../../../wp-load.php';
$plugins = str_replace( '\\', '/', dirname( $wp_load ) ) . '/wp-content/plugins/';
$plugin  = str_replace( $plugins, '', str_replace( '\\', '/', dirname( __DIR__ ) ) ) . '/text-to-audio.php';

$_SERVER['HTTP_HOST']   = 'localhost';
$_SERVER['REQUEST_URI'] = '/';

$hook                 = function ( $callback ) {
	return array( 10 => array( 'test' => array( 'function' => $callback, 'accepted_args' => 1 ) ) );
};
$GLOBALS['wp_filter'] = array(
	'pre_option_active_plugins' => $hook( function () use ( $plugin ) {
		return array( $plugin );
	} ),
	'pre_http_request'          => $hook( function () {
		return new WP_Error( 'test_offline', 'No network in this test.' );
	} ),
	'tts_get_player_id'         => $hook( function () {
		return 3;
	} ),
);
chdir( dirname( $wp_load ) );
require $wp_load;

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

$loaded = str_replace( '\\', '/', ( new ReflectionFunction( 'tta_get_button_content' ) )->getFileName() );
check( 'this checkout is the one tested', str_replace( '\\', '/', dirname( __DIR__ ) ) . '/includes/helpers.php', $loaded );

global $wpdb;
$now = current_time( 'mysql' );
$wpdb->insert( $wpdb->posts, array( 'post_author' => 1, 'post_title' => 'Locked page test', 'post_name' => 'atlasvoice-locked-page-test', 'post_content' => '<p>SECRETTEXT</p>', 'post_excerpt' => '', 'post_status' => 'publish', 'post_password' => 'test', 'post_type' => 'post', 'post_date' => $now, 'post_date_gmt' => $now, 'post_modified' => $now, 'post_modified_gmt' => $now, 'to_ping' => '', 'pinged' => '', 'post_content_filtered' => '' ) );
$post_id = (int) $wpdb->insert_id;
$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $post_id, 'meta_key' => 'tts_mp3_file_urls', 'meta_value' => serialize( array( 'en-US' => 'https://site.test/SECRETAUDIO.mp3' ) ) ) );
register_shutdown_function( function () use ( $post_id ) {
	global $wpdb;
	$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $post_id ) );
	$wpdb->delete( $wpdb->posts, array( 'ID' => $post_id ) );
} );

$render = function () use ( $post_id ) {
	query_posts( 'p=' . $post_id );
	the_post();
	ob_start();
	echo tta_get_button_content( array() );
	do_action( 'wp_footer' ); // The player's data is printed here.
	return (string) ob_get_clean();
};

unset( $_COOKIE[ 'wp-postpass_' . COOKIEHASH ] );
$locked = $render();
check( 'locked: no player', false, TTA\TTA_Helper::should_load_button( get_post( $post_id ) ) );
check( 'locked: no audio address', false, strpos( $locked, 'SECRETAUDIO' ) );
check( 'locked: no text', false, strpos( $locked, 'SECRETTEXT' ) );

require_once ABSPATH . WPINC . '/class-phpass.php';
$_COOKIE[ 'wp-postpass_' . COOKIEHASH ] = ( new PasswordHash( 8, true ) )->HashPassword( 'test' );
$open = $render();
check( 'password entered: the player is back', true, TTA\TTA_Helper::should_load_button( get_post( $post_id ) ) );
check( 'password entered: its audio plays', true, false !== strpos( $open, 'SECRETAUDIO' ) );

// The phone preview link is recognised by the page address the browser sends
// with each request, which a site's own Referrer-Policy header can switch off.
$head = function () {
	ob_start();
	TTA\AtlasVoice\Mode::keep_preview_address();
	return (string) ob_get_clean();
};
$is_preview = new ReflectionProperty( TTA\AtlasVoice\Mode::class, 'preview_request' );
$is_preview->setAccessible( true );
$is_preview->setValue( null, true );
check( 'preview page: own requests carry its address', "<meta name=\"referrer\" content=\"same-origin\">\n", $head() );
$is_preview->setValue( null, false );
check( 'other pages: the site decides', '', $head() );

echo "\n{$passed} passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
