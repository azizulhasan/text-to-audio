<?php
/**
 * When to ask for a WordPress.org review.
 *
 * We ask only on a live site where AtlasVoice clearly works, right after a
 * success and never after an error. The rules are a pure function
 * (evaluate()) so they are unit tested; the rest records the few events the
 * rules need, in one option that is not autoloaded.
 *
 * @package TTA
 */

namespace TTA;

defined( 'ABSPATH' ) || exit;

/**
 * Review-request rules and the events they need.
 */
class TTA_Review_Prompt {

	const OPTION = 'tta_review_usage';

	/** Test overrides: used only when the site defines ATLASVOICE_TEST_MODE. */
	const TEST_OPTION = 'tta_test_overrides';

	const MIN_DAYS_ACTIVE = 7;
	const MIN_LIVE_DAYS   = 3;
	const MAX_ASKS        = 3;
	const SNOOZE_DAYS     = 30;
	const HEALTH_HOURS    = 48;

	/**
	 * The proof needed for ask 1, 2 and 3. Each later ask needs a bigger number,
	 * so the message always has something new to celebrate.
	 */
	const MILESTONES = array(
		'plays'      => array( 50, 250, 1000 ),
		'audio'      => array( 3, 15, 50 ),
		'admin_play' => array( 2, 5, 10 ),
	);

	/** How many post ids we remember to count distinct posts with audio. */
	const MAX_AUDIO_IDS = 200;

	/** How many distinct days of admin plays we remember. */
	const MAX_PLAY_DAYS = 12;

	/**
	 * Listen for the events the rules need.
	 */
	public static function init() {
		add_action( 'atlasvoice_mode_changed', array( __CLASS__, 'record_mode' ) );
		add_action( 'atlasvoice_final_mp3_written', array( __CLASS__, 'record_audio' ), 10, 3 );
		add_action( 'atlasvoice_audio_failed', array( __CLASS__, 'record_failure' ) );
	}

	// ---------------------------------------------------------------------
	// The rules (pure)
	// ---------------------------------------------------------------------

	/**
	 * Decide whether to ask now.
	 *
	 * @param array $s Signals: days_active, live_days, analytics_on, plays,
	 *                 audio_posts, play_days, failed_recently, usage_out,
	 *                 paused, pro, wizard_done, asks, done, snoozed.
	 * @return array { due: bool, checks: array<string,bool>, proof: string, count: int }
	 */
	public static function evaluate( array $s ) {
		$s = array_merge( self::empty_signals(), $s );

		$ask_index = min( (int) $s['asks'], self::MAX_ASKS - 1 );
		$proof     = '';
		$count     = 0;
		foreach ( self::proofs( $s ) as $name => $value ) {
			if ( $value >= self::MILESTONES[ $name ][ $ask_index ] ) {
				$proof = $name;
				$count = (int) $value;
				break;
			}
		}

		$checks = array(
			'not_answered'   => ! $s['done'],
			'asks_left'      => (int) $s['asks'] < self::MAX_ASKS,
			'not_snoozed'    => ! $s['snoozed'],
			'free_site'      => ! $s['pro'],
			'days_active'    => (float) $s['days_active'] >= self::MIN_DAYS_ACTIVE,
			'setup_done'     => $s['wizard_done'] || (float) $s['days_active'] >= 14,
			'live_mode'      => (float) $s['live_days'] >= self::MIN_LIVE_DAYS,
			'proof_of_use'   => '' !== $proof,
			'no_recent_fail' => ! $s['failed_recently'],
			'allowance_left' => ! $s['usage_out'],
			'service_ok'     => ! $s['paused'],
		);

		return array(
			'due'    => ! in_array( false, $checks, true ),
			'checks' => $checks,
			'proof'  => $proof,
			'count'  => $count,
		);
	}

	/**
	 * Proof values in the order we prefer to quote them. Plays count only when
	 * analytics is on, because that is the only time plays are recorded.
	 *
	 * @param array $s Signals.
	 * @return array
	 */
	private static function proofs( array $s ) {
		return array(
			'plays'      => $s['analytics_on'] ? (int) $s['plays'] : 0,
			'audio'      => (int) $s['audio_posts'],
			'admin_play' => (int) $s['play_days'],
		);
	}

	/**
	 * Every signal with a value that never asks.
	 *
	 * @return array
	 */
	public static function empty_signals() {
		return array(
			'days_active'     => 0,
			'live_days'       => 0,
			'analytics_on'    => false,
			'plays'           => 0,
			'audio_posts'     => 0,
			'play_days'       => 0,
			'failed_recently' => false,
			'usage_out'       => false,
			'paused'          => false,
			'pro'             => false,
			'wizard_done'     => false,
			'asks'            => 0,
			'done'            => false,
			'snoozed'         => false,
		);
	}

	/**
	 * Stored state, with defaults.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array_merge(
			array(
				'live_since'   => 0,
				'audio_ids'    => array(),
				'audio_posts'  => 0,
				'play_days'    => array(),
				'last_failure' => 0,
				'asks'         => 0,
				'open'         => false,
				'snooze_until' => 0,
				'done'         => false,
			),
			$state
		);
	}

	/**
	 * Save the state (not autoloaded).
	 *
	 * @param array $state State.
	 */
	private static function save( array $state ) {
		update_option( self::OPTION, $state, false );
	}

	/**
	 * Remember when the site went live; going back to staging resets it.
	 *
	 * @param string $mode New mode.
	 */
	public static function record_mode( $mode ) {
		$state               = self::state();
		$state['live_since'] = 'production' === $mode ? time() : 0;
		self::save( $state );
	}

