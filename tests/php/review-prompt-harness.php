<?php
/**
 * Runs TTA_Review_Prompt::evaluate() / test_overrides() without WordPress, for
 * tests/review-prompt.test.mjs. Input: JSON on argv[1]; output: JSON.
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

$GLOBALS['options'] = array();
function add_action() {}
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default;
}

require __DIR__ . '/../../includes/TTA_Review_Prompt.php';

use TTA\TTA_Review_Prompt;

$input = json_decode( $argv[1], true );

if ( 'overrides' === $input['run'] ) {
	$GLOBALS['options']['tta_test_overrides'] = $input['stored'];
	if ( ! empty( $input['constant'] ) ) {
		define( 'ATLASVOICE_TEST_MODE', true );
	}
	echo json_encode( TTA_Review_Prompt::test_overrides( $input['group'] ) );
	exit;
}

$out = array();
foreach ( $input['cases'] as $name => $signals ) {
	$out[ $name ] = TTA_Review_Prompt::evaluate( $signals );
}
echo json_encode( $out );
