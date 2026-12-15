<?php
/**
 * AtlasVoice SDK: a provider id the registry cannot accept.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * Thrown by Provider_Registry::register(). The message is fixed text and the
 * id is kept on the exception (get_id()), so the message never carries data:
 * WordPress Plugin Check refuses exception text built from variables in the
 * copy the plugin ships. It extends \InvalidArgumentException, which the
 * registry threw before 0.5.0, so existing catch blocks keep working.
 */
class Invalid_Provider_Id extends \InvalidArgumentException {

	/** The id does not match Provider_Registry::ID_PATTERN. */
	const MALFORMED = 'malformed';

	/** Another provider already has this id. */
	const TAKEN = 'taken';

	/**
	 * The refused id, as given.
	 *
	 * @var mixed
	 */
	private $id;

	/**
	 * Why it was refused: self::MALFORMED or self::TAKEN.
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Builds the exception with its fixed message.
	 *
	 * @param mixed  $id     The refused id.
	 * @param string $reason self::MALFORMED or self::TAKEN.
	 */
	public function __construct( $id, $reason ) {
		if ( self::TAKEN === $reason ) {
			parent::__construct( 'A speech provider with this id is already registered.' );
		} else {
			$reason = self::MALFORMED;
			parent::__construct( 'A speech provider id must be a lower-case letter, then up to 31 lower-case letters, digits, "-" or "_".' );
		}

		$this->id     = $id;
		$this->reason = $reason;
	}

	/**
	 * The refused id, as given.
	 *
	 * @return mixed
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Why it was refused: self::MALFORMED or self::TAKEN.
	 *
	 * @return string
	 */
	public function get_reason() {
		return $this->reason;
	}
}
