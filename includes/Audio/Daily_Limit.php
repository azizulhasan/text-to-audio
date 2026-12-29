<?php

namespace TTA\Audio;

defined( 'ABSPATH' ) || exit;

/**
 * Counts how much visitors started today, per visitor and for the whole site.
 *
 * Each counter is one row of the options table, raised by one SQL statement that
 * also checks the limit, so two requests at the same moment cannot both take the
 * last place. Yesterday's rows are removed with the first count of a day.
 */
class Daily_Limit {

	/** Option name prefix; then the day and "site" or a hash of the visitor. */
	const PREFIX = '_atlasvoice_visitor_day_';

	/** New MP3s one visitor may start in a day. */
	const PER_VISITOR = 10;

	/** New MP3s all visitors together may start in a day. */
	const PER_SITE = 50;

	/** Characters all visitors together may have made into audio in a day: what voice providers bill. */
	const PER_SITE_CHARACTERS = 300000;

	/**
	 * Count one more MP3, when both limits allow it.
	 *
	 * @param string $visitor From visitor().
	 * @return bool False: a limit is reached and nothing was counted.
	 */
	public static function take( $visitor ) {
		/**
		 * New MP3s one visitor may start in a day.
		 *
		 * @param int $limit 0 lets no visitor start one.
		 */
		$per_visitor = (int) apply_filters( 'atlasvoice_visitor_daily_limit', self::PER_VISITOR );

		/**
		 * New MP3s all visitors together may start in a day.
		 *
		 * @param int $limit 0 lets no visitor start one.
		 */
		$per_site = (int) apply_filters( 'atlasvoice_visitors_site_daily_limit', self::PER_SITE );

		// The site first: once it is at its limit, no rows of new visitors are added.
		if ( ! self::add( 'site', $per_site ) ) {
			return false;
		}
		if ( ! self::add( $visitor, $per_visitor ) ) {
			self::give_back( 'site' );

			return false;
		}

		return true;
	}

	/**
	 * Count the characters of an MP3 a visitor starts, when the site's limit allows them.
	 *
	 * @param int $characters Length of the whole text.
	 * @return bool False: the limit is reached and nothing was counted.
	 */
	public static function take_characters( $characters ) {
		/**
		 * Characters all visitors together may have made into audio in a day.
		 *
		 * @param int $limit 0 lets no visitor start audio.
		 */
		$limit = (int) apply_filters( 'atlasvoice_visitors_site_daily_characters', self::PER_SITE_CHARACTERS );

		return self::add( 'characters', $limit, max( 1, (int) $characters ) );
	}

	/**
	 * Nothing was made after all.
	 *
	 * @param string $who "site" or a visitor.
	 */
	public static function give_back( $who ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a counter must change in one step.
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value - 1 WHERE option_name = %s AND option_value + 0 > 0", self::name( $who ) ) );
	}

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

		return 'v' . substr( wp_hash( 'atlasvoice_visitor|' . self::day() . '|' . $address ), 0, 20 );
	}

	/**
	 * Raise a counter unless it is at its limit.
	 *
	 * @param string $who   "site", "characters" or a visitor.
	 * @param int    $limit Limit.
	 * @param int    $by    How much to add.
	 * @return bool
	 */
	private static function add( $who, $limit, $by = 1 ) {
		global $wpdb;

		if ( $limit < 1 ) {
			return false;
		}

		$name = self::name( $who );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- add_option() is not atomic.
		$new = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'no')", $name ) );
		if ( 'site' === $who && 1 === (int) $new ) {
			self::remove_old_days();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- count and check in one step.
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + %d WHERE option_name = %s AND option_value + %d <= %d", $by, $name, $by, $limit ) );

		return 1 === (int) $rows;
	}

	/**
	 * Remove the counters of earlier days, and runs nobody finished.
	 */
	private static function remove_old_days() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- once a day.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name NOT LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%', $wpdb->esc_like( self::PREFIX . self::day() . '_' ) . '%' ) );
		Visitor_Run::remove_old();
	}

	/**
	 * @param string $who "site" or a visitor.
	 * @return string
	 */
	private static function name( $who ) {
		return self::PREFIX . self::day() . '_' . $who;
	}

	/**
	 * Today, in the site's own time zone.
	 *
	 * @return string
	 */
	private static function day() {
		return wp_date( 'Ymd' );
	}
}
