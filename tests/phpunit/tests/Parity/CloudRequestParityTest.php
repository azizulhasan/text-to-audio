<?php
/**
 * TTS-378 step 0: what a cloud audio job sends to the AtlasVoice service and saves.
 *
 * One job from start to file (TTA\Cloud\Jobs::start, then ::poll) records
 * every request (address, method, headers with the key replaced by a marker,
 * the Idempotency-Key, X-AtlasVoice-Client, the shape of X-Request-Id, body),
 * the file it saves under uploads/TTA/gtts/jobs/ and the post meta. The
 * synthesize request of player 3 is recorded by GenerationRouteParityTest.
 *
 * Golden file: tests/fixtures/parity/free/cloud-requests.json.
 * Nothing leaves the machine; the audio is fixed bytes, so the file name
 * (which ends with a hash of the bytes) is the same on every run.
 *
 * @package TTA
 */

use TTA\Cloud\Cloud;
use TTA\Cloud\Jobs;
use TTA\TTA_AtlasVoice_Service as Service;

require_once dirname( __DIR__, 2 ) . '/includes/class-parity-golden.php';

/**
 * @coversNothing
 */
class CloudRequestParityTest extends WP_UnitTestCase {

	const KEY  = 'av_live_parity1111111111111111111111111';
	const JOB  = '0b9d3c1e-7a52-4f0c-9d1e-2f6a8b7c5d41';
	const FILE = 'https://api.atlasvoice.cloud/files/avj-0123456789abcdef0123456789abcdef.mp3';
	const MP3  = "ID3\x03\x00\x00\x00\x00\x00\x00parity-job-bytes";

	/** @var int */
	private $post;

	/** @var array[] */
	private $sent = array();

	/** @var array<string, array[]> Answers by "METHOD fragment". */
	private $answers = array();

	/** @var string[] Job files that were there before: not ours to delete. */
	private $files_before = array();

	public function set_up() {
		parent::set_up();
		$this->files_before = (array) glob( Service::audio_dir() . 'jobs/post-*.mp3' );
		Cloud::reset();
		delete_transient( Jobs::HOSTS_CACHE );
		foreach ( array( 'tta_settings_data', 'tta_listening_settings' ) as $option ) {
			delete_option( $option );
		}
		\TTA\TTA_Cache::flush();
		update_option(
			Service::OPTION,
			array(
				'consent' => true,
				'api_key' => self::KEY,
			),
			false
		);
		update_option( 'tta_listening_settings', array( 'tta__listening_lang' => 'en' ) );
		$this->post = self::factory()->post->create(
			array(
				'post_title'   => 'The old mill',
				'post_content' => '<p>The mill stands by the <b>river</b>.</p>',
				'import_id'    => 900379,
			)
		);
		add_filter( 'pre_http_request', array( $this, 'intercept' ), 10, 3 );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'intercept' ), 10 );
		foreach ( array_diff( (array) glob( Service::audio_dir() . 'jobs/post-*.mp3' ), $this->files_before ) as $file ) {
			wp_delete_file( $file );
		}
		wp_clear_scheduled_hook( Jobs::HOOK, array( $this->post, 'en' ) );
		parent::tear_down();
	}

	public function intercept( $pre, $args, $url ) {
		$headers = array();
		foreach ( (array) $args['headers'] as $name => $value ) {
			$value = str_replace( self::KEY, '<KEY>', (string) $value );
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
		$this->sent[] = array(
			'url'     => str_replace( Service::base_url(), '<service>', $url ),
			'method'  => $args['method'],
			'headers' => $headers,
			'body'    => isset( $args['body'] ) ? json_decode( (string) $args['body'], true ) : null,
		);

		foreach ( $this->answers as $route => $list ) {
			list( $method, $fragment ) = explode( ' ', $route, 2 );
			if ( $method === $args['method'] && false !== strpos( $url, $fragment ) && $list ) {
				$answer = array_shift( $this->answers[ $route ] );

				return array(
					'response' => array(
						'code'    => $answer[0],
						'message' => '',
					),
					'headers'  => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary(
						array( 'Content-Type' => is_string( $answer[1] ) ? 'audio/mpeg' : 'application/json' )
					),
					'body'     => is_string( $answer[1] ) ? $answer[1] : wp_json_encode( $answer[1] ),
					'cookies'  => array(),
				);
			}
		}

		return new WP_Error( 'http_request_failed', 'Could not resolve host.' );
	}

	private function job( $status, array $more = array() ) {
		return array_merge(
			array(
				'id'           => self::JOB,
				'status'       => $status,
				'parts_total'  => 1,
				'parts_done'   => 'done' === $status ? 1 : 0,
				'chars'        => 44,
				'billed_chars' => 'done' === $status ? 44 : 0,
				'error'        => null,
				'file'         => null,
				'file_expired' => false,
			),
			$more
		);
	}

	public function test_a_whole_job_sends_and_saves_what_the_recording_says() {
		$this->assertSame( 900379, $this->post, 'the fixed post id is taken in the test database' );

		$this->answers['POST /v1/jobs'][]               = array(
			202,
			array(
				'job'           => $this->job( 'queued' ),
				'poll_after_ms' => 3200,
			),
		);
		$this->answers[ 'GET /v1/jobs/' . self::JOB ][] = array(
			200,
			array(
				'job'           => $this->job(
					'done',
					array(
						'file' => array(
							'url'    => self::FILE,
							'bytes'  => strlen( self::MP3 ),
							'sha256' => hash( 'sha256', self::MP3 ),
						),
					)
				),
				'poll_after_ms' => null,
			),
		);
		$this->answers['GET /v1/health'][]              = array( 200, array( 'file_hosts' => array( 'api.atlasvoice.cloud' ) ) );
		$this->answers['GET /files/'][]                 = array( 200, self::MP3 );

		Jobs::start( $this->post );
		Jobs::poll( $this->post, 'en' );

		$files = array();
		foreach ( array_diff( (array) glob( Service::audio_dir() . 'jobs/post-*.mp3' ), $this->files_before ) as $file ) {
			$files[ basename( $file ) ] = md5( (string) file_get_contents( $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		}
		$meta = array();
		foreach ( get_post_meta( $this->post ) as $key => $values ) {
			if ( in_array( $key, array( '_edit_lock', '_edit_last', '_encloseme', '_pingme' ), true ) ) {
				continue;
			}
			$meta[ $key ] = maybe_unserialize( $values[0] );
		}
		ksort( $meta );
		$record = array(
			'requests' => $this->sent,
			'files'    => $files,
			'meta'     => $meta,
		);
		$json   = str_replace(
			array( trailingslashit( Service::audio_dir_url() ), trailingslashit( Service::audio_dir() ) ),
			array( '<audio url>/', '<audio dir>/' ),
			wp_json_encode( $record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE )
		);
		$record = json_decode( $json, true );
		array_walk_recursive(
			$record,
			static function ( &$value, $key ) {
				if ( 'request_id' === $key ) {
					$value = preg_match( '/^[A-Za-z0-9-]{8,64}$/', (string) $value ) ? '<request id>' : 'UNEXPECTED: ' . $value;
				}
				if ( in_array( $key, array( 'time', 'created', 'started', 'updated', 'finished', 'next_check', 'created_at', 'updated_at' ), true ) ) {
					$value = is_numeric( $value ) ? '<time>' : ( is_string( $value ) && '' !== $value ? '<time string>' : $value );
				}
			}
		);

		Parity_Golden::assert_matches( $this, 'cloud-requests.json', $record );
	}
}
