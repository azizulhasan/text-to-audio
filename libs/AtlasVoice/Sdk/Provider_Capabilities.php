<?php
/**
 * AtlasVoice SDK: what a speech provider can do.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * The limits and features of one provider, so a host can cut the text to
 * the right size and know whether read-along timing will come back.
 */
final class Provider_Capabilities {

	/**
	 * The longest text one call may carry, in billed characters
	 * (Text::billed_characters()).
	 *
	 * @var int
	 */
	public $max_characters;

	/**
	 * Audio formats the provider can return, lower case ("mp3").
	 *
	 * @var string[]
	 */
	public $formats;

	/**
	 * Whether the provider can return word timing.
	 *
	 * @var bool
	 */
	public $timing;

	/**
	 * Whether the provider reads SSML.
	 *
	 * @var bool
	 */
	public $ssml;

	/**
	 * Builds the capabilities.
	 *
	 * @param array $fields max_characters (int, required, > 0), formats
	 *                      (default [ 'mp3' ]), timing (bool), ssml (bool).
	 *
	 * @throws \InvalidArgumentException When max_characters is missing or not positive: a provider bug, found in its first test.
	 */
	public function __construct( array $fields ) {
		$max = isset( $fields['max_characters'] ) ? (int) $fields['max_characters'] : 0;
		if ( $max < 1 ) {
			throw new \InvalidArgumentException( 'A speech provider must say how many characters one call may carry (max_characters > 0).' );
		}

		$formats = ( isset( $fields['formats'] ) && is_array( $fields['formats'] ) && $fields['formats'] ) ? $fields['formats'] : array( Speech_Request::FORMAT_MP3 );

		$this->max_characters = $max;
		$this->formats        = array_values( array_unique( array_map( 'strtolower', array_map( 'strval', $formats ) ) ) );
		$this->timing         = ! empty( $fields['timing'] );
		$this->ssml           = ! empty( $fields['ssml'] );
	}

	/**
	 * Whether the provider can return this audio format.
	 *
	 * @param string $format "mp3", any case.
	 *
	 * @return bool
	 */
	public function supports_format( $format ) {
		return in_array( strtolower( (string) $format ), $this->formats, true );
	}
}
