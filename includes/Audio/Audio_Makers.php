<?php

namespace TTA\Audio;

defined( 'ABSPATH' ) || exit;

/**
 * Who may make a post's MP3: the "Who Can Generate MP3 File" setting.
 *
 * One rule for every route of Free and Pro: the person has a chosen role AND may
 * edit that post. Everybody else hears saved audio, or the browser's own voice.
 */
class Audio_Makers {

	/** Key in tta_customize_settings → buttonSettings, beside who_can_download_mp3_file. */
	const SETTING = 'who_can_generate_mp3_file';

	/**
	 * Roles that write posts: the only ones the setting can offer.
	 *
	 * @return array<string,string> Role => name.
	 */
	public static function writing_roles() {
		return self::roles_with( 'edit_posts' );
	}

	/**
	 * The choice of a site that never saved the setting: roles that publish.
	 *
	 * @return string[]
	 */
	public static function default_roles() {
		return self::with_administrator( array_keys( self::roles_with( 'publish_posts' ) ) );
	}

	/**
	 * The roles that count now.
	 *
	 * @return string[]
	 */
	public static function chosen_roles() {
		$customize = json_decode( (string) wp_json_encode( get_option( 'tta_customize_settings' ) ), true );
		if ( ! isset( $customize['buttonSettings'][ self::SETTING ] ) ) {
			return self::default_roles();
		}

		return self::clean( $customize['buttonSettings'][ self::SETTING ] );
	}

	/**
	 * Keep only roles that write posts. "all", subscribers, customers and made-up
	 * names never count, also when a request or an import puts them there.
	 *
	 * @param mixed $roles Roles to check.
	 * @return string[]
	 */
	public static function clean( $roles ) {
		$roles = array_filter( (array) $roles, 'is_string' );

		return self::with_administrator( array_values( array_intersect( array_unique( $roles ), array_keys( self::writing_roles() ) ) ) );
	}

	/**
	 * Make the setting safe before Customize is saved.
	 *
	 * @param mixed $fields The decoded settings, an object or an array.
	 * @return mixed The same settings.
	 */
	public static function clean_settings( $fields ) {
		$data = json_decode( (string) wp_json_encode( $fields ), true );
		if ( ! is_array( $data ) ) {
			return $fields;
		}

		if ( isset( $data['buttonSettings'][ self::SETTING ] ) ) {
			$roles = self::clean( $data['buttonSettings'][ self::SETTING ] );
		} else {
			// A screen that does not know the setting must not reset it.
			$saved = json_decode( (string) wp_json_encode( get_option( 'tta_customize_settings' ) ), true );
			if ( ! isset( $saved['buttonSettings'][ self::SETTING ] ) ) {
				return $fields;
			}
			$roles = self::clean( $saved['buttonSettings'][ self::SETTING ] );
		}

		if ( is_object( $fields ) ) {
			if ( ! isset( $fields->buttonSettings ) || ! is_object( $fields->buttonSettings ) ) {
				$fields->buttonSettings = (object) ( isset( $data['buttonSettings'] ) ? (array) $data['buttonSettings'] : array() );
			}
			$fields->buttonSettings->{self::SETTING} = $roles;
		} else {
			$fields['buttonSettings']                  = isset( $data['buttonSettings'] ) ? (array) $data['buttonSettings'] : array();
			$fields['buttonSettings'][ self::SETTING ] = $roles;
		}

		return $fields;
	}

	/**
	 * May the current user make this post's audio?
	 *
	 * @param \WP_Post|int|null $post The post; none for the admin's own preview.
	 * @return bool
	 */
	public static function may_make( $post ) {
		$post = $post ? get_post( $post ) : null;
		if ( ! $post ) {
			return current_user_can( 'manage_options' );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return false;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		return (bool) array_intersect( (array) wp_get_current_user()->roles, self::chosen_roles() );
	}

	/**
	 * Roles that have a capability.
	 *
	 * @param string $capability Capability name.
	 * @return array<string,string> Role => name.
	 */
	private static function roles_with( $capability ) {
		$found = array();
		foreach ( wp_roles()->roles as $role => $data ) {
			if ( ! empty( $data['capabilities'][ $capability ] ) ) {
				$found[ $role ] = translate_user_role( $data['name'] );
			}
		}

		return $found;
	}

	/**
	 * Administrators always may, so the setting always shows them.
	 *
	 * @param string[] $roles Roles.
	 * @return string[]
	 */
	private static function with_administrator( $roles ) {
		return array_values( array_unique( array_merge( array( 'administrator' ), $roles ) ) );
	}
}
