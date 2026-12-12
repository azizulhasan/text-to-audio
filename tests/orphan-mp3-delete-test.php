<?php
/**
 * TTS-400: a post's MP3 must never outlive the post's record of it.
 *
 * Seen live: delete dropped the record but left the MP3 (its stored URL used
 * another scheme), and from then on the generate route found the file by name
 * and returned it, so the audio could never be remade and the panel showed
 * nothing to delete. Checks:
 *  - a file the post no longer lists shows in the audio panel and can be deleted;
 *  - a record saved with http:// or "www." still deletes the local file;
 *  - a file that cannot be deleted keeps its record and returns a message;
 *  - nothing to delete returns status false and a message, not silence.
 *
 * Integration test: needs a local WordPress with this Free plugin active (Pro
 * may be active too). Uses an MP3 player through the tts_get_player_id filter,
 * so no setting is changed; the post and files it makes are removed again.
 *
 * Run from the WordPress root:
 *   WP_LOAD=/path/to/wp-load.php php path/to/tests/orphan-mp3-delete-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
require getenv( 'WP_LOAD' ) ?: __DIR__ . '/../../../../wp-load.php';

use TTA\TTA_Helper;

$GLOBALS['orphan_passed'] = 0;
$GLOBALS['orphan_failed'] = 0;

function orphan_check( $name, $expected, $actual ) {
	if ( $expected === $actual ) {
		$GLOBALS['orphan_passed']++;
		return;
	}
	$GLOBALS['orphan_failed']++;
	echo "FAIL: $name\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
}

function orphan_delete( $post_id, $keys ) {
	$request = new WP_REST_Request( 'POST', '/tta/v1/delete_mp3_file' );
	$request->set_body( wp_json_encode( array( 'post_id' => $post_id, 'language_keys' => $keys ) ) );
	$routes   = new \TTA_Api\TTA_Api_Routes();
	$response = rest_ensure_response( $routes->atlasvoice_delete_mp3( $request ) );

	return (array) $response->get_data();
}

function orphan_row( $post, $key ) {
	$state = TTA_Helper::atlasvoice_panel_state( $post );
	foreach ( (array) $state['rows'] as $row ) {
		if ( 0 === strcasecmp( (string) $row['key'], $key ) ) {
			return $row;
		}
	}
	return array();
}

wp_set_current_user( (int) ( get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) )[0] ?? 0 ) );
// The delete route adds the post to the cache-clearing list; put the setting back afterwards.
$saved_settings = get_option( 'tta_settings_data' );

// An MP3 player without touching settings: 7 when Pro offers it, else 3.
$players   = TTA_Helper::get_available_players();
$player_id = isset( $players[7] ) ? 7 : 3;
add_filter( 'tts_get_player_id', function () use ( $player_id ) {
	return $player_id;
}, 999 );

$post_id = wp_insert_post( array(
	'post_title'   => 'TTS-400 orphan audio check',
	'post_content' => 'A short post for the orphan audio check.',
	'post_status'  => 'publish',
) );
$post = get_post( $post_id );

// Built here the way the page and the generate route build it, independently of
// the helper under test, so this test also runs (and fails) on the old code.
$settings = TTA_Helper::tts_get_settings();
$language = TTA_Helper::get_player_language_and_player_voice(
	TTA_Helper::tts_site_language( $settings ),
	TTA_Helper::tts_get_voice( $settings ),
	$settings,
	$post
);
$key  = TTA_Helper::tts_get_file_url_key( $language['language'], $language['voice'] );
$name = \TTA\TTA_Audio_Storage::safe_name( TTA_Helper::tts_file_name( TTA_Helper::sazitize_content( $post->post_title, true, 'title' ), $language['language'], $language['voice'], $post_id, $post ) );
$date = TTA_Helper::get_post_date( $post );
if ( 7 === $player_id ) {
	$dir = trailingslashit( TTA_PRO_ATLASVOICE_DIR );
	$url = trailingslashit( TTA_PRO_ATLASVOICE_DIR_URL );
} else {
	$dir = \TTA\TTA_AtlasVoice_Service::audio_dir();
	$url = \TTA\TTA_AtlasVoice_Service::audio_dir_url();
}
$file = array(
	'path' => $dir . $date . '/' . $name . '.mp3',
	'url'  => $url . $date . '/' . $name . '.mp3',
);
if ( method_exists( TTA_Helper::class, 'atlasvoice_expected_audio_file' ) ) {
	orphan_check( 'the helper names the same file as the generate route', $file, TTA_Helper::atlasvoice_expected_audio_file( $post, $language['language'], $language['voice'] ) );
}
wp_mkdir_p( dirname( $file['path'] ) );

// 1. The post lists nothing, but its MP3 is on disk.
file_put_contents( $file['path'], str_repeat( "\0", 2048 ) );
delete_post_meta( $post_id, 'tts_mp3_file_urls' );
$row = orphan_row( $post, $key );
orphan_check( 'an unlisted file shows in the panel as ready', 'ready', $row['status'] ?? '' );
orphan_check( 'and offers its key for deleting', $key, $row['storedKey'] ?? '' );
$result = orphan_delete( $post_id, array( $key ) );
orphan_check( 'deleting the unlisted file succeeds', true, $result['status'] ?? null );
orphan_check( 'the unlisted file is gone', false, file_exists( $file['path'] ) );

// 2. The record was saved with http:// and "www.".
file_put_contents( $file['path'], str_repeat( "\0", 2048 ) );
$old_url = preg_replace( '#^https?://#', 'http://www.', $file['url'] );
update_post_meta( $post_id, 'tts_mp3_file_urls', array( $key => $old_url ) );
$result = orphan_delete( $post_id, array( $key ) );
orphan_check( 'a record from before an https/www change deletes the file', false, file_exists( $file['path'] ) );
orphan_check( 'and its record', true, empty( get_post_meta( $post_id, 'tts_mp3_file_urls', true ) ) );

// 3. The file cannot be deleted (a folder where the MP3 should be).
wp_mkdir_p( $file['path'] );
file_put_contents( $file['path'] . '/keep', 'x' ); // a non-empty folder cannot be deleted.
update_post_meta( $post_id, 'tts_mp3_file_urls', array( $key => $file['url'] ) );
$result = orphan_delete( $post_id, array( $key ) );
orphan_check( 'a file that stays reports failure', false, $result['status'] ?? null );
orphan_check( 'with a message for the admin', true, '' !== (string) ( $result['message'] ?? '' ) );
orphan_check( 'and keeps its record', array( $key => $file['url'] ), get_post_meta( $post_id, 'tts_mp3_file_urls', true ) );
unlink( $file['path'] . '/keep' );
rmdir( $file['path'] );

// 4. Nothing at all to delete.
delete_post_meta( $post_id, 'tts_mp3_file_urls' );
$result = orphan_delete( $post_id, array( $key ) );
orphan_check( 'nothing to delete is not reported as success', false, $result['status'] ?? null );
orphan_check( 'and says so', true, '' !== (string) ( $result['message'] ?? '' ) );

wp_delete_post( $post_id, true );
update_option( 'tta_settings_data', $saved_settings );
@rmdir( dirname( $file['path'] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- only when empty.

echo "orphan-mp3-delete-test: {$GLOBALS['orphan_passed']} passed, {$GLOBALS['orphan_failed']} failed\n";
exit( $GLOBALS['orphan_failed'] ? 1 : 0 );
