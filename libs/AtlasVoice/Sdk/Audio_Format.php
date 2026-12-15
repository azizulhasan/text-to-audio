<?php
/**
 * AtlasVoice SDK: recognising audio by its first bytes.
 *
 * @package AtlasVoice\Sdk
 */

namespace AtlasVoice\Sdk;

/**
 * Parts of one audio file are joined as MP3, so a part in any other
 * format (WAV, an HTML error page with status 200) breaks the whole file.
 * Providers check what came back with this class instead of trusting a
 * Content-Type header.
 */
final class Audio_Format {

	const MIME_MP3 = 'audio/mpeg';

	/**
	 * Whether the bytes are an MP3 file: an ID3 tag, or an MPEG audio
	 * Layer III frame header (11 sync bits, a valid version, layer III).
	 *
	 * @param string $bytes Audio bytes (only the first ones are read).
	 *
	 * @return bool
	 */
	public static function is_mp3( $bytes ) {
		$bytes = (string) $bytes;
		if ( strlen( $bytes ) < 3 ) {
			return false;
		}
		if ( 'ID3' === substr( $bytes, 0, 3 ) ) {
			return true;
		}

		$first  = ord( $bytes[0] );
		$second = ord( $bytes[1] );
		$sync   = 0xFF === $first && 0xE0 === ( $second & 0xE0 );

		$version = ( $second >> 3 ) & 0x3; // 01 is reserved.
		$layer   = ( $second >> 1 ) & 0x3; // 01 is layer III.

		return $sync && 0x1 !== $version && 0x1 === $layer;
	}
}
