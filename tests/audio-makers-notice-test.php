<?php
/**
 * Who is told that visitors no longer create MP3 files. Run: php tests/audio-makers-notice-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */
namespace TTA {
	class TTA_Rollback {
		public static function version_history() {
			return array( 'current' => '2.4.5', 'previous' => '2.4.4' );
		}
	}
}

namespace {
define( 'ABSPATH', __DIR__ );
function __( $s ) { return $s; }
function esc_html( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function get_player_id() { return 3; }
function admin_url( $s ) { return 'https://site.test/wp-admin/' . $s; }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
function is_atlasvoice_addon_functional() { return $GLOBALS['pro']; }
require dirname( __DIR__ ) . '/includes/TTA_Notices.php';

$failed = 0;
$cases  = array(
	// Previous version, player, told.
	'updated from 2.4.4, AtlasVoice TTS' => array( '2.4.4', 3, true ),
	'updated from 2.3.9, Google Cloud'   => array( '2.3.9', 4, true ),
	'updated from 2.4.4, browser voice'  => array( '2.4.4', 1, false ),
	'updated from 2.4.4, browser Pro'    => array( '2.4.4', 2, false ),
	'new site'                           => array( '', 3, false ),
	'updated from a version with the rule' => array( '2.4.5', 3, false ),
	'updated from a later one'           => array( '2.10.0', 7, false ),
);
foreach ( $cases as $name => $case ) {
	$told = \TTA\TTA_Notices::visitors_made_audio_before( array( 'current' => 'x', 'previous' => $case[0] ), $case[1] );
	if ( $case[2] !== $told ) {
		$failed++;
		echo "FAIL: {$name}\n";
	}
}

// The wording the owner approved, word for word.
$why   = 'For security, only people who can publish posts on your site can now create MP3 files, so strangers cannot use your site to make audio or use up your voice allowance.';
$saved = "Saved MP3s still play, and other posts use the visitor's browser voice. To create an MP3, log in and play the post once";
foreach ( array( 'Free' => '.', 'Pro' => ', or use Bulk MP3.' ) as $plugin => $end ) {
	$pro     = 'Pro' === $plugin;
	$class   = new ReflectionClass( '\TTA\TTA_Notices' );
	$notices = $class->newInstanceWithoutConstructor();
	$add     = $class->getMethod( 'register_audio_makers_notice' );
	$list    = $class->getProperty( 'notices' );
	$add->setAccessible( true );
	$list->setAccessible( true );
	$add->invoke( $notices );
	$notice = $list->getValue( $notices )['atlasvoice_audio_makers'];
	$checks = array(
		'title'    => array( '<h3>AtlasVoice security update: visitors no longer create MP3 files</h3>', $notice['title'] ),
		'message'  => array( "<p>{$why}</p><p>{$saved}{$end}</p>", $notice['message'] ),
		'button'   => array( 'Choose who can create MP3 files', $notice['buttons'][0]['text'] ),
		'link'     => array( \TTA\TTA_Notices::audio_makers_url(), $notice['buttons'][0]['url'] ),
		'priority' => array( 'update', $notice['priority'] ),
	);
	foreach ( $checks as $name => $check ) {
		$cases[ "{$plugin}: {$name}" ] = $check;
		if ( $check[0] !== $check[1] ) {
			$failed++;
			echo "FAIL: {$plugin}: {$name}: {$check[1]}\n";
		}
	}
}
echo count( $cases ) - $failed . " passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
}
