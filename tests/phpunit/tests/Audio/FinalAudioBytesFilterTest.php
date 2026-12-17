<?php
/**
 * TTS-378 step 1: `atlasvoice_final_audio_bytes`, the one place for the AI mark (TTS-401).
 *
 * Runs once per finished file of the MP3 pipeline, never on a part (the audio
 * jobs get it in TTS-401). With nothing hooked the bytes do not change (the
 * step 0 recordings, run without a filter, pin that end to end).
 *
 * @package TTA
 */

require_once __DIR__ . '/Mp3PipelineTest.php'; // Mp3_Pipeline_Test_Provider.

use AtlasVoice\Sdk\Speech_Result;
use TTA\Audio\AtlasVoice_Pipeline;
use TTA\Audio\Mp3_Pipeline;
use TTA\Audio\Part_Claim;
use TTA\TTA_AtlasVoice_Service as Service;
use TTA\TTA_Generation_Lock as Lock;

/**
 * @covers \TTA\Audio\Mp3_Pipeline::final_audio_bytes
 */
class FinalAudioBytesFilterTest extends WP_UnitTestCase {

	const DATE = '2001/03/05';

	public function tear_down() {
		remove_all_filters( Mp3_Pipeline::FINAL_BYTES_FILTER );
		remove_all_filters( 'tts_get_player_id' );
		foreach ( (array) glob( trailingslashit( Service::audio_dir() . self::DATE ) . '*' ) as $file ) {
			wp_delete_file( $file );
		}
		delete_option( Service::OPTION );
		parent::tear_down();
	}

	public function test_with_nothing_hooked_the_same_string_comes_back() {
		$bytes = "ID3\x03" . random_bytes( 64 );

		$this->assertSame( $bytes, Mp3_Pipeline::final_audio_bytes( $bytes, array( 'source' => 'pipeline' ) ) );
	}

	public function test_a_filter_that_returns_nothing_useful_is_ignored() {
		$bytes = "ID3\x03abc";
		foreach ( array( '', null, false, array( 'x' ), 42 ) as $bad ) {
			$filter = static function () use ( $bad ) {
				return $bad;
			};
			add_filter( Mp3_Pipeline::FINAL_BYTES_FILTER, $filter );
			$this->assertSame( $bytes, Mp3_Pipeline::final_audio_bytes( $bytes, array() ), 'ignored: ' . wp_json_encode( $bad ) );
			remove_filter( Mp3_Pipeline::FINAL_BYTES_FILTER, $filter );
		}
	}

	public function test_the_pipeline_filters_the_finished_file_once_and_never_a_part() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Marked post',
				'post_status' => 'publish',
				'post_date'   => '2001-03-05 10:00:00',
			)
		);
		$title   = Mp3PipelineTest::title_for( $post_id );
		add_filter(
			'tts_get_player_id',
			static function () {
				return Service::PLAYER_ID;
			},
			9999
		);
		update_option(
			Service::OPTION,
			array(
				'consent' => true,
				'api_key' => 'av_live_pipeline000000000000000000000000',
			),
			false
		);

		$calls = array();
		add_filter(
			Mp3_Pipeline::FINAL_BYTES_FILTER,
			static function ( $bytes, $context ) use ( &$calls ) {
				$calls[] = array( strlen( $bytes ), $context );

				return $bytes . 'MARK';
			},
			10,
			2
		);

		$provider = new Mp3_Pipeline_Test_Provider(
			static function ( $request ) {
				return Speech_Result::success( "ID3\x03" . str_repeat( 'p', 300 ), 'audio/mpeg', 1 );
			}
		);
		$dir      = trailingslashit( Service::audio_dir() . self::DATE );
		foreach ( array( 1, 2 ) as $n ) {
			$answer = ( new AtlasVoice_Pipeline( $provider ) )->run(
				array(
					'post_id'       => $post_id,
					'title'         => $title,
					'temp_title'    => $title . '-' . $n,
					'content'       => 'Part ' . $n . '.',
					'path'          => self::DATE,
					'is_last_batch' => 2 === $n,
					'user_id'       => 'v',
					'settings'      => array( 'language' => 'en' ),
				)
			);
			Part_Claim::release( $dir, $title . '-' . $n );
			if ( 1 === $n ) {
				$this->assertSame( array(), $calls, 'a part is never filtered' );
			}
		}
		Lock::release( $post_id );

		$this->assertSame( 'completed', $answer['data']['message'] );
		$this->assertCount( 1, $calls, 'one call for the finished file' );
		$this->assertSame(
			array(
				'post_id'   => $post_id,
				'language'  => 'en',
				'player_id' => 3,
				'source'    => 'pipeline',
			),
			$calls[0][1]
		);
		$this->assertStringEndsWith( 'MARK', (string) file_get_contents( $dir . $title . '.mp3' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
	}
}
