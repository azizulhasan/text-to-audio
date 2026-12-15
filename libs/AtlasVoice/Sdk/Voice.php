<?php
/**
 * AtlasVoice SDK: one voice of a speech provider.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * A voice in a shape every provider shares, plus the provider's own record
 * for hosts whose screens already read that shape.
 */
final class Voice {

	/**
	 * The id to send back in Speech_Request::$voice.
	 *
	 * @var string
	 */
	public $id;

	/**
	 * A name people can read.
	 *
	 * @var string
	 */
	public $name;

	/**
	 * Languages the voice speaks ("en-US"), possibly empty when the provider
	 * does not say.
	 *
	 * @var string[]
	 */
	public $languages;

	/**
	 * "female", "male", "neutral" or ''.
	 *
	 * @var string
	 */
	public $gender;

	/**
	 * The provider's own record of the voice, unchanged.
	 *
	 * @var array
	 */
	public $raw;

	/**
	 * Builds a voice.
	 *
	 * @param string   $id        Voice id.
	 * @param string   $name      Readable name.
	 * @param string[] $languages Languages.
	 * @param string   $gender    Gender, or ''.
	 * @param array    $raw       Provider record.
	 */
	public function __construct( $id, $name, array $languages = array(), $gender = '', array $raw = array() ) {
		$this->id        = (string) $id;
		$this->name      = (string) $name;
		$this->languages = array_values( array_map( 'strval', $languages ) );
		$this->gender    = strtolower( (string) $gender );
		$this->raw       = $raw;
	}
}
