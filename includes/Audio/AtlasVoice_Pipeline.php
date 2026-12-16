<?php
/**
 * TTS-378 step 1: player 3 (AtlasVoice TTS) on the shared MP3 pipeline.
 *
 * @package TTA
 */

namespace TTA\Audio;

use AtlasVoice\Sdk\Contracts\Speech_Provider;
use AtlasVoice\Sdk\Speech_Request;
use TTA\Cloud\Jobs;
use TTA\TTA_AtlasVoice_Service;
use TTA\TTA_Audio_Storage;
use TTA\TTA_Generation_Lock;
use TTA\TTA_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * The stages of `tta/v1/gtts`, in the order TTA_GTTS_Generation::handle_legacy()
 * runs them, with the same answers. Step 0's generation-route recording
 * (tests/fixtures/parity/free/generation-route.json) pins every answer:
 * player_not_active, post_not_available, audio_off_for_post,
 * missing_parameters, batch_too_long, already made, not_connected, locked,
 * batch_skipped, not_writable, batch_stored, merge_failed, incomplete_audio,
 * completed.
 */
class AtlasVoice_Pipeline extends Mp3_Pipeline {

	/** @var Speech_Provider */
	private $provider;

	private $post_id    = 0;
	private $batch_no   = 0;
	private $user_id    = '';
	private $content    = '';
	private $title      = '';
	private $temp_title = '';
	private $is_last    = false;
	private $settings   = array();
	private $language   = '';
	private $total      = 0;
	private $parts      = 0;
	private $dir        = '';
	private $dir_url    = '';
	private $final_file = '';
	private $regenerate = false;

	/**
	 * @param Speech_Provider|null $provider The service (a test may pass a fake).
	 */
	public function __construct( ?Speech_Provider $provider = null ) {
		$this->provider = $provider ? $provider : new Service_Provider();
	}

	protected function stages() {
		return array(
			'valid_body',
			'player_active',
			'gate',
			'post_available',
			'audio_on',
			'fields',
			'batch_size',
			'drop_on_regenerate',
			'already_made',
			'stored_copy',
			'connected',
			'run_lock',
			'run_open',
			'part_claim',
			'make_part',
			'finish',
		);
	}

	protected function no_answer() {
		return self::fail( 'invalid_body' );
	}

	protected function valid_body() {
		return is_array( $this->body ) ? null : self::fail( 'invalid_body' );
	}

	/** Only while the site is on player 3, so the route is never a generic speech proxy. */
	protected function player_active() {
		return TTA_AtlasVoice_Service::PLAYER_ID === (int) get_player_id() ? null : self::fail( 'player_not_active' );
	}

	/** The same server checks as Pro's players (post, file name, folder, size). */
	protected function gate() {
		$body = Text_Gate::check( $this->body );
		if ( is_wp_error( $body ) ) {
			return self::fail( $body->get_error_code() );
		}
		$this->body     = $body;
		$this->batch_no = (int) $body['batch_no'];

		return null;
	}

	/** Published content only; editors may preview their own drafts. */
	protected function post_available() {
		$this->post_id = isset( $this->body['post_id'] ) ? absint( $this->body['post_id'] ) : 0;
		$post          = $this->post_id ? get_post( $this->post_id ) : null;

		if ( ! $post || ( 'publish' !== $post->post_status && ! current_user_can( 'edit_post', $this->post_id ) ) ) {
			return self::fail( 'post_not_available' );
		}

		return null;
	}

	/** TTS-347: an editor chose "never make audio for this post". */
	protected function audio_on() {
		if ( Jobs::is_off( $this->post_id ) && empty( get_post_meta( $this->post_id, 'tts_mp3_file_urls', true ) ) ) {
			return self::fail( 'audio_off_for_post' );
		}

		return null;
	}

