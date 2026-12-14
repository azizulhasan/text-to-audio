<?php
/**
 * What is new in AtlasVoice, for the Home screen (TTS-347).
 *
 * @package TTA
 */

namespace TTA\Help;

defined( 'ABSPATH' ) || exit;

/**
 * A short list of changes a site owner can use, each with the place in the
 * plugin that opens it. Plain words, no version numbers: the full changelog
 * is on WordPress.org.
 */
class Whats_New {

	/**
	 * The plugin's changelog.
	 */
	const CHANGELOG_URL = 'https://wordpress.org/plugins/text-to-audio/#developers';

	/**
	 * The items.
	 *
	 * @return array<int, array{title:string, help:string, route:string}>
	 */
	public static function all() {
		$items = array(
			array(
				'title' => __( 'Every setting has a new home', 'text-to-audio' ),
				'help'  => __( 'One section at a time, with the old names listed under Help.', 'text-to-audio' ),
				'route' => 'help:moved',
			),
			array(
				'title' => __( 'Help where you are', 'text-to-audio' ),
				'help'  => __( '“How to” explains the screen or setup step in front of you.', 'text-to-audio' ),
				'route' => '',
			),
			array(
				'title' => __( 'Undo an update', 'text-to-audio' ),
				'help'  => __( 'Go back to an earlier version from Versions.', 'text-to-audio' ),
				'route' => 'site:versions',
			),
			array(
				'title' => __( 'Tell listeners it is an AI voice', 'text-to-audio' ),
				'help'  => __( 'An optional line with the player, in their language.', 'text-to-audio' ),
				'route' => 'player:ai',
			),
		);

		/**
		 * Filters what Home lists as new, so an extension can add its own.
		 *
		 * @param array[] $items Each: title, help, route (a screen of the app, or '').
		 */
		$items = apply_filters( 'atlasvoice_whats_new', $items );

		return self::clean( is_array( $items ) ? $items : array() );
	}

	/**
	 * Keeps well-formed items only, as plain text.
	 *
	 * @param array $items From the filter.
	 *
	 * @return array[]
	 */
	private static function clean( array $items ) {
		$clean = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || empty( $item['title'] ) || ! is_string( $item['title'] ) ) {
				continue;
			}
			$clean[] = array(
				'title' => sanitize_text_field( $item['title'] ),
				'help'  => isset( $item['help'] ) && is_string( $item['help'] ) ? sanitize_text_field( $item['help'] ) : '',
				// A route is "screen" or "screen:tab": letters, digits, - and _.
				'route' => isset( $item['route'] ) && is_string( $item['route'] ) ? preg_replace( '/[^a-z0-9:_-]/', '', strtolower( $item['route'] ) ) : '',
			);
		}

		return array_slice( $clean, 0, 6 );
	}
}
