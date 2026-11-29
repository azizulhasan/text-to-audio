<?php
/**
 * TTS-385: while AtlasVoice Cloud cannot make audio, visitors get a fallback
 * player instead of an error; posts that already have audio keep it; the site
 * admin gets a notice. Free-only case (Pro inactive): the fallback is player 1.
 *
 * Integration test: needs a local WordPress with this Free plugin active and
 * Pro NOT active. The voice service is never called (every HTTP request is
 * answered here). The player and the service state are put back at the end.
 *
 * Run from the WordPress root:
 *   WP_LOAD=/path/to/wp-load.php php path/to/tests/cloud-fallback-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
require getenv( 'WP_LOAD' ) ?: __DIR__ . '/../../../../wp-load.php';

use TTA\TTA_AtlasVoice_Service;

if ( ! method_exists( TTA_AtlasVoice_Service::class, 'pause_reason' ) ) {
	exit( "This Free build has no TTS-385 fallback.\n" );
}
if ( function_exists( 'ttsp_fs' ) || class_exists( '\TTA_Pro\TTA_Pro_Service_Bridge', false ) ) {
	exit( "Run this with Pro inactive: it tests the Free-only case.\n" );
}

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

// ---- service mock ---------------------------------------------------------------
$next = array( 'code' => 200 );
add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$next ) {
	$json = array( 'content-type' => 'application/json' );
	if ( false !== strpos( $url, '/v1/usage' ) ) {
		$plan = $next['plan'] ?? 'free';
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => $json, 'cookies' => array(),
			'body' => wp_json_encode( array( 'usage' => array( 'plan' => $plan, 'chars_used' => 10, 'chars_limit' => 'premium' === $plan ? null : 100000, 'chars_remaining' => 'premium' === $plan ? null : 99990, 'resets_at' => gmdate( 'c', time() + 86400 ) ) ) ) );
	}
	if ( false !== strpos( $url, '/v1/synthesize' ) ) {
		if ( 200 === $next['code'] ) {
			return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'audio/mpeg' ), 'cookies' => array(), 'body' => str_repeat( "\xFF", 400 ) );
		}
		if ( 0 === $next['code'] ) {
			return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		}
		return array( 'response' => array( 'code' => $next['code'], 'message' => '' ), 'headers' => $json, 'cookies' => array(),
			'body' => wp_json_encode( array( 'error' => array( 'code' => $next['error'], 'message' => 'x' ) ) ) );
	}
	return new WP_Error( 'test_offline', 'No network in this test.' );
}, 10, 3 );

// ---- fixtures -------------------------------------------------------------------
$customize_before = get_option( 'tta_customize_settings' );
$service_before   = get_option( TTA_AtlasVoice_Service::OPTION, null );
$set_player = function ( $id ) {
	$c = get_option( 'tta_customize_settings' );
	if ( is_object( $c ) ) {
		$c->buttonSettings->id = $id;
	} else {
		$c['buttonSettings']['id'] = $id;
	}
	update_option( 'tta_customize_settings', $c );
	\TTA\TTA_Cache::flush();
	wp_cache_flush();
};
$connect = function ( array $extra = array() ) use ( $service_before ) {
	update_option( TTA_AtlasVoice_Service::OPTION, array_merge( (array) $service_before, array(
		'consent' => true, 'api_key' => 'av_test_mock', 'key_prefix' => 'av_test', 'exhausted_until' => 0,
		'pending_approval' => false, 'paused_until' => 0, 'paused_reason' => '', 'plan' => 'free', 'usage_at' => 0,
	), $extra ), false );
};

$published = get_posts( array( 'post_status' => 'publish', 'post_type' => 'post', 'numberposts' => 2 ) );
if ( count( $published ) < 2 ) {
	exit( "Needs two published posts.\n" );
}
list( $with_audio, $without_audio ) = $published;
$meta_before = get_post_meta( $with_audio->ID, 'tts_mp3_file_urls', true );
$meta_other  = get_post_meta( $without_audio->ID, 'tts_mp3_file_urls', true );
update_post_meta( $with_audio->ID, 'tts_mp3_file_urls', array( 'en' => 'https://example.test/a.mp3' ) );
delete_post_meta( $without_audio->ID, 'tts_mp3_file_urls' );

/** The player a visitor gets on a single post page (template_redirect runs the swap). */
$player_on = function ( $post_id ) {
	remove_all_filters( 'tts_get_player_id', 20 );
	$GLOBALS['wp_query']     = new WP_Query( array( 'p' => $post_id, 'post_type' => 'any' ) );
	$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
	( new \TTA_Admin\TTA_Admin( 'text-to-audio', TEXT_TO_AUDIO_VERSION ) )->serve_player_1_until_ready();
	$id = (int) get_player_id();
	remove_all_filters( 'tts_get_player_id', 20 );

	return $id;
};

