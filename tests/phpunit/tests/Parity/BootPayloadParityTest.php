<?php
/**
 * TTS-378 step 0: frozen key names and types of the admin app's boot payload.
 *
 * Every screen starts from TTA_Admin\Admin_App::boot_data(). A renamed,
 * removed or retyped key breaks a screen, so any change turns this red.
 * Recorded for the free plugin alone (Pro adds its keys through the filter
 * atlasvoice_admin_app_boot_data; Pro's own test pins those).
 *
 * Golden file: tests/fixtures/parity/free/boot-payload.json. After step 0
 * only the TTS-347 lead changes it (PARITY_UPDATE=1).
 *
 * @package TTA
 */

use TTA_Admin\Admin_App;

require_once dirname( __DIR__, 2 ) . '/includes/class-parity-golden.php';

/**
 * @coversNothing
 */
class BootPayloadParityTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		add_filter( 'pre_http_request', array( $this, 'block_http' ), 1 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'block_http' ), 1 );
		parent::tear_down();
	}

	public function block_http() {
		return new WP_Error( 'parity_offline', 'Network blocked in parity tests.' );
	}

	public function test_boot_payload_keys_and_types_equal_the_recording() {
		Parity_Golden::assert_matches( $this, 'boot-payload.json', Parity_Golden::shape( Admin_App::boot_data() ) );
	}

	public function test_boot_payload_holds_no_secret() {
		$json = wp_json_encode( Admin_App::boot_data() );
		foreach ( array( 'password', 'secret', 'api_key', 'apiKey', 'token' ) as $word ) {
			$this->assertStringNotContainsStringIgnoringCase( '"' . $word . '"', $json, $word );
		}
	}
}
