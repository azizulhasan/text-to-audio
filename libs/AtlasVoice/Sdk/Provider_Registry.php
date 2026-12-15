<?php
/**
 * AtlasVoice SDK: the speech providers a host has set up.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

use AtlasVoice\Sdk\Contracts\Speech_Provider;

/**
 * Holds one provider per id. The host builds each provider with its
 * credentials and registers it; code that makes audio asks for it by id.
 *
 * A wrong id is a programming mistake, not a runtime condition, so it
 * throws with a clear message instead of returning a result.
 */
final class Provider_Registry {

	/**
	 * What an id may look like: a lower-case letter, then up to 31 lower-case
	 * letters, digits, '-' or '_'.
	 */
	const ID_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/D'; // D: "$" must not match before a final newline.

	/**
	 * Id => provider, in the order they were registered.
	 *
	 * @var array<string, Speech_Provider>
	 */
	private $providers = array();

	/**
	 * Adds a provider.
	 *
	 * @param Speech_Provider $provider The provider.
	 *
	 * @return $this
	 *
	 * @throws Invalid_Provider_Id When the id is malformed or already taken (an \InvalidArgumentException).
	 */
	public function register( Speech_Provider $provider ) {
		$id = $provider->id();

		// Built first, thrown alone: the message stays fixed text (see Invalid_Provider_Id).
		$refused = null;
		if ( ! self::is_valid_id( $id ) ) {
			$refused = new Invalid_Provider_Id( $id, Invalid_Provider_Id::MALFORMED );
		} elseif ( isset( $this->providers[ $id ] ) ) {
			$refused = new Invalid_Provider_Id( $id, Invalid_Provider_Id::TAKEN );
		}
		if ( $refused ) {
			throw $refused;
		}

		$this->providers[ $id ] = $provider;

		return $this;
	}

	/**
	 * Whether a provider with this id is registered.
	 *
	 * @param string $id Provider id.
	 *
	 * @return bool
	 */
	public function has( $id ) {
		return isset( $this->providers[ (string) $id ] );
	}

	/**
	 * The provider with this id.
	 *
	 * @param string $id Provider id.
	 *
	 * @return Speech_Provider
	 *
	 * @throws Unknown_Provider_Id When no provider has this id (an \OutOfBoundsException).
	 */
	public function get( $id ) {
		$id = (string) $id;
		if ( ! isset( $this->providers[ $id ] ) ) {
			$unknown = new Unknown_Provider_Id( $id, array_keys( $this->providers ) );
			throw $unknown;
		}

		return $this->providers[ $id ];
	}

	/**
	 * Every provider, id => provider, in the order they were registered.
	 *
	 * @return array<string, Speech_Provider>
	 */
	public function all() {
		return $this->providers;
	}

	/**
	 * Whether a string is a well-formed provider id.
	 *
	 * @param string $id Candidate id.
	 *
	 * @return bool
	 */
	public static function is_valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id );
	}
}
