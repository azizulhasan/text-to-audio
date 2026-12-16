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

	// 1. A connected free site whose service answers 100,000.
	$GLOBALS['tts413_option'] = array(
		'consent' => true,
		'api_key' => 'k',
		'plan'    => 'free',
		'usage'   => array( 'plan' => 'free', 'chars_limit' => 100000, 'chars_used' => 387, 'chars_remaining' => 99613, 'resets_at' => '2027-01-01T00:00:00Z' ),
	);
	$summary = \TTA\TTA_AtlasVoice_Service::usage_summary();
	$out['free_chars'] = \TTA\TTA_AtlasVoice_Service::free_monthly_chars();
	$out['free_limit'] = $summary['limit'];
	$out['free_left']  = $summary['left'];

	// 45,000 of the 50,000 used: the warnings follow the number on screen.
	$GLOBALS['tts413_option']['usage']['chars_used'] = 45000;
	$out['free_band_45k'] = \TTA\TTA_AtlasVoice_Service::usage_band();

	// Premium (no monthly limit) stays unlimited.
	$GLOBALS['tts413_option']['usage'] = array( 'plan' => 'premium', 'chars_limit' => null, 'chars_used' => 10 );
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
