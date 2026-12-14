<?php
/**
 * Tests for the scripts player 3 loads (TTS-378 step 4).
 *
 * Player 3 makes audio through the JS core's audio part, which ships as its own
 * file (atlasvoice-sdk-audio.min.js) so TextToSpeech.min.js stays small on every
 * other player's page. The order must be: TextToSpeech, then the audio file,
 * then player 3. The handles player 3 already had stay as they were.
 *
 * @package TTA
 */

use TTA_Admin\TTA_Admin;

/**
 * @covers \TTA_Admin\TTA_Admin
 */
class Player3ScriptsTest extends WP_UnitTestCase {

	private const HANDLES = array( 'atlasvoice-mp3-player', 'atlasvoice-sdk-audio', 'text-to-audio-button' );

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

	public function test_player_3_loads_after_the_audio_file_and_the_text_to_speech_bundle() {
		$this->enqueue_player_3();

		$player = wp_scripts()->registered['atlasvoice-mp3-player'];
		$this->assertSame( array( 'TextToSpeech', 'atlasvoice-sdk-audio', 'wp-hooks', 'wp-i18n' ), $player->deps );
		$this->assertStringEndsWith( 'js/build/atlasvoice-mp3-player.min.js', $player->src, 'player 3 keeps its file name' );
		$this->assertTrue( wp_script_is( 'atlasvoice-mp3-player', 'enqueued' ) );
	}

	public function test_the_audio_file_loads_after_the_text_to_speech_bundle_in_the_footer() {
		$this->enqueue_player_3();

		$audio = wp_scripts()->registered['atlasvoice-sdk-audio'];
		$this->assertSame( array( 'TextToSpeech' ), $audio->deps );
		$this->assertStringEndsWith( 'js/build/atlasvoice-sdk-audio.min.js', $audio->src );
		$this->assertSame( 1, $audio->extra['group'] ?? 0, 'in the footer, like player 3' );
		$this->assertFileExists( dirname( __DIR__, 4 ) . '/admin/js/build/atlasvoice-sdk-audio.min.js', 'the built file ships' );
	}
}
