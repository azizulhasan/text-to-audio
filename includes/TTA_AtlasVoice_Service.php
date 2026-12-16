<?php

namespace TTA;

defined( 'ABSPATH' ) || exit;

/**
 * TTS-314: the AtlasVoice speech service (API v1) for player 3, AtlasVoice TTS.
 *
 * Player 3 reads posts with the Google Translate voice through our own service.
 * The service needs a free site key, which the site owner requests from the
 * Listening screen by ticking the consent box (wp.org Guideline 7: nothing is
 * sent before that). The service meters a monthly character allowance per site
 * and lifts it for Premium; the plugin never locks anything itself.
 *
 * One reuse surface for the free/Pro boundary: Pro calls attach_license() and
 * the generation handler rather than keeping its own copies.
 */
class TTA_AtlasVoice_Service {

	const OPTION = 'tta_atlasvoice_service';

	/** Player id served by this service. */
	const PLAYER_ID = 3;

	/** Per-request limit the service enforces; batches stay well under it. */
	const MAX_BATCH_CHARS = 5000;

	/**
	 * Characters a month on the free plan, per AtlasVoice account (one email),
	 * shared by every site connected with it. Owner decision 2026-12-04.
	 * The screens always show this number for the free plan (TTS-413).
	 */
	const FREE_MONTHLY_CHARS = 50000;

	/**
	 * TTS-385: answers after which the service cannot make new audio for a
	 * while, and for how long (seconds) visitors get the fallback player before
	 * the next try. Plan answers wait longer than a busy or unreachable service.
	 */
	const PAUSE_SECONDS = array(
		'engine_not_in_plan'  => 3600,
		'quota_exceeded'      => 3600,
		'engine_failed'       => 300,
		'server_busy'         => 120,
		'synthesis_failed'    => 300,
		'service_unreachable' => 300,
	);

	/**
	 * Base URL of the speech service, without a trailing slash.
	 *
	 * @return string
	 */
	public static function base_url() {
		// Always the live service, unless a developer names another one in
		// wp-config.php (e.g. http://localhost:4000). Never guessed from the
		// environment: customers test on local servers (Local by Flywheel marks
		// sites 'local') and turn on debugging, and must still reach the service.
		if ( defined( 'TTA_ATLASVOICE_SERVICE_URL' ) ) {
			$url = TTA_ATLASVOICE_SERVICE_URL;
		} else {
			// TTS-314: the AtlasVoice API's production home (was gtts.atlasaidev.com).
			$url = 'https://api.atlasvoice.cloud';
		}

		/**
		 * Speech service base URL for player 3.
		 *
		 * @param string $url
		 */
		return untrailingslashit( (string) apply_filters( 'atlasvoice_service_url', $url ) );
	}

	/**
	 * The customer dashboard (sites, keys, usage), without a trailing slash.
	 * In production it has its own subdomain; a local service serves it under
	 * /app.
	 *
	 * @return string
	 */
	public static function dashboard_url() {
		if ( defined( 'TTA_ATLASVOICE_DASHBOARD_URL' ) ) {
			$url = TTA_ATLASVOICE_DASHBOARD_URL;
		} elseif ( defined( 'TTA_ATLASVOICE_SERVICE_URL' ) ) {
			// A developer's own service serves the dashboard under /app.
			$url = self::base_url() . '/app';
		} else {
			$url = 'https://app.atlasvoice.cloud';
		}

		/**
		 * AtlasVoice dashboard URL (the "Manage your sites" link).
		 *
		 * @param string $url
		 */
		return untrailingslashit( (string) apply_filters( 'atlasvoice_dashboard_url', $url ) );
	}

	/**
	 * Where player 3 stores its MP3s: uploads/TTA/gtts/.
	 *
	 * Files made by Pro before TTS-314 stay in uploads/TTA_Pro/gtts/ and keep
	 * playing from their stored URLs; they are never moved.
	 *
	 * @return string Absolute path with a trailing slash.
	 */
	public static function audio_dir() {
		$upload = wp_upload_dir( null, false );

		return trailingslashit( $upload['basedir'] ) . 'TTA/gtts/';
	}

	/**
	 * @return string URL with a trailing slash.
	 */
	public static function audio_dir_url() {
		$upload = wp_upload_dir( null, false );

		return trailingslashit( set_url_scheme( $upload['baseurl'] ) ) . 'TTA/gtts/';
	}

	// ------------------------------------------------------------------ state

