<?php
/**
 * AtlasVoice SDK: the shared rules for counting text.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * How AtlasVoice counts characters, the same in every SDK and on the
 * service. The rule and its test cases live in
 * contracts/char-count-vectors.json (the same bytes in the JavaScript core);
 * this class is the PHP side of that contract and is tested against every case.
 *
 * The billed count is Unicode code points of the text after JavaScript's
 * String.prototype.trim(), as the service counts (unicodeLength(text.trim())).
 * PHP's own trim() removes ASCII white space only, so the same set as
 * JavaScript is trimmed here: see JS_WHITE_SPACE. A browser's String.length
 * counts UTF-16 code units of the untrimmed text, which is larger for
 * characters outside the Basic Multilingual Plane (most emoji): that count is
 * here too, so a host can compare the two, but it is never billed.
 */
final class Text {

	/**
	 * ECMAScript WhiteSpace and LineTerminator, the characters trim() removes:
	 * tab, line feed, vertical tab, form feed, carriage return, space, U+00A0,
	 * U+1680, U+2000 to U+200A, U+2028, U+2029, U+202F, U+205F, U+3000 and
	 * U+FEFF. Not U+0085, and no zero-width character such as U+200B.
	 */
	const JS_WHITE_SPACE = '\x{9}-\x{D}\x{20}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

	/**
	 * The billed length: Unicode code points after trim().
	 *
	 * @param string $text UTF-8 text.
	 *
	 * @return int
	 */
	public static function billed_characters( $text ) {
		return self::code_points( self::trim( $text ) );
	}

	/**
	 * Removes white space at both ends exactly as JavaScript's trim() does.
	 * Text that is not valid UTF-8 falls back to the ASCII part of that set.
	 *
	 * @param string $text UTF-8 text.
	 *
	 * @return string
	 */
	public static function trim( $text ) {
		$text    = (string) $text;
		$trimmed = preg_replace( '/^[' . self::JS_WHITE_SPACE . ']+|[' . self::JS_WHITE_SPACE . ']+$/u', '', $text );

		return null === $trimmed ? trim( $text, "\t\n\x0B\x0C\r " ) : $trimmed;
	}

	/**
	 * The length a browser reports (String.length) for the text as it is:
	 * UTF-16 code units. One per code point, plus one more for each code
	 * point above U+FFFF.
	 *
	 * @param string $text UTF-8 text.
	 *
	 * @return int
	 */
	public static function utf16_length( $text ) {
		$text = (string) $text;

		// A 4-byte UTF-8 sequence starts with 11110xxx and is one code point above U+FFFF.
		return self::code_points( $text ) + (int) preg_match_all( '/[\xF0-\xF7]/', $text );
	}

	/**
	 * Unicode code points of UTF-8 text, as it is.
	 *
	 * @param string $text UTF-8 text.
	 *
	 * @return int
	 */
	private static function code_points( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return 0;
		}

		if ( function_exists( 'mb_strlen' ) ) {
			return (int) mb_strlen( $text, 'UTF-8' );
		}

		// Without mbstring: count the bytes that start a character (every byte
		// that is not a UTF-8 continuation byte 10xxxxxx).
		return (int) preg_match_all( '/[^\x80-\xBF]/', $text );
	}
}
