<?php
/**
 * TTS-431 regression test, run without WordPress:
 *   php tests/php/wizard-newest-post-test.php
 *
 * The wizard page must carry the newest published address of every post type,
 * because the type is picked in step 1, after the page is built.
 */
define( 'ABSPATH', __DIR__ );

$GLOBALS['opts']  = array();
$GLOBALS['posts'] = array();
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts'] ) ? $GLOBALS['opts'][ $k ] : $d; }
function home_url() { return 'https://example.com'; }
function get_permalink( $id ) { return "https://example.com/?p=$id"; }
function get_posts( $args ) { return isset( $GLOBALS['posts'][ $args['post_type'] ] ) ? $GLOBALS['posts'][ $args['post_type'] ] : array(); }
function item( $id ) { return (object) array( 'ID' => $id, 'post_title' => "Item $id" ); }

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
$method = preg_match( '/    public static function get_newest_post_url\(.*?\n    \}\n/s', $read( '/includes/TTA_Helper.php' ), $m ) ? $m[0] : '';
eval( 'class TTA_Helper {' . $method . '}' );

// The real lines of TTA_Admin that build the addresses for the wizard page.
$admin = $read( '/admin/TTA_Admin.php' );
$start = strpos( $admin, '$recent_posts_by_type = array();' );
$end   = strpos( $admin, "wp_register_script(\n                'tts-welcome-wizard'" );
if ( false === $start || false === $end ) {
	check( 'the wizard data lines are found in TTA_Admin', false );
	exit( 1 );
}
eval( 'function wizard_data( $post_types_data, $current_settings ) {' . substr( $admin, $start, $end - $start )
	. 'return array( "old" => $latest_post_url, "urls" => isset( $latest_post_urls ) ? $latest_post_urls : array(), "recent" => $recent_posts_by_type ); }' );

$types = array( array( 'slug' => 'post' ), array( 'slug' => 'page' ), array( 'slug' => 'product' ) );
$GLOBALS['posts'] = array( 'post' => array( item( 30 ), item( 10 ) ), 'page' => array( item( 25 ), item( 5 ) ) );

$data = wizard_data( $types, array() );
check( 'Pages has its own newest address', isset( $data['urls']['page'] ) && 'https://example.com/?p=25' === $data['urls']['page'] );
check( 'Posts has its own newest address', isset( $data['urls']['post'] ) && 'https://example.com/?p=30' === $data['urls']['post'] );
check( 'a type with nothing published has no address, not the home page', isset( $data['urls']['product'] ) && '' === $data['urls']['product'] );
check( 'the list for the analytics step is unchanged', array( 'id' => 25, 'title' => 'Item 25' ) === $data['recent']['page'][0] );
check( 'the older single address still works', 'https://example.com/?p=30' === $data['old'] );

$data = wizard_data( $types, array( 'tta__settings_allow_listening_for_post_types' => array( 'product' ) ) );
check( 'the older single address still falls back to the home page', 'https://example.com' === $data['old'] );

$GLOBALS['opts'] = array( 'show_on_front' => 'page', 'page_for_posts' => 25 );
$data = wizard_data( $types, array() );
check( 'the "Posts page" is skipped: it has no player', isset( $data['urls']['page'] ) && 'https://example.com/?p=5' === $data['urls']['page'] );

$GLOBALS['opts'] = array( 'show_on_front' => 'posts', 'page_for_posts' => 25 );
$data = wizard_data( $types, array() );
check( 'an old "Posts page" value is ignored when the front page lists posts', isset( $data['urls']['page'] ) && 'https://example.com/?p=25' === $data['urls']['page'] );

echo "\n" . ( $count - $fail ) . " passed, $fail failed\n";
exit( $fail ? 1 : 0 );
