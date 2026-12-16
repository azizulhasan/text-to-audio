<?php
/**
 * TTS-413, run by tests/tts-413-free-player.test.mjs (needs a php binary).
 * Loads only TTA_AtlasVoice_Service and TTA_GTTS_Generation with small stubs,
 * so no WordPress is needed. Prints one JSON object.
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'DAY_IN_SECONDS', 86400 );
	$GLOBALS['tts413_option'] = array();
	$GLOBALS['tts413_uploads'] = sys_get_temp_dir() . '/tts413-uploads';
	function get_option( $name, $default = false ) { return 'atlasvoice_service' === $name || true ? $GLOBALS['tts413_option'] : $default; }
	function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
	function apply_filters( $hook, $value ) { return $value; }
	function wp_upload_dir() { return array( 'baseurl' => 'https://site.test/wp-content/uploads', 'basedir' => $GLOBALS['tts413_uploads'] ); }
}

namespace TTA {
	// Stub: only the TTS-239 cache buster is needed, copied from TTA_Helper.
	class TTA_Helper {
		public static function append_cache_buster_to_urls( $urls ) {
			$up = wp_upload_dir();
			foreach ( $urls as $k => $url ) {
				if ( ! is_string( $url ) || 0 !== strpos( $url, $up['baseurl'] ) ) {
					continue;
				}
				$path = str_replace( $up['baseurl'], $up['basedir'], strtok( $url, '?' ) );
				if ( file_exists( $path ) ) {
					$urls[ $k ] = $url . ( false !== strpos( $url, '?' ) ? '&' : '?' ) . 'v=' . filemtime( $path );
				}
			}
			return $urls;
		}
	}
}

namespace {
	$root = dirname( __DIR__, 2 );
	require $root . '/includes/TTA_AtlasVoice_Service.php';
	require $root . '/includes/TTA_GTTS_Generation.php';

	$out = array();

	// 1. The screens show the service's own limit (the server is the one
	// source: 50,000 for the free plan, more for an account given extra).
	$base = array( 'consent' => true, 'api_key' => 'k', 'plan' => 'free' );
	$GLOBALS['tts413_option'] = $base;
	$out['before_answer'] = \TTA\TTA_AtlasVoice_Service::free_monthly_chars();

	$GLOBALS['tts413_option'] = $base + array( 'usage' => array( 'plan' => 'free', 'chars_limit' => 50000, 'chars_used' => 387, 'chars_remaining' => 49613, 'resets_at' => '2027-01-01T00:00:00Z' ) );
	$out['free_limit'] = \TTA\TTA_AtlasVoice_Service::usage_summary()['limit'];

	// An account given 500,000 for testing: 99,728 used is not "used up".
	$GLOBALS['tts413_option'] = $base + array( 'usage' => array( 'plan' => 'free', 'chars_limit' => 500000, 'chars_used' => 99728, 'chars_remaining' => 400272, 'resets_at' => '2027-01-01T00:00:00Z' ) );
	$summary = \TTA\TTA_AtlasVoice_Service::usage_summary();
	$out['override_limit'] = $summary['limit'];
	$out['override_band']  = $summary['band'];

	// Premium (no monthly limit) stays unlimited.
	$GLOBALS['tts413_option'] = $base + array( 'usage' => array( 'plan' => 'premium', 'chars_limit' => null, 'chars_used' => 10 ) );
	$out['premium_limit'] = \TTA\TTA_AtlasVoice_Service::usage_summary()['limit'];
	$out['premium_band']  = \TTA\TTA_AtlasVoice_Service::usage_band();

	// 3. The URL handed back after audio is made carries ?v=<file time>.
	@mkdir( $GLOBALS['tts413_uploads'] . '/TTA/gtts', 0777, true );
	$file = $GLOBALS['tts413_uploads'] . '/TTA/gtts/post.mp3';
	file_put_contents( $file, 'mp3' );
	$ok = new ReflectionMethod( \TTA\TTA_GTTS_Generation::class, 'ok' );
	$ok->setAccessible( true );
	$res = $ok->invoke( null, 'https://site.test/wp-content/uploads/TTA/gtts/post.mp3', 'completed', false );
	$out['url']       = $res['data']['url'];
	$out['mtime']     = filemtime( $file );
	$out['empty_url'] = $ok->invoke( null, '', 'locked', false )['data']['url'];
	unlink( $file );

	echo json_encode( $out );
}
