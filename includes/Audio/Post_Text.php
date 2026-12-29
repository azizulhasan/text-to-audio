<?php

namespace TTA\Audio;

use TTA\TTA_Helper;
use TTA\TTA_Speech;

defined( 'ABSPATH' ) || exit;

/**
 * The text of a post's audio, built by the server alone.
 *
 * Used when a visitor's play starts the audio: nothing of the text comes from
 * the request. The post is rendered as a logged-out visitor sees it, and text
 * that is not on that page is never read. When the server is not sure it has the
 * page's text it says so, and the visitor hears the browser's own voice.
 */
class Post_Text {

	/** What the loop and the main query set; put back after rendering. */
	const LOOP_GLOBALS = array( 'wp_query', 'wp_the_query', 'post', 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );

	/** Characters that end a sentence, in every script the players read. */
	const SENTENCE_ENDS = array( '.', '!', '?', '…', '。', '！', '？', '।', '॥', '۔', '؟', '։', '።' );

	/**
	 * The parts of a post's audio.
	 *
	 * @param \WP_Post $post   The post.
	 * @param int      $player Player id.
	 * @return string[]|\WP_Error
	 */
	public static function parts( $post, $player ) {
		$text = self::build( $post, $player );
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		$most = 5 === $player ? 3000 : Text_Gate::MAX_BATCH_CHARS;

		/**
		 * Characters in the first part and in the later ones. The first is short,
		 * so the visitor hears something soon.
		 *
		 * @param int[] $sizes  First, later.
		 * @param int   $player Player id.
		 */
		$sizes = array_values( (array) apply_filters( 'atlasvoice_visitor_part_sizes', array( 400, 1500 ), $player ) );
		$first = min( $most, max( 50, isset( $sizes[0] ) ? (int) $sizes[0] : 400 ) );
		$later = min( $most, max( 50, isset( $sizes[1] ) ? (int) $sizes[1] : 1500 ) );
		$parts = self::split( $text, $first, $later );

		return $parts && count( $parts ) <= Text_Gate::MAX_BATCHES ? $parts : self::unsure();
	}

	/**
	 * The whole text, or an error when it cannot be the page's own.
	 *
	 * @param \WP_Post $post   The post.
	 * @param int      $player Player id.
	 * @return string|\WP_Error
	 */
	public static function build( $post, $player ) {
		// A post of several pages is one file per post, but another text per page.
		if ( ! is_string( $post->post_content ) || ! is_post_type_viewable( $post->post_type ) || false !== strpos( $post->post_content, '<!--nextpage-->' ) ) {
			return self::unsure();
		}

		$text = self::as_visitor(
			$post,
			static function ( $post ) use ( $player ) {
				$settings = TTA_Helper::tts_get_settings( 'settings' );
				$page     = (string) apply_filters( 'the_content', get_the_content() );
				$composed = tta_compose_post_text( $post, is_array( $settings ) ? $settings : (array) $settings, tta_player_title( $post ) );
				$text     = self::is_on_page( self::clean( $composed['description'] ), self::clean( $page ) )
					? tta_finish_player_text( $composed['content'], $post )
					: self::unsure();

				/**
				 * The text of audio a visitor starts. An add-on whose player reads the
				 * page another way returns that text, or a WP_Error when it cannot.
				 *
				 * @param string|\WP_Error $text     Text of Free's player, or why there is none.
				 * @param \WP_Post         $post     The post.
				 * @param int              $player   Player id.
				 * @param string           $page     The post's HTML as a visitor sees it.
				 * @param array            $composed From tta_compose_post_text().
				 */
				return apply_filters( 'atlasvoice_visitor_text', $text, $post, $player, $page, $composed );
			}
		);

		if ( is_wp_error( $text ) ) {
			return $text;
		}
		$text = is_string( $text ) ? trim( $text ) : '';

		return preg_match( '/[\p{L}\p{N}]/u', $text ) ? $text : self::unsure();
	}

