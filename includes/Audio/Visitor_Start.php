<?php

namespace TTA\Audio;

use TTA\TTA_AtlasVoice_Service;
use TTA\TTA_Generation_Lock;
use TTA\TTA_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * "Visitors" in "Who Can Generate MP3 File": a visitor's play may start the
 * first audio of a post.
 *
 * The visitor names a post and a part, nothing else. Text, parts, language,
 * voice and file name are the server's own. Audio a post has is never replaced.
 * Off by default (Audio_Makers::VISITORS).
 */
class Visitor_Start {

	/** Transient name prefix; then the post id. Holds the parts, or that there are none. */
	const TEXT = 'atlasvoice_visitor_text_';

	/** Post meta: file name => folder and text of the parts a visitor's run left behind. */
	const PARTS = '_atlasvoice_visitor_parts';

	/** @var array|null The part this request may make. Only ever set here, never read from a request. */
	private static $approved = null;

	/**
	 * May visitors start audio for this post at all?
	 *
	 * @param \WP_Post $post The post.
	 * @return bool
	 */
	public static function is_available( $post ) {
		$player = (int) get_player_id();
		if ( ! Audio_Makers::visitors_may_start_in( $player ) ) {
			return false;
		}
		if ( 'publish' !== get_post_status( $post ) || ! is_post_type_viewable( $post->post_type ) || '' !== (string) $post->post_password ) {
			return false;
		}

		$mode = '\TTA\AtlasVoice\Mode';
		if ( class_exists( $mode ) && ! $mode::is_production() ) {
			return false;
		}
		// GTranslate's own servers ask for the page to show it in another language.
		if ( ! empty( $_SERVER['HTTP_X_GT_LANG'] ) ) {
			return false;
		}
		// The players that use the AtlasVoice service: only the site owner connects it.
		if ( in_array( $player, array( 3, 7 ), true ) && ! TTA_AtlasVoice_Service::is_connected() ) {
			return false;
		}

		/**
		 * Whether a visitor's play may start this post's first audio.
		 *
		 * A plugin that keeps a post from some visitors in its own way can return
		 * false for that post.
		 *
		 * @param bool     $allowed Allowed.
		 * @param \WP_Post $post    The post.
		 * @param int      $player  Player id.
		 */
		return (bool) apply_filters( 'atlasvoice_visitor_start_allowed', true, $post, $player );
	}

	/**
	 * What the page gives its player to start audio with; '' when it may not.
	 *
	 * Only a page served to somebody who is not signed in gives it: that page is
	 * public, whatever keeps other posts for members.
	 *
	 * @param \WP_Post $post     The post.
	 * @param string   $key      File key the page printed.
	 * @param string   $name     File name the page printed.
	 * @param bool     $own_text The shortcode or block brings its own text.
	 * @return string
	 */
	public static function page_token( $post, $key, $name, $own_text ) {
		if ( $own_text || is_user_logged_in() || Audio_Makers::may_make( $post ) || ! self::is_available( $post ) ) {
			return '';
		}

		$names = self::names( $post );
		// A shortcode with its own language or voice: the server would make another file.
		if ( $names['key'] !== (string) $key || $names['name'] !== (string) $name ) {
			return '';
		}
		if ( '' !== TTA_Helper::atlasvoice_stored_audio_url( $post->ID, $names['key'] ) ) {
			return '';
		}

		$version = self::version( $post, $names );
		$cached  = get_transient( self::TEXT . $post->ID );

		return is_array( $cached ) && $version === $cached['version'] && ! $cached['parts'] ? '' : self::token( $version );
	}

