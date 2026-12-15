<?php
/**
 * TTS-378 step 1: the one MP3 pipeline every generation route runs through.
 *
 * @package TTA
 */

namespace TTA\Audio;

use AtlasVoice\Sdk\Contracts\Speech_Provider;
use AtlasVoice\Sdk\Speech_Request;
use AtlasVoice\Sdk\Speech_Result;
use TTA\TTA_Audio_Storage;

defined( 'ABSPATH' ) || exit;

/**
 * Makes a post's MP3 batch by batch: check the request, reuse a stored copy,
 * hold the post's run, claim the batch, ask a speech provider for the part,
 * write it, and join the parts on the last batch.
 *
 * The routes of players 3 to 6 did this in five copies that answer in
 * slightly different words (step 0 recorded every answer). So the runner is
 * a list of named stages: each stage either answers (and the run stops) or
 * returns null (and the next stage runs). A player lists its stages in its
 * own order and overrides only the stages that differ; each override names
 * the recording that pins it.
 *
 * One object serves one request: the request's state lives on the object,
 * never in a static, so nothing leaks from one request to the next.
 *
 * Generic on purpose: no provider, plan or key lives here (wp.org Guideline 5).
 * Free runs player 3 on it; Pro extends it for its own players.
 */
abstract class Mp3_Pipeline {

	/**
	 * Rollback switch. `add_filter( 'atlasvoice_mp3_pipeline_enabled', '__return_false' )`
	 * puts every player back on the code that ran before the pipeline.
	 */
	const SWITCH_FILTER = 'atlasvoice_mp3_pipeline_enabled';

	/**
	 * One place to change the finished audio (TTS-401: the AI mark). Step 1
	 * runs it in this runner only; TTS-401 adds the audio jobs (Tess's area).
	 */
	const FINAL_BYTES_FILTER = 'atlasvoice_final_audio_bytes';

	/**
	 * The request body: as decoded until a stage checks it, then the checked array.
	 *
	 * @var mixed
	 */
	protected $body;

	/**
	 * Whether a player's requests go through the pipeline (default yes).
	 *
	 * @param int $player_id Player id (3 to 7).
	 * @return bool
	 */
	public static function enabled( $player_id ) {
		/**
		 * Whether a player's MP3 batches go through the shared pipeline.
		 *
		 * Return false to run the code that served the player before TTS-378
		 * step 1. It changes no stored data, so it can be switched either way
		 * at any time, also in the middle of a post's run.
		 *
		 * @param bool $enabled   Default true.
		 * @param int  $player_id The player whose request this is.
		 */
		return (bool) apply_filters( self::SWITCH_FILTER, true, (int) $player_id );
	}

	/**
	 * The finished audio after the filter (TTS-401 hooks the AI mark here).
	 *
	 * With nothing hooked the very same string comes back. A filter that
	 * returns anything but a non-empty string is ignored, so a broken
	 * callback can never empty a post's audio.
	 *
	 * @param string $bytes   The finished MP3.
	 * @param array  $context Where it comes from: `source` ('pipeline'; TTS-401 adds 'job'), `post_id`, `language`, `player_id`.
	 * @return string
	 */
	public static function final_audio_bytes( $bytes, array $context ) {
		if ( ! has_filter( self::FINAL_BYTES_FILTER ) ) {
			return $bytes;
		}

		/**
		 * The bytes of a finished MP3, once per post and language, never a part.
		 *
		 * @param string $bytes   The finished MP3.
		 * @param array  $context `source`, `post_id`, `language`, `player_id`.
		 */
		$filtered = apply_filters( self::FINAL_BYTES_FILTER, $bytes, $context );

		return ( is_string( $filtered ) && '' !== $filtered ) ? $filtered : $bytes;
	}

	/**
	 * Runs the stages in order until one answers.
	 *
	 * @param mixed $body Decoded request body.
	 * @return mixed The first answer.
	 */
	public function run( $body ) {
		$this->body = $body;

		foreach ( $this->stages() as $stage ) {
			$answer = $this->{$stage}();
			if ( null !== $answer ) {
				return $answer;
			}
		}

		// Every list ends with a stage that always answers.
		return $this->no_answer();
	}

	/**
	 * Names of the stage methods, in the order this player runs them.
	 *
	 * Each stage reads and updates the object's state and returns an answer or null.
	 *
	 * @return string[]
	 */
	abstract protected function stages();

	/**
	 * Answer when no stage answered (a programming error in stages()).
	 *
	 * @return mixed
	 */
	abstract protected function no_answer();

	/**
	 * Asks a provider for one part. A provider that throws becomes a failed
	 * result, so a run always releases its locks.
	 *
	 * @param Speech_Provider $provider The player's provider.
	 * @param Speech_Request  $request  What to say.
	 * @return Speech_Result
	 */
	protected function speak( Speech_Provider $provider, Speech_Request $request ) {
		try {
			return $provider->synthesize( $request );
		} catch ( \Throwable $e ) {
			// The message may name a file or a host; it never reaches the visitor.
			return Speech_Result::failure( 'provider_unavailable' );
		}
	}

	/**
	 * Joins parts 1..N into `{title}.mp3`, then passes the result through the
	 * final-bytes filter.
	 *
	 * @param string $dir      Folder with a trailing slash.
	 * @param string $title    File name without `.mp3`.
	 * @param int    $batch_no Number of the last batch.
	 * @param array  $context  For the filter (see final_audio_bytes()).
	 * @return string[]|\WP_Error Part files joined, or why not.
	 */
	protected function merge_parts( $dir, $title, $batch_no, array $context ) {
		$parts = $this->merger()::merge( $dir, $title, $batch_no );
		if ( is_wp_error( $parts ) || ! has_filter( self::FINAL_BYTES_FILTER ) ) {
			return $parts;
		}

		$final = $dir . $title . '.mp3';
		$bytes = (string) file_get_contents( $final ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file just written.
		$new   = self::final_audio_bytes( $bytes, $context + array( 'source' => 'pipeline' ) );
		if ( $new !== $bytes ) {
			TTA_Audio_Storage::put_contents( $final, $new );
		}

		return $parts;
	}

	/**
	 * The class that joins parts. Pro passes its own (it rebuilds the Xing
	 * header for ElevenLabs).
	 *
	 * @return string Class name with a static merge( $dir, $title, $batch_no ).
	 */
	protected function merger() {
		return Batch_Merger::class;
	}
}