	/**
	 * @return array
	 */
	private static function get() {
		$state = get_option( self::OPTION, array() );

		return wp_parse_args( is_array( $state ) ? $state : array(), array(
			'consent'         => false,
			'api_key'         => '',
			'key_prefix'      => '',
			'email'           => '',
			'project_id'      => 0,
			'plan'            => '',
			'usage'           => array(),
			'usage_at'        => 0,
			'exhausted_until' => 0,
			'license_attached' => false,
			// TTS-314: the email already has an account, so its owner must approve this site.
			'pending_approval' => false,
			// Set when the service refused the Pro licence because all its seats are in use.
			'license_seats_full' => false,
			// TTS-353: Freemius does not list the licence as activated on this site,
			// so the service keeps it Free until the licence is activated here.
			'license_not_on_site' => false,
			// The service refused the key (revoked or rejected in the dashboard):
			// the site was disconnected and Listening says why.
			'key_revoked' => false,
			// TTS-385: the service cannot make new audio until this time, and why.
			'paused_until'  => 0,
			'paused_reason' => '',
		) );
	}

	/**
	 * @param array $changes
	 */
	private static function put( array $changes ) {
		update_option( self::OPTION, array_merge( self::get(), $changes ), false );
	}

	/**
	 * Has the site owner agreed to use the service, and does the site have a key?
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$state = self::get();

		return $state['consent'] && '' !== $state['api_key'];
	}

	/**
	 * Can player 3 make audio for visitors right now? Not before the owner
	 * connects (unless an extension connects on the first play, as Pro does),
	 * and not while the connection waits for the account owner's approval.
	 * A used-up allowance is not included: it ends by itself, and posts that
	 * already have audio keep playing it.
	 *
	 * @return bool
	 */
	public static function can_serve_visitors() {
		if ( self::is_connected() ) {
			return ! self::get()['pending_approval'];
		}

		return (bool) apply_filters( 'atlasvoice_service_auto_connect', false );
	}