	/**
	 * Turn a visitor's request into one the server made itself.
	 *
	 * @param array    $request Post id, visitor_start (the page's token) and part.
	 * @param \WP_Post $post    The post.
	 * @return array|\WP_Error A complete generation body, or why there is none.
	 */
	public static function body( $request, $post ) {
		if ( ! self::is_available( $post ) ) {
			return new \WP_Error( 'audio_not_allowed' );
		}

		$part  = isset( $request['part'] ) ? absint( $request['part'] ) : 0;
		$names = self::names( $post );
		if ( ! $part || ! Text_Gate::is_safe_name( $names['name'] ) ) {
			return new \WP_Error( 'invalid_request' );
		}

		$visitor = Visitor_Run::visitor();
		$body    = array(
			'post_id'    => (string) $post->ID,
			'user_id'    => $visitor,
			'title'      => $names['name'],
			'temp_title' => $names['name'] . '-' . $part,
			'path'       => TTA_Helper::get_post_date( $post ),
			'batch_no'   => $part,
			'content'    => '',
			'settings'   => array(
				'language'     => $names['language'],
				'voice'        => $names['voice'],
				'file_url_key' => $names['key'],
			),
		);

		// The page shows another text, language or voice than the site has now, or
		// it is a language the server does not see here: never guess.
		$version = self::version( $post, $names );
		if ( ! is_string( $request['visitor_start'] ) || ! hash_equals( self::token( $version ), $request['visitor_start'] ) ) {
			return new \WP_Error( 'page_changed' );
		}

		// Made since the page was opened: play it. Routes want some text before they
		// look for the file; it is not approved, so it can never be spoken.
		$saved = Text_Gate::with_saved_audio_key( array( 'content' => $names['name'], 'is_last_batch' => false ) + $body, $post );
		if ( ! is_wp_error( $saved ) ) {
			return $saved;
		}

		$parts = 1 === $part
			? self::open( $post, $visitor, $version, $names['name'] )
			: self::go_on( $post, $visitor, $version, $names['name'], $part );
		if ( is_wp_error( $parts ) ) {
			return $parts;
		}
		if ( ! isset( $parts[ $part - 1 ] ) ) {
			return new \WP_Error( 'invalid_request' );
		}

		$total                 = array_sum( array_map( 'mb_strlen', $parts ) );
		$body['content']       = $parts[ $part - 1 ];
		$body['is_last_batch'] = count( $parts ) === $part;
		if ( 1 === $part ) {
			$body['total_chars'] = $total;
		}

		self::$approved = array(
			'post_id'     => $body['post_id'],
			'title'       => $body['title'],
			'temp_title'  => $body['temp_title'],
			'content'     => $body['content'],
			'parts'       => count( $parts ),
			'total_chars' => $total,
		);
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'answer' ) );
		register_shutdown_function( array( __CLASS__, 'close' ), $post->ID, $names['key'], $body['is_last_batch'] );

		return $body;
	}

	/**
	 * Did this very request get its text from the server? Everything that makes
	 * audio asks this beside Text_Gate::may_make_audio().
	 *
	 * @param array $body Request body.
	 * @return bool
	 */
	public static function is_approved( $body ) {
		if ( null === self::$approved ) {
			return false;
		}
		foreach ( array( 'post_id', 'title', 'temp_title', 'content' ) as $field ) {
			if ( ! isset( $body[ $field ] ) || ! is_scalar( $body[ $field ] ) || (string) $body[ $field ] !== self::$approved[ $field ] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Tell the player how many parts there are: only the server knows. After a
	 * failure the player gives up, so the run ends: nobody has to wait for it.
	 *
	 * @param mixed $response The route's response.
	 * @return mixed
	 */
	public static function answer( $response ) {
		if ( null === self::$approved || ! $response instanceof \WP_REST_Response ) {
			return $response;
		}
		$data = $response->get_data();
		if ( is_array( $data ) && isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$data['data'] += array(
				'parts'       => self::$approved['parts'],
				'chars'       => mb_strlen( self::$approved['content'] ),
				'total_chars' => self::$approved['total_chars'],
			);
			$response->set_data( $data );
		}
		if ( isset( $data['status'] ) && false === $data['status'] ) {
			Visitor_Run::stop( (int) self::$approved['post_id'] );
			self::$approved = null;
		}

		return $response;
	}

	/**
	 * The request is over: end the run, or wait for its next part.
	 *
	 * @param int    $post_id Post id.
	 * @param string $key     File key.
	 * @param bool   $is_last The last part.
	 */
	public static function close( $post_id, $key, $is_last ) {
		if ( null === self::$approved ) {
			return; // Ended by a failure; the post may have a new run.
		}
		if ( $is_last && '' !== TTA_Helper::atlasvoice_stored_audio_url( $post_id, $key ) ) {
			Visitor_Run::stop( $post_id );
			delete_transient( self::TEXT . $post_id );
			self::forget_parts( $post_id, self::$approved['title'] );

			return;
		}
		Visitor_Run::wait( $post_id );
	}

	/**
	 * Somebody who may make the audio starts it: remove the parts a visitor's run
	 * left. They are cut in other places, so together they would repeat or miss text.
	 *
	 * @param \WP_Post $post The post.
	 * @param array    $body Request body.
	 */
	public static function make_way( $post, $body ) {
		if ( 1 !== TTA_Generation_Lock::batch_number( isset( $body['temp_title'] ) && is_scalar( $body['temp_title'] ) ? $body['temp_title'] : '' ) ) {
			return;
		}
		$left = get_post_meta( $post->ID, self::PARTS, true );
		if ( ! is_array( $left ) || TTA_Generation_Lock::is_active( $post->ID ) ) {
			return;
		}
		Visitor_Run::stop( $post->ID );
		foreach ( $left as $name => $parts ) {
			if ( isset( $parts['dir'] ) ) {
				Batch_Merger::delete_parts( $parts['dir'], $name );
			}
		}
		delete_post_meta( $post->ID, self::PARTS );
	}

	/**
	 * Forget the parts of one file; a page in another language may have its own.
	 *
	 * @param int    $post_id Post id.
	 * @param string $name    File name.
	 */
	private static function forget_parts( $post_id, $name ) {
		$left = get_post_meta( $post_id, self::PARTS, true );
		if ( ! is_array( $left ) ) {
			return;
		}
		unset( $left[ $name ] );
		if ( $left ) {
			update_post_meta( $post_id, self::PARTS, wp_slash( $left ) );
		} else {
			delete_post_meta( $post_id, self::PARTS );
		}
	}

	/**
	 * Part 1: take the post, then build its text.
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $visitor Who plays.
	 * @param string   $version Which text.
	 * @param string   $name    File name.
	 * @return string[]|\WP_Error
	 */
	private static function open( $post, $visitor, $version, $name ) {
		$cached = self::cached( $post, $version );
		if ( array() === $cached ) {
			return new \WP_Error( 'text_not_available' );
		}
		// An editor's run has the post: its parts must stay.
		if ( TTA_Generation_Lock::is_active( $post->ID ) ) {
			return new \WP_Error( 'locked' );
		}
		if ( ! Visitor_Run::start( $post->ID, $visitor, $version ) ) {
			return new \WP_Error( 'locked' );
		}
		// Audio that cannot be saved would be paid for again with every play.
		$dir = self::audio_dir( $post );
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			Visitor_Run::stop( $post->ID );

			return new \WP_Error( 'not_writable' );
		}

		$parts = $cached ? $cached : Post_Text::parts( $post, (int) get_player_id() );
		$found = ! is_wp_error( $parts );
		set_transient(
			self::TEXT . $post->ID,
			array(
				'version' => $version,
				'parts'   => $found ? $parts : array(),
			),
			$found ? HOUR_IN_SECONDS : DAY_IN_SECONDS
		);
		if ( ! $found ) {
			Visitor_Run::stop( $post->ID );

			return $parts;
		}

		// Parts on disk may be joined into the audio: keep those of this very text
		// and voice, however long ago they were paid for, and no others.
		$left = get_post_meta( $post->ID, self::PARTS, true );
		$left = is_array( $left ) ? $left : array();
		$mine = array(
			'dir'  => $dir,
			'text' => md5( (string) wp_json_encode( array( $version, $parts ) ) ),
		);
		if ( ! isset( $left[ $name ] ) || $left[ $name ] !== $mine ) {
			Batch_Merger::delete_parts( $dir, $name );
		}
		$left[ $name ] = $mine;
		update_post_meta( $post->ID, self::PARTS, wp_slash( $left ) );
		Visitor_Run::set_parts( $post->ID, count( $parts ) );

		return $parts;
	}

	/**
	 * A later part of this visitor's own run.
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $visitor Who plays.
	 * @param string   $version Which text.
	 * @param string   $name    File name.
	 * @param int      $part    Which part.
	 * @return string[]|\WP_Error
	 */
	private static function go_on( $post, $visitor, $version, $name, $part ) {
		$parts = self::cached( $post, $version );
		if ( ! $parts || ! Visitor_Run::goes_on( $post->ID, $visitor, $version ) ) {
			return new \WP_Error( 'run_not_open' );
		}
		// The player asks in order. A last part without the ones before it can never
		// be joined, so it would be paid for again and again.
		$before = Batch_Merger::parts( self::audio_dir( $post ), $name, $part - 1 );
		if ( isset( $parts[ $part - 1 ] ) && is_wp_error( $before ) && ! empty( $before->get_error_data()['missing'] ) ) {
			return new \WP_Error( 'run_not_open' );
		}

		return $parts;
	}

	/**
	 * Where the active player keeps this post's audio.
	 *
	 * @param \WP_Post $post The post.
	 * @return string With a trailing slash.
	 */
	private static function audio_dir( $post ) {
		return TTA_Helper::atlasvoice_player_audio_dir( (int) get_player_id() ) . TTA_Helper::get_post_date( $post ) . '/';
	}

	/**
	 * The parts built for this version of the post.
	 *
	 * @param \WP_Post $post    The post.
	 * @param string   $version Which text.
	 * @return string[]|null Empty: there is no text for it. Null: not built yet.
	 */
	private static function cached( $post, $version ) {
		$cached = get_transient( self::TEXT . $post->ID );

		return is_array( $cached ) && $version === $cached['version'] ? $cached['parts'] : null;
	}

	/**
	 * Language, voice, file key and file name, as the post's page prints them
	 * without a shortcode's own (get_enqueued_js_object()).
	 *
	 * @param \WP_Post $post The post.
	 * @return array
	 */
	private static function names( $post ) {
		$settings = TTA_Helper::tts_get_settings( '', $post->ID );
		$chosen   = TTA_Helper::get_player_language_and_player_voice( TTA_Helper::tts_site_language( $settings ), TTA_Helper::tts_get_voice( $settings ), $settings, $post );

		return array(
			'language' => (string) $chosen['language'],
			'voice'    => (string) $chosen['voice'],
			'key'      => (string) TTA_Helper::tts_get_file_url_key( $chosen['language'], $chosen['voice'] ),
			'name'     => (string) TTA_Helper::tts_file_name( tta_player_title( $post ), $chosen['language'], $chosen['voice'], $post->ID, $post ),
		);
	}

	/**
	 * Fingerprint of everything the audio is made from. An edit, another voice or
	 * another reading setting makes a new one.
	 *
	 * @param \WP_Post $post  The post.
	 * @param array    $names From names().
	 * @return string
	 */
	private static function version( $post, $names ) {
		$from = array( $post->ID, TTA_Helper::atlasvoice_content_hash( $post ), $post->post_excerpt, $post->post_modified_gmt, $names, (int) get_player_id(), get_locale() );
		$from[] = get_post_meta( $post->ID, 'tts_pro_custom_css_selectors', true );
		foreach ( array( 'tta_settings_data', 'tta_listening_settings', 'tts_text_aliases', 'tta_compatible_data' ) as $option ) {
			$value = (array) get_option( $option );
			// A list of posts whose cache is to be cleared: any saved post changes it.
			unset( $value['tta__settings_clear_cache'] );
			$from[] = $value;
		}

		return md5( (string) wp_json_encode( $from ) );
	}

	/**
	 * @param string $version From version().
	 * @return string
	 */
	private static function token( $version ) {
		return wp_hash( 'atlasvoice_visitor_start|' . $version );
	}
}
