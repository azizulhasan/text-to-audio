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
	 * @throws \InvalidArgumentException When the id is malformed or already taken.
	 */
	public function register( Speech_Provider $provider ) {
		$id = $provider->id();

		if ( ! self::is_valid_id( $id ) ) {
			throw new \InvalidArgumentException( sprintf( 'A speech provider id must match %s; "%s" does not.', self::ID_PATTERN, $id ) );
		}
		if ( isset( $this->providers[ $id ] ) ) {
			throw new \InvalidArgumentException( sprintf( 'A speech provider with the id "%s" is already registered.', $id ) );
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
	 * @throws \OutOfBoundsException When no provider has this id.
	 */
	public function get( $id ) {
		$id = (string) $id;
		if ( ! isset( $this->providers[ $id ] ) ) {
			$known = $this->providers ? implode( ', ', array_keys( $this->providers ) ) : 'none';
			throw new \OutOfBoundsException( sprintf( 'No speech provider with the id "%s" is registered (registered: %s).', $id, $known ) );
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
