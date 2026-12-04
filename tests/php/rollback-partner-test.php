<?php
/**
 * TTS-266 regression test (beta.14 test run): "Both" rollback was blocked for
 * every version, because the release table stopped at 2.3.16 and an older
 * version missing from it took the installed build's requirements.
 * Run without WordPress:  php tests/php/rollback-partner-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'TEXT_TO_AUDIO_VERSION', '2.4.0' );
	define( 'TTA_REQUIRED_PRO_VERSION', '3.5.0' );
	function __( $text, $domain = '' ) { return $text; }
	function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }

	require dirname( __DIR__, 2 ) . '/includes/TTA_Rollback_Source.php';
	require dirname( __DIR__, 2 ) . '/includes/TTA_Rollback_Source_WordPress_Org.php';

	$fail = 0;
	function check( $label, $ok ) { global $fail; echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n"; if ( ! $ok ) { $fail++; } }
}

namespace TTA {
	/** A source whose table stops early, like a build released before newer versions existed. */
	class Fake_Old_Table_Source extends TTA_Rollback_Source {
		public $installed = '3.5.0';
		public $table     = array();
		public $default   = '';
		public function id() { return 'pro'; }
		public function label() { return 'Fake'; }
		public function plugin_file() { return 'fake/fake.php'; }
		public function installed_version() { return $this->installed; }
		public function available_versions() { return array(); }
		public function package( $version ) { return array( 'url' => '' ); }
		public function ajax_action() { return 'fake'; }
		public function releases() { return $this->table; }
		protected function default_min_partner( $version ) { return $this->default; }
	}
}

namespace {
	$free = new \TTA\TTA_Rollback_Source_WordPress_Org();

	// Pairs released together (tag dates); "Both" needs these.
	check( 'AtlasVoice 2.3.29 pairs with Pro 3.4.18', '3.4.18' === $free->partner_of( '2.3.29' ) );
	check( 'AtlasVoice 2.3.24 pairs with Pro 3.4.18', '3.4.18' === $free->partner_of( '2.3.24' ) );
	check( 'AtlasVoice 2.3.17 pairs with Pro 3.4.12', '3.4.12' === $free->partner_of( '2.3.17' ) );
	check( 'AtlasVoice 2.3.16 still pairs with Pro 3.4.11', '3.4.11' === $free->partner_of( '2.3.16' ) );
	check( 'AtlasVoice 2.3.29 needs only the 2.3.x minimum Pro, not the installed build\'s', '3.3.1' === $free->min_partner( '2.3.29' ) );

	// The rule for a version the table does not list (a release that forgot its line).
	$pro          = new \TTA\Fake_Old_Table_Source();
	$pro->default = '2.4.0';
	$pro->table   = array(
		'3.4.11' => array( 'partner' => '2.3.16', 'min_partner' => '2.3.10', 'security_fixed_in' => '3.4.12', 'php_max' => '8.3' ),
		'3.4.7'  => array( 'partner' => '2.3.10' ),
	);
	check( 'an unlisted older version pairs like the nearest older listed release', '2.3.16' === $pro->partner_of( '3.4.18' ) );
	check( 'an unlisted older version needs what the nearest older listed release needs', '2.3.10' === $pro->min_partner( '3.4.18' ) );
	check( 'an unlisted older version does not take the installed build\'s requirement', '2.4.0' !== $pro->min_partner( '3.4.18' ) );
	$facts = $pro->release_facts( '3.4.18' );
	check( 'security facts are not carried to an unlisted version', '' === $facts['security_fixed_in'] );
	check( 'PHP limits are not carried to an unlisted version', '' === $facts['php_max'] );
	check( 'a listed version keeps its own facts', '3.4.12' === $pro->release_facts( '3.4.11' )['security_fixed_in'] );
	check( 'the installed version still uses its own requirement', '2.4.0' === $pro->min_partner( '3.5.0' ) );
	check( 'a version older than every listed release has no known partner', '' === $pro->partner_of( '3.4.2' ) );

	echo $fail ? "\n$fail failed\n" : "\nall passed\n";
	exit( $fail ? 1 : 0 );
}
