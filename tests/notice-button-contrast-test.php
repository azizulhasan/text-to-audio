<?php
/**
 * TTS-422: the main button of every notice type is readable (WCAG AA, at least 4.5:1).
 * Run: php tests/notice-button-contrast-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */
define( 'ABSPATH', __DIR__ );
function __( $s ) { return $s; }
function esc_html( $s ) { return $s; }
function esc_attr( $s ) { return $s; }
function esc_url( $s ) { return $s; }
function wp_parse_args( $a, $d ) { return array_merge( $d, $a ); }
require dirname( __DIR__ ) . '/includes/TTA_Notices.php';

/** Relative luminance of "#rrggbb" (WCAG 2.1). */
function luminance( $hex ) {
	$parts = array_map(
		function ( $pair ) {
			$c = hexdec( $pair ) / 255;
			return $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		},
		str_split( ltrim( $hex, '#' ), 2 )
	);
	return 0.2126 * $parts[0] + 0.7152 * $parts[1] + 0.0722 * $parts[2];
}

$failed  = 0;
$passed  = 0;
$source  = file_get_contents( dirname( __DIR__ ) . '/includes/TTA_Notices.php' );
preg_match( '/\$type_colors = array\((.*?)\);/s', $source, $list );
preg_match_all( "/'(\w+)'\s*=>\s*'(#[0-9A-Fa-f]{6})'/", $list[1], $types, PREG_SET_ORDER );
$class   = new ReflectionClass( '\TTA\TTA_Notices' );
$notices = $class->newInstanceWithoutConstructor();
$render  = $class->getMethod( 'render_button' );
$render->setAccessible( true );
foreach ( $types as list( , $type, $background ) ) {
	$html = $render->invoke( $notices, 'x', array( 'text' => 'Go', 'url' => 'https://site.test' ), $background );
	$text = preg_match( '/[" ;]color: (#[0-9a-f]{6});/', $html, $found ) ? $found[1] : '#ffffff'; // WordPress' own colour.
	$l    = array( luminance( $text ), luminance( $background ) );
	$ratio = ( max( $l ) + 0.05 ) / ( min( $l ) + 0.05 );
	if ( $ratio >= 4.5 ) {
		++$passed;
	} else {
		++$failed;
		printf( "FAIL: %s: %s on %s is only %.2f:1\n", $type, $text, $background, $ratio );
	}
}
if ( 4 !== count( $types ) ) {
	++$failed;
	echo "FAIL: four notice types expected\n";
}
echo "$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