	/**
	 * Run something on the post's own page, as a logged-out visitor without
	 * cookies. The current user, post and query are put back whatever happens.
	 *
	 * @param \WP_Post $post The post.
	 * @param callable $work Gets the post, returns the text.
	 * @return mixed The answer, or a WP_Error.
	 */
	private static function as_visitor( $post, $work ) {
		$user_id = get_current_user_id();
		$loop    = array();
		foreach ( self::LOOP_GLOBALS as $name ) {
			if ( array_key_exists( $name, $GLOBALS ) ) {
				$loop[ $name ] = $GLOBALS[ $name ];
			}
		}
		// phpcs:disable WordPress.Security.NonceVerification -- set aside and put back, never read.
		$request   = array( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER );
		$no_player = '__return_false';
		$level     = ob_get_level();
		ob_start();

		try {
			// What this visitor sent or bought must not end up in everybody's audio.
			$_GET     = array();
			$_POST    = array();
			$_REQUEST = array();
			$_COOKIE  = array();
			unset( $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_ACCEPT_LANGUAGE'] );
			wp_set_current_user( 0 );
			add_filter( 'tta_should_load_button', $no_player, PHP_INT_MAX );

			// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- plugins that hide text ask the main query; put back below.
			$query                   = new \WP_Query();
			$GLOBALS['wp_query']     = $query;
			$GLOBALS['wp_the_query'] = $query;
			// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
			$query->query(
				array(
					'page' === $post->post_type ? 'page_id' : 'p' => $post->ID,
					'post_type'   => $post->post_type,
					'post_status' => 'publish',
				)
			);
			if ( ! $query->have_posts() ) {
				return self::unsure();
			}
			$query->the_post();
			$shown = get_post();
			if ( ! $shown || (int) $shown->ID !== (int) $post->ID || post_password_required( $shown ) ) {
				return self::unsure();
			}

			return $work( $shown );
		} catch ( \Throwable $e ) {
			return self::unsure();
		} finally {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			remove_filter( 'tta_should_load_button', $no_player, PHP_INT_MAX );
			list( $_GET, $_POST, $_REQUEST, $_COOKIE, $_SERVER ) = $request;
			foreach ( self::LOOP_GLOBALS as $name ) {
				if ( array_key_exists( $name, $loop ) ) {
					$GLOBALS[ $name ] = $loop[ $name ];
				} else {
					unset( $GLOBALS[ $name ] );
				}
			}
			wp_set_current_user( $user_id );
		}
		// phpcs:enable WordPress.Security.NonceVerification
	}

	/**
	 * The players' cleaning, for a text that is only compared.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function clean( $html ) {
		return TTA_Helper::clean_content( TTA_Helper::sazitize_content( tta_clean_content( $html ) ) );
	}

	/**
	 * Is everything that will be read on the visitor's page, in that order?
	 * Text for members, or text a plugin puts in or swaps, makes this false.
	 *
	 * @param string $text Clean text of the article.
	 * @param string $page Clean text of the page.
	 * @return bool
	 */
	public static function is_on_page( $text, $page ) {
		$page   = self::letters( $page );
		$offset = 0;
		foreach ( preg_split( '/[\s\p{P}]*[' . preg_quote( implode( '', TTA_Speech::delimiter_characters() ), '/' ) . '\r\n][\s\p{P}]*/u', $text ) as $piece ) {
			$piece = self::letters( $piece );
			if ( '' === $piece ) {
				continue;
			}
			$at = strpos( $page, $piece, $offset );
			if ( false === $at ) {
				return false;
			}
			$offset = $at + strlen( $piece );
		}

		return true;
	}

	/**
	 * Letters and digits only: quotes, dashes and spaces differ between the
	 * saved text and the page. WordPress also shows "2x4" with a "×".
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function letters( $text ) {
		$text = str_replace( '×', 'x', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return mb_strtolower( (string) preg_replace( '/[^\p{L}\p{N}\p{M}]+/u', '', $text ) );
	}

	/**
	 * Cut a text into parts, at the end of a sentence where one is near.
	 *
	 * @param string $text  The text.
	 * @param int    $first Most characters in the first part.
	 * @param int    $later Most characters in each later part.
	 * @return string[]
	 */
	public static function split( $text, $first, $later ) {
		$parts = array();
		$rest  = trim( $text );
		$size  = $first;

		while ( mb_strlen( $rest ) > $size ) {
			$window  = mb_substr( $rest, 0, $size );
			$cut     = self::last_end( $window, $size );
			$parts[] = trim( mb_substr( $rest, 0, $cut ) );
			$rest    = trim( mb_substr( $rest, $cut ) );
			$size    = $later;
		}
		$parts[] = $rest;

		return array_values( array_filter( $parts, 'strlen' ) );
	}

	/**
	 * Where to cut a window: the site's own delimiter, another sentence end, a
	 * space, or its full length.
	 *
	 * @param string $window Text of at most $size characters.
	 * @param int    $size   Its length limit.
	 * @return int Characters, at least 1.
	 */
	private static function last_end( $window, $size ) {
		$own = trim( TTA_Speech::default_delimiter() );
		foreach ( array( '' === $own ? array() : array( $own ), self::SENTENCE_ENDS ) as $ends ) {
			if ( ! $ends ) {
				continue;
			}
			$any = implode( '|', array_map( static function ( $end ) { return preg_quote( $end, '/' ); }, $ends ) );
			// After a Latin mark a space must follow ("3.5"); Chinese and Japanese have none.
			if ( preg_match( '/^.*(?:(?:' . $any . ')["\')\]»”’]*(?=\s|$)|[。！？])/su', $window, $found ) && mb_strlen( $found[0] ) > $size * 0.5 ) {
				return mb_strlen( $found[0] );
			}
		}
		$space = mb_strrpos( $window, ' ' );

		return $space ? $space : max( 1, mb_strlen( $window ) );
	}

	/**
	 * @return \WP_Error
	 */
	private static function unsure() {
		return new \WP_Error( 'text_not_available' );
	}
}