	/**
	 * While a connection waits for approval, ask the service again on an admin
	 * page view (at most every 15 minutes): the owner may have approved it from
	 * the email, and visitors get player 3 back without opening Listening.
	 */
	public static function maybe_recheck_approval() {
		if ( ! self::is_connected() || ! self::get()['pending_approval'] || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( get_transient( 'atlasvoice_approval_recheck' ) ) {
			return;
		}
		set_transient( 'atlasvoice_approval_recheck', 1, 15 * MINUTE_IN_SECONDS );
		self::refresh_usage();
	}

	/**
	 * Headers that identify this site to AtlasVoice services: its key and the
	 * client. For other AtlasVoice engines the site calls itself (Pro's player 7
	 * service checks the key with the AtlasVoice service before making audio).
	 * Server-side only; never output them.
	 *
	 * @return array Empty when the site is not connected.
	 */
	public static function auth_headers() {
		if ( ! self::is_connected() ) {
			return array();
		}

		return array(
			'Authorization'       => 'Bearer ' . self::get()['api_key'],
			'X-AtlasVoice-Client' => 'wordpress/' . ( defined( 'TEXT_TO_AUDIO_VERSION' ) ? TEXT_TO_AUDIO_VERSION : '0' ),
		);
	}

	/**
	 * Let another AtlasVoice engine report an error code from the service, so a
	 * revoked key or a pending approval is handled the same way everywhere.
	 *
	 * @param string $code Error code from the service.
	 */
	public static function note_error( $code ) {
		self::note_key_error( (string) $code );
		self::note_pause( (string) $code );
	}

	/**
	 * TTS-385: another AtlasVoice engine made audio, so the service works again.
	 */
	public static function note_success() {
		if ( self::get()['paused_until'] ) {
			self::put( array( 'paused_until' => 0, 'paused_reason' => '' ) );
		}
	}

	/**
	 * TTS-385: why the service cannot make new audio right now, or '' when it can.
	 * Read from saved options only (never a remote call). Posts that already
	 * have audio keep playing it whatever this says.
	 *
	 * @return string approval_required|quota_exceeded|engine_not_in_plan|engine_failed|server_busy|synthesis_failed|service_unreachable, or ''.
	 */
	public static function pause_reason() {
		if ( ! self::is_connected() ) {
			return '';
		}
		if ( self::is_pending_approval() ) {
			return 'approval_required';
		}
		if ( self::is_exhausted() ) {
			return 'quota_exceeded';
		}
		$state = self::get();

		return (int) $state['paused_until'] > time() ? (string) $state['paused_reason'] : '';
	}

	/**
	 * TTS-266: can this Cloud player make audio on the plan the service last
	 * reported? Read from saved options only (never a remote call), so visitors
	 * get the fallback player on the first page view, not after a refusal.
	 *
	 * @param int $player_id
	 * @return string '' (allowed, or the player works on every plan), engine_not_in_plan
	 *                (the reported plan lacks it) or plan_unconfirmed (no plan reported yet).
	 */
	public static function plan_reason( $player_id ) {
		/**
		 * The plan a Cloud player needs: '' for every plan (player 3), e.g.
		 * 'premium' for Pro's player 7.
		 *
		 * @param string $plan      Default ''.
		 * @param int    $player_id
		 */
		$needed = (string) apply_filters( 'atlasvoice_cloud_player_plan', '', (int) $player_id );
		if ( '' === $needed ) {
			return '';
		}

		$plan = self::is_connected() ? (string) self::get()['plan'] : '';
		if ( '' === $plan ) {
			return 'plan_unconfirmed';
		}

		return $needed === $plan ? '' : 'engine_not_in_plan';
	}

	/**
	 * When the current pause ends (a timestamp), 0 when there is none.
	 *
	 * @return int
	 */
	public static function paused_until() {
		if ( self::is_exhausted() ) {
			return (int) self::get()['exhausted_until'];
		}

		return '' !== self::pause_reason() ? (int) self::get()['paused_until'] : 0;
	}

	/**
	 * @param string $code Error code from the service (or this plugin's own).
	 */
	private static function note_pause( $code ) {
		if ( ! isset( self::PAUSE_SECONDS[ $code ] ) ) {
			return;
		}
		self::put( array(
			'paused_until'  => time() + (int) self::PAUSE_SECONDS[ $code ],
			'paused_reason' => $code,
		) );
	}

	/**
	 * Is the monthly allowance known to be used up right now?
	 *
	 * @return bool
	 */
	public static function is_exhausted() {
		return self::get()['exhausted_until'] > time();
	}

	/**
	 * Does the site owner still have to confirm the connection from their email?
	 *
	 * @return bool
	 */
	public static function is_pending_approval() {
		return self::is_connected() && (bool) self::get()['pending_approval'];
	}

	/**
	 * TTS-320: where the site stands with its monthly allowance, read from the
	 * saved usage (never a remote call, so admin screens never wait on the
	 * service). 'covered' = no monthly limit (Premium).
	 *
	 * @return string none|covered|ok|heads|low|out
	 */
	public static function usage_band() {
		$state = self::get();
		$usage = $state['usage'];

		if ( ! self::is_connected() || $state['pending_approval'] || ! is_array( $usage ) || ! array_key_exists( 'chars_limit', $usage ) ) {
			return 'none';
		}
		if ( null === $usage['chars_limit'] ) {
			return 'covered';
		}

		$limit = (int) self::shown_limit( $usage );
		if ( $limit <= 0 ) {
			return 'none';
		}

		$share = ( isset( $usage['chars_used'] ) ? (int) $usage['chars_used'] : 0 ) / $limit;

		if ( $share >= 1 || self::is_exhausted() ) {
			return 'out';
		}
		if ( $share >= 0.95 ) {
			return 'low';
		}
		if ( $share >= 0.8 ) {
			return 'heads';
		}

		return 'ok';
	}

	/**
	 * The free plan's monthly characters, the one number every screen, notice
	 * and wizard step shows.
	 *
	 * TTS-413: always the plugin's own number (owner decision 2026-12-04). The
	 * service's free plan still answers 100,000, which the screens showed.
	 *
	 * @return int
	 */
	public static function free_monthly_chars() {
		/**
		 * Characters a month on AtlasVoice TTS's free plan, per account.
		 *
		 * @param int $chars
		 */
		return max( 1, (int) apply_filters( 'atlasvoice_free_monthly_chars', self::FREE_MONTHLY_CHARS ) );
	}

	/**
	 * TTS-413: the monthly limit the screens show. The free plan shows
	 * free_monthly_chars(); other plans show the service's limit, and null
	 * (no monthly limit) stays null.
	 *
	 * @param array $usage Saved usage from the service.
	 * @return int|null
	 */
	private static function shown_limit( $usage ) {
		if ( ! is_array( $usage ) || ! array_key_exists( 'chars_limit', $usage ) || null === $usage['chars_limit'] ) {
			return null;
		}
		if ( isset( $usage['plan'] ) && 'free' === (string) $usage['plan'] ) {
			return self::free_monthly_chars();
		}

		return (int) $usage['chars_limit'];
	}

	/**
	 * TTS-320: the saved usage as the screens and notices show it.
	 *
	 * @return array{band:string, used:int, limit:int|null, left:int|null, resets_at:int, cycle:string, run_out:int}
	 */
	public static function usage_summary() {
		$usage  = self::get()['usage'];
		$usage  = is_array( $usage ) ? $usage : array();
		$limit  = self::shown_limit( $usage );
		$used   = isset( $usage['chars_used'] ) ? (int) $usage['chars_used'] : 0;
		$resets = ! empty( $usage['resets_at'] ) ? (int) strtotime( (string) $usage['resets_at'] ) : 0;

		return array(
			'band'      => self::usage_band(),
			'used'      => $used,
			'limit'     => $limit,
			'left'      => null === $limit ? null : max( 0, $limit - $used ),
			'resets_at' => $resets,
			// One key per allowance month: a dismissed warning comes back next month.
			'cycle'     => $resets ? gmdate( 'Ymd', $resets ) : '',
			'run_out'   => self::run_out_estimate( $used, $limit, $resets ),
		);
	}

	/**
	 * When the allowance runs out at this month's pace; 0 when it lasts until
	 * the reset (or there is nothing to go on).
	 *
	 * @param int      $used
	 * @param int|null $limit
	 * @param int      $resets Unix time of the next reset.
	 * @return int Unix time.
	 */
	private static function run_out_estimate( $used, $limit, $resets ) {
		if ( null === $limit || $used <= 0 || ! $resets || $used >= $limit ) {
			return 0;
		}

		// The allowance runs by calendar month: this one started a month before the reset.
		$start   = (int) strtotime( '-1 month', $resets );
		$elapsed = max( 0.5, ( time() - $start ) / DAY_IN_SECONDS );
		$per_day = $used / $elapsed;
		$when    = (int) ( time() + ( ( $limit - $used ) / $per_day ) * DAY_IN_SECONDS );

		return $when < $resets ? $when : 0;
	}

	/**
	 * TTS-320: the one upgrade button every allowance prompt shows.
	 *
	 * @return array{text:string, url:string}
	 */
	public static function upgrade_cta() {
		$state = self::get();

		if ( $state['license_not_on_site'] ) {
			// TTS-353: a paying customer whose licence is not activated here needs to
			// activate it, not buy again. Pro supplies the link to its Account page.
			$cta = array(
				'text' => __( 'Activate your licence here', 'text-to-audio' ),
				'url'  => '',
			);
		} elseif ( $state['license_seats_full'] ) {
			// A Pro customer whose licence covers other sites needs a seat, not Pro.
			$cta = array(
				'text' => __( 'Add this site to your licence', 'text-to-audio' ),
				'url'  => TTA_Helper::get_pro_url( 'admin', 'atlasvoice_tts_seats', 'pricing' ),
			);
		} else {
			$cta = array(
				'text' => __( 'Go unlimited with Pro', 'text-to-audio' ),
				'url'  => TTA_Helper::get_pro_url( 'admin', 'atlasvoice_tts_allowance', 'pricing' ),
			);
		}

		/**
		 * The upgrade button shown with the AtlasVoice TTS allowance warnings.
		 *
		 * @param array $cta {text, url}
		 */
		$cta = apply_filters( 'atlasvoice_upgrade_cta', $cta );

		return array(
			'text' => isset( $cta['text'] ) ? (string) $cta['text'] : '',
			'url'  => isset( $cta['url'] ) ? esc_url_raw( (string) $cta['url'] ) : '',
		);
	}

	/**
	 * TTS-320: what the dashboard, the wizard and the widget show, from saved
	 * options only.
	 *
	 * @return array
	 */
	public static function dashboard_summary() {
		return array(
			'connected'    => self::is_connected(),
			'pending'      => self::is_pending_approval(),
			'playerId'     => (int) get_player_id(),
			'usage'        => self::usage_summary(),
			'freeChars'    => self::free_monthly_chars(),
			'cta'          => self::upgrade_cta(),
			'seatsFull'    => (bool) self::get()['license_seats_full'],
			'licenseNotOnSite' => self::license_not_on_site(),
			'pausedReason' => self::pause_reason(),
			'pausedUntil'  => self::paused_until(),
			'termsUrl'     => 'https://atlasaidev.com/terms-and-conditions/',
			'privacyUrl'   => 'https://atlasaidev.com/privacy-policy/',
		);
	}

	/**
	 * Count characters the service just billed, so warnings stay current
	 * between usage refreshes. The service counts the whole account; the next
	 * refresh (Listening, or ten minutes) replaces this estimate.
	 *
	 * @param int $chars
	 */
	private static function add_usage( $chars ) {
		$usage = self::get()['usage'];
		if ( $chars <= 0 || ! is_array( $usage ) || ! isset( $usage['chars_used'] ) ) {
			return;
		}

		$usage['chars_used'] = (int) $usage['chars_used'] + $chars;
		if ( isset( $usage['chars_remaining'] ) && null !== $usage['chars_remaining'] ) {
			$usage['chars_remaining'] = max( 0, (int) $usage['chars_remaining'] - $chars );
		}

		self::put( array( 'usage' => $usage ) );
	}

	/**
	 * What the Listening screen shows. Never includes the key itself.
	 *
	 * @return array
	 */
	public static function public_state() {
		$state = self::get();

		$public = array(
			'consent'     => (bool) $state['consent'],
			'connected'   => self::is_connected(),
			'keyPrefix'   => $state['key_prefix'],
			'email'       => $state['email'] ? $state['email'] : (string) get_option( 'admin_email' ),
			'plan'        => $state['plan'],
			'usage'       => $state['usage'],
			'exhausted'   => self::is_exhausted(),
			'pendingApproval' => (bool) $state['pending_approval'],
			'licenseSeatsFull' => (bool) $state['license_seats_full'],
			'licenseNotOnSite' => (bool) $state['license_not_on_site'],
			'pausedReason' => self::pause_reason(),
			'pausedUntil'  => self::paused_until(),
			'keyRevoked'  => ! self::is_connected() && (bool) $state['key_revoked'],
			'diagnostics' => self::diagnostics_offer(),
			'serviceUrl'  => self::base_url(),
			'dashboardUrl' => self::dashboard_url(),
			'usageSummary' => self::usage_summary(),
			'upgradeCta'  => self::upgrade_cta(),
			'termsUrl'    => 'https://atlasaidev.com/terms-and-conditions/',
			'privacyUrl'  => 'https://atlasaidev.com/privacy-policy/',
		);

		/**
		 * TTS-385: what the Listening screen shows about the service. Pro adds
		 * its fallback player choice and the "licence not linked" state.
		 * Never put the key or the licence key in it.
		 *
		 * @param array $public
		 */
		return (array) apply_filters( 'atlasvoice_service_public_state', $public );
	}

	/**
	 * The optional "help improve AtlasVoice" opt-in shown next to Connect. It is
	 * the plugin's existing tracking library (the same as the admin notice's
	 * Allow button), offered only when that notice would still ask.
	 *
	 * @return array{offer:bool, items:string[]}
	 */
	private static function diagnostics_offer() {
		if ( ! class_exists( TTA_Lib_AtlasAiDev::class ) || ! TTA_Lib_AtlasAiDev::instance()->can_offer_tracking() ) {
			return array( 'offer' => false, 'items' => array() );
		}

		$items = array_map(
			static function ( $item ) {
				return wp_strip_all_tags( html_entity_decode( (string) $item, ENT_QUOTES, 'UTF-8' ) );
			},
			(array) TTA_Lib_AtlasAiDev::instance()->get_data_collection_description()
		);

		return array( 'offer' => true, 'items' => array_values( $items ) );
	}

	// ------------------------------------------------------------------- HTTP

	/**
	 * Call the service. Returns the decoded JSON (or raw body) with the status.
	 *
	 * @param string     $method
	 * @param string     $path    e.g. '/v1/usage'.
	 * @param array|null $body
	 * @param bool       $raw     Return the body untouched (audio).
	 * @param int        $timeout
	 * @return array{status:int, data:mixed, headers:array, error:string}
	 */
	private static function request( $method, $path, $body = null, $raw = false, $timeout = 30 ) {
		$state   = self::get();
		$headers = array(
			'Accept'              => $raw ? 'audio/mpeg' : 'application/json',
			'X-AtlasVoice-Client' => 'wordpress/' . ( defined( 'TEXT_TO_AUDIO_VERSION' ) ? TEXT_TO_AUDIO_VERSION : '0' ),
		);

		if ( '' !== $state['api_key'] ) {
			$headers['Authorization'] = 'Bearer ' . $state['api_key'];
		}

		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => $headers,
		);

		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}

