<?php
/**
 * The Versions screen warns about a version with a known security problem and
 * asks for a confirmation; it does not block it and never suggests it.
 * Run without WordPress:  php tests/php/rollback-security-warning-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'WP_PLUGIN_DIR', __DIR__ . '/no-plugins-here' );
	define( 'TEXT_TO_AUDIO_VERSION', '2.4.6' );
	define( 'TEXT_TO_AUDIO_ROOT_FILE', '/plugins/text-to-audio/text-to-audio.php' );
	define( 'TTA_REQUIRED_PRO_VERSION', '3.3.1' );

	const DAY_IN_SECONDS = 86400; const HOUR_IN_SECONDS = 3600; const MINUTE_IN_SECONDS = 60;
	class WP_Error {
		private $code; private $message;
		public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; }
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}
	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
	function __( $text, $domain = '' ) { return $text; }
	function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
	function trailingslashit( $path ) { return rtrim( $path, '/' ) . '/'; }
	function current_user_can() { return true; }
	function wp_is_file_mod_allowed() { return true; }
	function is_multisite() { return false; }
	function get_bloginfo() { return '7.2'; }
	function get_site_option( $name, $default = false ) { return $default; }
	function get_site_transient( $name ) { return isset( $GLOBALS['versions'][ $name ] ) ? $GLOBALS['versions'][ $name ] : false; }
	function apply_filters( $name, $value ) { return 'atlasvoice_rollback_sources' === $name ? $GLOBALS['other_sources'] : $value; }
	function get_player_id() { return 1; }
	// A rollback is "already running": a step that passes every check stops at
	// this lock, so nothing is ever downloaded or replaced by this test.
	function get_transient( $name ) { return 1; }

	$fail = 0; $pass = 0;
	function check( $label, $ok ) { global $fail, $pass; echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n"; $ok ? $pass++ : $fail++; }
	function row( array $plan, $mode, $version ) {
		foreach ( $plan['modes'][ $mode ] as $row ) {
			if ( $version === $row['version'] ) { return $row; }
		}
		return array( 'status' => 'not listed', 'blocks' => array(), 'security' => array() );
	}
	function code( $result ) { return is_wp_error( $result ) ? $result->get_error_code() : 'ran'; }
	function step( $id, $version, $confirmed ) { return \TTA\TTA_Rollback::run_step( $id, $version, $confirmed, false ); }
	function listed( array $list ) { return array_fill_keys( $list, 'https://downloads.wordpress.org/x.zip' ); }

	$root = dirname( __DIR__, 2 );
	require $root . '/includes/TTA_Rollback_Source.php';
	require $root . '/includes/TTA_Rollback_Source_WordPress_Org.php';
	require $root . '/includes/TTA_Rollback.php';
}

namespace TTA {
	class TTA_AtlasVoice_Service { const PLAYER_ID = 3; }

	/** A second plugin whose old version is protected by a new enough AtlasVoice. */
	class Fake_Partner_Source extends TTA_Rollback_Source {
		public function id() { return 'pro'; }
		public function label() { return 'Partner'; }
		public function plugin_file() { return 'partner/partner.php'; }
		public function installed_version() { return '3.5.9'; }
		public function available_versions() { return array( '3.5.3', '3.4.18' ); }
		public function package( $version ) { return new \WP_Error( 'must_not_download' ); }
		public function ajax_action() { return 'partner_run'; }
		public function releases() {
			return array(
				'3.5.3'  => array( 'partner' => '2.4.3', 'security_fixed_in' => '3.5.4', 'security_covered_by' => '2.4.5' ),
				'3.4.18' => array( 'partner' => '2.3.29', 'security_fixed_in' => '3.5.4', 'php_max' => '7.0' ),
			);
		}
	}
}

namespace {
	use TTA\TTA_Rollback;

	$other_sources = array();
	$versions      = array( 'tta_rollback_versions_free' => listed( array( '2.4.6', '2.4.5', '2.4.4', '2.4.0', '2.3.29', '2.3.16' ) ) );

	// AtlasVoice alone.
	$plan = TTA_Rollback::plan();
	foreach ( array( '2.4.4', '2.4.0' ) as $version ) {
		$row = row( $plan, 'free', $version );
		check( "$version is marked unsafe, not blocked", 'unsafe' === $row['status'] && ! $row['blocks'] );
		check( "$version says which release fixed it", "AtlasVoice $version has a security problem that was fixed in 2.4.5." === ( $row['security'][0]['text'] ?? '' ) );
		check( "$version offers 2.4.5, not another unsafe version", '2.4.5' === ( $row['security'][0]['fix']['version'] ?? '' ) );
		check( "$version is not recommended", empty( $row['recommended'] ) );
		check( "$version is refused without the confirmation", 'rollback_unconfirmed' === code( step( 'free', $version, false ) ) );
		check( "$version goes on with the confirmation", 'rollback_running' === code( step( 'free', $version, true ) ) );
	}
	foreach ( array( '2.4.5', '2.3.29' ) as $version ) {
		$row = row( $plan, 'free', $version );
		check( "$version has no warning", 'safe' === $row['status'] && ! $row['security'] );
		check( "$version needs no confirmation", 'rollback_running' === code( step( 'free', $version, false ) ) );
	}
	check( '2.4.5 is the recommended one', ! empty( row( $plan, 'free', '2.4.5' )['recommended'] ) );

	// Only unsafe versions to go back to: nothing is suggested, all stay possible.
	$versions = array( 'tta_rollback_versions_free' => listed( array( '2.4.4', '2.4.3', '2.4.2', '2.4.1', '2.4.0' ) ) );
	$rows     = TTA_Rollback::plan()['modes']['free'];
	check( 'five unsafe versions are listed', array( 'unsafe' ) === array_values( array_unique( array_column( $rows, 'status' ) ) ) && 5 === count( $rows ) );
	check( 'none of them is recommended', ! array_filter( array_column( $rows, 'recommended' ) ) );
	check( 'none of them suggests another one', ! array_filter( array_map( static function ( $row ) { return $row['security'][0]['fix']; }, $rows ) ) );

	// With a second plugin.
	$other_sources = array( new \TTA\Fake_Partner_Source() );
	$versions      = array( 'tta_rollback_versions_free' => listed( array( '2.4.5', '2.4.3', '2.3.29' ) ) );
	$plan          = TTA_Rollback::plan();
	check( 'a covered partner version has no warning', 'safe' === row( $plan, 'pro', '3.5.3' )['status'] );
	$row = row( $plan, 'both', '2.4.3' );
	check( 'the same partner version warns next to an AtlasVoice that does not cover it', 'unsafe' === $row['status'] && 2 === count( $row['security'] ) );
	$row = row( $plan, 'pro', '3.4.18' );
	check( 'a PHP block still blocks a version that also has a security problem', 'blocked' === $row['status'] && $row['blocks'] && $row['security'] );
	check( 'the confirmation does not open a blocked version', 'rollback_blocked' === code( step( 'pro', '3.4.18', true ) ) );

	echo "\n$pass passed, $fail failed\n";
	exit( $fail ? 1 : 0 );
}
