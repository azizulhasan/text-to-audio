<?php
/**
 * AtlasVoice SDK: asked for a provider id nobody registered.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * Thrown by Provider_Registry::get(). The message is fixed text; the id and
 * the registered ids are kept on the exception, for the same reason as
 * Invalid_Provider_Id. It extends \OutOfBoundsException, which the registry
 * threw before 0.5.0, so existing catch blocks keep working.
 */
class Unknown_Provider_Id extends \OutOfBoundsException {

	/**
	 * The id that was asked for.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * The ids that are registered, in order.
	 *
	 * @var string[]
	 */
	private $registered;

	/**
	 * Builds the exception with its fixed message.
	 *
	 * @param string   $id         The id that was asked for.
	 * @param string[] $registered The ids that are registered.
	 */
	public function __construct( $id, array $registered ) {
		parent::__construct( 'No speech provider with this id is registered.' );

		$this->id         = (string) $id;
		$this->registered = array_values( $registered );
	}

	/**
	 * The id that was asked for.
	 *
	 * @return string
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * The ids that are registered, in order.
	 *
	 * @return string[]
	 */
	public function get_registered() {
		return $this->registered;
	}
}