		$response = wp_remote_request( self::base_url() . $path, $args );

		if ( is_wp_error( $response ) ) {
			return array( 'status' => 0, 'data' => null, 'headers' => array(), 'error' => $response->get_error_message() );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$text   = wp_remote_retrieve_body( $response );
		$type   = (string) wp_remote_retrieve_header( $response, 'content-type' );
		$data   = ( $raw && 200 === $status && false === strpos( $type, 'json' ) ) ? $text : json_decode( $text, true );

		return array(
			'status'  => $status,
			'data'    => $data,
			'headers' => wp_remote_retrieve_headers( $response ),
			'error'   => ( $status >= 400 && is_array( $data ) && isset( $data['error']['code'] ) ) ? $data['error']['code'] : '',
		);
	}

	/**
	 * Remember the usage block the service returned.
	 *
	 * @param array $usage
	 */
	private static function remember_usage( $usage ) {
		if ( ! is_array( $usage ) ) {
			return;
		}

		$exhausted = 0;
		if ( null !== $usage['chars_remaining'] && (int) $usage['chars_remaining'] <= 0 && ! empty( $usage['resets_at'] ) ) {
			$exhausted = (int) strtotime( $usage['resets_at'] );
		}

		$changes = array(
			'usage'           => $usage,
			'usage_at'        => time(),
			'plan'            => isset( $usage['plan'] ) ? (string) $usage['plan'] : '',
			'exhausted_until' => $exhausted,
		);

		// TTS-385: the plan now covers what was refused, so stop the pause early.
		$reason = (string) self::get()['paused_reason'];
		if ( ( 'engine_not_in_plan' === $reason && 'premium' === $changes['plan'] )
			|| ( 'quota_exceeded' === $reason && ! $exhausted ) ) {
			$changes['paused_until']  = 0;
			$changes['paused_reason'] = '';
		}

		self::put( $changes );
	}

