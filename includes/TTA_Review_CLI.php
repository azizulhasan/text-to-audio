<?php
/**
 * WP-CLI: see and test the review request and the wizard's AtlasMCP box.
 *
 * Commands:
 *   wp atlasvoice review status
 *   wp atlasvoice review reset
 *   wp atlasvoice test set <key> <value>
 *   wp atlasvoice test atlasmcp <missing|installed|active>
 *   wp atlasvoice test clear
 *
 * Forced values work only when wp-config.php defines ATLASVOICE_TEST_MODE as
 * true, so a value left behind can never change what a real site does.
 *
 * @package TTA
 */

namespace TTA;

defined( 'ABSPATH' ) || exit;

/**
 * The `wp atlasvoice review` and `wp atlasvoice test` commands.
 */
class TTA_Review_CLI {

	/**
	 * Add the commands when WP-CLI runs.
	 */
	public static function register() {
		if ( ! defined( 'WP_CLI' ) || ! \WP_CLI ) {
			return;
		}
		\WP_CLI::add_command( 'atlasvoice review', array( __CLASS__, 'review' ) );
		\WP_CLI::add_command( 'atlasvoice test', array( __CLASS__, 'test' ) );
	}

	/**
	 * Show or reset the review request.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : status | reset
	 *
	 * @param array $args Command arguments.
	 */
	public static function review( $args ) {
		$action = isset( $args[0] ) ? $args[0] : 'status';

		if ( 'reset' === $action ) {
			delete_option( TTA_Review_Prompt::OPTION );
			delete_option( 'tta_review_notice_next_show_time' );
			delete_option( 'tta_reshow_review' );
			delete_metadata( 'user', 0, 'tta_dismiss_review', '', true );
			delete_metadata( 'user', 0, 'tta_review_notice_dismissed', '', true );
			\WP_CLI::success( 'Review request reset: counters, answers and snoozes cleared.' );
			return;
		}

		$signals = TTA_Review_Prompt::signals( (int) get_option( 'tta_total_plays_counter', 0 ) );
		$result  = TTA_Review_Prompt::evaluate( $signals );

		$rows = array();
		foreach ( $signals as $key => $value ) {
			$rows[] = array(
				'item'  => 'signal: ' . $key,
				'value' => is_bool( $value ) ? ( $value ? 'yes' : 'no' ) : (string) ( is_float( $value ) ? round( $value, 1 ) : $value ),
			);
		}
		foreach ( $result['checks'] as $key => $pass ) {
			$rows[] = array(
				'item'  => 'check: ' . $key,
				'value' => $pass ? 'PASS' : 'fail',
			);
		}
		$rows[] = array(
			'item'  => 'proof',
			'value' => $result['proof'] . ' ' . $result['count'],
		);
		$rows[] = array(
			'item'  => 'test mode',
			'value' => ( defined( 'ATLASVOICE_TEST_MODE' ) && ATLASVOICE_TEST_MODE ) ? 'on' : 'off',
		);
		$rows[] = array(
			'item'  => 'DUE',
			'value' => $result['due'] ? 'YES (shown on Dashboard, Plugins, AtlasVoice)' : 'no',
		);

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'item', 'value' ) );
	}

	/**
	 * Force values for testing.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : set | atlasmcp | clear
	 *
	 * [<key>]
	 * : For set: a review signal (days_active, live_days, plays, analytics_on,
	 *   audio_posts, play_days, failed_recently, usage_out, paused, pro,
	 *   wizard_done, asks, done, snoozed). For atlasmcp: missing | installed | active.
	 *
	 * [<value>]
	 * : For set: a number, or true / false.
	 *
	 * @param array $args Command arguments.
	 */
	public static function test( $args ) {
		$action = isset( $args[0] ) ? $args[0] : '';
		$all    = get_option( TTA_Review_Prompt::TEST_OPTION, array() );
		$all    = is_array( $all ) ? $all : array();

		if ( ! defined( 'ATLASVOICE_TEST_MODE' ) || ! ATLASVOICE_TEST_MODE ) {
			\WP_CLI::warning( "Test mode is off: add define( 'ATLASVOICE_TEST_MODE', true ); to wp-config.php, or forced values are ignored." );
		}

		if ( 'clear' === $action ) {
			delete_option( TTA_Review_Prompt::TEST_OPTION );
			\WP_CLI::success( 'All forced test values removed.' );
			return;
		}

		if ( 'atlasmcp' === $action ) {
			$status = isset( $args[1] ) ? $args[1] : '';
			if ( ! in_array( $status, array( 'missing', 'installed', 'active' ), true ) ) {
				\WP_CLI::error( 'Use: wp atlasvoice test atlasmcp <missing|installed|active>' );
			}
			$all['atlasmcp'] = array( 'status' => $status );
			update_option( TTA_Review_Prompt::TEST_OPTION, $all, false );
			\WP_CLI::success( "The wizard now treats AtlasMCP as {$status}." );
			return;
		}

		if ( 'set' === $action ) {
			$key   = isset( $args[1] ) ? $args[1] : '';
			$value = isset( $args[2] ) ? $args[2] : '';
			if ( ! array_key_exists( $key, TTA_Review_Prompt::empty_signals() ) ) {
				\WP_CLI::error( 'Unknown signal. Known: ' . implode( ', ', array_keys( TTA_Review_Prompt::empty_signals() ) ) );
			}
			if ( in_array( strtolower( $value ), array( 'true', 'yes', 'on' ), true ) ) {
				$value = true;
			} elseif ( in_array( strtolower( $value ), array( 'false', 'no', 'off' ), true ) ) {
				$value = false;
			} else {
				$value = (float) $value;
			}
			$all['review']         = isset( $all['review'] ) && is_array( $all['review'] ) ? $all['review'] : array();
			$all['review'][ $key ] = $value;
			update_option( TTA_Review_Prompt::TEST_OPTION, $all, false );
			\WP_CLI::success( "Forced {$key} = " . wp_json_encode( $value ) );
			return;
		}

		\WP_CLI::error( 'Use: wp atlasvoice test set <key> <value> | atlasmcp <status> | clear' );
	}
}
