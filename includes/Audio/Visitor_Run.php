<?php

namespace TTA\Audio;

defined( 'ABSPATH' ) || exit;

/**
 * The one run of parts a visitor has started for a post.
 *
 * One row of the options table per post: whose run it is, which text it reads
 * and until when the post is theirs. Inserting a name that exists fails, so of
 * two visitors who press play together exactly one starts, on every server that
 * shares the database.
 */
class Visitor_Run {

	/** Option name prefix; then the post id. */
	const PREFIX = '_atlasvoice_visitor_run_';

	/** Transient: runs nobody finished were removed today. */
	const CLEANED = 'atlasvoice_visitor_runs_cleaned';

	/** Seconds after a part in which the next one must be asked for. */
	const GAP = 90;

	/**
	 * Who is playing: the account, or for everybody else a hash of the address the
	 * request came from. Headers a visitor can write are not used.
	 *
	 * @return string
	 */
	public static function visitor() {
		$user_id = get_current_user_id();
		if ( $user_id ) {
			return 'u' . $user_id;
		}

		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * The visitor's address. A site behind a proxy that does not restore it can
		 * return the right one, from a header only its proxy can set.
		 *
		 * @param string $address IP address.
		 */
		$address = (string) apply_filters( 'atlasvoice_visitor_address', $address );
		// Some servers write IPv4 as "::ffff:192.0.2.1".
		$address = (string) preg_replace( '/^::ffff:(?=[\d.]+$)/i', '', $address );
		$binary  = filter_var( $address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? inet_pton( $address ) : false;
		if ( $binary ) {
			$address = bin2hex( substr( $binary, 0, 8 ) ); // One IPv6 home or phone has the whole /64.
		}

		return 'v' . substr( wp_hash( 'atlasvoice_visitor|' . wp_date( 'Ymd' ) . '|' . $address ), 0, 20 );
	}

	/**
	 * Start a run.
	 *
	 * @param int    $post_id Post id.
	 * @param string $visitor Who starts it.
	 * @param string $version Which text it reads.
	 * @return bool False: another run has the post.
	 */
	public static function start( $post_id, $visitor, $version ) {
		$run = self::get( $post_id );
		if ( $run ) {
			if ( $run['until'] >= time() ) {
				return false;
			}
			self::delete( $post_id, $run );
		}
		if ( ! get_transient( self::CLEANED ) ) {
			set_transient( self::CLEANED, 1, DAY_IN_SECONDS );
			self::remove_old();
		}

		global $wpdb;
		$value = self::pack(
			array(
				'until'   => time() + Part_Claim::TTL,
				'visitor' => $visitor,
				'version' => $version,
				'parts'   => 0,
				'asked'   => 1,
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() is not atomic; this must be.
		$rows = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::PREFIX . $post_id, $value ) );

		return 1 === (int) $rows;
	}

	/**
	 * How many parts the started run has.
	 *
	 * @param int $post_id Post id.
	 * @param int $parts   Number of parts.
	 */
	public static function set_parts( $post_id, $parts ) {
		$run = self::get( $post_id );
		if ( $run ) {
			self::change( $post_id, $run, array( 'parts' => $parts ) + $run );
		}
	}

	/**
	 * May this visitor ask for a later part now?
	 *
	 * @param int    $post_id Post id.
	 * @param string $visitor Who asks.
	 * @param string $version Which text the post has now.
	 * @return bool
	 */
	public static function goes_on( $post_id, $visitor, $version ) {
		$run = self::get( $post_id );
		if ( ! $run || $run['until'] < time() || $run['visitor'] !== $visitor || $run['version'] !== $version ) {
			return false;
		}
		// Every part once, and once more after a failure.
		if ( $run['asked'] >= 2 * $run['parts'] ) {
			return false;
		}

		$next = array(
			'until' => time() + Part_Claim::TTL,
			'asked' => $run['asked'] + 1,
		) + $run;

		return self::change( $post_id, $run, $next );
	}

	/**
	 * A part is done, or failed: the run waits for its next request.
	 *
	 * @param int $post_id Post id.
	 */
	public static function wait( $post_id ) {
		$run = self::get( $post_id );
		if ( $run ) {
			self::change( $post_id, $run, array( 'until' => time() + self::GAP ) + $run );
		}
	}

	/**
	 * End the post's run.
	 *
	 * @param int $post_id Post id.
	 */
	public static function stop( $post_id ) {
		self::delete( $post_id, null );
	}

	/**
	 * Remove runs that were left a while ago.
	 */
	public static function remove_old() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- once a day.
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 500", $wpdb->esc_like( self::PREFIX ) . '%' ) );
		foreach ( (array) $names as $name ) {
			$post_id = (int) substr( (string) $name, strlen( self::PREFIX ) );
			$run     = self::get( $post_id );
			if ( $run && $run['until'] < time() ) {
				self::delete( $post_id, $run );
			}
		}
	}

	/**
	 * @param int $post_id Post id.
	 * @return array|null The run, and the stored row itself to compare with.
	 */
	private static function get( $post_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must read the row, not a cached copy.
		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::PREFIX . $post_id ) );
		if ( null === $value ) {
			return null;
		}
		$run = json_decode( (string) $value, true );

		return array( 'row' => (string) $value ) + ( is_array( $run ) ? $run : array() ) + array(
			'until'   => 0,
			'visitor' => '',
			'version' => '',
			'parts'   => 0,
			'asked'   => 0,
		);
	}

	/**
	 * Change the row only when nobody else changed it first.
	 *
	 * @param int   $post_id Post id.
	 * @param array $old     The run as it was read.
	 * @param array $new     The run to store.
	 * @return bool
	 */
	private static function change( $post_id, $old, $new ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- compare and change in one step.
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", self::pack( $new ), self::PREFIX . $post_id, $old['row'] ) );

		return 1 === (int) $rows;
	}

	/**
	 * @param int        $post_id Post id.
	 * @param array|null $run     Only this run, or null for whichever there is.
	 */
	private static function delete( $post_id, $run ) {
		global $wpdb;

		$where = array( 'option_name' => self::PREFIX . $post_id );
		if ( null !== $run ) {
			$where['option_value'] = $run['row'];
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the row was written directly, so it is removed the same way.
		$wpdb->delete( $wpdb->options, $where, '%s' );
	}

	/**
	 * The run as it is stored.
	 *
	 * @param array $run The run.
	 * @return string
	 */
	private static function pack( $run ) {
		return (string) wp_json_encode(
			array(
				'until'   => (int) $run['until'],
				'visitor' => (string) $run['visitor'],
				'version' => (string) $run['version'],
				'parts'   => (int) $run['parts'],
				'asked'   => (int) $run['asked'],
			)
		);
	}
}
