<?php
/**
 * Who is told that visitors no longer create MP3 files. Run: php tests/audio-makers-notice-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */
define( 'ABSPATH', __DIR__ );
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
echo count( $cases ) - $failed . " passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