	protected function fields() {
		$body             = $this->body;
		$this->user_id    = isset( $body['user_id'] ) ? sanitize_text_field( (string) $body['user_id'] ) : '';
		$this->content    = isset( $body['content'] ) ? trim( (string) $body['content'] ) : '';
		$this->title      = TTA_Audio_Storage::safe_name( isset( $body['title'] ) ? $body['title'] : '' );
		$this->temp_title = TTA_Audio_Storage::safe_name( isset( $body['temp_title'] ) ? $body['temp_title'] : '' );
		$date_path        = TTA_Audio_Storage::safe_date_path( isset( $body['path'] ) ? $body['path'] : '' );
		$this->is_last    = ! empty( $body['is_last_batch'] );
		$this->settings   = isset( $body['settings'] ) && is_array( $body['settings'] ) ? $body['settings'] : array();
		$this->language   = isset( $this->settings['language'] ) ? sanitize_text_field( (string) $this->settings['language'] ) : '';
		// The whole post's size, sent with its first batch.
		$this->total = isset( $body['total_chars'] ) ? absint( $body['total_chars'] ) : 0;
		// TTS-347: how many batches this run has, for a visitor who waits for it.
		$this->parts = isset( $body['total_parts'] ) ? absint( $body['total_parts'] ) : 0;

		if ( '' === $this->title || '' === $this->temp_title || '' === $this->content ) {
			return self::fail( 'missing_parameters' );
		}

		if ( '' === $this->language ) {
			$this->language = TTA_Helper::tts_normalize_language_code( get_locale() );
		}

		$this->dir        = trailingslashit( TTA_AtlasVoice_Service::audio_dir() . $date_path );
		$this->dir_url    = trailingslashit( TTA_AtlasVoice_Service::audio_dir_url() . $date_path );
		$this->final_file = $this->dir . $this->title . '.mp3';

		return null;
	}

	protected function batch_size() {
		return mb_strlen( $this->content ) > TTA_AtlasVoice_Service::MAX_BATCH_CHARS ? self::fail( 'batch_too_long' ) : null;
	}

	/**
	 * "Regenerate" replaces the file: drop it on the first batch. Only people
	 * who can edit the post: a visitor must not delete finished audio and
	 * spend the allowance again.
	 */
	protected function drop_on_regenerate() {
		$this->regenerate = ( ! empty( $this->body['is_regenerate_file'] ) || ! empty( $this->body['regenerate_file'] ) )
			&& current_user_can( 'edit_post', $this->post_id );
		if ( $this->regenerate && preg_match( '/-1$/', $this->temp_title ) && file_exists( $this->final_file ) ) {
			wp_delete_file( $this->final_file );
		}

		return null;
	}

	/** Already made: stop batching and play it. */
	protected function already_made() {
		if ( ! $this->regenerate && file_exists( $this->final_file ) && filesize( $this->final_file ) > 0 ) {
			TTA_Generation_Lock::release( $this->post_id );

			return self::ok( $this->final_url(), '', true );
		}

		return null;
	}

	/** Already made but moved to Cloud Storage: play the stored copy. */
	protected function stored_copy() {
		if ( $this->regenerate ) {
			return null;
		}
		$stored = TTA_Helper::atlasvoice_stored_audio_url( $this->post_id, $this->file_url_key() );
		if ( '' !== $stored ) {
			TTA_Generation_Lock::release( $this->post_id );

			return self::ok( $stored, '', true );
		}

		return null;
	}

	protected function connected() {
		if ( TTA_AtlasVoice_Service::is_connected() ) {
			return null;
		}

		/** This filter is documented in TTA_GTTS_Generation::handle_legacy(). */
		if ( ! apply_filters( 'atlasvoice_service_auto_connect', false ) ) {
			return self::fail( 'not_connected' );
		}
		$connected = TTA_AtlasVoice_Service::connect( get_option( 'admin_email' ) );

		return is_wp_error( $connected ) ? self::fail( 'not_connected' ) : null;
	}

	/** Another run is making this post: back off instead of paying twice. */
	protected function run_lock() {
		if ( TTA_Generation_Lock::acquire( $this->post_id, $this->user_id, $this->batch_no, $this->parts ) ) {
			return null;
		}
		$locked = self::ok( '', 'locked', false );
		// TTS-347: which part the other run is at, when it is known.
		$progress = TTA_Generation_Lock::progress( $this->post_id );
		if ( $progress ) {
			$locked['data'] += $progress;
		}

		return $locked;
	}

	/** A later batch whose run is gone would make a part nobody can join. */
	protected function run_open() {
		return Batch_Merger::run_is_open( $this->dir, $this->title, $this->batch_no ) ? null : $this->incomplete();
	}

