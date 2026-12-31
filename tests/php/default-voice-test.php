<?php
/**
 * TTS-430 regression test, run without WordPress:
 *   php tests/php/default-voice-test.php
 *
 * A new install must read in the site's own language, whatever the locale, and
 * a site that already has listening settings must keep them.
 */
define( 'ABSPATH', __DIR__ );
$GLOBALS['opts']   = array();
$GLOBALS['writes'] = array();
$GLOBALS['locale'] = 'en_US';

function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; $GLOBALS['writes'][] = $k; return true; }
function get_locale() { return $GLOBALS['locale']; }

$fail  = 0;
$count = 0;
function check( $label, $ok ) {
	global $fail, $count;
	$count++;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) { $fail++; }
}

// Run the real listening block of activate(), without the database parts around it.
$src = str_replace( "\r\n", "\n", file_get_contents( dirname( __DIR__, 2 ) . '/includes/TTA_Activator.php' ) );
if ( ! preg_match( '/\n\t\tif \( \$renew_all_settings \|\| ! get_option\( \'tta_listening_settings\' \) \) \{\n.*?\n\t\t\}\n/s', $src, $block ) ) {
	check( 'the listening block of activate() is found', false );
	exit( 1 );
}
$helper = preg_match( '/\tpublic static function get_default_voice\(.*?\n\t\}\n/s', $src, $found ) ? $found[0] : '';
eval( 'class Listening_Probe { public static function activate( $renew_all_settings = false ) {' . $block[0] . '} ' . $helper . '}' );

function fresh_install( $locale ) {
	$GLOBALS['opts']   = array();
	$GLOBALS['locale'] = $locale;
	Listening_Probe::activate();
	$saved = $GLOBALS['opts']['tta_listening_settings'];
	return array( $saved['tta__listening_voice'], $saved['tta__listening_lang'] );
}

$expected = array(
	// Locales the plugin knows a voice name for: unchanged.
	'en_US'          => array( 'Google US English', 'en-US' ),
	'en_GB'          => array( 'Google UK English Female', 'en-GB' ),
	'en_AU'          => array( 'Google UK English Female', 'en-GB' ),
	'de_DE'          => array( 'Google Deutsch', 'de-DE' ),
	'pt_BR'          => array( 'Google português do Brasil', 'pt-BR' ),
	'ja'             => array( 'Google 日本語', 'ja-JP' ),
	'vi'             => array( 'Google Tiếng Việt', 'vi-VN' ),
	// A variant of a known locale gets the same voice.
	'de_DE_formal'   => array( 'Google Deutsch', 'de-DE' ),
	'nl_NL_formal'   => array( 'Google Nederlands', 'nl-NL' ),
	// Every other locale: the site's own language, voice left to the device.
	'de_AT'          => array( '', 'de-AT' ),
	'de_CH_informal' => array( '', 'de-CH' ),
	'es_MX'          => array( '', 'es-MX' ),
	'fr_CA'          => array( '', 'fr-CA' ),
	'pt_PT'          => array( '', 'pt-PT' ),
	'pt_PT_ao90'     => array( '', 'pt-PT' ),
	'fa_IR'          => array( '', 'fa-IR' ),
	'ckb'            => array( '', 'ckb' ),
	'ar'             => array( '', 'ar' ),
	'ca_valencia'    => array( '', 'ca' ),
	'nb_NO'          => array( '', 'nb-NO' ),
	'nn_NO'          => array( '', 'nb-NO' ),
	'tl'             => array( '', 'fil-PH' ),
	'ary'            => array( '', 'ar-MA' ),
	'es-419'         => array( '', 'es-419' ),
	// Nothing usable: the old default.
	''               => array( 'Google UK English Female', 'en-GB' ),
);
foreach ( $expected as $locale => $want ) {
	$got = fresh_install( $locale );
	check( sprintf( 'new install, %s: "%s" / %s', '' === $locale ? '(no locale)' : $locale, $want[0], $want[1] ), $want === $got );
}

// An existing site, after an update and after being deactivated and activated again.
$saved = array(
	'tta__listening_voice'  => 'Google UK English Female',
	'tta__listening_pitch'  => 2,
	'tta__listening_rate'   => 1.3,
	'tta__listening_volume' => 0.8,
	'tta__listening_lang'   => 'en-GB',
);
foreach ( array( 'de_AT', 'fa_IR', 'fr_FR' ) as $locale ) {
	$GLOBALS['locale'] = $locale;
	$GLOBALS['opts']   = array( 'tta_listening_settings' => $saved );
	$GLOBALS['writes'] = array();
	Listening_Probe::activate();
	Listening_Probe::activate();
	check( "existing site, $locale: saved voice and language stay", $saved === get_option( 'tta_listening_settings' ) );
	check( "existing site, $locale: nothing is written", array() === $GLOBALS['writes'] );
}

// An update runs no activation: nothing else in the plugin may write the default voice.
$callers = array();
foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( dirname( __DIR__, 2 ) . '/includes', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
	if ( 'php' === $file->getExtension() && false !== strpos( file_get_contents( $file->getPathname() ), 'get_default_voice(' ) ) {
		$callers[] = $file->getFilename();
	}
}
check( 'the default voice is used by activation only', array( 'TTA_Activator.php' ) === $callers );

echo "\n" . ( $count - $fail ) . " passed, $fail failed\n";
exit( $fail ? 1 : 0 );
