<?php
/**
 * TTS-378 step 1: the shared MP3 pipeline, beyond what the step 0 recording pins.
 *
 * @package TTA
 */

use AtlasVoice\Sdk\Contracts\Speech_Provider;
use AtlasVoice\Sdk\Provider_Capabilities;
use AtlasVoice\Sdk\Result;
use AtlasVoice\Sdk\Speech_Request;
use AtlasVoice\Sdk\Speech_Result;
use TTA\Audio\AtlasVoice_Pipeline;
use TTA\Audio\Mp3_Pipeline;
use TTA\Audio\Part_Claim;
use TTA\Audio\Service_Provider;
use TTA\TTA_AtlasVoice_Service as Service;
use TTA\TTA_Generation_Lock as Lock;

/**
 * A provider that answers from a script and remembers what it was asked.
 */
class Mp3_Pipeline_Test_Provider implements Speech_Provider {

	/** @var Speech_Request[] */
	public $asked = array();

	/** @var callable Returns a Speech_Result for a request. */
	public $answer;

	public function __construct( callable $answer ) {
		$this->answer = $answer;
	}

	public function id(): string {
		return 'test';
	}

	public function capabilities(): Provider_Capabilities {
		return new Provider_Capabilities( array( 'max_characters' => 5000 ) );
	}

	public function synthesize( Speech_Request $request ): Speech_Result {
		$this->asked[] = $request;

		return call_user_func( $this->answer, $request );
	}

	public function voices( ?string $language = null ): Result {
		return new Result( 200, array(), '', '', array(), '', '' );
	}

	public function check(): Result {
		return new Result( 200, array(), '', '', array(), '', '' );
	}
}

/**
 * @covers \TTA\Audio\Mp3_Pipeline
 * @covers \TTA\Audio\AtlasVoice_Pipeline
 * @covers \TTA\Audio\Service_Provider
 */
class Mp3PipelineTest extends WP_UnitTestCase {

	const DATE = '2001/03/04';

	/** @var int */
	private $post_id;

	/** @var string The post's file name, as the player sends it. */
	private $title;

	/**
	 * The file name the server gate expects for a post (Text_Gate::title_belongs_to_post()).
	 *
	 * @param int $post_id Post.
	 * @return string
	 */
	public static function title_for( $post_id ) {
		$post  = get_post( $post_id );
		$clean = tta_append_delimiter( tta_clean_content( $post->post_title ), \TTA\TTA_Speech::default_delimiter() );

		return (string) \TTA\TTA_Helper::tts_file_name( $clean, 'en', '', $post_id, $post );
	}

	public function set_up() {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->post_id = self::factory()->post->create(
			array(
				'post_title'  => 'Pipeline post',
				'post_status' => 'publish',
				'post_date'   => '2001-03-04 10:00:00',
			)
		);
		$this->title   = self::title_for( $this->post_id );
		add_filter( 'tts_get_player_id', array( $this, 'player_three' ), 9999 );
		update_option(
			Service::OPTION,
			array(
				'consent' => true,
				'api_key' => 'av_live_pipeline000000000000000000000000',
			),
			false
		);
	}

	public function tear_down() {
		remove_filter( 'tts_get_player_id', array( $this, 'player_three' ), 9999 );
		Lock::release( $this->post_id );
		foreach ( array( 1, 2 ) as $n ) {
			Part_Claim::release( $this->dir(), $this->title . '-' . $n );
		}
		foreach ( (array) glob( $this->dir() . '*' ) as $file ) {
			wp_delete_file( $file );
		}
		delete_option( Service::OPTION );
		parent::tear_down();
	}

	public function player_three() {
		return Service::PLAYER_ID;
	}

	private function dir() {
		return trailingslashit( Service::audio_dir() . self::DATE );
	}

	private function batch( $n, $last ) {
		return array(
			'post_id'       => $this->post_id,
			'title'         => $this->title,
			'temp_title'    => $this->title . '-' . $n,
			'content'       => 'Batch number ' . $n . '.',
			'path'          => self::DATE,
			'is_last_batch' => $last,
			'user_id'       => 'visitor-1',
			'total_chars'   => 1 === $n ? 40 : 0,
			'total_parts'   => 2,
			'settings'      => array( 'language' => 'en' ),
		);
	}

	private static function audio( $n ) {
		return Speech_Result::success( "ID3\x03pipe-{$n}" . str_repeat( (string) $n, 300 ), 'audio/mpeg', 10 );
	}

	public function test_the_switch_is_on_by_default_and_asks_per_player() {
		$asked = array();
		$spy   = static function ( $enabled, $player ) use ( &$asked ) {
			$asked[] = array( $enabled, $player );

			return $enabled;
		};
		add_filter( 'atlasvoice_mp3_pipeline_enabled', $spy, 10, 2 );
		$on = Mp3_Pipeline::enabled( 5 );
		remove_filter( 'atlasvoice_mp3_pipeline_enabled', $spy, 10 );

		$this->assertTrue( $on );
		$this->assertSame( array( array( true, 5 ) ), $asked );

		add_filter( 'atlasvoice_mp3_pipeline_enabled', '__return_false' );
		$this->assertFalse( Mp3_Pipeline::enabled( 5 ) );
		remove_filter( 'atlasvoice_mp3_pipeline_enabled', '__return_false' );
	}

