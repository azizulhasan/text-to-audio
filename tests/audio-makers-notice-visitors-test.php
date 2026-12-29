<?php
/**
 * TTS-423: "visitors no longer create MP3 files" is told only while it is true.
 * Run: php tests/audio-makers-notice-visitors-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */
namespace TTA {
	class TTA_Rollback {
		public static function version_history() {
			return array( 'current' => '2.4.7', 'previous' => '2.4.4' );
		}
	}
}

namespace {
define( 'ABSPATH', __DIR__ );
function __( $s ) { return $s; }
function esc_html( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function admin_url( $s ) { return $s; }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
function wp_json_encode( $s ) { return json_encode( $s ); }
function translate_user_role( $s ) { return $s; }
function get_player_id() { return $GLOBALS['player']; }
function is_atlasvoice_addon_functional() { return null !== $GLOBALS['pro']; }
function current_user_can( $what ) { return $GLOBALS['admin']; }
function get_option( $name ) { return 'tta_customize_settings' === $name ? $GLOBALS['saved'] : false; }
function apply_filters( $name, $value ) { return 'atlasvoice_visitor_start_players' === $name && $GLOBALS['pro'] ? $GLOBALS['pro'] : $value; }
function wp_roles() {
	return (object) array(
		'roles' => array(
			'administrator' => array( 'name' => 'Administrator', 'capabilities' => array( 'edit_posts' => true, 'publish_posts' => true ) ),
			'subscriber'    => array( 'name' => 'Subscriber', 'capabilities' => array() ),
		),
	);
}
require dirname( __DIR__ ) . '/includes/Audio/Audio_Makers.php';
require dirname( __DIR__ ) . '/includes/TTA_Notices.php';

$on    = array( 'administrator', 'atlasvoice_visitors' );
$cases = array(
	// Saved choice (null: never saved), Pro's players (null: no Pro), player, admin, shown.
	'never saved'                       => array( null, null, 3, true, true ),
	'visitors off'                      => array( array( 'administrator' ), null, 3, true, true ),
	'visitors on'                       => array( $on, null, 3, true, false ),
	'visitors on, saved as an object'   => array( (object) $on, null, 3, true, false ),
	'off, not an administrator'         => array( array( 'administrator' ), null, 3, false, false ),
	'Pro, visitors off'                 => array( array( 'administrator' ), array( 3, 4, 5, 6, 7 ), 4, true, true ),
	'Pro, visitors on'                  => array( $on, array( 3, 4, 5, 6, 7 ), 4, true, false ),
	'an older Pro: the choice does nothing' => array( $on, array(), 4, true, true ),
	'a player the choice does not reach'    => array( $on, array( 3 ), 4, true, true ),
);
$failed = 0;
foreach ( $cases as $name => $case ) {
	list( $choice, $pro, $player, $admin, $shown ) = $case;
	$saved   = array( 'buttonSettings' => null === $choice ? array() : array( 'who_can_generate_mp3_file' => $choice ) );
	$class   = new ReflectionClass( '\TTA\TTA_Notices' );
	$notices = $class->newInstanceWithoutConstructor();
	$add     = $class->getMethod( 'register_audio_makers_notice' );
	$list    = $class->getProperty( 'notices' );
	$add->setAccessible( true );
	$list->setAccessible( true );
	$add->invoke( $notices );
	$notice = $list->getValue( $notices )['atlasvoice_audio_makers'];
	if ( $shown !== (bool) call_user_func( $notice['condition'] ) ) {
		$failed++;
		echo "FAIL: {$name}\n";
	}
}
echo count( $cases ) - $failed . " passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
}
