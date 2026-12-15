<?php
/**
 * TTS-378 step 0: helpers for the parity (golden-file) tests.
 *
 * A golden file under tests/fixtures/parity/ holds what the code does today.
 * A parity test compares the live result with it; any difference is a
 * behaviour change and turns the test red.
 *
 * Record a golden file again ON PURPOSE with PARITY_UPDATE=1 in the
 * environment. After step 0, only the TTS-347 lead changes the REST and boot
 * shape files (rest-shapes.json, boot-payload.json).
 *
 * @package TTA
 */

defined( 'ABSPATH' ) || exit;

/**
 * Golden files and value shapes.
 */
class Parity_Golden {

	/**
	 * Absolute path of a golden file of the free plugin.
	 *
	 * @param string $name File name under tests/fixtures/parity/free/.
	 * @return string
	 */
	public static function path( $name ) {
		return dirname( __DIR__, 2 ) . '/fixtures/parity/free/' . $name;
	}

	/**
	 * Compare $actual with the golden file, or write it in update mode.
	 *
	 * @param PHPUnit\Framework\TestCase $test   The running test.
	 * @param string                     $name   Golden file name.
	 * @param mixed                      $actual What the code gives today.
	 */
	public static function assert_matches( $test, $name, $actual ) {
		$file = self::path( $name );
		$json = wp_json_encode( $actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";

		if ( '1' === getenv( 'PARITY_UPDATE' ) || ! file_exists( $file ) ) {
			if ( getenv( 'CI' ) && ! file_exists( $file ) ) {
				$test->fail( "Golden file missing in CI: {$file}" );
			}
			wp_mkdir_p( dirname( $file ) );
			file_put_contents( $file, $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			$test->addToAssertionCount( 1 );
			return;
		}

		$expected = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$test->assertSame( $expected, json_decode( $json, true ), "Differs from the golden file {$file}" );
	}

	/**
	 * The shape of a value: key names and types, never the values.
	 *
	 * Numbers are "number" (an int that becomes a float breaks no screen).
	 * A list becomes ["list", <shape of its items, merged>]; an empty array
	 * is "empty" (PHP cannot tell an empty list from an empty object).
	 *
	 * @param mixed $value Any decoded value.
	 * @return mixed
	 */
	public static function shape( $value ) {
		if ( is_object( $value ) ) {
			$value = json_decode( wp_json_encode( $value ), true );
		}
		if ( null === $value ) {
			return 'null';
		}
		if ( is_bool( $value ) ) {
			return 'bool';
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 'number';
		}
		if ( is_string( $value ) ) {
			return 'string';
		}
		if ( ! is_array( $value ) ) {
			return gettype( $value );
		}
		if ( array() === $value ) {
			return 'empty';
		}
		if ( array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {
			$merged = null;
			foreach ( $value as $item ) {
				$merged = self::merge( $merged, self::shape( $item ) );
			}
			return array( 'list', $merged );
		}

		$out = array();
		foreach ( $value as $key => $item ) {
			$out[ (string) $key ] = self::shape( $item );
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Merge two shapes of list items: union of keys, types joined with "|".
	 *
	 * @param mixed $a Shape or null.
	 * @param mixed $b Shape.
	 * @return mixed
	 */
	private static function merge( $a, $b ) {
		if ( null === $a || $a === $b ) {
			return $b;
		}
		$a_map = is_array( $a ) && ! isset( $a[0] );
		$b_map = is_array( $b ) && ! isset( $b[0] );
		if ( $a_map && $b_map ) {
			foreach ( $b as $key => $shape ) {
				$a[ $key ] = isset( $a[ $key ] ) ? self::merge( $a[ $key ], $shape ) : $shape;
			}
			ksort( $a );
			return $a;
		}
		if ( is_string( $a ) && is_string( $b ) ) {
			$types = array_unique( array_merge( explode( '|', $a ), explode( '|', $b ) ) );
			sort( $types );
			return implode( '|', $types );
		}
		return 'mixed';
	}

	/**
	 * Every REST route string the admin app calls, read from its sources.
	 *
	 * Built by the test itself (never by hand) so a new screen call cannot slip
	 * past: each 'tta/v1/...' literal, plus ROUTE + '/suffix' joins in the same
	 * file. A query string stays part of the route (it is a distinct call).
	 *
	 * @param string $src  The admin app's src folder.
	 * @param string $base Namespace prefix, e.g. 'tta/v1/'.
	 * @return string[] Sorted, unique.
	 */
	public static function admin_app_routes( $src, $base ) {
		$routes = array();
		$files  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ) );
		$quoted = preg_quote( $base, '#' );

		foreach ( $files as $file ) {
			$name = $file->getFilename();
			if ( ! preg_match( '/\.(js|jsx|ts|tsx)$/', $name ) || preg_match( '/\.test\.|__tests__|__mocks__/', $file->getPathname() ) ) {
				continue;
			}
			$code = (string) file_get_contents( $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

			// 'tta/v1/x', "tta/v1/x", `tta/v1/x` (a template literal is cut at its first ${).
			preg_match_all( '#[\'"`](' . $quoted . '[^\'"`$]*)#', $code, $found );
			foreach ( $found[1] as $route ) {
				$routes[] = $route;
			}

			// const ROUTE = 'tta/v1/x'; ... ROUTE + '/y', for any name (route,
			// ROUTE, panelRoute). A value that ends in '/' and goes on with
			// "+ something" is a per-post base: 'tta/v1/post-panel/' + id, so
			// route + '/audio' is tta/v1/post-panel/{id}/audio.
			preg_match_all( '#const\s+([A-Za-z_$][A-Za-z0-9_$]*)\s*=\s*[\'"`](' . $quoted . '[^\'"`]*)[\'"`](\s*\+)?#', $code, $constants, PREG_SET_ORDER );
			foreach ( $constants as $constant ) {
				$prefix = $constant[2];
				if ( ! empty( $constant[3] ) && '/' === substr( $prefix, -1 ) ) {
					$prefix .= '{id}';
				}
				preg_match_all( '#(?<![A-Za-z0-9_$.])' . preg_quote( $constant[1], '#' ) . '\s*\+\s*[\'"`](/[^\'"`$]*)#', $code, $joins );
				foreach ( $joins[1] as $suffix ) {
					$routes[] = $prefix . $suffix;
				}
			}
		}

		$routes = array_values( array_unique( $routes ) );
		sort( $routes );
		return $routes;
	}

	/**
	 * HTML as WordPress core renders it, in one form for every core version.
	 *
	 * Core versions differ in markup the plugin does not make: newer core adds
	 * class "wp-block-paragraph" and rewrites tags through the HTML API
	 * (attribute order, void tags without "/"). A parity golden must not fail on
	 * the WordPress version, so each tag's attributes are sorted, void tags lose
	 * the slash, and that core-only class is dropped. Text, tags and attribute
	 * values are kept, so a change made by the plugin still shows.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	public static function core_markup( $html ) {
		return preg_replace_callback(
			'/<([a-zA-Z][a-zA-Z0-9-]*)((?:\s+[^\s=<>\/"]+(?:\s*=\s*"[^"]*")?)*)\s*\/?>/',
			static function ( $tag ) {
				preg_match_all( '/([^\s=<>\/"]+)(?:\s*=\s*"([^"]*)")?/', $tag[2], $found, PREG_SET_ORDER );
				$attributes = array();
				foreach ( $found as $one ) {
					$value = isset( $one[2] ) ? $one[2] : null;
					if ( 'class' === strtolower( $one[1] ) && null !== $value ) {
						$value = trim( preg_replace( '/(^|\s)wp-block-paragraph(?=\s|$)/', ' ', $value ) );
						$value = preg_replace( '/\s+/', ' ', $value );
						if ( '' === $value ) {
							continue;
						}
					}
					$attributes[ strtolower( $one[1] ) ] = null === $value ? strtolower( $one[1] ) : strtolower( $one[1] ) . '="' . $value . '"';
				}
				ksort( $attributes );
				return '<' . $tag[1] . ( $attributes ? ' ' . implode( ' ', $attributes ) : '' ) . '>';
			},
			$html
		);
	}
}
