<?php
/**
 * TTS-378 step 0: what player 3's route tta/v1/gtts answers, sends and saves.
 *
 * One scripted run through TTA\TTA_GTTS_Generation::handle() (the code behind
 * the route) records, step by step: the answer, every request to the
 * AtlasVoice service (address, method, timeout, headers with the key replaced
 * by a marker, body), the audio files in the post's folder, and the post meta.
 * Each named answer of the route is reached once. The recording is the golden
 * file tests/fixtures/parity/free/generation-route.json; steps 1 and 2 of the
 * SDK plan must leave it identical.
 *
 * No request leaves the machine (pre_http_request answers everything) and the
 * audio is fixed stub bytes, so file names and contents are the same on every
 * run. Files are written under a date folder no real post uses (2001/02/03)
 * and removed afterwards.
 *
 * @package TTA
 */

use TTA\TTA_AtlasVoice_Service as Service;
use TTA\TTA_GTTS_Generation as Generation;
use TTA\TTA_Generation_Lock as Lock;

require_once dirname( __DIR__, 2 ) . '/includes/class-parity-golden.php';

/**
 * @coversNothing
 */
class GenerationRouteParityTest extends WP_UnitTestCase {

	const KEY      = 'av_live_parity0000000000000000000000000';
	const DATE     = '2001/02/03';
	const KEY_MARK = '<KEY>';

	/** @var int */
	private $post_id;

	/** @var string Final file name the player sends (from the page data). */
	private $title;

	/** @var array[] Requests sent during the current step. */
	private $sent = array();

	/** @var array Answers to give, in order: [status, body string, content type]. */
	private $answers = array();