	public function test_the_provider_gets_the_text_language_reference_and_size_of_the_batch() {
		$provider = new Mp3_Pipeline_Test_Provider( array( __CLASS__, 'audio_for' ) );
		$answer   = ( new AtlasVoice_Pipeline( $provider ) )->run( $this->batch( 1, false ) );

		$this->assertSame( 'batch_stored', $answer['data']['message'] );
		$this->assertCount( 1, $provider->asked );
		$request = $provider->asked[0];
		$this->assertSame( 'Batch number 1.', $request->text );
		$this->assertSame( 'en', $request->language );
		$this->assertSame( 'post-' . $this->post_id, $request->option( 'ref' ) );
		$this->assertSame( 40, $request->option( 'total_chars' ) );
	}

	public static function audio_for( Speech_Request $request ) {
		return self::audio( (int) substr( $request->text, -2, 1 ) );
	}

	public function test_a_failed_part_releases_the_run_lock_and_answers_the_providers_code() {
		$provider = new Mp3_Pipeline_Test_Provider(
			static function () {
				return Speech_Result::failure( 'quota_exceeded' );
			}
		);
		$answer   = ( new AtlasVoice_Pipeline( $provider ) )->run( $this->batch( 1, false ) );

		$this->assertFalse( $answer['status'] );
		$this->assertSame( 'quota_exceeded', $answer['data']['message'] );
		$this->assertFalse( Lock::is_held( $this->post_id ), 'the run lock is released' );
		$this->assertSame( array(), glob( $this->dir() . $this->title . '*' ), 'no part was written' );
	}

	public function test_a_provider_that_throws_is_a_failed_part_and_releases_the_run_lock() {
		$provider = new Mp3_Pipeline_Test_Provider(
			static function () {
				throw new \RuntimeException( 'D:/secret/path and key av_live_x' );
			}
		);
		$answer   = ( new AtlasVoice_Pipeline( $provider ) )->run( $this->batch( 1, false ) );

		$this->assertSame( 'provider_unavailable', $answer['data']['message'] );
		$this->assertStringNotContainsString( 'secret', wp_json_encode( $answer ) );
		$this->assertFalse( Lock::is_held( $this->post_id ) );
	}

	public function test_the_part_claim_is_kept_for_the_request_and_blocks_a_second_one() {
		$provider = new Mp3_Pipeline_Test_Provider( array( __CLASS__, 'audio_for' ) );
		( new AtlasVoice_Pipeline( $provider ) )->run( $this->batch( 1, false ) );

		// Same request still running (claims are freed at shutdown): a second
		// request for the same batch waits instead of paying again.
		wp_delete_file( $this->dir() . $this->title . '-1.mp3' );
		$second = ( new AtlasVoice_Pipeline( $provider ) )->run( $this->batch( 1, false ) );

		$this->assertSame( 'locked', $second['data']['message'] );
		$this->assertCount( 1, $provider->asked, 'the second request did not call the provider' );
	}

	public function test_two_batches_make_the_file_and_record_it() {
		$provider = new Mp3_Pipeline_Test_Provider( array( __CLASS__, 'audio_for' ) );
		( new AtlasVoice_Pipeline( $provider ) )->run( $this->batch( 1, false ) );
		Part_Claim::release( $this->dir(), $this->title . '-1' );
		$last = ( new AtlasVoice_Pipeline( $provider ) )->run( $this->batch( 2, true ) );

		$this->assertSame( 'completed', $last['data']['message'] );
		$this->assertFileExists( $this->dir() . $this->title . '.mp3' );
		$this->assertFileDoesNotExist( $this->dir() . $this->title . '-1.mp3', 'parts are removed' );
		$this->assertFalse( Lock::is_held( $this->post_id ) );
		// TTS-413: the address carries ?v=<file time>, so a remade file is a new address.
		$this->assertMatchesRegularExpression( '#/' . preg_quote( $this->title, '#' ) . '\.mp3\?v=\d+$#', $last['data']['url'] );
	}

	public function test_a_body_that_is_not_an_array_is_refused_before_anything_else() {
		$answer = ( new AtlasVoice_Pipeline( new Mp3_Pipeline_Test_Provider( array( __CLASS__, 'audio_for' ) ) ) )->run( 'text' );

		$this->assertSame(
			array(
				'status' => false,
				'data'   => array(
					'url'                 => '',
					'message'             => 'invalid_body',
					'file_already_exists' => false,
				),
			),
			$answer
		);
	}

	public function test_the_service_provider_keeps_the_services_own_codes() {
		delete_option( Service::OPTION );
		$result = ( new Service_Provider() )->synthesize( new Speech_Request( 'Hello.', 'en' ) );

		$this->assertFalse( $result->ok() );
		$this->assertSame( 'not_connected', $result->code() );
		$this->assertSame( 'atlasvoice', ( new Service_Provider() )->id() );
		$this->assertSame( Service::MAX_BATCH_CHARS, ( new Service_Provider() )->capabilities()->max_characters );
		$this->assertSame( 'not_connected', ( new Service_Provider() )->check()->error );
	}
}