	/**
	 * A post got its audio file: one success. Counted once per post.
	 *
	 * @param string $file    File path (unused).
	 * @param string $url     File URL (unused).
	 * @param int    $post_id Post ID.
	 */
	public static function record_audio( $file = '', $url = '', $post_id = 0 ) {
		$state = self::state();
		if ( $state['done'] ) {
			return;
		}
		$post_id = (int) $post_id;
		if ( $post_id && ! in_array( $post_id, $state['audio_ids'], true ) ) {
			$state['audio_ids'][] = $post_id;
			$state['audio_ids']   = array_slice( $state['audio_ids'], -self::MAX_AUDIO_IDS );
			++$state['audio_posts'];
			self::save( $state );
		}
	}

	/** Audio could not be made: no ask for the next 48 hours. */
	public static function record_failure() {
		$state                 = self::state();
		$state['last_failure'] = time();
		self::save( $state );
	}

	/** An admin heard a full play. Counted once per day. */
	public static function record_admin_play() {
		$state = self::state();
		$today = gmdate( 'Y-m-d' );
		if ( $state['done'] || in_array( $today, $state['play_days'], true ) ) {
			return false;
		}
		$state['play_days'][] = $today;
		$state['play_days']   = array_slice( $state['play_days'], -self::MAX_PLAY_DAYS );
		self::save( $state );
		return true;
	}

	/** The notice is on screen: one ask, counted once until it is answered. */
	public static function mark_shown() {
		$state = self::state();
		if ( $state['open'] ) {
			return;
		}
		$state['open'] = true;
		++$state['asks'];
		self::save( $state );
	}

	/**
	 * The admin answered. "later" and "help" wait 30 days; the rest stop it.
	 *
	 * @param string $answer given | done | never | later | help.
	 */
	public static function answer( $answer ) {
		$state         = self::state();
		$state['open'] = false;
		if ( in_array( $answer, array( 'given', 'done', 'never' ), true ) ) {
			$state['done'] = true;
			// Nothing more is counted once they answered.
			$state['audio_ids'] = array();
		} else {
			$state['snooze_until'] = time() + DAY_IN_SECONDS * self::SNOOZE_DAYS;
		}
		self::save( $state );
	}

	/**
	 * Read the signals from the site.
	 *
	 * @param int $total_plays Plays recorded by analytics (already cached by the caller).
	 * @return array Signals for evaluate().
	 */
	public static function signals( $total_plays = 0 ) {
		$state = self::state();
		$now   = time();

		$activated_at = (int) get_option( 'tta_activated_at', 0 );
		$live         = class_exists( '\TTA\AtlasVoice\Mode' ) ? \TTA\AtlasVoice\Mode::is_production() : false;

		// Sites that were already live before this release have no date yet:
		// they count from activation, so they are not made to wait again.
		if ( $live && ! $state['live_since'] ) {
			$state['live_since'] = $activated_at ? $activated_at : $now;
			self::save( $state );
		}

		$analytics = get_option( 'tta_analytics_settings', array() );
		$analytics = is_object( $analytics ) ? (array) $analytics : (array) $analytics;

		$usage_out = false;
		$paused    = false;
		if ( class_exists( '\TTA\TTA_AtlasVoice_Service' ) ) {
			$usage     = TTA_AtlasVoice_Service::usage_summary();
			$usage_out = isset( $usage['band'] ) && 'out' === $usage['band'];
			$paused    = method_exists( TTA_AtlasVoice_Service::class, 'pause_reason' ) && '' !== TTA_AtlasVoice_Service::pause_reason();
		}

		$signals = array(
			'days_active'     => $activated_at ? ( $now - $activated_at ) / DAY_IN_SECONDS : 0,
			'live_days'       => ( $live && $state['live_since'] ) ? ( $now - (int) $state['live_since'] ) / DAY_IN_SECONDS : 0,
			'analytics_on'    => ! empty( $analytics['tts_enable_analytics'] ),
			'plays'           => (int) $total_plays,
			'audio_posts'     => (int) $state['audio_posts'],
			'play_days'       => count( (array) $state['play_days'] ),
			'failed_recently' => $state['last_failure'] && ( $now - (int) $state['last_failure'] ) < HOUR_IN_SECONDS * self::HEALTH_HOURS,
			'usage_out'       => $usage_out,
			'paused'          => $paused,
			'pro'             => TTA_Helper::is_atlasvoice_addon_functional(),
			'wizard_done'     => (bool) get_option( 'tta_onboarding_completed', false ),
			'asks'            => (int) $state['asks'] - ( $state['open'] ? 1 : 0 ),
			'done'            => (bool) $state['done'],
			'snoozed'         => $now < (int) $state['snooze_until'],
		);

		return array_merge( $signals, self::test_overrides( 'review' ) );
	}

	/** Should the player tell us when an admin heard a full play? */
	public static function wants_play_signal() {
		if ( ! is_user_logged_in() || ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		$state = self::state();
		return ! $state['done'] && ! TTA_Helper::is_atlasvoice_addon_functional();
	}

	// ---------------------------------------------------------------------
	// Test mode
	// ---------------------------------------------------------------------

	/**
	 * Values a tester forced with `wp atlasvoice test`. Ignored unless
	 * wp-config.php defines ATLASVOICE_TEST_MODE as true, so a value left in the
	 * database can never change what a real site does.
	 *
	 * @param string $group review | atlasmcp.
	 * @return array
	 */
	public static function test_overrides( $group ) {
		if ( ! defined( 'ATLASVOICE_TEST_MODE' ) || ! ATLASVOICE_TEST_MODE ) {
			return array();
		}
		$all = get_option( self::TEST_OPTION, array() );
		return ( is_array( $all ) && isset( $all[ $group ] ) && is_array( $all[ $group ] ) ) ? $all[ $group ] : array();
	}
}
