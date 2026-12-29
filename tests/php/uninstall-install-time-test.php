<?php
/**
 * TTS-432 regression test, run without WordPress:
 *   php tests/php/uninstall-install-time-test.php
 *
 * The answer to the deactivation form carries the install time. Someone who
 * gives no reason sends exactly what they sent before.
 */
define( 'ABSPATH', __DIR__ );

$GLOBALS['opts']    = array();
$GLOBALS['filters'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function add_filter( $tag, $callback ) { $GLOBALS['filters'][ $tag ][] = $callback; }
function apply_filters( $tag, $value ) {
	foreach ( isset( $GLOBALS['filters'][ $tag ] ) ? $GLOBALS['filters'][ $tag ] : array() as $callback ) { $value = call_user_func( $callback, $value ); }
	return $value;
}
function check_ajax_referer() {}
function wp_get_current_user() { return (object) array( 'user_email' => 'a@example.com', 'display_name' => 'A', 'first_name' => 'A', 'last_name' => 'B' ); }
function sanitize_text_field( $v ) { return $v; }
function sanitize_textarea_field( $v ) { return $v; }
function wp_unslash( $v ) { return $v; }
function esc_url( $v ) { return $v; }
function esc_html__( $v ) { return $v; }
function home_url() { return 'https://example.com'; }
function get_bloginfo() { return '6.9'; }
function get_locale() { return 'en_US'; }
function is_multisite() { return false; }
function wp_send_json_success() {}
function wp_send_json_error() {}
function wp_die() {}
$GLOBALS['wpdb'] = new class { public function db_version() { return '8'; } };

$fail  = 0;
$count = 0;
function check( $label, $ok ) {
	global $fail, $count;
	$count++;
	echo ( $ok ? 'ok   ' : 'FAIL ' ) . $label . "\n";
	if ( ! $ok ) { $fail++; }
}

$root   = dirname( __DIR__, 2 );
$read   = function ( $file ) use ( $root ) { return str_replace( "\r\n", "\n", file_get_contents( $root . $file ) ); };
$insight = $read( '/libs/AtlasAiDev/Insights.php' );
$plugin  = $read( '/includes/TTA_Lib_AtlasAiDev.php' );

// The real submit handler, with a client that records the request.
if ( ! preg_match( '/\tpublic function uninstall_reason_submission\(\) \{.*?\n\t\}\n/s', $insight, $submit ) ) {
	check( 'uninstall_reason_submission() is found', false );
	exit( 1 );
}
class Recording_Client {
	public $sent = array();
	public function getSlug() { return 'text-to-audio'; }
	public function getHash() { return 'hash'; }
	public function getName() { return 'AtlasVoice'; }
	public function getProjectVersion() { return '2.4.6'; }
	public function send_request( $data, $route ) { $this->sent[] = array( $route, $data ); }
}
eval( 'class Form_Probe { public $client; public function __call( $n, $a ) { return array(); } ' . $submit[0] . '}' );

// The plugin's own part, hooked the way insightInit() hooks it.
$method = preg_match( '/    public function add_install_time\(.*?\n    \}\n/s', $plugin, $found ) ? $found[0] : '';
eval( 'class Plugin_Probe {' . $method . '}' );
if ( $method && preg_match( "/add_filter\( \\\$projectSlug \. '(_uninstall_reason_data)', array\( \\\$this, 'add_install_time' \)/", $plugin, $hook ) ) {
	add_filter( 'text-to-audio' . $hook[1], array( new Plugin_Probe(), 'add_install_time' ) );
}

function answer( $reason, $installed_at ) {
	$GLOBALS['opts'] = null === $installed_at ? array() : array( 'tta_activated_at' => $installed_at );
	$_POST           = array( 'reason_id' => $reason );
	$_REQUEST        = array( 'reason_id' => $reason, 'reason_info' => '' );
	$form            = new Form_Probe();
	$form->client    = new Recording_Client();
	$form->uninstall_reason_submission();
	return $form->client->sent;
}

$sent = answer( 'did-not-work-as-expected', 1766966400 );
check( 'one request, to the same address', 1 === count( $sent ) && 'tracker/reason' === $sent[0][0] );
check( 'an answer carries the install time', isset( $sent[0][1]['installed_at'] ) && 1766966400 === $sent[0][1]['installed_at'] );

$with = $sent[0][1];
unset( $with['installed_at'] );
$without = answer( 'did-not-work-as-expected', null );
check( 'nothing else in the answer changes', $with === $without[0][1] );
check( 'no install time known: no field, never a guess', ! array_key_exists( 'installed_at', $without[0][1] ) );

foreach ( array( 'no-comment' => '"I rather wouldn\'t say"', 'none' => 'no reason picked', '' => 'an empty reason' ) as $reason => $label ) {
	$sent = answer( $reason, 1766966400 );
	check( "$label: the install time is not sent", ! array_key_exists( 'installed_at', $sent[0][1] ) );
}

check( 'the weekly report does not carry it', false === strpos( preg_match( '/public function get_plugin_telemetry\(.*?\n    \}\n/s', $plugin, $weekly ) ? $weekly[0] : 'tta_activated_at', 'tta_activated_at' ) );
check( 'the readme says it is sent', 1 === preg_match( '/deactivation form sends .*install time/', $read( '/readme.txt' ) ) );
check( 'the privacy text says it is sent', 1 === preg_match( '/deactivated, the answer is sent .*time the plugin was installed/', $read( '/includes/TTA.php' ) ) );
check( 'the "what we collect" list says it is sent', 1 === preg_match( '/The time the plugin was installed/', $plugin ) );

echo "\n" . ( $count - $fail ) . " passed, $fail failed\n";
exit( $fail ? 1 : 0 );
