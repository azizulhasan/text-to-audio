<?php
/**
 * AtlasVoice SDK: what a speech provider gives back.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * The audio for one piece of text, or the reason there is none.
 *
 * Like Result, it never carries a sentence meant for people: `error` is a
 * stable code (Error_Codes) and `message` is the provider's own words, with
 * every credential cut out, for logs and for hosts that show them today.
 */
final class Speech_Result {

	/**
	 * Audio bytes, or '' on failure.
	 *
	 * @var string
	 */
	public $audio = '';

	/**
	 * MIME type of the audio ("audio/mpeg"), or ''.
	 *
	 * @var string
	 */
	public $mime_type = '';

	/**
	 * Billed characters of the text that was sent (Text::billed_characters()).
	 *
	 * @var int
	 */
	public $characters = 0;

	/**
	 * The provider's id for this call (from its answer headers), or ''.
	 *
	 * @var string
	 */
	public $request_id = '';

	/**
	 * Word timing, when asked for and given: a list of
	 * [ 'text' => word, 'start' => seconds, 'offset' => byte offset in the text ].
	 * An empty list when there is none.
	 *
	 * @var array
	 */
	public $timing = array();

	/**
	 * Length of the audio in seconds as the provider reported it, or null.
	 * A host that needs the exact length measures the audio.
	 *
	 * @var float|null
	 */
	public $duration;

	/**
	 * What the provider sent back besides the audio, in its own shape (for
	 * example ElevenLabs' character alignment), for hosts that store it.
	 *
	 * @var array
	 */
	public $provider_data = array();

	/**
	 * Error code (Error_Codes), or '' on success.
	 *
	 * @var string
	 */
	public $error = '';

	/**
	 * The provider's own error text, credentials removed, or ''.
	 *
	 * @var string
	 */
	public $message = '';

	/**
	 * HTTP status of the provider's answer, or 0 when no call was made or
	 * no answer came.
	 *
	 * @var int
	 */
	public $status = 0;

	/**
	 * Use success() or failure().
	 */
	private function __construct() {
	}

	/**
	 * Audio was made.
	 *
	 * @param string $audio      Audio bytes.
	 * @param string $mime_type  MIME type.
	 * @param int    $characters Billed characters of the text sent.
	 * @param array  $extra      Optional: request_id, timing, duration, provider_data, status.
	 *
	 * @return Speech_Result
	 */
	public static function success( $audio, $mime_type, $characters, array $extra = array() ) {
		$result                = new self();
		$result->audio         = (string) $audio;
		$result->mime_type     = (string) $mime_type;
		$result->characters    = max( 0, (int) $characters );
		$result->request_id    = isset( $extra['request_id'] ) ? (string) $extra['request_id'] : '';
		$result->timing        = ( isset( $extra['timing'] ) && is_array( $extra['timing'] ) ) ? array_values( $extra['timing'] ) : array();
		$result->duration      = isset( $extra['duration'] ) ? (float) $extra['duration'] : null;
		$result->provider_data = ( isset( $extra['provider_data'] ) && is_array( $extra['provider_data'] ) ) ? $extra['provider_data'] : array();
		$result->status        = isset( $extra['status'] ) ? (int) $extra['status'] : 200;

		return $result;
	}

	/**
	 * No audio.
	 *
	 * @param string $code    Error code (Error_Codes).
	 * @param string $message The provider's words, already without credentials.
	 * @param int    $status  HTTP status, or 0.
	 * @param array  $extra   Optional: request_id, provider_data.
	 *
	 * @return Speech_Result
	 */
	public static function failure( $code, $message = '', $status = 0, array $extra = array() ) {
		$result                = new self();
		$result->error         = '' !== (string) $code ? (string) $code : Error_Codes::PROVIDER_UNAVAILABLE;
		$result->message       = (string) $message;
		$result->status        = (int) $status;
		$result->request_id    = isset( $extra['request_id'] ) ? (string) $extra['request_id'] : '';
		$result->provider_data = ( isset( $extra['provider_data'] ) && is_array( $extra['provider_data'] ) ) ? $extra['provider_data'] : array();

		return $result;
	}

	/**
	 * Whether audio was made.
	 *
	 * @return bool
	 */
	public function ok() {
		return '' === $this->error;
	}

	/**
	 * The code to act on, or '' on success.
	 *
	 * @return string
	 */
	public function code() {
		return $this->error;
	}

	/**
	 * Whether trying the same text again later can help: the provider was
	 * down or busy, or asked to slow down.
	 *
	 * @return bool
	 */
	public function is_temporary() {
		if ( $this->ok() ) {
			return false;
		}

		return Error_Codes::PROVIDER_UNAVAILABLE === $this->error || 429 === $this->status;
	}

	/**
	 * The error code for a provider's HTTP status. Shared by every provider,
	 * so the same status means the same code whoever made the audio.
	 *
	 * @param int $status HTTP status, 0 when no answer came.
	 *
	 * @return string An error code, or '' for a success status.
	 */
	public static function code_for_status( $status ) {
		$status = (int) $status;

		if ( $status >= 200 && $status < 300 ) {
			return '';
		}
		if ( 401 === $status || 403 === $status ) {
			return Error_Codes::PROVIDER_AUTH_FAILED;
		}
		if ( 402 === $status || 429 === $status ) {
			return Error_Codes::PROVIDER_QUOTA;
		}
		if ( 413 === $status ) {
			return Error_Codes::PROVIDER_TEXT_TOO_LONG;
		}
		if ( 0 === $status || $status >= 500 || 408 === $status ) {
			return Error_Codes::PROVIDER_UNAVAILABLE;
		}

		return Error_Codes::PROVIDER_REJECTED;
	}

	/**
	 * Cuts every credential out of a text before it is kept or shown.
	 *
	 * @param string   $text    A provider's message, a body, a transport error.
	 * @param string[] $secrets The credentials in use. Values shorter than 4
	 *                          characters are ignored (they would cut ordinary words).
	 *
	 * @return string
	 */
	public static function redact( $text, array $secrets ) {
		$text = (string) $text;
		foreach ( $secrets as $secret ) {
			$secret = (string) $secret;
			if ( strlen( $secret ) >= 4 ) {
				$text = str_replace( $secret, '[redacted]', $text );
			}
		}

		return $text;
	}
}
