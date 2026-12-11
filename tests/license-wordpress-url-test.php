<?php
/**
 * TTS-395: "Link my licence" when WordPress lives in its own directory.
 *
 * Freemius records the install at the WordPress Address (site_url(), e.g.
 * host/lfm), while the site's AtlasVoice project is at the Site Address
 * (home_url(), host). The service can only match the licence when the plugin
 * sends both addresses with the licence key: site_url = home_url('/') and
 * wordpress_url = site_url('/') (gtts server/API-V1.md, POST /v1/projects/license).
 *
 * Standalone: loads only the service class with a few WordPress functions
 * stubbed, so it tests this checkout's code without a WordPress site. No
 * request leaves the machine (wp_remote_request is stubbed).
 *
 *   php tests/license-wordpress-url-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

namespace {
	define( 'ABSPATH', __DIR__ . '/' );

	$GLOBALS['tts395_options'] = array();
	$GLOBALS['tts395_requests'] = array();

	class WP_Error {
		private $code;
		public function __construct( $code = '', $message = '' ) { $this->code = $code; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return ''; }
	}

	function get_option( $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['tts395_options'] ) ? $GLOBALS['tts395_options'][ $name ] : $default;
	}
	function update_option( $name, $value, $autoload = null ) {
		$GLOBALS['tts395_options'][ $name ] = $value;
		return true;
	}
	function wp_parse_args( $args, $defaults ) { return array_merge( $defaults, $args ); }
	function apply_filters( $hook, $value ) { return $value; }
	function __( $text ) { return $text; }
	function sanitize_text_field( $text ) { return (string) $text; }
	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
	function wp_json_encode( $data ) { return json_encode( $data ); }
	function untrailingslashit( $s ) { return rtrim( $s, '/\\' ); }
	// WordPress in its own directory: the WordPress Address is host/lfm.
	function home_url( $path = '' ) { return 'https://example.com' . $path; }
	function site_url( $path = '' ) { return 'https://example.com/lfm' . $path; }

	function wp_remote_request( $url, $args ) {
		$GLOBALS['tts395_requests'][] = array( 'url' => $url, 'args' => $args );
		return array( 'status' => 200, 'body' => json_encode( array( 'plan' => 'premium', 'usage' => null ) ) );
	}
	function wp_remote_retrieve_response_code( $r ) { return $r['status']; }
	function wp_remote_retrieve_body( $r ) { return $r['body']; }
	function wp_remote_retrieve_header( $r, $name ) { return 'application/json'; }
	function wp_remote_retrieve_headers( $r ) { return array(); }

	require __DIR__ . '/../includes/TTA_AtlasVoice_Service.php';

	$passed = 0;
	$failed = 0;
	$check  = function ( $name, $expected, $actual ) use ( &$passed, &$failed ) {
		if ( $expected === $actual ) {
			$passed++;
			echo "ok   {$name}\n";
			return;
		}
		$failed++;
		echo "FAIL {$name}\n  expected: " . var_export( $expected, true ) . "\n  actual:   " . var_export( $actual, true ) . "\n";
	};

	// A connected site.
	update_option( \TTA\TTA_AtlasVoice_Service::OPTION, array( 'consent' => true, 'api_key' => 'av_test_key' ) );

	$result = \TTA\TTA_AtlasVoice_Service::attach_license( 'sk_test_licence' );
	$check( 'the licence is linked', true, $result );

	$sent = end( $GLOBALS['tts395_requests'] );
	$check( 'it posts to the licence route', true, false !== strpos( $sent['url'], '/v1/projects/license' ) );

	$body = json_decode( $sent['args']['body'], true );
	$check( 'the licence key is sent', 'sk_test_licence', $body['license_key'] ?? null );
	$check( 'the Site Address is sent as site_url', 'https://example.com/', $body['site_url'] ?? null );
	$check( 'the WordPress Address is sent as wordpress_url', 'https://example.com/lfm/', $body['wordpress_url'] ?? null );

	echo "\n{$passed} passed, {$failed} failed\n";
	exit( $failed ? 1 : 0 );
}