	// ---------------------------------------------------------------- actions

	/**
	 * Record consent and request a site key.
	 *
	 * @param string $email Where AtlasVoice may contact the site owner about the service.
	 * @return true|\WP_Error
	 */
	public static function connect( $email ) {
		$email = sanitize_email( $email );

		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'text-to-audio' ) );
		}

		// A new registration must not reuse an old key's Authorization header.
		self::put( array( 'api_key' => '' ) );

		$result = self::request( 'POST', '/v1/projects/register', array(
			'platform' => 'wordpress',
			'site_url' => home_url( '/' ),
			'email'    => $email,
			'name'     => get_bloginfo( 'name' ),
		) );

		if ( ! in_array( $result['status'], array( 200, 201 ), true ) || empty( $result['data']['api_key'] ) ) {
			return self::error_from( $result );
		}

		return self::store_key( $result['data'], $email );
	}

	/**
	 * The site is registered to another email: move it to this one by proving
	 * control of the site. The service issues a one-time code, this site
	 * publishes it at ?atlasvoice_verify=<id> (serve_takeover_code()), and the
	 * service fetches it from the site's registered address before moving the
	 * site and issuing a new key. A site the service cannot reach (localhost,
	 * a private network) cannot be moved this way.
	 *
	 * @param string $email
	 * @return true|\WP_Error
	 */
	public static function takeover( $email ) {
		$email = sanitize_email( $email );
		if ( ! is_email( $email ) ) {
			return new \WP_Error( 'invalid_email', __( 'Enter a valid email address.', 'text-to-audio' ) );
		}

		self::put( array( 'api_key' => '' ) );

		$start = self::request( 'POST', '/v1/projects/takeover', array(
			'platform' => 'wordpress',
			'site_url' => home_url( '/' ),
			'email'    => $email,
		) );
		if ( 201 !== $start['status'] || empty( $start['data']['challenge_id'] ) || empty( $start['data']['token'] ) ) {
			return self::error_from( $start );
		}

		set_transient( 'atlasvoice_takeover', array(
			'id'    => (string) $start['data']['challenge_id'],
			'token' => (string) $start['data']['token'],
		), 15 * MINUTE_IN_SECONDS );

		$result = self::request( 'POST', '/v1/projects/takeover/verify', array(
			'challenge_id' => (string) $start['data']['challenge_id'],
		) );
		delete_transient( 'atlasvoice_takeover' );

		if ( 200 !== $result['status'] || empty( $result['data']['api_key'] ) ) {
			return self::error_from( $result );
		}

		return self::store_key( $result['data'], $email );
	}

	/**
	 * Answer the service's check during a takeover: print the one-time code at
	 * ?atlasvoice_verify=<id> while this site is moving, and nothing otherwise.
	 * The code is useless on its own: it only confirms the request came from
	 * someone who can run this site's admin.
	 */
	public static function serve_takeover_code() {
		if ( ! isset( $_GET['atlasvoice_verify'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public check, no state change.
			return;
		}
		$pending = get_transient( 'atlasvoice_takeover' );
		$asked   = sanitize_text_field( wp_unslash( $_GET['atlasvoice_verify'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! is_array( $pending ) || empty( $pending['id'] ) || ! hash_equals( (string) $pending['id'], $asked ) ) {
			return;
		}
		nocache_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html( $pending['token'] );
		exit;
	}

	/**
	 * Keep a key the service issued (registration or takeover).
	 *
	 * @param array  $data  Service response: api_key, key_prefix, project_id, plan, approval.
	 * @param string $email
	 * @return true
	 */
	private static function store_key( array $data, $email ) {
		self::put( array(
			'consent'    => true,
			'api_key'    => (string) $data['api_key'],
			'key_prefix' => (string) $data['key_prefix'],
			'email'      => $email,
			'project_id' => (int) $data['project_id'],
			'plan'       => (string) $data['plan'],
			'pending_approval' => isset( $data['approval'] ) && 'pending' === $data['approval'],
			'key_revoked'      => false,
		) );

		/**
		 * Fires once the site has a service key. Pro attaches its licence here.
		 */
		do_action( 'atlasvoice_service_connected' );

		self::refresh_usage( true );

		return true;
	}

	/**
	 * Withdraw consent. The key is forgotten locally; generation stops.
	 */
	public static function disconnect() {
		self::put( array(
			'consent'          => false,
			'api_key'          => '',
			'key_prefix'       => '',
			'project_id'       => 0,
			'plan'             => '',
			'usage'            => array(),
			'exhausted_until'  => 0,
			'license_attached' => false,
			'pending_approval' => false,
			'license_seats_full' => false,
			'license_not_on_site' => false,
			'key_revoked'      => false,
			'paused_until'     => 0,
			'paused_reason'    => '',
		) );
	}

	/**
	 * Current usage, cached for ten minutes (not cached while waiting for approval).
	 *
	 * @param bool $force
	 * @return array
	 */
	public static function refresh_usage( $force = false ) {
		$state = self::get();

		if ( ! self::is_connected() ) {
			return array();
		}

		if ( ! $force && ! $state['pending_approval'] && $state['usage_at'] > time() - 10 * MINUTE_IN_SECONDS ) {
			return $state['usage'];
		}

		$result = self::request( 'GET', '/v1/usage' );

		if ( 200 === $result['status'] && isset( $result['data']['usage'] ) ) {
			self::put( array( 'pending_approval' => false ) );
			self::remember_usage( $result['data']['usage'] );

			return $result['data']['usage'];
		}

		self::note_key_error( $result['error'] );

		return $state['usage'];
	}

	/**
	 * Premium through a licence. Called by Pro with its licence key; the key
	 * is sent once and not stored by this plugin.
	 *
	 * @param string $license_key
	 * @return true|\WP_Error
	 */
	public static function attach_license( $license_key ) {
		if ( ! self::is_connected() ) {
			return new \WP_Error( 'not_connected', __( 'Connect AtlasVoice TTS first.', 'text-to-audio' ) );
		}

		// TTS-395: Freemius records the install at the WordPress Address, which differs
		// from the Site Address when WordPress has its own directory (host/wp for host).
		// The service matches the licence against either; older services ignore both.
		$result = self::request( 'POST', '/v1/projects/license', array(
			'license_key'   => (string) $license_key,
			'site_url'      => home_url( '/' ),
			'wordpress_url' => site_url( '/' ),
		) );

		if ( 200 !== $result['status'] ) {
			// Every site of the licence already uses it: this site stays Free, and the
			// Listening screen says why. Pro retries hourly, so a freed seat is picked up.
			if ( 'license_quota_reached' === $result['error'] ) {
				self::put( array( 'license_seats_full' => true, 'license_not_on_site' => false ) );
			}
			// TTS-353: Freemius does not list the licence as activated on this site.
			// The site stays Free; Pro retries hourly and on every licence change.
			if ( 'license_not_active_on_site' === $result['error'] ) {
				self::put( array( 'license_not_on_site' => true, 'license_seats_full' => false ) );
			}

			return self::error_from( $result );
		}

		self::put( array( 'license_attached' => true, 'license_seats_full' => false, 'license_not_on_site' => false ) );
		self::remember_usage( isset( $result['data']['usage'] ) ? $result['data']['usage'] : null );

		return true;
	}

	/**
	 * Return the site to the free allowance (e.g. the licence was removed).
	 *
	 * @return true|\WP_Error
	 */
	public static function detach_license() {
		if ( ! self::is_connected() ) {
			return true;
		}

		$result = self::request( 'DELETE', '/v1/projects/license' );

		if ( 200 !== $result['status'] ) {
			return self::error_from( $result );
		}

		self::put( array( 'license_attached' => false, 'license_seats_full' => false, 'license_not_on_site' => false ) );
		self::remember_usage( isset( $result['data']['usage'] ) ? $result['data']['usage'] : null );

		return true;
	}

	/**
	 * @return bool
	 */
	public static function has_license_attached() {
		return (bool) self::get()['license_attached'];
	}

	/**
	 * TTS-353: the service refused the Pro licence because Freemius does not list
	 * it as activated on this site.
	 *
	 * @return bool
	 */
	public static function license_not_on_site() {
		return (bool) self::get()['license_not_on_site'];
	}

	/**
	 * Generate one batch of speech.
	 *
	 * @param string $text
	 * @param string $language
	 * @param string $ref      Reference kept in the service's usage log (post id). Never content.
	 * @param int    $total    The whole post's size, on its first batch: on Free the
	 *                         service refuses a post the allowance cannot finish before
	 *                         billing any of it. 0 = not sent (the older behaviour).
	 * @return array{ok:bool, audio?:string, code?:string}
	 */
	public static function synthesize( $text, $language, $ref = '', $total = 0 ) {
		if ( ! self::is_connected() ) {
			return array( 'ok' => false, 'code' => 'not_connected' );
		}

		if ( self::is_exhausted() ) {
			return array( 'ok' => false, 'code' => 'quota_exceeded' );
		}

		/**
		 * Timeout for one batch, in seconds. The service fetches one Google
		 * request per sentence, so a long batch on a slow link needs time.
		 *
		 * @param int $timeout
		 */
		$timeout = (int) apply_filters( 'atlasvoice_service_timeout', 120 );

		$payload = array(
			'text'   => $text,
			'lang'   => $language,
			'engine' => 'gtts',
			'ref'    => $ref,
		);
		if ( $total > 0 ) {
			$payload['total_chars'] = (int) $total;
		}

		$result = self::request( 'POST', '/v1/synthesize?raw=1', $payload, true, $timeout );

		if ( 200 === $result['status'] && is_string( $result['data'] ) && '' !== $result['data'] ) {
			if ( self::get()['pending_approval'] ) {
				self::put( array( 'pending_approval' => false ) );
			}
			// TTS-320: the service reports what it billed; keep the warnings current.
			$billed = isset( $result['headers']['x-atlasvoice-chars'] ) ? (int) $result['headers']['x-atlasvoice-chars'] : 0;
			self::add_usage( $billed );
			self::note_success();

			return array( 'ok' => true, 'audio' => $result['data'] );
		}

		if ( 'quota_exceeded' === $result['error'] ) {
			self::remember_usage( isset( $result['data']['usage'] ) ? $result['data']['usage'] : null );
		}

		self::note_key_error( $result['error'] );
		// No answer, or a server error without a code: the service is unreachable.
		$unreachable = 0 === $result['status'] || ( $result['status'] >= 500 && '' === $result['error'] );
		self::note_pause( $unreachable ? 'service_unreachable' : $result['error'] );

		return array( 'ok' => false, 'code' => $result['error'] ? $result['error'] : 'service_unreachable' );
	}

	/**
	 * React to what the service says about this site's key.
	 *
	 * @param string $code Error code from the service.
	 */
	private static function note_key_error( $code ) {
		if ( 'invalid_api_key' === $code ) {
			// Revoked or rejected on the service: disconnect, so visitors get
			// player 1 at once, and ask the owner to connect again.
			self::put( array( 'api_key' => '', 'key_prefix' => '', 'pending_approval' => false, 'key_revoked' => true ) );
		} elseif ( 'approval_required' === $code ) {
			self::put( array( 'pending_approval' => true ) );
		}
	}

	/**
	 * @param array $result
	 * @return \WP_Error
	 */
	private static function error_from( $result ) {
		$message = __( 'The AtlasVoice service could not be reached. Please try again in a few minutes.', 'text-to-audio' );

		if ( is_array( $result['data'] ) && isset( $result['data']['error']['message'] ) ) {
			$message = sanitize_text_field( $result['data']['error']['message'] );
		}

		$data = array( 'status' => $result['status'] );
		// project_exists: who owns the site (masked) and whether it can be moved.
		if ( is_array( $result['data'] ) && isset( $result['data']['owner_hint'] ) ) {
			$data['owner_hint'] = sanitize_text_field( (string) $result['data']['owner_hint'] );
			$data['takeover']   = ! empty( $result['data']['takeover'] );
		}

		return new \WP_Error( $result['error'] ? $result['error'] : 'service_unreachable', $message, $data );
	}
}
