<?php
/**
 * TTS-389 regression test (behaviour, not source text), run without WordPress:
 *   php tests/php/tracker-pro-active-test.php
 *
 * TTS-266 kept the tracker behind "Pro is not active"; TTS-389 makes the free
 * plugin the only tracker. After merging both, a site with Pro active must
 * start the free tracker exactly once and keep a yes given to Pro's old tracker.
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

namespace AtlasAiDev\AppService {
	class FakePromotions {
		public function set_source( $url ) {}
		public function init() {}
	}
	class FakeInsights {
		public $init_calls = 0;
		public function init() { $this->init_calls++; }
		public function __is_local_server() { return false; }
	}
	// Stands in for the bundled client; the class_exists() check in init() then skips the real one.
	class Client {
		public static $insights_calls = 0;
		public static $insights;
		public function __construct( $hash, $name, $file ) {}
		public function getSlug() { return 'text-to-audio'; }
		public function promotions() { return new FakePromotions(); }
		public function insights() {
			self::$insights_calls++;
			if ( null === self::$insights ) {
				self::$insights = new FakeInsights();
			}
			return self::$insights;
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'TEXT_TO_AUDIO_PLUGIN_NAME', 'Text To Speech TTS Accessibility' );
	define( 'TEXT_TO_AUDIO_ROOT_FILE', '/wp/plugins/text-to-audio/text-to-audio.php' );
	define( 'TTA_LIBS_PATH', '/nonexistent/' );
	// Pro is active, as Pro 3.5.0 defines it.
	define( 'TTA_PRO_PLUGIN_PATH', '/wp/plugins/text-to-audio-pro/' );
	define( 'TTA_PRO_ROOT_FILE', '/wp/plugins/text-to-audio-pro/text-to-audio-pro.php' );
	define( 'TTA_PRO_VERSION', '3.5.0-beta.14' );

	$GLOBALS['opts']    = array( 'text-to-audio-pro_allow_tracking' => 'yes' );
	$GLOBALS['filters'] = array();
	function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
	function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
	function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ][] = $cb; return true; }
	function add_action( $hook, $cb, $prio = 10, $args = 1 ) { return add_filter( $hook, $cb, $prio, $args ); }

	require dirname( __DIR__, 2 ) . '/includes/TTA_Lib_AtlasAiDev.php';

	$fail = 0;
	function check( $label, $ok ) { global $fail; echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n"; if ( ! $ok ) { $fail++; } }

	\TTA\TTA_Lib_AtlasAiDev::instance()->init();
	$client = \AtlasAiDev\AppService\Client::class;

	check( 'with Pro active, the free tracker is created once', 1 === $client::$insights_calls );
	check( 'with Pro active, the free tracker is started once', null !== $client::$insights && 1 === $client::$insights->init_calls );
	check( "Pro's earlier yes is carried over to the free tracker", 'yes' === get_option( 'text-to-audio_allow_tracking' ) );
	check( 'the carried-over yes is not asked again', 'hide' === get_option( 'text-to-audio_tracking_notice' ) );
	check( 'TTS-266 Pro promo version filter is still registered', ! empty( $GLOBALS['filters']['text-to-audio_promo_version'] ) );
	$promo_version = $GLOBALS['filters']['text-to-audio_promo_version'][0];
	check( 'a Pro-audience promo compares the Pro version', '3.5.0-beta.14' === $promo_version( '2.4.0-beta.14', (object) array( 'audience' => 'pro' ) ) );
	check( 'a free-audience promo keeps the free version', '2.4.0-beta.14' === $promo_version( '2.4.0-beta.14', (object) array( 'audience' => 'free' ) ) );

	echo $fail ? "\n$fail failed\n" : "\nall passed\n";
	exit( $fail ? 1 : 0 );
}