	/** One request per batch: a second one waits and reuses the part. */
	protected function part_claim() {
		return Part_Claim::acquire( $this->dir, $this->temp_title ) ? null : self::ok( '', 'locked', false );
	}

	protected function make_part() {
		$result = $this->speak(
			$this->provider,
			new Speech_Request(
				$this->content,
				$this->language,
				array(
					'options' => array(
						'ref'         => 'post-' . $this->post_id,
						'total_chars' => $this->total,
					),
				)
			)
		);

		// A batch that is only code or symbols has nothing to say: skip it.
		$skipped = ! $result->ok() && 'nothing_to_speak' === $result->code();

		if ( ! $result->ok() && ! $skipped ) {
			TTA_Generation_Lock::release( $this->post_id );

			return self::fail( $result->code() );
		}

		if ( $skipped ) {
			// Counts as present when the parts are joined, but adds no audio.
			Batch_Merger::mark_skipped( $this->dir, $this->temp_title );

			return $this->is_last ? null : self::ok( '', 'batch_skipped', false );
		}

		if ( ! TTA_Audio_Storage::put_contents( $this->dir . $this->temp_title . '.mp3', $result->audio ) ) {
			TTA_Generation_Lock::release( $this->post_id );

			return self::fail( 'not_writable' );
		}

		return $this->is_last ? null : self::ok( $this->dir_url . $this->temp_title . '.mp3', 'batch_stored', false );
	}

	/** The last batch: join 1..N, record the file, tell Pro. */
	protected function finish() {
		$parts = $this->merge_parts(
			$this->dir,
			$this->title,
			$this->batch_no,
			array(
				'post_id'   => $this->post_id,
				'language'  => $this->language,
				'player_id' => TTA_AtlasVoice_Service::PLAYER_ID,
			)
		);
		if ( is_wp_error( $parts ) ) {
			if ( 'incomplete_audio' === $parts->get_error_code() ) {
				return $this->incomplete();
			}
			TTA_Generation_Lock::release( $this->post_id );

			return self::fail( 'merge_failed' );
		}
		array_map( 'wp_delete_file', $parts );
		TTA_Generation_Lock::release( $this->post_id );

		/** This filter is documented in TTA_GTTS_Generation::handle_legacy(). */
		$file_url = (string) apply_filters( 'atlasvoice_final_mp3_url', $this->final_url(), $this->final_file, $this->post_id );

		TTA_Helper::atlasvoice_store_audio_url( $this->post_id, $this->file_url_key(), $file_url );

		/** This action is documented in Pro's player 7 route (TTS-266). */
		do_action( 'atlasvoice_final_mp3_written', $this->final_file, $file_url, $this->post_id, $this->body );

		return self::ok( $file_url, 'completed', false );
	}

	/**
	 * A batch is missing, so nothing was joined. A complete file from an
	 * earlier run stays and is played; otherwise "could not be made".
	 */
	private function incomplete() {
		TTA_Generation_Lock::release( $this->post_id );

		if ( is_file( $this->final_file ) && filesize( $this->final_file ) > 0 ) {
			return self::ok( $this->final_url(), '', true );
		}

		return self::fail( 'incomplete_audio' );
	}

	private function final_url() {
		return $this->dir_url . $this->title . '.mp3';
	}

	private function file_url_key() {
		return isset( $this->settings['file_url_key'] ) && '' !== $this->settings['file_url_key']
			? sanitize_text_field( (string) $this->settings['file_url_key'] )
			: TTA_Helper::tts_get_file_url_key( $this->language );
	}

	private static function ok( $url, $message, $exists ) {
		// TTS-413: the same ?v=<file time> as the old path, so a remade file is a
		// new address and the browser does not replay its old copy (412).
		if ( '' !== $url ) {
			$url = (string) TTA_Helper::append_cache_buster_to_urls( array( $url ) )[0];
		}

		return array(
			'status' => true,
			'data'   => array( 'url' => $url, 'message' => $message, 'file_already_exists' => $exists ),
		);
	}

	private static function fail( $message ) {
		return array(
			'status' => false,
			'data'   => array( 'url' => '', 'message' => $message, 'file_already_exists' => false ),
		);
	}
}