	public function set_up() {
		parent::set_up();
		\TTA\TTA_Cache::flush();
		update_option( 'tta_listening_settings', array( 'tta__listening_lang' => 'en' ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->post_id = self::factory()->post->create(
			array(
				'post_title'   => 'Parity mill',
				'post_content' => '<p>The mill stands by the river.</p>',
				'post_status'  => 'publish',
				'post_date'    => '2001-02-03 10:00:00',
				// A fixed id: it is part of the file name, the ref and the meta.
				'import_id'    => 900378,
			)
		);
		$post          = get_post( $this->post_id );
		$clean         = tta_append_delimiter( tta_clean_content( $post->post_title ), \TTA\TTA_Speech::default_delimiter() );
		$this->title   = (string) \TTA\TTA_Helper::tts_file_name( $clean, 'en', '', $this->post_id, $post );
		$this->assertSame( 900378, $this->post_id, 'the fixed post id is taken in the test database' );
		add_filter( 'pre_http_request', array( $this, 'intercept' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'intercept' ), 10 );
		remove_all_filters( 'tts_get_player_id' );
		Lock::release( $this->post_id );
		delete_option( Service::OPTION );
		foreach ( (array) glob( $this->dir() . '*' ) as $file ) {
			wp_delete_file( $file );
		}
		// The date folders were made by this test; remove them when empty.
		foreach ( array( self::DATE, '2001/02', '2001' ) as $folder ) {
			$path = Service::audio_dir() . $folder;
			if ( is_dir( $path ) && ! glob( $path . '/*' ) ) {
				rmdir( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
			}
		}
		\TTA\TTA_Cache::flush();
		parent::tear_down();
	}

	public function intercept( $pre, $args, $url ) {
		$headers = array();
		foreach ( (array) $args['headers'] as $name => $value ) {
			$value = str_replace( self::KEY, self::KEY_MARK, (string) $value );
			// The versions change with every release; the form of the header is what is pinned.
			if ( 0 === strcasecmp( $name, 'X-AtlasVoice-Client' ) ) {
				$value = preg_replace( '/\d+\.\d+\.\d+(?:[-.][A-Za-z0-9.]+)?/', '<version>', $value );
			}
			if ( 0 === strcasecmp( $name, 'X-Request-Id' ) ) {
				$value = preg_match( '/^[A-Za-z0-9-]{8,64}$/', $value ) ? '<request id>' : 'UNEXPECTED: ' . $value;
			}
			$headers[ $name ] = $value;
		}
		ksort( $headers );
		$body         = isset( $args['body'] ) ? $args['body'] : null;
		$decoded      = is_string( $body ) ? json_decode( $body, true ) : null;
		$this->sent[] = array(
			'url'     => str_replace( Service::base_url(), '<service>', $url ),
			'method'  => $args['method'],
			'timeout' => isset( $args['timeout'] ) ? $args['timeout'] : null,
			'headers' => $headers,
			'body'    => null === $decoded ? $body : $decoded,
		);

		if ( ! $this->answers ) {
			return new WP_Error( 'http_request_failed', 'No answer queued.' );
		}
		list( $status, $answer, $type ) = array_shift( $this->answers );

		return array(
			'response' => array(
				'code'    => $status,
				'message' => '',
			),
			'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( array( 'content-type' => $type ) ),
			'body'     => $answer,
			'cookies'  => array(),
		);
	}

	private function dir() {
		return trailingslashit( Service::audio_dir() . self::DATE );
	}

	private function connect() {
		update_option(
			Service::OPTION,
			array(
				'consent' => true,
				'api_key' => self::KEY,
			),
			false
		);
	}

	private function player_three() {
		add_filter(
			'tts_get_player_id',
			static function () {
				return Service::PLAYER_ID;
			},
			9999
		);
	}

	/** A body as player 3 sends it for batch $n. */
	private function batch( $n, $content, $last, array $more = array() ) {
		return array_merge(
			array(
				'post_id'       => $this->post_id,
				'title'         => $this->title,
				'temp_title'    => $this->title . '-' . $n,
				'content'       => $content,
				'path'          => self::DATE,
				'is_last_batch' => $last,
				'user_id'       => 'visitor-1',
				'total_chars'   => 1 === $n ? 120 : 0,
				'total_parts'   => 2,
				'settings'      => array( 'language' => 'en' ),
			),
			$more
		);
	}

	/** What one step changed: answer, requests, files, meta. */
	private function step( $body ) {
		$this->sent = array();
		$answer     = Generation::handle( $body );
		// A part claim is released when the request ends (shutdown); each step
		// is one request, so release it here as the end of that request would.
		foreach ( array( 1, 2 ) as $n ) {
			\TTA\Audio\Part_Claim::release( $this->dir(), $this->title . '-' . $n );
		}
		$files = array();
		foreach ( (array) glob( $this->dir() . '*' ) as $file ) {
			$name           = str_replace( $this->title, '<title>', basename( $file ) );
			$files[ $name ] = md5( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		ksort( $files );
		$meta = array();
		foreach ( get_post_meta( $this->post_id ) as $key => $values ) {
			// WordPress's own bookkeeping, not the plugin's.
			if ( in_array( $key, array( '_edit_lock', '_edit_last', '_encloseme', '_pingme' ), true ) ) {
				continue;
			}
			$meta[ $key ] = maybe_unserialize( $values[0] );
		}
		// When a file was made changes on every run: keep only that it is a number.
		array_walk_recursive(
			$meta,
			static function ( &$value, $key ) {
				if ( 'time' === $key ) {
					$value = is_int( $value ) ? '<unix time>' : 'NOT A NUMBER';
				}
			}
		);
		ksort( $meta );
		$base = trailingslashit( Service::audio_dir_url() );

		// TTS-413: answer addresses carry ?v=<file time>; keep only that it is there.
		$json = str_replace(
			array( $base, $this->title ),
			array( '<audio url>/', '<title>' ),
			wp_json_encode(
				array(
					'answer'   => $answer,
					'requests' => $this->sent,
					'files'    => $files,
					'meta'     => $meta,
				),
				JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
			)
		);

		return json_decode( preg_replace( '/\?v=\d+/', '?v=<file time>', $json ), true );
	}

	public function test_every_answer_request_file_and_meta_equals_the_recording() {
		$text  = 'The mill stands by the river.';
		$audio = static function ( $n ) {
			// Fixed bytes, over Batch_Merger::MIN_PART_BYTES, so a part counts as made.
			return array( 200, "ID3\x03parity-part-{$n}" . str_repeat( (string) $n, 256 ), 'audio/mpeg' );
		};
		$run   = array();

		$run['player_not_active'] = $this->step( $this->batch( 1, $text, false ) );

		$this->player_three();
		$run['missing_post (admin preview without a post)'] = $this->step( array_merge( $this->batch( 1, $text, false ), array( 'post_id' => 0 ) ) );
		$run['invalid_title']                               = $this->step( $this->batch( 1, $text, false, array( 'temp_title' => 'other-1' ) ) );
		$run['missing_parameters (empty text)']             = $this->step( $this->batch( 1, '', false ) );
		$run['batch_too_long']                              = $this->step( $this->batch( 1, str_repeat( 'a ', 2600 ), false ) );

		update_post_meta( $this->post_id, \TTA\Cloud\Jobs::OFF_META, '1' );
		$run['audio_off_for_post'] = $this->step( $this->batch( 1, $text, false ) );
		delete_post_meta( $this->post_id, \TTA\Cloud\Jobs::OFF_META );

		$run['not_connected'] = $this->step( $this->batch( 1, $text, false ) );

		$this->connect();
		Lock::acquire( $this->post_id, 'someone-else', 1, 2 );
		$run['locked (another visitor)'] = $this->step( $this->batch( 1, $text, false ) );
		Lock::release( $this->post_id );

		$this->answers[]      = array(
			402,
			wp_json_encode(
				array(
					'error' => array(
						'code'    => 'quota_exceeded',
						'message' => 'Allowance used.',
					),
				)
			),
			'application/json',
		);
		$run['service error'] = $this->step( $this->batch( 1, $text, false ) );

		$this->answers[]      = array(
			422,
			wp_json_encode(
				array(
					'error' => array(
						'code'    => 'nothing_to_speak',
						'message' => 'Nothing to speak.',
					),
				)
			),
			'application/json',
		);
		$run['batch_skipped'] = $this->step( $this->batch( 1, '{}', false ) );
		// A new run starts clean: the skipped run's marker and lock are gone.
		foreach ( (array) glob( $this->dir() . '*' ) as $file ) {
			wp_delete_file( $file );
		}
		Lock::release( $this->post_id );

		$this->answers[]     = $audio( 1 );
		$run['batch_stored'] = $this->step( $this->batch( 1, $text, false ) );
		$this->answers[]     = $audio( 2 );
		$run['completed']    = $this->step( $this->batch( 2, 'It turns all day.', true ) );
		$run['already made'] = $this->step( $this->batch( 1, $text, false ) );

		Parity_Golden::assert_matches( $this, 'generation-route.json', $run );
	}
}
