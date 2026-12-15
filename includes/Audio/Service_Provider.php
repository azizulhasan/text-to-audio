<?php
/**
 * TTS-378 step 1: player 3's speech provider (the AtlasVoice service).
 *
 * @package TTA
 */

namespace TTA\Audio;

use AtlasVoice\Sdk\Contracts\Speech_Provider;
use AtlasVoice\Sdk\Provider_Capabilities;
use AtlasVoice\Sdk\Result;
use AtlasVoice\Sdk\Speech_Request;
use AtlasVoice\Sdk\Speech_Result;
use TTA\TTA_AtlasVoice_Service;

defined( 'ABSPATH' ) || exit;

/**
 * Wraps TTA_AtlasVoice_Service::synthesize() as a Speech_Provider, so player 3
 * runs on the same pipeline as the other players.
 *
 * It sends exactly what the service call sent before (step 0's cloud-requests
 * recording pins the body): the text, the language, `post-<id>` as the
 * reference and, on a first batch, the whole post's size. The service's own
 * codes (`not_connected`, `quota_exceeded`, `nothing_to_speak`, ...) are kept
 * as the result's code, because the route answers with them.
 */
class Service_Provider implements Speech_Provider {

	/** Provider id. */
	const ID = 'atlasvoice';

	public function id(): string {
		return self::ID;
	}

	public function capabilities(): Provider_Capabilities {
		return new Provider_Capabilities( array( 'max_characters' => TTA_AtlasVoice_Service::MAX_BATCH_CHARS ) );
	}

	/**
	 * One part from the service.
	 *
	 * Options: `ref` (the reference sent with the batch) and `total_chars`
	 * (the whole post's size, first batch only).
	 *
	 * @param Speech_Request $request What to say.
	 * @return Speech_Result
	 */
	public function synthesize( Speech_Request $request ): Speech_Result {
		$result = TTA_AtlasVoice_Service::synthesize(
			$request->text,
			$request->language,
			(string) $request->option( 'ref', '' ),
			(int) $request->option( 'total_chars', 0 )
		);

		if ( ! empty( $result['ok'] ) ) {
			return Speech_Result::success( $result['audio'], 'audio/mpeg', $request->characters() );
		}

		return Speech_Result::failure( isset( $result['code'] ) ? (string) $result['code'] : '' );
	}

	/**
	 * The service picks the voice from the language; there is no list.
	 *
	 * @param string|null $language Unused.
	 * @return Result
	 */
	public function voices( ?string $language = null ): Result {
		return new Result( 200, array(), '', '', array(), '', '' );
	}

	/**
	 * Whether the site is connected. Sends nothing: connecting is the
	 * settings screen's job.
	 *
	 * @return Result
	 */
	public function check(): Result {
		if ( TTA_AtlasVoice_Service::is_connected() ) {
			return new Result( 200, array( 'connected' => true ), '', '', array(), '', '' );
		}

		return new Result( 0, null, 'not_connected', '', array(), '', '' );
	}
}
