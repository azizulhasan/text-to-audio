<?php
/**
 * TTS-389 regression test, run without WordPress:
 *   php tests/php/tracker-consent-test.php
 *
 * The free plugin is the only usage tracker. It must start even when Pro is
 * active, carry over a 'yes' given to Pro's old tracker, and never invent a yes.
 */
namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['opts'] = array();
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }

	$src = file_get_contents( dirname( __DIR__, 2 ) . '/includes/TTA_Lib_AtlasAiDev.php' );
	$fail = 0;
	function check( $label, $ok ) { global $fail; echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n"; if ( ! $ok ) { $fail++; } }

	check( 'tracker is not switched off when Pro is active',
		! preg_match( '/if\s*\(\s*!\s*defined\(\s*.TTA_PRO_PLUGIN_PATH.\s*\)\s*\)\s*\{\s*\$this->insights/', $src ) );
	check( 'tracking data says whether Pro is active', false !== strpos( $src, "['av_is_pro']" ) );

	// Pull carry_over_pro_consent() out and run it against a fake client.
	if ( ! preg_match( '/private function carry_over_pro_consent\(\) \{(.*?)\n    \}/s', $src, $m ) ) {
		check( 'carry_over_pro_consent() exists', false );
		exit( 1 );
	}
	eval( 'class Probe { public $client; function run() {' . $m[1] . '} }' );
	class FakeClient { function getSlug() { return 'text-to-audio'; } }
	define( 'TTA_PRO_ROOT_FILE', '/wp/plugins/text-to-audio-pro/text-to-audio-pro.php' );
	$p = new Probe(); $p->client = new FakeClient();

	$GLOBALS['opts'] = array( 'text-to-audio-pro_allow_tracking' => 'yes' );
	$p->run();
	check( "Pro's yes carries over to Free", 'yes' === get_option( 'text-to-audio_allow_tracking' ) );

	$GLOBALS['opts'] = array( 'text-to-audio-pro_allow_tracking' => 'no' );
	$p->run();
	check( 'no yes is invented when Pro said no', false === get_option( 'text-to-audio_allow_tracking' ) );

	$GLOBALS['opts'] = array( 'text-to-audio_allow_tracking' => 'no', 'text-to-audio-pro_allow_tracking' => 'yes' );
	$p->run();
	check( "Free's own answer is never overwritten", 'no' === get_option( 'text-to-audio_allow_tracking' ) );

	echo $fail ? "\n$fail failed\n" : "\nall passed\n";
	exit( $fail ? 1 : 0 );
}