try {
	$set_player( 3 );
	$connect();

	// ---- the pause state ---------------------------------------------------------
	check( 'no pause at first', '', TTA_AtlasVoice_Service::pause_reason() );

	TTA_AtlasVoice_Service::note_error( 'engine_not_in_plan' );
	check( 'a plan refusal pauses new audio', 'engine_not_in_plan', TTA_AtlasVoice_Service::pause_reason() );
	$until = TTA_AtlasVoice_Service::paused_until();
	check( '… for about an hour', true, $until > time() + 3500 && $until <= time() + 3600 );
	check( 'Listening sees the reason', 'engine_not_in_plan', TTA_AtlasVoice_Service::public_state()['pausedReason'] );
	check( 'the dashboard sees it too', 'engine_not_in_plan', TTA_AtlasVoice_Service::dashboard_summary()['pausedReason'] );

	TTA_AtlasVoice_Service::note_success();
	check( 'audio made again ends the pause', '', TTA_AtlasVoice_Service::pause_reason() );

	TTA_AtlasVoice_Service::note_error( 'rate_limited' );
	check( 'a rate limit is not a pause', '', TTA_AtlasVoice_Service::pause_reason() );
	TTA_AtlasVoice_Service::note_error( 'invalid_title' );
	check( 'a refused request is not a pause', '', TTA_AtlasVoice_Service::pause_reason() );

	update_option( TTA_AtlasVoice_Service::OPTION, array_merge( get_option( TTA_AtlasVoice_Service::OPTION ), array( 'paused_until' => time() - 1, 'paused_reason' => 'server_busy' ) ), false );
	check( 'an ended pause is no pause', '', TTA_AtlasVoice_Service::pause_reason() );

	// The plan changes: a premium plan ends a plan pause early.
	TTA_AtlasVoice_Service::note_error( 'engine_not_in_plan' );
	$next = array( 'code' => 200, 'plan' => 'free' );
	TTA_AtlasVoice_Service::refresh_usage( true );
	check( 'still free: the plan pause stays', 'engine_not_in_plan', TTA_AtlasVoice_Service::pause_reason() );
	$next = array( 'code' => 200, 'plan' => 'premium' );
	TTA_AtlasVoice_Service::refresh_usage( true );
	check( 'premium now: the plan pause ends', '', TTA_AtlasVoice_Service::pause_reason() );

	// What synthesize() hears from the service.
	$connect();
	$next = array( 'code' => 503, 'error' => 'server_busy' );
	$r    = TTA_AtlasVoice_Service::synthesize( 'Hello there.', 'en' );
	check( 'a busy service fails the batch', array( false, 'server_busy' ), array( $r['ok'], $r['code'] ) );
	check( '… and pauses for two minutes', true, 'server_busy' === TTA_AtlasVoice_Service::pause_reason() && TTA_AtlasVoice_Service::paused_until() <= time() + 120 );
	$next = array( 'code' => 200 );
	check( 'the next batch works', true, TTA_AtlasVoice_Service::synthesize( 'Hello there.', 'en' )['ok'] );
	check( '… and ends the pause', '', TTA_AtlasVoice_Service::pause_reason() );
	$next = array( 'code' => 0 );
	TTA_AtlasVoice_Service::synthesize( 'Hello there.', 'en' );
	check( 'an unreachable service pauses', 'service_unreachable', TTA_AtlasVoice_Service::pause_reason() );
	$connect( array( 'pending_approval' => true ) );
	check( 'waiting for approval counts as a pause reason', 'approval_required', TTA_AtlasVoice_Service::pause_reason() );
	$connect( array( 'exhausted_until' => time() + 3600 ) );
	check( 'a used-up allowance counts as a pause reason', 'quota_exceeded', TTA_AtlasVoice_Service::pause_reason() );

	// ---- visitors: the fallback player -------------------------------------------
	$connect();
	check( 'no pause: player 3 stays', 3, $player_on( $without_audio->ID ) );
	TTA_AtlasVoice_Service::note_error( 'engine_not_in_plan' );
	check( 'paused: a post without audio gets player 1', 1, $player_on( $without_audio->ID ) );
	check( 'paused: a post with audio keeps player 3', 3, $player_on( $with_audio->ID ) );
	check( 'wp-admin and REST keep the saved player', 3, (int) get_player_id() );

	add_filter( 'atlasvoice_cloud_fallback_player', $self = function () { return 3; } );
	check( 'a player never stands in for itself', 1, $player_on( $without_audio->ID ) );
	remove_filter( 'atlasvoice_cloud_fallback_player', $self );

	$connect( array( 'api_key' => '' ) );
	check( 'not connected: player 1 as before (TTS-314)', 1, $player_on( $without_audio->ID ) );

	$connect();
	TTA_AtlasVoice_Service::note_error( 'engine_not_in_plan' );
	$set_player( 1 );
	check( 'another player is never swapped', 1, $player_on( $without_audio->ID ) );
	$set_player( 3 );

	// ---- the site admin is told why ----------------------------------------------
	$notices = new ReflectionClass( \TTA\TTA_Notices::class );
	$method  = $notices->getMethod( 'register_pause_notice' );
	$method->setAccessible( true );
	$method->invoke( \TTA\TTA_Notices::instance() );
	$ids = array_keys( \TTA\TTA_Notices::instance()->get_notices() );
	check( 'a plan pause registers an admin notice', true, in_array( 'atlasvoice_paused_plan_' . gmdate( 'Ymd' ), $ids, true ) );

	// ---- the shared surface -------------------------------------------------------
	add_filter( 'atlasvoice_service_public_state', $extend = function ( $s ) { $s['extra'] = 1; return $s; } );
	check( 'extensions can add to what Listening shows', 1, TTA_AtlasVoice_Service::public_state()['extra'] ?? 0 );
	remove_filter( 'atlasvoice_service_public_state', $extend );
	check( 'the key never reaches Listening', false, strpos( wp_json_encode( TTA_AtlasVoice_Service::public_state() ), 'av_test_mock' ) !== false );
} finally {
	'' === $meta_before ? delete_post_meta( $with_audio->ID, 'tts_mp3_file_urls' ) : update_post_meta( $with_audio->ID, 'tts_mp3_file_urls', $meta_before );
	'' === $meta_other ? delete_post_meta( $without_audio->ID, 'tts_mp3_file_urls' ) : update_post_meta( $without_audio->ID, 'tts_mp3_file_urls', $meta_other );
	update_option( 'tta_customize_settings', $customize_before );
	null === $service_before ? delete_option( TTA_AtlasVoice_Service::OPTION ) : update_option( TTA_AtlasVoice_Service::OPTION, $service_before, false );
	\TTA\TTA_Cache::flush();
	wp_cache_flush();
}

echo "\n{$passed} passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
