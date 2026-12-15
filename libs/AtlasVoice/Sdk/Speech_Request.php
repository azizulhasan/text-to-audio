<?php
/**
 * AtlasVoice SDK: what a speech provider is asked to say.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * One piece of text to turn into audio, and how. A plain value: it is
 * built once and read by the provider.
 *
 * The fields every provider understands have their own property. Anything
 * one provider alone knows (ElevenLabs' stability, OpenAI's instructions,
 * Google's voice gender) travels in $options under the provider's own
 * name, so the common shape never has to change for one provider.
 */
final class Speech_Request {

	const FORMAT_MP3 = 'mp3';

	/**
	 * The text to say, as it will be sent.
	 *
	 * @var string
	 */
	public $text;

	/**
	 * Language as the site stores it ("en-US", "bn", "pt_BR"), or ''.
	 *
	 * @var string
	 */
	public $language;

	/**
	 * Provider voice id or name, or '' for the provider's default.
	 *
	 * @var string
	 */
	public $voice;

	/**
	 * Provider model ("tts-1", "eleven_multilingual_v2"), or '' for the default.
	 *
	 * @var string
	 */
	public $model;

	/**
	 * Speaking speed (1.0 is normal), or null to let the provider decide.
	 *
	 * @var float|null
	 */
	public $speed;

	/**
	 * Audio format asked for, lower case. Parts are joined as MP3, so this
	 * is 'mp3' unless a host knows better.
	 *
	 * @var string
	 */
	public $format;

	/**
	 * Whether word timing is wanted (read-along). A provider that cannot
	 * time words ignores it and returns no timing.
	 *
	 * @var bool
	 */
	public $timing;

	/**
	 * Provider-specific options, name => value.
	 *
	 * @var array
	 */
	public $options;

	/**
	 * Builds the request.
	 *
	 * @param string $text     The text to say.
	 * @param string $language Language, or ''.
	 * @param array  $fields   Optional: voice, model, speed, format, timing,
	 *                         options (array of provider-specific values).
	 */
	public function __construct( $text, $language = '', array $fields = array() ) {
		$this->text     = (string) $text;
		$this->language = (string) $language;
		$this->voice    = isset( $fields['voice'] ) ? (string) $fields['voice'] : '';
		$this->model    = isset( $fields['model'] ) ? (string) $fields['model'] : '';
		$this->speed    = ( isset( $fields['speed'] ) && '' !== $fields['speed'] && is_numeric( $fields['speed'] ) ) ? (float) $fields['speed'] : null;
		$this->format   = isset( $fields['format'] ) && '' !== (string) $fields['format'] ? strtolower( (string) $fields['format'] ) : self::FORMAT_MP3;
		$this->timing   = ! empty( $fields['timing'] );
		$this->options  = ( isset( $fields['options'] ) && is_array( $fields['options'] ) ) ? $fields['options'] : array();
	}

	/**
	 * One provider-specific option.
	 *
	 * @param string $name    Option name.
	 * @param mixed  $default Returned when the option is absent.
	 *
	 * @return mixed
	 */
	public function option( $name, $default = null ) {
		return array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default;
	}

	/**
	 * The billed length of the text (see Text::billed_characters()).
	 *
	 * @return int
	 */
	public function characters() {
		return Text::billed_characters( $this->text );
	}
}
