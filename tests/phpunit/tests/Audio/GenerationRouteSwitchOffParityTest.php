<?php
/**
 * TTS-378 step 1: player 3's route with the pipeline switched off.
 *
 * The parent test runs every answer of tta/v1/gtts through the pipeline (the
 * switch is on by default). This one runs the same steps with
 * `atlasvoice_mp3_pipeline_enabled` returning false, so the old code
 * (TTA_GTTS_Generation::handle_legacy()) answers, and compares them with the
 * same golden file: both paths must give the step 0 recording.
 *
 * @package TTA
 */

require_once dirname( __DIR__ ) . '/Parity/GenerationRouteParityTest.php';

/**
 * @coversNothing
 */
class GenerationRouteSwitchOffParityTest extends GenerationRouteParityTest {

	/** @var int[] Player ids the switch was asked about. */
	private $asked = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'atlasvoice_mp3_pipeline_enabled', array( $this, 'switch_off' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( 'atlasvoice_mp3_pipeline_enabled', array( $this, 'switch_off' ), 10 );
		parent::tear_down();
	}

	public function switch_off( $enabled, $player_id ) {
		$this->asked[] = $player_id;

		return false;
	}

	public function test_every_answer_request_file_and_meta_equals_the_recording() {
		parent::test_every_answer_request_file_and_meta_equals_the_recording();

		$this->assertNotEmpty( $this->asked, 'the route asked the switch' );
		$this->assertSame( array( 3 ), array_values( array_unique( $this->asked ) ), 'the switch is asked for player 3 only' );
	}
}
