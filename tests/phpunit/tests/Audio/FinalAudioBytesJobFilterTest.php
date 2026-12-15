<?php
/**
 * TTS-378 step 1: `atlasvoice_final_audio_bytes` in the audio-job runner (TTA\Cloud\Jobs::finish()).
 *
 * @package TTA
 */

require_once dirname( __DIR__ ) . '/Parity/CloudRequestParityTest.php';

use TTA\Audio\Mp3_Pipeline;

/**
 * The audio job's runner calls the filter once, on the downloaded file,
 * with source "job". The parent records the whole job (the golden file); a
 * filter that keeps the bytes leaves that recording identical.
 *
 * @coversNothing
 */
class FinalAudioBytesJobFilterTest extends CloudRequestParityTest {

	/** @var array[] */
	private $calls = array();

	public function set_up() {
		parent::set_up();
		add_filter( Mp3_Pipeline::FINAL_BYTES_FILTER, array( $this, 'record_call' ), 10, 2 );
	}

	public function tear_down() {
		remove_filter( Mp3_Pipeline::FINAL_BYTES_FILTER, array( $this, 'record_call' ), 10 );
		parent::tear_down();
	}

	public function record_call( $bytes, $context ) {
		$this->calls[] = $context;

		return $bytes;
	}

	public function test_a_whole_job_sends_and_saves_what_the_recording_says() {
		parent::test_a_whole_job_sends_and_saves_what_the_recording_says();

		$this->assertCount( 1, $this->calls, 'one call for the finished file of the job' );
		$this->assertSame( 'job', $this->calls[0]['source'] );
		$this->assertSame( 'en', $this->calls[0]['language'] );
		$this->assertSame( 3, $this->calls[0]['player_id'] );
	}
}
