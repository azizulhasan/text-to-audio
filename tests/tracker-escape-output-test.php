<?php
/**
 * TTS-404: the bundled AtlasAiDev tracker library escapes everything it prints,
 * and the escaping changes nothing a site owner sees.
 *
 * 1. The promotion notice, its styles and script, and the plugin deactivation
 *    modal render byte for byte the same markup as before the fix (fixture in
 *    tests/fixtures/tts-404-tracker-markup.html; nonces, the admin's name and
 *    email and the site URL are replaced by placeholders before comparing).
 * 2. Hostile promotion data (it comes from a remote JSON file) comes out escaped.
 *
 * The library is loaded from THIS checkout under a test namespace, so it never
 * clashes with the copy the active plugin already loaded, and the real
 * WordPress escaping functions are used.
 *
 * Run from the WordPress root:
 *   WP_LOAD=/path/to/wp-load.php php path/to/tests/tracker-escape-output-test.php
 * Write a new fixture (only when the markup is meant to change):
 *   UPDATE_FIXTURE=1 WP_LOAD=... php path/to/tests/tracker-escape-output-test.php
 * Not shipped: gulpfile.js excludes tests/ from the ZIP.
 */

$_SERVER['HTTP_HOST']   = $_SERVER['HTTP_HOST'] ?? 'localhost';
$_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';
require getenv( 'WP_LOAD' ) ?: __DIR__ . '/../../../../wp-load.php';

$lib_dir = getenv( 'LIB_DIR' ) ?: __DIR__ . '/../libs/AtlasAiDev';
$fixture = __DIR__ . '/fixtures/tts-404-tracker-markup.html';

$passed = 0;
$failed = 0;

function tts404_check( $name, $ok, $detail = '' ) {
	global $passed, $failed;
	if ( $ok ) {
		$passed++;
		return;
	}
	$failed++;
	echo "FAIL: {$name}\n" . ( $detail ? "  {$detail}\n" : '' );
}

// Load Client, Insights and Promotions from this checkout under a namespace of their own.
foreach ( array( 'Client', 'Insights', 'Promotions' ) as $class ) {
	$code = file_get_contents( $lib_dir . '/' . $class . '.php' );
	$code = str_replace( 'AtlasAiDev\\AppService', 'TTS404Test', $code );
	$code = preg_replace( '/^<\?php/', '', $code, 1 );
	eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- test only, our own file.
}

$client = new TTS404Test\Client( 'test-hash', 'Text To Speech TTS Accessibility', WP_PLUGIN_DIR . '/text-to-audio/text-to-audio.php' );

/**
 * Render a callback and return what it printed.
 */
function tts404_render( $callback ) {
	ob_start();
	call_user_func( $callback );
	return ob_get_clean();
}

function tts404_set_private( $object, $property, $value ) {
	$ref = new ReflectionProperty( $object, $property );
	$ref->setAccessible( true );
	$ref->setValue( $object, $value );
}

// --- A normal promotion, as the remote JSON describes one. -------------------
$promo = json_decode(
	wp_json_encode(
		array(
			'hash'            => 'promo-2026-bf',
			'dismissible'     => 1,
			'color'           => '#ffffff',
			'backgroundColor' => '#1d2327',
			'logo'            => array( 'src' => 'https://atlasaidev.com/logo.png', 'alt' => 'AtlasVoice' ),
			'content'         => '<h3>Black Friday</h3><p>Save 40% on <strong>AtlasVoice Pro</strong>.</p>',
			'button'          => array( 'url' => 'https://atlasaidev.com/pricing/', 'label' => 'Get the deal', 'backgroundColor' => '#2271b1', 'color' => '#fff' ),
		)
	)
);

$promotions = new TTS404Test\Promotions( $client, 'https://atlasaidev.com/promotions.json' );
tts404_set_private( $promotions, 'promotions', array( $promo ) );

global $pagenow;
$pagenow = 'plugins.php';
$insights = new TTS404Test\Insights( $client );

$markup  = "<!-- promotion notice -->\n" . tts404_render( array( $promotions, '__show_promos' ) );
$markup .= "<!-- promotion styles -->\n" . tts404_render( array( $promotions, '__get_promo_styles' ) );
$markup .= "<!-- promotion script -->\n" . tts404_render( array( $promotions, '__get_promo_scripts' ) );
$markup .= "<!-- deactivation modal -->\n" . tts404_render( array( $insights, 'deactivate_scripts' ) );

