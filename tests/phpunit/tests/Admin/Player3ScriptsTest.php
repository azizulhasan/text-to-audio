<?php
/**
 * Tests for the scripts player 3 loads (TTS-378 step 4).
 *
 * Player 3 makes audio through the JS core's audio part, which ships inside its
 * own bundle (atlasvoice-mp3-player.min.js). No new script handle is added, so
 * existing sites' caching and optimisation plugins (delay-JS, combine lists,
 * dependency order) see exactly the scripts they saw before.
 *
 * @package TTA
 */

use TTA_Admin\TTA_Admin;

/**
 * @covers \TTA_Admin\TTA_Admin
 */
class Player3ScriptsTest extends WP_UnitTestCase {

	private const HANDLES = array( 'atlasvoice-mp3-player', 'text-to-audio-button' );

	public function tear_down() {
		foreach ( self::HANDLES as $handle ) {
			wp_dequeue_script( $handle );
			wp_deregister_script( $handle );
		}
		wp_dequeue_style( 'atlasvoice-plyr' );
		wp_dequeue_style( 'text-to-audio-button' );
		parent::tear_down();
	}

	/** Run the private enqueue_mp3_player() as the page does for player 3. */
	private function enqueue_player_3() {
		$method = new ReflectionMethod( TTA_Admin::class, 'enqueue_mp3_player' );
		$method->setAccessible( true );
		$method->invoke( new TTA_Admin( 'text-to-audio', '1' ) );
	}

	public function test_player_3_keeps_its_handle_file_and_dependencies() {
		$this->enqueue_player_3();

		$player = wp_scripts()->registered['atlasvoice-mp3-player'];
		$this->assertSame( array( 'TextToSpeech', 'wp-hooks', 'wp-i18n' ), $player->deps );
		$this->assertStringEndsWith( 'js/build/atlasvoice-mp3-player.min.js', $player->src );
		$this->assertTrue( wp_script_is( 'atlasvoice-mp3-player', 'enqueued' ) );
	}

	public function test_no_separate_audio_script_is_added() {
		$this->enqueue_player_3();

		$this->assertFalse( wp_script_is( 'atlasvoice-sdk-audio', 'registered' ) );
		$ours = array_filter(
			array_keys( wp_scripts()->registered ),
			static function ( $handle ) {
				return 0 === strpos( $handle, 'atlasvoice-' );
			}
		);
		$this->assertSame( array( 'atlasvoice-mp3-player' ), array_values( $ours ), 'the only atlasvoice-* script on a player 3 page' );
	}
}