// Values that differ between sites and runs become placeholders.
$admins = get_users( array( 'role' => 'administrator', 'orderby' => 'ID', 'order' => 'ASC', 'number' => 1 ) );
if ( $admins ) {
	$admin   = $admins[0];
	$names   = array_filter( array( trim( $admin->first_name . ' ' . $admin->last_name ), $admin->display_name ) );
	$markup  = str_replace( esc_attr( $admin->user_email ), '{ADMIN_EMAIL}', $markup );
	foreach ( $names as $name ) {
		$markup = str_replace( esc_attr( $name ), '{ADMIN_NAME}', $markup );
	}
}
$markup = str_replace( array( esc_attr( site_url() ), esc_attr( home_url() ) ), '{SITE_URL}', $markup );
$markup = preg_replace( '/(nonce["\']?\s*[:=]\s*["\'])[0-9a-f]{10}/i', '$1{NONCE}', $markup );

if ( getenv( 'UPDATE_FIXTURE' ) ) {
	wp_mkdir_p( dirname( $fixture ) );
	file_put_contents( $fixture, $markup ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- test only.
	echo "Fixture written: {$fixture}\n";
}

tts404_check( 'fixture exists', file_exists( $fixture ), $fixture );
if ( file_exists( $fixture ) ) {
	// Git may check the fixture out with CRLF line endings; compare the text, not the line endings.
	$expected = str_replace( "\r\n", "\n", file_get_contents( $fixture ) );
	$markup   = str_replace( "\r\n", "\n", $markup );
	$same     = ( $expected === $markup );
	$detail   = '';
	if ( ! $same ) {
		$a = explode( "\n", $expected );
		$b = explode( "\n", $markup );
		foreach ( $a as $i => $line ) {
			if ( ! isset( $b[ $i ] ) || $b[ $i ] !== $line ) {
				$detail = 'first difference at line ' . ( $i + 1 ) . ":\n  expected: " . trim( $line ) . "\n  actual:   " . trim( $b[ $i ] ?? '(missing)' );
				break;
			}
		}
	}
	tts404_check( 'notice, styles, script and modal markup are unchanged', $same, $detail );
}

// The markup really contains what a site owner sees.
tts404_check( 'promotion wrapper class', false !== strpos( $markup, 'class="atlasvoice-promo-wrap"' ) );
tts404_check( 'promotion dismiss button', false !== strpos( $markup, 'class="notice-dismiss"' ) );
tts404_check( 'dismiss handler bound to the promo', false !== strpos( $markup, "'.atlasvoice-promo .notice-dismiss'" ) );
tts404_check( 'dismiss ajax action', false !== strpos( $markup, "'atlasvoice_dismiss_promo'" ) );
tts404_check( 'deactivation modal', false !== strpos( $markup, 'id="atlasvoice-dr-modal"' ) );

// --- Hostile promotion data comes out escaped. -------------------------------
$hostile = json_decode(
	wp_json_encode(
		array(
			'hash'            => '"><script>alert(1)</script>',
			'dismissible'     => 1,
			'color'           => 'red;" onmouseover="alert(2)',
			'logo'            => array( 'src' => 'javascript:alert(3)', 'alt' => '"><img src=x onerror=alert(4)>' ),
			'content'         => '<p>Hi</p><script>alert(5)</script><img src=x onerror="alert(6)">',
			'button'          => array( 'url' => 'javascript:alert(7)', 'label' => '<b>Go</b><script>alert(8)</script>', 'after' => '<iframe src="https://evil.test"></iframe>' ),
		)
	)
);
tts404_set_private( $promotions, 'promotions', array( $hostile ) );
$out = tts404_render( array( $promotions, '__show_promos' ) );

tts404_check( 'no <script> from promotion data', false === stripos( $out, '<script' ), $out );
tts404_check( 'no event handler attribute from promotion data', ! preg_match( '/\son[a-z]+\s*=\s*["\']/i', $out ), $out );
tts404_check( 'no javascript: URL', false === stripos( $out, 'javascript:' ), $out );
tts404_check( 'no iframe from promotion data', false === stripos( $out, '<iframe' ), $out );
tts404_check( 'hash is attribute-escaped', false !== strpos( $out, 'id="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"' ), $out );
tts404_check( 'allowed markup is kept', false !== strpos( $out, '<p>Hi</p>' ) && false !== strpos( $out, '<b>Go</b>' ), $out );

echo "\n{$passed} passed, {$failed} failed\n";
exit( $failed ? 1 : 0 );
