<?php

namespace TTA;

/**
 * Data-Driven Admin Notice System
 *
 * Reusable admin notice system with per-user dismissal, timed re-show,
 * version-based resets, and backward compatibility with legacy meta keys.
 *
 * @since      2.2.0
 * @package    TTA
 * @subpackage TTA/includes
 */

defined( 'ABSPATH' ) || exit;

class TTA_Notices {

	/**
	 * Singleton instance.
	 *
	 * @var TTA_Notices
	 */
	private static $instance = null;

	/**
	 * Registered notices.
	 *
	 * @var array
	 */
	private $notices = array();

	/**
	 * TTS-236: Flag to prevent double registration.
	 *
	 * @var bool
	 */
	private $notices_registered = false;

	/**
	 * Get singleton instance.
	 *
	 * @return TTA_Notices
	 */
	public static function instance() {
		if ( self::$instance === null ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — hooks and register all notices.
	 */
	private function __construct() {
		add_action( 'admin_notices', array( $this, 'display_notices' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'wp_ajax_tta_dismiss_notice', array( $this, 'ajax_dismiss_notice' ) );
		add_action( 'wp_ajax_tta_dismiss_milestone', array( $this, 'ajax_dismiss_milestone' ) );
		add_action( 'wp_ajax_tta_track_notice_action', array( $this, 'ajax_track_notice_action' ) );

		// Backward compat: keep old AJAX action name working.
		add_action( 'wp_ajax_tta_hide_notice', array( $this, 'ajax_dismiss_notice_legacy' ) );
		add_action( 'wp_ajax_tta_download_translations', array( $this, 'ajax_download_translations' ) );

		// TTS-236: Lazy-register notices on admin_init so REST/AJAX/cron requests
		// don't trigger expensive analytics queries they don't need. This dramatically
		// reduces the scan trigger rate on large sites with many analytics rows.
		add_action( 'admin_init', array( $this, 'lazy_register_notices' ), 20 );
	}

	/**
	 * TTS-236: Lazily register notices only on actual HTML admin page loads.
	 *
	 * Notices are not needed on AJAX, REST, or cron requests — but the previous
	 * code ran the full analytics scan on every single admin request, which
	 * caused memory exhaustion on sites with large analytics tables
	 * (reported by expose-news.com with ~50k+ analytics rows).
	 */
	public function lazy_register_notices() {
		if ( $this->notices_registered ) {
			return;
		}

		// Skip on any request type that doesn't render admin notices.
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return;
		}
		if ( defined( 'WP_CLI' ) && \WP_CLI ) {
			return;
		}

		$this->register_notices();
		$this->notices_registered = true;
	}

	/**
	 * Enqueue notice scripts.
	 */
	public function enqueue_scripts() {
		if ( empty( $this->notices ) ) {
			return;
		}

		wp_enqueue_script(
			'tta-admin-notice',
			TTA_PLUGIN_URL . 'admin/js/tta-admin-notice.js',
			array( 'jquery' ),
			TEXT_TO_AUDIO_VERSION,
			true
		);

		// TTS-249 (I3): notice CSS (rotation keyframe + browser-support notice)
		// as an enqueued stylesheet instead of a JS-injected <style>.
		wp_enqueue_style(
			'tta-admin-notice',
			TTA_PLUGIN_URL . 'admin/css/minify/tta-admin-notice.min.css',
			array(),
			TEXT_TO_AUDIO_VERSION,
			'all'
		);

		wp_localize_script(
			'tta-admin-notice',
			'ttaNoticeData',
			array(
				'ajaxurl'          => admin_url( 'admin-ajax.php' ),
				'nonce'            => wp_create_nonce( 'tta_notice_nonce' ),
				'isRtl'            => function_exists( 'tta_is_rtl' ) && tta_is_rtl() ? '1' : '0',
				// TTS-249 (I3): browser-support feature-detect notice (was an inline <script>).
				'browserSupport'   => array(
					'strongLabel' => __( 'AtlasVoice:', 'text-to-audio' ),
					'message'     => __( 'This browser does not support the speechSynthesis API. Please use Chrome, Firefox, Safari, Samsung, Edge, or Opera. The Pro version works in all browsers.', 'text-to-audio' ),
				),
				// TTS-249 (I3): translation-download handler strings (was an inline <script>).
				'translation'      => array(
					'downloading'  => __( 'Downloading...', 'text-to-audio' ),
					'downloadedReloading' => __( 'Downloaded! Reloading...', 'text-to-audio' ),
					'downloaded'   => __( 'Downloaded!', 'text-to-audio' ),
					'retry'        => __( 'Retry Download', 'text-to-audio' ),
					'networkError' => __( 'Network error. Please try again.', 'text-to-audio' ),
				),
			)
		);
	}

	// =========================================================================
	// Registration
	// =========================================================================

	/**
	 * Get all registered notices.
	 *
	 * @return array
	 */
	public function get_notices() {
		return $this->notices;
	}

	/**
	 * Register a new notice.
	 *
	 * @param array $args Notice configuration.
	 * @return bool
	 */
	public function register_notice( $args ) {
		$defaults = array(
			'id'                    => '',
			'title'                 => '',
			'message'               => '',
			'type'                  => 'info',
			'icon'                  => '',
			'dismissible'           => true,
			'show_once'             => false,
			'reshow_after_days'     => 0,
			// TTS-320: after this many dismissals the notice never comes back (0 = no cap).
			'max_dismissals'        => 0,
			'condition'             => null,
			'screens'               => array(),
			'buttons'               => array(),
			'footer_text'           => '',
			'track_clicks'          => false,
			'max_clicks'            => 0,
			'click_action'          => null,
			'message_callback'      => null,
			'auto_dismiss_condition' => null,
			'render_callback'       => null,
			'legacy_dismiss_meta'   => '',
			'legacy_option_key'     => '',
			'version'               => '',
			'version_option'        => '',
			// TTS-347: which kind of notice it is (see PRIORITIES); '' = worked out from its id.
			'priority'              => '',
			// Shown only when no other of our notices rendered on this page.
			'solo'                  => false,
			// Called once the notice is printed.
			'on_render'             => null,
		);

		$notice = wp_parse_args( $args, $defaults );

		if ( empty( $notice['id'] ) ) {
			return false;
		}

		$this->notices[ $notice['id'] ] = $notice;
		return true;
	}

	/**
	 * Register all plugin notices.
	 */
	private function register_notices() {

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		// ── 1. Browser Support (render_callback — client-side JS check) ──
		$this->register_notice( array(
			'id'              => 'browser_support',
			'title'           => '',
			'dismissible'     => false,
			'render_callback' => array( $this, 'render_browser_support' ),
		) );

		// ── 2. Onboarding (auto_dismiss_condition) ──
		$this->register_notice( array(
			'id'                    => 'onboarding',
			'title'                 => '🔊 ' . __( 'AtlasVoice is Active — Let\'s Set It Up!', 'text-to-audio' ),
			'message'               => __( 'Your text-to-speech player is ready. Choose which posts to add audio to, pick a voice, and customize the player style. Takes under 2 minutes.', 'text-to-audio' ),
			'type'                  => 'info',
			'dismissible'           => true,
			'condition'             => function() {
				return current_user_can( 'manage_options' );
			},
			'auto_dismiss_condition' => array( $this, 'check_onboarding_auto_dismiss' ),
			'buttons'               => array(
				array(
					'text' => __( 'Configure Now', 'text-to-audio' ),
					'url'  => admin_url( 'admin.php?page=text-to-audio' ),
					'type' => 'primary',
				),
				array(
					'text'    => __( 'View Docs', 'text-to-audio' ),
					'url'     => 'https://atlasaidev.com/docs/',
					'type'    => 'secondary',
					'new_tab' => true,
				),
			),
			'legacy_dismiss_meta' => 'tta_onboarding_notice_dismissed',
		) );

		// ── 3. Translation Request ── (TTS-247: temporarily disabled in free)
		/*
		$this->register_notice( array(
			'id'                  => 'translation',
			'title'               => sprintf( '<h3>%s</h3>', sprintf( '<b>%s</b>', esc_html__( 'AtlasVoice', 'text-to-audio' ) ) ),
			'message_callback'    => array( $this, 'get_translation_message' ),
			'type'                => 'info',
			'dismissible'         => true,
			// TTS-247: only on the AtlasVoice dashboard. Without this, the notice
			// had no `screens` filter and leaked onto every admin page (incl. the
			// "Other Plugins" page where it collided with the JS hero).
			'screens'             => array( 'toplevel_page_text-to-audio' ),
			'reshow_after_days'   => 90,
			'buttons'             => array(
				array(
					'text'    => __( 'Translate Here', 'text-to-audio' ),
					'url'     => 'https://translate.wordpress.org/projects/wp-plugins/text-to-audio/',
					'type'    => 'primary',
					'new_tab' => true,
				),
			),
			'legacy_dismiss_meta' => 'tta_translation_notice_dismissed',
			'legacy_option_key'   => 'tta_translation_notice_next_show_time',
			'version'             => 'dec_26',
			'version_option'      => 'tts_is_displayed_force_notice_december_26',
		) );
		*/

		// ── 4. AtlasVoice TTS: the free natural voice (TTS-320) ──
		// Replaces the old "Voice & Language Compatibility" notice, which named the
		// browser-voice problem but only offered Pro, and showed even on sites that
		// already play AtlasVoice TTS. A new id, so people who dismissed the old
		// one see this once; after the third dismissal it never returns.
		$this->register_notice( array(
			'id'                => 'atlasvoice_tts_intro',
			'title'             => '<h3>' . esc_html__( 'AtlasVoice: A natural voice for your posts, now free', 'text-to-audio' ) . '</h3>',
			'message'           => '<p>' . esc_html( sprintf(
				/* translators: %s: number of characters (the free monthly allowance). */
				__( 'Your visitors hear their own device’s voice, so it sounds different in Chrome, Safari and on Android, and some languages have none. AtlasVoice TTS reads every post in one natural voice, saves it as an MP3, and includes %s characters a month at no cost, shared by all sites connected with the same email.', 'text-to-audio' ),
				number_format_i18n( TTA_AtlasVoice_Service::free_monthly_chars() )
			) ) . '</p>',
			'type'              => 'info',
			'dismissible'       => true,
			'reshow_after_days' => 30,
			'max_dismissals'    => 3,
			// AtlasVoice's Settings and Listening screens show this as a card.
			'screens'           => self::wp_screens(),
			'condition'         => function () {
				return current_user_can( 'manage_options' ) && self::is_browser_voice_site();
			},
			'buttons'           => array(
				array(
					'text' => __( 'Set up AtlasVoice TTS', 'text-to-audio' ),
					'url'  => admin_url( 'admin.php?page=text-to-audio#/listening?setup=atlasvoice-tts' ),
					'type' => 'primary',
				),
			),
		) );

		// ── 4b. Waiting for the owner's email confirmation (TTS-320) ──
		$this->register_notice( array(
			'id'          => 'atlasvoice_tts_pending',
			'title'       => '<h3>' . esc_html__( 'Confirm your email to finish connecting AtlasVoice TTS', 'text-to-audio' ) . '</h3>',
			'message'     => '<p>' . esc_html__( 'We sent a link to your email address. Visitors keep hearing the browser voice until you click it.', 'text-to-audio' ) . '</p>',
			'type'        => 'info',
			'dismissible' => false,
			'screens'     => self::atlasvoice_screens(),
			'condition'   => function () {
				return current_user_can( 'manage_options' ) && TTA_AtlasVoice_Service::is_pending_approval();
			},
			'buttons'     => array(
				array(
					'text' => __( 'Open Listening', 'text-to-audio' ),
					'url'  => admin_url( 'admin.php?page=text-to-audio#/listening' ),
					'type' => 'secondary',
				),
			),
		) );

		// ── 4c. AtlasVoice TTS allowance nearly or fully used (TTS-320) ──
		$this->register_usage_notices();
		$this->register_pause_notice();

		// ── 4d. Just updated: the way back (TTS-320) ──
		$this->register_updated_notice();

		// ── 5. Pro Features (free only, random features) ── (TTS-247: temporarily disabled in free)
		/*
		$this->register_notice( array(
			'id'                  => 'features',
			'title'               => sprintf( '<h3>%s ' . esc_html__( 'Features', 'text-to-audio' ) . '</h3>', sprintf( '<b>%s</b>', esc_html__( 'AtlasVoice Pro', 'text-to-audio' ) ) ),
			'message_callback'    => array( $this, 'get_features_message' ),
			'type'                => 'info',
			'dismissible'         => true,
			// TTS-247: dashboard-only (see translation notice above).
			'screens'             => array( 'toplevel_page_text-to-audio' ),
			'reshow_after_days'   => 90,
			'condition'           => function() {
				return ! is_atlasvoice_addon_functional();
			},
			'buttons'             => array(
				array(
					'text'    => __( 'View Pro Features', 'text-to-audio' ),
					'url'     => TTA_Helper::get_pro_url( 'admin', 'notice_pro_features' ),
					'type'    => 'secondary',
					'new_tab' => true,
				),
			),
			'legacy_dismiss_meta' => 'tts_plugin_features_notice_dismissed',
			'legacy_option_key'   => 'tts_plugin_features_notice_next_show_time',
			'version'             => '2',
			'version_option'      => 'plugin_features_notice_2',
		) );
		*/

		// ── 5b. Pro Add-on Update Required (TTS-250) ──
		// Some UI now lives only in the AtlasVoice Pro add-on and is mounted into
		// the free dashboard at runtime: the Listening tab's premium voice
		// settings (#tts_listening_pro), the voice-provider integrations
		// (#tts_integrations_pro), and the player-2..6 customize preview. That
		// mounting code shipped in Pro 3.3.1. A Pro user still on an older add-on
		// would see empty / non-working screens, so warn them to update. Shown
		// only when the add-on is active but older than the required version.
		// Non-dismissible: updating is required, and the notice removes itself
		// once the add-on reaches TTA_REQUIRED_PRO_VERSION (condition turns false).
		$this->register_notice( array(
			'id'                => 'pro_update_required',
			'title'             => '<h3>' . esc_html__( 'AtlasVoice Pro — Please Update', 'text-to-audio' ) . '</h3>',
			'message_callback'  => array( $this, 'get_pro_update_required_message' ),
			'type'              => 'warning',
			'dismissible'       => false,
			'condition'         => function () {
				if ( ! current_user_can( 'update_plugins' ) ) {
					return false;
				}
				// Add-on active (present) but older than the version that mounts
				// the moved UI — or so old it predates the version constant.
				return is_atlasvoice_addon_functional()
					&& ( ! defined( 'TTA_PRO_VERSION' ) || version_compare( TTA_PRO_VERSION, TTA_REQUIRED_PRO_VERSION, '<' ) );
			},
			'buttons'           => array(
				array(
					'text' => __( 'Update AtlasVoice Pro', 'text-to-audio' ),
					'url'  => self_admin_url( 'admin.php?page=text-to-audio-account' ),
					'type' => 'primary',
				),
			),
		) );

		// ── 6. Promotion / Sale (commented out — uncomment to activate) ──
		// $this->register_notice( array(
		// 	'id'                  => 'promotion',
		// 	'title'               => '',
		// 	'dismissible'         => true,
		// 	'condition'           => function() {
		// 		return ! is_atlasvoice_addon_functional();
		// 	},
		// 	'render_callback'     => array( $this, 'render_promotion_notice' ),
		// 	'legacy_dismiss_meta' => 'tta_promotion_new_year_26_notice_dismissed',
		// ) );

		// ── 7. AR/VR Plugin Cross-Promo (commented out) ──
		// $this->register_notice( array(
		// 	'id'                  => 'ar_vr_plugin',
		// 	'title'               => '<h1 style="color:red">' . esc_html__( 'Introducing 3D Model Viewer & AR for WordPress — Free & Powerful!', 'text-to-audio' ) . '</h1>',
		// 	'message'             => esc_html__( 'New from AtlasAiDev! Supercharge your WooCommerce store with our free AR/VR Plugin — let customers try products in real-world spaces using 3D & Augmented Reality, no app needed!', 'text-to-audio' ),
		// 	'type'                => 'info',
		// 	'icon'                => '🚀',
		// 	'dismissible'         => true,
		// 	'reshow_after_days'   => 30,
		// 	'buttons'             => array(
		// 		array(
		// 			'text'    => __( 'Install 3D Model Viewer', 'text-to-audio' ),
		// 			'url'     => admin_url( 'plugin-install.php?tab=plugin-information&plugin=ar-vr-3d-model-try-on&TB_iframe=true&width=772&height=500' ),
		// 			'type'    => 'primary',
		// 		),
		// 		array(
		// 			'text'    => __( 'Try It Now', 'text-to-audio' ),
		// 			'url'     => 'https://wordpress.org/plugins/ar-vr-3d-model-try-on/?preview=1',
		// 			'type'    => 'primary',
		// 			'new_tab' => true,
		// 		),
		// 		array(
		// 			'text'    => __( 'Real World Demo', 'text-to-audio' ),
		// 			'url'     => 'https://wpaugmentedreality.com/shop/',
		// 			'type'    => 'primary',
		// 			'new_tab' => true,
		// 		),
		// 		array(
		// 			'text'    => __( 'How To Use', 'text-to-audio' ),
		// 			'url'     => 'https://wordpress.org/plugins/ar-vr-3d-model-try-on/',
		// 			'type'    => 'primary',
		// 			'new_tab' => true,
		// 		),
		// 	),
		// 	'legacy_dismiss_meta' => 'tta_ar_vr_plugin_notice_dismissed',
		// 	'legacy_option_key'   => 'tta_ar_vr_plugin_notice_next_show_time',
		// 	'version'             => '1',
		// 	'version_option'      => 'tts_is_displayed_ar_vr_plugin_notice',
		// ) );

		// ── 8. Plugin Compatible (commented out) ──
		// $this->register_notice( array(
		// 	'id'                  => 'compatible',
		// 	'title'               => sprintf( '<h3>%s</h3>', sprintf( '<b>%s</b>', esc_html__( 'Text To Speech TTS', 'text-to-audio' ) ) ),
		// 	'message'             => sprintf(
		// 		esc_html__( '%1$s plugin is compatible with %2$s.', 'text-to-audio' ),
		// 		sprintf( '<b>%s</b>', esc_html__( 'WPML Multilingual CMS, GTranslate, TranslatePress', 'text-to-audio' ) ),
		// 		sprintf( '<b>%s</b>', esc_html__( 'Text To Speech TTS Pro', 'text-to-audio' ) )
		// 	) . ' <a href="https://atlasaidev.com/plugins/text-to-speech-pro/" target="_blank" style="color:blue">' . esc_html__( 'Learn more', 'text-to-audio' ) . '</a>',
		// 	'type'                => 'info',
		// 	'dismissible'         => true,
		// 	'reshow_after_days'   => 30,
		// 	'condition'           => function() {
		// 		return ! is_atlasvoice_addon_functional();
		// 	},
		// 	'buttons'             => array(
		// 		array(
		// 			'text'    => __( 'Buy Now', 'text-to-audio' ),
		// 			'url'     => TTA_Helper::get_pro_url( 'admin', 'notice_pro_features' ),
		// 			'type'    => 'primary',
		// 			'new_tab' => true,
		// 		),
		// 	),
		// 	'legacy_dismiss_meta' => 'tts_plugin_compatible_notice_dismissed',
		// 	'legacy_option_key'   => 'tts_plugin_compatible_notice_next_show_time',
		// 	'version'             => 'aug_25',
		// 	'version_option'      => 'wpml_and_gtranslate_notice_displayed_aug_25',
		// ) );

		// ── 9. Smart Review Prompt ──
		// Backfill activation timestamp for existing users.
		if ( ! get_option( 'tta_activated_at' ) && get_option( 'tta_has_been_activated_before', false ) ) {
			update_option( 'tta_activated_at', time() - ( DAY_IN_SECONDS * 30 ), false );
		}

		// Asked only on a live site where AtlasVoice clearly works, right after a
		// success and never after an error. The rules: TTA_Review_Prompt::evaluate().
		$review = TTA_Review_Prompt::evaluate( TTA_Review_Prompt::signals( $this->get_cached_total_plays() ) );

		$this->register_notice( array(
			'id'                  => 'review',
			'title'               => sprintf( '<h3>%s</h3>', esc_html__( 'Is AtlasVoice working well for you?', 'text-to-audio' ) ),
			'message'             => $this->get_review_message( $review ),
			'type'                => 'info',
			'dismissible'         => true,
			'reshow_after_days'   => TTA_Review_Prompt::SNOOZE_DAYS,
			// Never beside another of our notices, never in the setup wizard.
			'solo'                => true,
			'screens'             => self::atlasvoice_screens(),
			'condition'           => function() use ( $review ) {
				if ( ! current_user_can( 'manage_options' ) || ! $review['due'] ) {
					return false;
				}
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check.
				return ! isset( $_GET['welcome'] );
			},
			'on_render'           => array( TTA_Review_Prompt::class, 'mark_shown' ),
			'buttons'             => array(
				array(
					'text'    => __( 'Yes, leave a review', 'text-to-audio' ),
					'type'    => 'primary',
					'action'  => 'given',
					'track'   => true,
					// A real link: opening it after the AJAX call is blocked as a pop-up.
					'url'     => 'https://wordpress.org/support/plugin/text-to-audio/reviews/?rate=5#new-post',
					'new_tab' => true,
				),
				array(
					'text'    => __( 'Not really, I need help', 'text-to-audio' ),
					'type'    => 'secondary',
					'action'  => 'help',
					'track'   => true,
					'url'     => 'https://wordpress.org/support/plugin/text-to-audio/',
					'new_tab' => true,
				),
				array(
					'text'   => __( 'Ask me later', 'text-to-audio' ),
					'type'   => 'secondary',
					'action' => 'later',
					'track'  => true,
				),
				array(
					'text'   => __( 'I already did', 'text-to-audio' ),
					'type'   => 'secondary',
					'action' => 'done',
					'track'  => true,
				),
			),
			'click_action'        => array( $this, 'handle_review_action' ),
			'legacy_dismiss_meta' => 'tta_review_notice_dismissed',
			'legacy_option_key'   => 'tta_review_notice_next_show_time',
		) );

		// ── 10. Feedback (commented out) ──
		// $this->register_notice( array(
		// 	'id'                  => 'feedback',
		// 	'title'               => sprintf( '<h3>%s</h3>', sprintf( '<b>%s</b>', esc_html__( 'Asking Feedback For Text To Speech TTS', 'text-to-audio' ) ) ),
		// 	'message'             => sprintf(
		// 		esc_html__( '%1$s We are looking for your feedback to improve the product, and we would really appreciate it if you drop us a quick feedback. Your opinion matters a lot to us. It helps us to get better. Thanks for using Text To Speech.', 'text-to-audio' ),
		// 		'<span style="font-size: 16px;">&#128516;</span>'
		// 	),
		// 	'type'                => 'info',
		// 	'dismissible'         => true,
		// 	'reshow_after_days'   => 30,
		// 	'buttons'             => array(
		// 		array(
		// 			'text'   => __( 'Give Feedback Now', 'text-to-audio' ),
		// 			'type'   => 'primary',
		// 			'action' => 'given',
		// 			'track'  => true,
		// 		),
		// 		array(
		// 			'text'   => __( 'Remind Me Later', 'text-to-audio' ),
		// 			'type'   => 'secondary',
		// 			'action' => 'later',
		// 			'track'  => true,
		// 		),
		// 		array(
		// 			'text'   => __( 'Already Done!', 'text-to-audio' ),
		// 			'type'   => 'secondary',
		// 			'action' => 'done',
		// 			'track'  => true,
		// 		),
		// 		array(
		// 			'text'   => __( 'Never Ask Again', 'text-to-audio' ),
		// 			'type'   => 'secondary',
		// 			'action' => 'never',
		// 			'track'  => true,
		// 		),
		// 	),
		// 	'click_action'        => array( $this, 'handle_feedback_action' ),
		// 	'legacy_dismiss_meta' => 'tta_feedback_notice_dismissed',
		// 	'legacy_option_key'   => 'tta_feedback_notice_next_show_time',
		// ) );

		// ── 11. Setup Support (commented out) ──
		// $this->register_notice( array(
		// 	'id'                  => 'setup',
		// 	'title'               => '<h1><strong>' . esc_html__( 'Text To Speech TTS Plugin Support', 'text-to-audio' ) . '</strong></h1>',
		// 	'message'             => esc_html__( 'Do you need support for setup of Text To Speech TTS plugin? We will give you support as soon as possible.', 'text-to-audio' ),
		// 	'type'                => 'info',
		// 	'dismissible'         => true,
		// 	'reshow_after_days'   => 30,
		// 	'buttons'             => array(
		// 		array(
		// 			'text'    => __( 'Get Support', 'text-to-audio' ),
		// 			'url'     => 'https://atlasaidev.com/contact-us/',
		// 			'type'    => 'primary',
		// 			'new_tab' => true,
		// 		),
		// 	),
		// 	'legacy_dismiss_meta' => 'tts_setup_notice_dismissed',
		// 	'legacy_option_key'   => 'tts_setup_notice_next_show_time',
		// ) );

		// ── 12. Analytics Features (commented out) ──
		// $this->register_notice( array(
		// 	'id'                  => 'analytics',
		// 	'title'               => '<h3>' . esc_html__( 'Enhance Your Content with Text To Speech: Now Featuring Detailed Post Analytics!', 'text-to-audio' ) . '</h3>',
		// 	'message_callback'    => array( $this, 'get_analytics_message' ),
		// 	'type'                => 'info',
		// 	'dismissible'         => true,
		// 	'reshow_after_days'   => 30,
		// 	'condition'           => function() {
		// 		return ! is_atlasvoice_addon_functional();
		// 	},
		// 	'buttons'             => array(
		// 		array(
		// 			'text'    => __( 'Unlock The Premium Features', 'text-to-audio' ),
		// 			'url'     => TTA_Helper::get_pro_url( 'admin', 'notice_pro_features' ),
		// 			'type'    => 'primary',
		// 			'new_tab' => true,
		// 		),
		// 	),
		// 	'legacy_dismiss_meta' => 'tts_plugin_analytics_notice_dismissed',
		// 	'legacy_option_key'   => 'tts_plugin_analytics_notice_next_show_time',
		// ) );

		// ── 13. Usage Milestone Celebrations ──
		$this->register_milestone_notices();

		// ── 14. Translation Download ──
		$this->register_translation_download_notice();

		// ── 15. CORS / CDN issue (TTS-240) ──
		// Triggered only when the front-end detector has reported a cross-origin
		// script load failure. Scoped to the AtlasVoice dashboard page.
		$cors = get_option( 'tta_cors_detected' );
		if ( is_array( $cors ) && ! empty( $cors['url'] ) ) {
			$script_host = isset( $cors['script_host'] ) ? $cors['script_host'] : '';
			$message = '<p>' . esc_html__( "A visitor's browser blocked one of our scripts because your CDN is not sending the Access-Control-Allow-Origin header. Fix your server's CORS headers and purge your CDN cache.", 'text-to-audio' ) . '</p>';
			if ( $script_host ) {
				$message .= '<p><code>' . esc_html( $script_host ) . '</code></p>';
			}

			$this->register_notice( array(
				'id'          => 'cors_cdn_issue',
				'title'       => '<h3>' . esc_html__( 'AtlasVoice: CDN / CORS issue detected', 'text-to-audio' ) . '</h3>',
				'message'     => $message,
				'type'        => 'warning',
				'dismissible' => true,
				'screens'     => array( 'toplevel_page_text-to-audio' ),
				'condition'   => function () {
					return current_user_can( 'manage_options' );
				},
				'buttons'     => array(
					array(
						'text'    => __( 'Read the fix guide', 'text-to-audio' ),
						'url'     => 'https://atlasaidev.com/docs/text-to-speech/faq/cors-cdn-errors/',
						'type'    => 'primary',
						'new_tab' => true,
					),
				),
			) );
		}

		// ── Step-rail staging / live notices (TTS-247) ──────────────────────
		// Shown only on the AtlasVoice dashboard page, branched on the current
		// mode. Staging: a persistent status notice explaining the workflow.
		// Production: a short, dismiss-once tip + doc link.
		$steprail_doc = apply_filters( 'tts_steprail_doc_url', 'https://atlasaidev.com/docs/text-to-speech/getting-started/atlasvoice-content-selector-staging-live/' );

		// While in Staging the player is hidden from visitors but still shown
		// to logged-in admins, so an admin can preview the real player and
		// confirm the right content is read aloud before going live.
		// TTS-279: this used to end "click Go Live in the top admin bar", which sent
		// people to a toolbar they may have hidden — and which was the only route
		// once the setup wizard was finished. The button below replaces that.
		$steprail_staging_msg = esc_html__( 'Your audio player is hidden from visitors while in Staging — only logged-in admins can see it, so you can confirm the right content is read aloud before going live. Use “Pick Visually” on the Settings tab to check the content, then go live to show the player to all visitors.', 'text-to-audio' );

		$this->register_notice( array(
			'id'          => 'steprail_staging',
			'title'       => '<h3>' . esc_html__( '🎚️ AtlasVoice is in Staging — not visible to visitors yet', 'text-to-audio' ) . '</h3>',
			'message'     => '<p>' . $steprail_staging_msg . '</p>',
			'type'        => 'info',
			'dismissible' => false,
			'screens'     => array( 'toplevel_page_text-to-audio' ),
			'condition'   => function () {
				if ( ! current_user_can( 'manage_options' ) ) { return false; }
				if ( ! class_exists( '\\TTA\\AtlasVoice\\Mode' ) ) { return false; }
				return \TTA\AtlasVoice\Mode::get() !== 'production';
			},
			'buttons'     => array(
				// TTS-279: the action the user actually came for is primary; the
				// documentation link demotes to secondary. Opens the shared dialog
				// from Mode::render_inline_script().
				array(
					'text'  => __( 'Go live now', 'text-to-audio' ),
					'url'   => '#',
					'type'  => 'primary',
					'icon'  => 'megaphone',
					'attrs' => array( 'data-atlasvoice-action' => 'go-live' ),
				),
				array(
					'text'    => __( 'How Staging → Live works', 'text-to-audio' ),
					'url'     => $steprail_doc,
					'type'    => 'secondary',
					'new_tab' => true,
				),
			),
		) );

		/**
		 * TTS-279: one-line staging reminder on every OTHER wp-admin screen.
		 *
		 * Staging is a silent failure — the logged-in admin sees the player working
		 * while visitors get nothing — so an admin who never opens the AtlasVoice
		 * page would otherwise never find out. Deliberately short: the full
		 * explanation lives in steprail_staging above, and repeating it everywhere
		 * would be a nag.
		 *
		 * Dismissible, and the dismissal is permanent (stored in user meta), unlike
		 * steprail_staging which stays put on the plugin's own page.
		 */
		$this->register_notice( array(
			'id'          => 'staging_sitewide',
			'title'       => '',
			'message'     => '<p>' . esc_html__( 'AtlasVoice is in Staging — visitors can’t hear your audio player yet.', 'text-to-audio' ) . '</p>',
			'type'        => 'warning',
			'dismissible' => true,
			// Empty screens = every admin screen; the condition below carves out
			// the AtlasVoice page so two staging warnings never stack.
			'screens'     => array(),
			'condition'   => function () {
				if ( ! current_user_can( 'manage_options' ) ) { return false; }
				if ( ! class_exists( '\\TTA\\AtlasVoice\\Mode' ) ) { return false; }
				if ( \TTA\AtlasVoice\Mode::get() === 'production' ) { return false; }

				// The buttons need the shared dialog; if it won't be emitted on this
				// request there is no point showing a button that cannot work.
				if ( ! \TTA\AtlasVoice\Mode::should_render_go_live_ui() ) { return false; }

				$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

				return ! ( $screen && 'toplevel_page_text-to-audio' === $screen->id );
			},
			'buttons'     => array(
				array(
					'text'  => __( 'Go live now', 'text-to-audio' ),
					'url'   => '#',
					'type'  => 'primary',
					'attrs' => array( 'data-atlasvoice-action' => 'go-live' ),
				),
			),
		) );

		$this->register_notice( array(
			'id'          => 'steprail_production',
			'title'       => '<h3>' . esc_html__( '✅ AtlasVoice is Live', 'text-to-audio' ) . '</h3>',
			'message'     => '<p>' . esc_html__( 'Tip: AtlasVoice has a Staging → Live workflow. Before a post’s audio goes out, you can verify exactly what gets read with “Pick Visually”, then Go Live — so listeners never hear the wrong content.', 'text-to-audio' ) . '</p>',
			'type'        => 'success',
			'dismissible' => true,
			'show_once'   => true,
			'screens'     => array( 'toplevel_page_text-to-audio' ),
			'condition'   => function () {
				if ( ! current_user_can( 'manage_options' ) ) { return false; }
				if ( ! class_exists( '\\TTA\\AtlasVoice\\Mode' ) ) { return false; }
				return \TTA\AtlasVoice\Mode::get() === 'production';
			},
			'buttons'     => array(
				array(
					'text'    => __( 'Learn more', 'text-to-audio' ),
					'url'     => $steprail_doc,
					'type'    => 'secondary',
					'new_tab' => true,
				),
			),
		) );
	}

	// =========================================================================
	// TTS-320: AtlasVoice TTS launch notices
	// =========================================================================

	/**
	 * Where the AtlasVoice TTS notices may appear. wp.org Guideline 11: not on
	 * every admin screen — only the Dashboard, Plugins and AtlasVoice's own page.
	 *
	 * @return string[]
	 */
	private static function atlasvoice_screens() {
		return array_merge( self::wp_screens(), array( 'toplevel_page_text-to-audio' ) );
	}

	/**
	 * Only WordPress's Dashboard and Plugins screens, for a notice whose message
	 * AtlasVoice's own page already shows as a card (no saying it twice).
	 *
	 * @return string[]
	 */
	private static function wp_screens() {
		return array( 'dashboard', 'dashboard-network', 'plugins', 'plugins-network' );
	}

	/**
	 * A site that reads posts with the browser voice and has not connected
	 * AtlasVoice TTS. Pro sites are left alone (a presence check, used only to
	 * decide whether to show the notice).
	 *
	 * @return bool
	 */
	private static function is_browser_voice_site() {
		return 1 === (int) get_player_id()
			&& ! TTA_AtlasVoice_Service::is_connected()
			&& ! is_atlasvoice_addon_functional();
	}

	/**
	 * The 95% and 100% warnings. Ids carry the allowance month, so a dismissed
	 * warning comes back next month (a new id), never within the same month.
	 */
	private function register_usage_notices() {
		$usage = TTA_AtlasVoice_Service::usage_summary();
		if ( ! in_array( $usage['band'], array( 'low', 'out' ), true ) || '' === $usage['cycle'] ) {
			return;
		}

		$reset_date = date_i18n( get_option( 'date_format' ), $usage['resets_at'] );
		$cta        = TTA_AtlasVoice_Service::upgrade_cta();
		$buttons    = array(
			array(
				'text' => __( 'See usage and options', 'text-to-audio' ),
				'url'  => admin_url( 'admin.php?page=text-to-audio#/listening' ),
				'type' => 'primary',
			),
		);
		if ( '' !== $cta['url'] ) {
			$buttons[] = array(
				'text'    => $cta['text'],
				'url'     => $cta['url'],
				'type'    => 'secondary',
				'new_tab' => true,
			);
		}

		if ( 'low' === $usage['band'] ) {
			$message = $usage['run_out']
				/* translators: 1: date the allowance is expected to run out, 2: date it resets. */
				? sprintf( __( 'At this pace it runs out around %1$s. After that, new and edited posts are read by the browser voice until %2$s. Posts that already have audio keep playing.', 'text-to-audio' ), date_i18n( get_option( 'date_format' ), $usage['run_out'] ), $reset_date )
				/* translators: %s: date the allowance resets. */
				: sprintf( __( 'When it runs out, new and edited posts are read by the browser voice until %s. Posts that already have audio keep playing.', 'text-to-audio' ), $reset_date );

			$this->register_notice( array(
				'id'          => 'atlasvoice_usage_low_' . $usage['cycle'],
				/* translators: %s: number of characters left this month. */
				'title'       => '<h3>' . esc_html( sprintf( __( 'AtlasVoice: %s characters left this month', 'text-to-audio' ), number_format_i18n( (int) $usage['left'] ) ) ) . '</h3>',
				'message'     => '<p>' . esc_html( $message ) . '</p>',
				'type'        => 'warning',
				'dismissible' => true,
				'screens'     => self::atlasvoice_screens(),
				'condition'   => function () {
					return current_user_can( 'manage_options' );
				},
				'buttons'     => $buttons,
			) );

			return;
		}

		$this->register_notice( array(
			'id'          => 'atlasvoice_usage_out_' . $usage['cycle'],
			'title'       => '<h3>' . esc_html__( 'AtlasVoice: this month’s allowance is used up', 'text-to-audio' ) . '</h3>',
			/* translators: %s: date the allowance resets. */
			'message'     => '<p>' . esc_html( sprintf( __( 'New and edited posts are read by the browser voice until %s. Posts that already have audio keep playing normally.', 'text-to-audio' ), $reset_date ) ) . '</p>',
			'type'        => 'error',
			'dismissible' => true,
			'screens'     => self::atlasvoice_screens(),
			'condition'   => function () {
				return current_user_can( 'manage_options' );
			},
			'buttons'     => $buttons,
		) );
	}

	/**
	 * TTS-385: AtlasVoice Cloud cannot make new audio for a reason other than
	 * the allowance (that one has its own notice above): the voice is not in the
	 * plan, or the service is busy or unreachable. Visitors get the fallback
	 * player meanwhile; only the site admin is told why.
	 */
	private function register_pause_notice() {
		if ( ! method_exists( TTA_AtlasVoice_Service::class, 'pause_reason' ) ) {
			return;
		}
		$reason = TTA_AtlasVoice_Service::pause_reason();
		if ( '' === $reason || in_array( $reason, array( 'quota_exceeded', 'approval_required' ), true ) ) {
			return;
		}

		$listening = array(
			'text' => __( 'Open Listening', 'text-to-audio' ),
			'url'  => admin_url( 'admin.php?page=text-to-audio#/listening' ),
			'type' => 'primary',
		);

		if ( 'engine_not_in_plan' === $reason ) {
			$cta     = TTA_AtlasVoice_Service::upgrade_cta();
			$buttons = array( $listening );
			if ( '' !== $cta['url'] ) {
				$buttons[] = array( 'text' => $cta['text'], 'url' => $cta['url'], 'type' => 'secondary', 'new_tab' => true );
			}
			$this->register_notice( array(
				// One id per day: dismissing hides it until tomorrow, while the cause lasts.
				'id'          => 'atlasvoice_paused_plan_' . gmdate( 'Ymd' ),
				'title'       => '<h3>' . esc_html__( 'AtlasVoice: the chosen voice is not in your AtlasVoice Cloud plan', 'text-to-audio' ) . '</h3>',
				'message'     => '<p>' . esc_html__( 'New audio is paused, so visitors hear the fallback player instead of an error. Posts that already have audio keep playing. Choose a voice in your plan, or make this site Premium.', 'text-to-audio' ) . '</p>',
				'type'        => 'warning',
				'dismissible' => true,
				'screens'     => self::atlasvoice_screens(),
				'condition'   => function () {
					return current_user_can( 'manage_options' );
				},
				'buttons'     => $buttons,
			) );

			return;
		}

		$this->register_notice( array(
			'id'          => 'atlasvoice_paused_service_' . gmdate( 'YmdH' ),
			'title'       => '<h3>' . esc_html__( 'AtlasVoice: the voice service did not answer', 'text-to-audio' ) . '</h3>',
			/* translators: %s: time the next try happens. */
			'message'     => '<p>' . esc_html( sprintf( __( 'Visitors hear the fallback player for a few minutes instead of an error. New audio is tried again after %s. Posts that already have audio keep playing.', 'text-to-audio' ), wp_date( get_option( 'time_format' ), TTA_AtlasVoice_Service::paused_until() ) ) ) . '</p>',
			'type'        => 'info',
			'dismissible' => true,
			'screens'     => self::atlasvoice_screens(),
			'condition'   => function () {
				return current_user_can( 'manage_options' );
			},
			'buttons'     => array( $listening ),
		) );
	}

	/**
	 * "Updated — roll back if something broke", for two weeks after an update.
	 */
	private function register_updated_notice() {
		$history = TTA_Rollback::version_history();
		if ( empty( $history['previous'] ) || ! version_compare( $history['current'], $history['previous'], '>' ) ) {
			return;
		}
		if ( time() - (int) $history['updated_at'] > 14 * DAY_IN_SECONDS ) {
			return;
		}

		$this->register_notice( array(
			'id'          => 'atlasvoice_updated_' . str_replace( '.', '_', $history['current'] ),
			/* translators: %s: plugin version number. */
			'title'       => '<h3>' . esc_html( sprintf( __( 'AtlasVoice updated to %s', 'text-to-audio' ), $history['current'] ) ) . '</h3>',
			'message'     => '<p>' . esc_html__( 'If something on your site doesn’t work as before, you can go back to the previous version. Your settings and audio files are kept.', 'text-to-audio' ) . '</p>',
			'type'        => 'success',
			'dismissible' => true,
			'screens'     => array( 'dashboard', 'dashboard-network', 'plugins', 'plugins-network' ),
			'condition'   => function () {
				return TTA_Rollback::is_available();
			},
			'buttons'     => array(
				array(
					'text' => __( 'Roll back', 'text-to-audio' ),
					'url'  => TTA_Rollback::screen_url(),
					'type' => 'secondary',
				),
			),
		) );
	}

	/**
	 * How long a dismissal lasts for the notices above. Dismissals arrive over
	 * AJAX, where notices are not registered (see lazy_register_notices), so
	 * the rules must be known without registering them. Ids ending in '*'
	 * match a prefix.
	 *
	 * @param string $notice_id
	 * @return array|null {reshow_after_days, max_dismissals}
	 */
	private static function dismiss_policy( $notice_id ) {
		$policies = array(
			'atlasvoice_tts_intro'   => array( 'reshow_after_days' => 30, 'max_dismissals' => 3 ),
			// The X on the review request waits like "Ask me later".
			'review'                 => array( 'reshow_after_days' => TTA_Review_Prompt::SNOOZE_DAYS, 'max_dismissals' => 0 ),
			// One id per month / per version: dismissed means gone for good.
			'atlasvoice_usage_low_*' => array( 'reshow_after_days' => 0, 'max_dismissals' => 0 ),
			'atlasvoice_usage_out_*' => array( 'reshow_after_days' => 0, 'max_dismissals' => 0 ),
			'atlasvoice_updated_*'   => array( 'reshow_after_days' => 0, 'max_dismissals' => 0 ),
		);

		foreach ( $policies as $key => $policy ) {
			$prefix = rtrim( $key, '*' );
			if ( $key === $notice_id || ( $prefix !== $key && 0 === strpos( $notice_id, $prefix ) ) ) {
				return $policy;
			}
		}

		return null;
	}

	// =========================================================================
	// Display Pipeline
	// =========================================================================

	/**
	 * TTS-347: the kinds of notice, most pressing first. Outside AtlasVoice's
	 * own page a screen gets at most one AtlasVoice notice: the first of
	 * these that has something to say.
	 */
	const PRIORITIES = array( 'problem', 'staging', 'usage', 'update', 'setup', 'review', 'news' );

	/**
	 * The kind of a notice: what it was registered with, else worked out
	 * from its id, else "news".
	 *
	 * @param string $notice_id Notice ID.
	 * @param array  $notice    Notice configuration.
	 * @return string One of PRIORITIES.
	 */
	public static function priority_of( $notice_id, array $notice = array() ) {
		$kind = isset( $notice['priority'] ) ? (string) $notice['priority'] : '';

		if ( '' === $kind ) {
			$by_id = array(
				'browser_support'        => 'problem',
				'cors_cdn_issue'         => 'problem',
				'pro_update_required'    => 'problem',
				'pro_writable'           => 'problem',
				'pro_writable_permanent' => 'problem',
				'atlasvoice_tts_pending' => 'problem',
				'steprail_staging'       => 'staging',
				'staging_sitewide'       => 'staging',
				'steprail_production'    => 'staging',
				'features'               => 'update',
				'translation'            => 'update',
				'onboarding'             => 'setup',
				'atlasvoice_tts_intro'   => 'setup',
				'review'                 => 'review',
			);
			if ( isset( $by_id[ $notice_id ] ) ) {
				$kind = $by_id[ $notice_id ];
			} elseif ( 0 === strpos( (string) $notice_id, 'atlasvoice_usage_' ) ) {
				$kind = 'usage';
			} elseif ( 0 === strpos( (string) $notice_id, 'atlasvoice_updated_' ) ) {
				// "AtlasVoice updated to x.y.z", with the way back to the version before.
				$kind = 'update';
			} elseif ( 0 === strpos( (string) $notice_id, 'milestone' ) ) {
				$kind = 'review';
			}
		}

		/**
		 * Filters the kind of an AtlasVoice notice.
		 *
		 * @param string $kind      One of TTA_Notices::PRIORITIES.
		 * @param string $notice_id Notice ID.
		 */
		$kind = (string) apply_filters( 'atlasvoice_notice_priority', $kind, $notice_id );

		return in_array( $kind, self::PRIORITIES, true ) ? $kind : 'news';
	}

	/**
	 * Whether a screen gets one notice at a time: the new admin is in use and
	 * the screen is not AtlasVoice's own page (there every notice goes into
	 * the Notices bell).
	 *
	 * @return bool
	 */
	public static function one_at_a_time() {
		if ( ! class_exists( '\\TTA_Admin\\Admin_App' ) || ! \TTA_Admin\Admin_App::is_enabled() ) {
			return false;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only reads which admin page is open.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		return 'text-to-audio' !== $page;
	}

	/**
	 * The registered notices, most pressing kind first; within a kind, in
	 * the order they were registered.
	 *
	 * @return array<string, array>
	 */
	public function notices_by_priority() {
		$rank  = array_flip( self::PRIORITIES );
		$order = array();
		$index = 0;

		foreach ( $this->notices as $notice_id => $notice ) {
			$order[ $notice_id ] = array( $rank[ self::priority_of( $notice_id, $notice ) ], $index++ );
		}
		uasort(
			$order,
			static function ( $a, $b ) {
				return $a[0] === $b[0] ? $a[1] - $b[1] : $a[0] - $b[0];
			}
		);

		$sorted = array();
		foreach ( array_keys( $order ) as $notice_id ) {
			$sorted[ $notice_id ] = $this->notices[ $notice_id ];
		}

		return $sorted;
	}

	/**
	 * Display all active notices.
	 */
	public function display_notices() {
		// TTS-347: with the new screens on, outside AtlasVoice's own page a screen
		// gets one AtlasVoice notice: the most pressing kind that prints something.
		if ( self::one_at_a_time() ) {
			foreach ( $this->notices_by_priority() as $notice_id => $notice ) {
				if ( $this->print_notice( $notice_id, $notice ) ) {
					return;
				}
			}

			return;
		}

		$shown = 0;
		foreach ( $this->notices as $notice_id => $notice ) {
			if ( empty( $notice['solo'] ) && $this->print_notice( $notice_id, $notice ) ) {
				++$shown;
			}
		}
		// A 'solo' notice (the review request) never shares the page with
		// another of our notices, and only one solo notice shows at a time.
		foreach ( $this->notices as $notice_id => $notice ) {
			if ( ! empty( $notice['solo'] ) && 0 === $shown && $this->print_notice( $notice_id, $notice ) ) {
				++$shown;
			}
		}
	}

	/**
	 * Print one notice and say whether anything visible was printed. Some
	 * render callbacks output nothing (their work moved to JavaScript), so they
	 * must not count as a notice on the page.
	 *
	 * @param string $notice_id Notice ID.
	 * @param array  $notice    Notice configuration.
	 * @return bool
	 */
	private function print_notice( $notice_id, $notice ) {
		ob_start();
		$this->display_notice( $notice_id, $notice );
		$html = (string) ob_get_contents();
		ob_end_flush();
		return '' !== trim( $html );
	}

	/**
	 * Display a single notice through the full pipeline.
	 *
	 * @param string $notice_id Notice ID.
	 * @param array  $notice    Notice configuration.
	 * @return bool True when the notice was printed.
	 */
	private function display_notice( $notice_id, $notice ) {

		// 1. Condition check.
		if ( is_callable( $notice['condition'] ) && ! call_user_func( $notice['condition'] ) ) {
			return false;
		}

		// 2. Auto-dismiss condition.
		if ( is_callable( $notice['auto_dismiss_condition'] ) && call_user_func( $notice['auto_dismiss_condition'] ) ) {
			$user_id = get_current_user_id();
			update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );
			// Also write legacy key for consistency.
			if ( ! empty( $notice['legacy_dismiss_meta'] ) ) {
				update_user_meta( $user_id, $notice['legacy_dismiss_meta'], true );
			}
			return false;
		}

		// 3. Screen check.
		if ( ! empty( $notice['screens'] ) && ! $this->is_current_screen( $notice['screens'] ) ) {
			return false;
		}

		// 4. Version reset check.
		if ( ! empty( $notice['version'] ) && ! empty( $notice['version_option'] ) ) {
			$stored_version = get_option( $notice['version_option'], '' );
			if ( $stored_version !== $notice['version'] && ! empty( $stored_version ) ) {
				// Version changed — reset dismiss state for all users of this notice.
				$user_id = get_current_user_id();
				delete_user_meta( $user_id, 'tta_dismiss_' . $notice_id );
				if ( ! empty( $notice['legacy_dismiss_meta'] ) ) {
					delete_user_meta( $user_id, $notice['legacy_dismiss_meta'] );
				}
				if ( ! empty( $notice['legacy_option_key'] ) ) {
					delete_option( $notice['legacy_option_key'] );
				}
			}
			// Ensure version flag is set.
			if ( empty( $stored_version ) || $stored_version !== $notice['version'] ) {
				update_option( $notice['version_option'], $notice['version'], false );
			}
		}

		// 5. Dismissed check.
		if ( $notice['dismissible'] && $this->is_dismissed( $notice_id, $notice ) ) {
			return false;
		}

		// 6. Show-once check.
		if ( $notice['show_once'] ) {
			$user_id = get_current_user_id();
			$shown   = get_user_meta( $user_id, 'tta_shown_' . $notice_id, true );
			if ( $shown ) {
				return false;
			}
			update_user_meta( $user_id, 'tta_shown_' . $notice_id, true );
		}

		// 7. Click tracking limit check.
		$total_clicks = 0;
		$user_clicked = false;
		if ( $notice['track_clicks'] ) {
			$total_clicks = (int) get_option( 'tta_clicks_' . $notice_id, 0 );
			$user_clicked = get_user_meta( get_current_user_id(), 'tta_clicked_' . $notice_id, true );

			if ( $notice['max_clicks'] > 0 && $total_clicks >= $notice['max_clicks'] ) {
				return false;
			}
		}

		// 8. Dynamic message via callback.
		if ( is_callable( $notice['message_callback'] ) ) {
			$notice['message'] = call_user_func( $notice['message_callback'] );
		}

		// 9. Render — custom or standard.
		if ( is_callable( $notice['render_callback'] ) ) {
			call_user_func( $notice['render_callback'], $notice_id, $notice );
		} else {
			$this->render_notice( $notice_id, $notice, $total_clicks, $user_clicked );
		}

		if ( is_callable( $notice['on_render'] ) ) {
			call_user_func( $notice['on_render'], $notice_id );
		}

		return true;
	}

	// =========================================================================
	// Rendering
	// =========================================================================

	/**
	 * Render a standard notice HTML.
	 *
	 * @param string $notice_id    Notice ID.
	 * @param array  $notice       Notice configuration.
	 * @param int    $total_clicks Total clicks count.
	 * @param bool   $user_clicked Whether current user already clicked.
	 */
	private function render_notice( $notice_id, $notice, $total_clicks = 0, $user_clicked = false ) {

		$type_colors = array(
			'info'    => '#2563EB',
			'success' => '#00a32a',
			'warning' => '#ffc107',
			'error'   => '#dc3545',
		);

		$border_color      = isset( $type_colors[ $notice['type'] ] ) ? $type_colors[ $notice['type'] ] : $type_colors['info'];
		$dismissible_class = $notice['dismissible'] ? 'is-dismissible' : '';
		$rtl_dir           = function_exists( 'tta_is_rtl' ) && tta_is_rtl() ? 'ltr' : 'auto';

		?>
		<div class="notice notice-<?php echo esc_attr( $notice['type'] ); ?> <?php echo esc_attr( $dismissible_class ); ?> tta-admin-notice"
		     data-notice-id="<?php echo esc_attr( $notice_id ); ?>"
		     dir="<?php echo esc_attr( $rtl_dir ); ?>"
		     style="position: relative; border-left-color: <?php echo esc_attr( $border_color ); ?>; padding: 20px;">

			<?php if ( $notice['dismissible'] ) : ?>
			<button type="button" class="notice-dismiss tta-notice-dismiss" data-notice-id="<?php echo esc_attr( $notice_id ); ?>">
				<span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'text-to-audio' ); ?></span>
			</button>
			<?php endif; ?>

			<div style="display: flex; align-items: center; gap: 20px;">
				<?php if ( ! empty( $notice['icon'] ) ) : ?>
				<div style="flex-shrink: 0;">
					<span style="font-size: 48px;"><?php echo esc_html( $notice['icon'] ); ?></span>
				</div>
				<?php endif; ?>

				<div style="flex-grow: 1;">
					<?php if ( ! empty( $notice['title'] ) ) : ?>
					<div style="margin: 0 0 10px 0;">
						<?php echo wp_kses_post( $notice['title'] ); ?>
					</div>
					<?php endif; ?>

					<?php if ( ! empty( $notice['message'] ) ) : ?>
					<div style="margin: 0 0 10px 0; font-size: 14px; line-height: 1.6;">
						<div class="tta-review-notice-logo"></div>
						<?php echo wp_kses_post( $notice['message'] ); ?>
					</div>
					<?php endif; ?>

					<?php if ( $user_clicked ) : ?>
					<div style="background: #d1ecf1; border: 1px solid #bee5eb; border-radius: 4px; padding: 10px 15px; margin-bottom: 10px;">
						<strong style="color: #0c5460;"><?php esc_html_e( 'You have already responded to this notice.', 'text-to-audio' ); ?></strong>
					</div>
					<?php endif; ?>

					<?php if ( ! empty( $notice['buttons'] ) ) : ?>
					<div style="display: flex; gap: 10px; margin-top: 15px; flex-wrap: wrap;">
						<?php foreach ( $notice['buttons'] as $button ) : ?>
							<?php echo $this->render_button( $notice_id, $button, $border_color ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_button() escapes every value it prints. ?>
						<?php endforeach; ?>
					</div>
					<?php endif; ?>

					<?php if ( ! empty( $notice['footer_text'] ) ) : ?>
					<p style="margin: 12px 0 0 0; font-size: 12px; color: #666; line-height: 1.5;">
						<?php echo wp_kses_post( $notice['footer_text'] ); ?>
					</p>
					<?php endif; ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a single button.
	 *
	 * @param string $notice_id    Notice ID.
	 * @param array  $button       Button configuration.
	 * @param string $border_color The notice border color.
	 * @return string Button HTML.
	 */
	private function render_button( $notice_id, $button, $border_color ) {
		$btn_defaults = array(
			'text'             => __( 'Click Here', 'text-to-audio' ),
			'url'              => '#',
			'type'             => 'primary',
			'icon'             => '',
			'action'           => '',
			'track'            => false,
			'new_tab'          => false,
			'dismiss_on_click' => false,
			// TTS-279: extra HTML attributes, so a notice button can trigger shared
			// client behaviour (the Go Live dialog) instead of navigating somewhere.
			'attrs'            => array(),
		);

		$btn = wp_parse_args( $button, $btn_defaults );

		$btn_class = $btn['type'] === 'primary' ? 'button-primary' : 'button-secondary';
		$btn_style = $btn['type'] === 'primary'
			? 'background: ' . esc_attr( $border_color ) . '; border-color: ' . esc_attr( $border_color ) . '; padding: 8px 20px; height: auto; font-size: 14px;'
			: 'padding: 8px 20px; height: auto; font-size: 14px;';

		$data_attrs = '';
		$css_class  = 'button ' . esc_attr( $btn_class );

		if ( ! empty( $btn['action'] ) ) {
			// AJAX action button.
			$css_class  .= ' tta-notice-action-btn';
			$data_attrs .= ' data-action="' . esc_attr( $btn['action'] ) . '"';
			if ( $btn['track'] ) {
				$data_attrs .= ' data-track="true"';
			}
		} elseif ( $btn['url'] && $btn['url'] !== '#' ) {
			// URL button.
			$css_class .= ' tta-notice-url-btn';
			if ( $btn['dismiss_on_click'] ) {
				$data_attrs .= ' data-dismiss-on-click="true"';
			}
			if ( $btn['new_tab'] ) {
				$data_attrs .= ' data-new-tab="true"';
			}
		}

		// TTS-279: emitted for every button type, including url === '#' buttons
		// that exist purely to open a dialog.
		if ( ! empty( $btn['attrs'] ) && is_array( $btn['attrs'] ) ) {
			foreach ( $btn['attrs'] as $attr_name => $attr_value ) {
				$data_attrs .= ' ' . esc_attr( $attr_name ) . '="' . esc_attr( $attr_value ) . '"';
			}
		}

		ob_start();
		?>
		<a href="<?php echo esc_url( $btn['url'] ); ?>"
		   class="<?php echo esc_attr( $css_class ); ?>"
		   data-notice-id="<?php echo esc_attr( $notice_id ); ?>"
		   <?php echo $data_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each name and value was passed through esc_attr() above. ?>
		   style="<?php echo esc_attr( $btn_style ); ?>"
		   <?php echo ( $btn['new_tab'] && $btn['url'] && '#' !== $btn['url'] ) ? 'target="_blank" rel="noopener"' : ''; ?>>
			<?php if ( ! empty( $btn['icon'] ) ) : ?>
			<span class="dashicons dashicons-<?php echo esc_attr( $btn['icon'] ); ?>" style="margin-top: 3px;"></span>
			<?php endif; ?>
			<?php echo esc_html( $btn['text'] ); ?>
		</a>
		<?php
		return ob_get_clean();
	}

	// =========================================================================
	// Dismissal Logic
	// =========================================================================

	/**
	 * Check if a notice is dismissed for the current user.
	 *
	 * Handles backward compatibility with legacy meta keys and timed re-show.
	 *
	 * @param string $notice_id Notice ID.
	 * @param array  $notice    Notice configuration.
	 * @return bool
	 */
	private function is_dismissed( $notice_id, $notice ) {
		$user_id = get_current_user_id();

		// 1. Check legacy meta key first (backward compatibility).
		if ( ! empty( $notice['legacy_dismiss_meta'] ) ) {
			$legacy_dismissed = get_user_meta( $user_id, $notice['legacy_dismiss_meta'], true );
			if ( $legacy_dismissed ) {
				// Migrate: also set new standardized key.
				update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );

				// If timed re-show, check if cooldown expired.
				if ( $notice['reshow_after_days'] > 0 && ! empty( $notice['legacy_option_key'] ) ) {
					$next_timestamp = get_option( $notice['legacy_option_key'] );
					if ( ! empty( $next_timestamp ) && time() > $next_timestamp ) {
						// Cooldown expired — clear dismiss to re-show.
						delete_user_meta( $user_id, 'tta_dismiss_' . $notice_id );
						delete_user_meta( $user_id, $notice['legacy_dismiss_meta'] );
						return false;
					}
				}
				return true;
			}
		}

		// 2. Check new standardized key.
		$dismissed = get_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );
		if ( $dismissed ) {
			// If timed re-show, check cooldown.
			if ( $notice['reshow_after_days'] > 0 ) {
				$reshow_key     = 'tta_reshow_' . $notice_id;
				$next_timestamp = get_option( $reshow_key );
				// Also check legacy option key.
				if ( empty( $next_timestamp ) && ! empty( $notice['legacy_option_key'] ) ) {
					$next_timestamp = get_option( $notice['legacy_option_key'] );
				}
				if ( ! empty( $next_timestamp ) && time() > $next_timestamp ) {
					// Cooldown expired — clear dismiss.
					delete_user_meta( $user_id, 'tta_dismiss_' . $notice_id );
					if ( ! empty( $notice['legacy_dismiss_meta'] ) ) {
						delete_user_meta( $user_id, $notice['legacy_dismiss_meta'] );
					}
					return false;
				}
			}
			return true;
		}

		// 3. Check legacy option key for timed re-show (no dismiss meta set but cooldown active).
		if ( ! empty( $notice['legacy_option_key'] ) ) {
			$next_timestamp = get_option( $notice['legacy_option_key'] );
			if ( ! empty( $next_timestamp ) && is_numeric( $next_timestamp ) && time() <= $next_timestamp ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if current screen matches.
	 *
	 * @param array $screens Screen IDs.
	 * @return bool
	 */
	private function is_current_screen( $screens ) {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}
		return in_array( $screen->id, $screens, true );
	}

	// =========================================================================
	// AJAX Handlers
	// =========================================================================

	/**
	 * AJAX handler for dismissing notices (new system).
	 */
	public function ajax_dismiss_notice() {
		check_ajax_referer( 'tta_notice_nonce', 'nonce' );

		$notice_id = isset( $_POST['notice_id'] ) ? sanitize_text_field( wp_unslash( $_POST['notice_id'] ) ) : '';

		if ( empty( $notice_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid notice ID.', 'text-to-audio' ) ) );
		}

		$user_id = get_current_user_id();
		$notice  = isset( $this->notices[ $notice_id ] ) ? $this->notices[ $notice_id ] : null;

		// TTS-320: notices with their own dismissal rules (known without registering).
		$policy = self::dismiss_policy( $notice_id );
		if ( ! $notice && $policy ) {
			update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );
			if ( 'review' === $notice_id ) {
				TTA_Review_Prompt::answer( 'later' );
			}

			$count = (int) get_user_meta( $user_id, 'tta_dismiss_count_' . $notice_id, true ) + 1;
			update_user_meta( $user_id, 'tta_dismiss_count_' . $notice_id, $count );

			$final = $policy['max_dismissals'] > 0 && $count >= $policy['max_dismissals'];
			if ( $policy['reshow_after_days'] > 0 && ! $final ) {
				update_option( 'tta_reshow_' . $notice_id, time() + DAY_IN_SECONDS * $policy['reshow_after_days'], false );
			} else {
				// No reshow time: is_dismissed() keeps it dismissed for good.
				delete_option( 'tta_reshow_' . $notice_id );
			}

			wp_send_json_success( array( 'message' => __( 'Notice dismissed.', 'text-to-audio' ) ) );
		}

		// Save new standardized dismiss key.
		update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );

		// Also save legacy meta key for backward compatibility.
		if ( $notice && ! empty( $notice['legacy_dismiss_meta'] ) ) {
			update_user_meta( $user_id, $notice['legacy_dismiss_meta'], true );
		}

		// Save timed re-show option if configured.
		if ( $notice && $notice['reshow_after_days'] > 0 ) {
			$next_time = time() + ( DAY_IN_SECONDS * $notice['reshow_after_days'] );
			update_option( 'tta_reshow_' . $notice_id, $next_time, false );

			// Also save to legacy option key.
			if ( ! empty( $notice['legacy_option_key'] ) ) {
				update_option( $notice['legacy_option_key'], $next_time, false );
			}
		} elseif ( ! $notice ) {
			// Notices are not registered during AJAX (lazy_register_notices skips them
			// to prevent memory exhaustion). Without the notice config we can't read
			// reshow_after_days, so write a 90-day fallback to tta_reshow_{id}.
			// This prevents any stale legacy option timestamp (e.g.
			// tta_translation_notice_next_show_time) from being treated as
			// "cooldown expired" by is_dismissed() on the very next page load,
			// which would silently clear the dismiss meta and re-show the notice.
			update_option( 'tta_reshow_' . $notice_id, time() + ( 90 * DAY_IN_SECONDS ), false );
		}

		wp_send_json_success( array( 'message' => __( 'Notice dismissed.', 'text-to-audio' ) ) );
	}

	/**
	 * Legacy AJAX handler — maps old `tta_hide_notice` action to new system.
	 *
	 * This maintains backward compatibility with any cached admin pages
	 * that still use the old inline JS sending `which` parameter.
	 */
	public function ajax_dismiss_notice_legacy() {
		check_ajax_referer( 'tta_notice_nonce' );

		// Map old 'which' values to new notice IDs.
		$legacy_map = array(
			'onboarding'                  => 'onboarding',
			'translate'                   => 'translation',
			'voice_and_language'          => 'voice_language_mismatch',
			'features'                    => 'features',
			'promotion_black_friday_close' => 'promotion',
			'ar_vr_plugin'                => 'ar_vr_plugin',
			'compitable'                  => 'compatible',
			'rating'                      => 'review',
			'feedback'                    => 'feedback',
			'setup'                       => 'setup',
			'analytics'                   => 'analytics',
			'writable'                    => 'writable',
		);

		$which = isset( $_REQUEST['which'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['which'] ) ) : '';

		if ( empty( $which ) || ! isset( $legacy_map[ $which ] ) ) {
			wp_send_json_error( __( 'Invalid Request.', 'text-to-audio' ) );
			wp_die();
		}

		// Inject mapped notice_id and call new handler.
		$_POST['notice_id'] = $legacy_map[ $which ];
		$_POST['nonce']     = wp_create_nonce( 'tta_notice_nonce' );
		$this->ajax_dismiss_notice();
	}

	/**
	 * AJAX handler for notice action tracking.
	 */
	public function ajax_track_notice_action() {
		check_ajax_referer( 'tta_notice_nonce', 'nonce' );

		$notice_id   = isset( $_POST['notice_id'] ) ? sanitize_text_field( wp_unslash( $_POST['notice_id'] ) ) : '';
		$action_name = isset( $_POST['action_name'] ) ? sanitize_text_field( wp_unslash( $_POST['action_name'] ) ) : '';

		// Notices are not registered during AJAX (see lazy_register_notices), so
		// a notice whose buttons have their own handler is answered from here.
		$handlers = array( 'review' => array( $this, 'handle_review_action' ) );
		if ( ! isset( $this->notices[ $notice_id ] ) && isset( $handlers[ $notice_id ] ) ) {
			$result = call_user_func( $handlers[ $notice_id ], $notice_id, $action_name, wp_get_current_user() );
			wp_send_json_success( is_array( $result ) ? $result : array( 'dismiss' => true ) );
		}

		if ( empty( $notice_id ) || ! isset( $this->notices[ $notice_id ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid notice ID.', 'text-to-audio' ) ) );
		}

		$notice  = $this->notices[ $notice_id ];
		$user_id = get_current_user_id();
		$user    = wp_get_current_user();

		// Track click if enabled.
		if ( $notice['track_clicks'] ) {
			$total_clicks = (int) get_option( 'tta_clicks_' . $notice_id, 0 );

			if ( $notice['max_clicks'] > 0 && $total_clicks >= $notice['max_clicks'] ) {
				wp_send_json_error( array( 'message' => __( 'This action is no longer available.', 'text-to-audio' ) ) );
			}

			$already_clicked = get_user_meta( $user_id, 'tta_clicked_' . $notice_id, true );

			if ( ! $already_clicked ) {
				update_option( 'tta_clicks_' . $notice_id, $total_clicks + 1, false );
				update_user_meta( $user_id, 'tta_clicked_' . $notice_id, true );
			}
		}

		// Execute custom action callback.
		if ( is_callable( $notice['click_action'] ) ) {
			$result = call_user_func( $notice['click_action'], $notice_id, $action_name, $user );

			if ( is_wp_error( $result ) ) {
				wp_send_json_error( array( 'message' => $result->get_error_message() ) );
			}

			if ( is_array( $result ) ) {
				wp_send_json_success( $result );
			}
		}

		wp_send_json_success( array(
			'message' => __( 'Action tracked.', 'text-to-audio' ),
			'dismiss' => true,
		) );
	}

	// =========================================================================
	// Render Callbacks (registered via render_callback parameter)
	// =========================================================================

	/**
	 * Render browser support check (client-side script).
	 *
	 * @param string $notice_id Notice ID.
	 * @param array  $notice    Notice configuration.
	 */
	public function render_browser_support( $notice_id, $notice ) {
		// TTS-249 (I3): the client-side speechSynthesis feature-detect that
		// builds this warning notice moved into the enqueued tta-admin-notice.js
		// (strings localized via ttaNoticeData.browserSupport). No inline
		// <script> is printed here anymore.
	}

	/**
	 * Render promotion / sale banner.
	 *
	 * @param string $notice_id Notice ID.
	 * @param array  $notice    Notice configuration.
	 */
	public function render_promotion_notice( $notice_id, $notice ) {
		$rtl_dir = function_exists( 'tta_is_rtl' ) && tta_is_rtl() ? 'ltr' : 'auto';

		// Check dismissed.
		if ( $this->is_dismissed( $notice_id, $notice ) ) {
			return;
		}
		?>
		<div class="notice notice-info is-dismissible tta-admin-notice"
		     data-notice-id="<?php echo esc_attr( $notice_id ); ?>"
		     dir="<?php echo esc_attr( $rtl_dir ); ?>"
		     style="line-height: 1.5; padding: 20px;">

			<button type="button" class="notice-dismiss tta-notice-dismiss" data-notice-id="<?php echo esc_attr( $notice_id ); ?>">
				<span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'text-to-audio' ); ?></span>
			</button>

			<h3 style="margin: 0 0 8px 0;">
				<?php esc_html_e( 'AtlasVoice Pro — Limited-Time Discount', 'text-to-audio' ); ?>
			</h3>
			<p style="margin: 0 0 12px 0; font-size: 14px;">
				<?php esc_html_e( 'Save 30% on AtlasVoice Pro with the coupon code below.', 'text-to-audio' ); ?>
			</p>
			<p style="margin: 0 0 12px 0;">
				<code style="font-size: 14px; padding: 4px 8px;">ATLASNEWYEAR26</code>
			</p>
			<p>
				<a href="<?php echo esc_url( TTA_Helper::get_pro_url( 'admin', 'new_year_26' ) ); ?>"
				   class="button button-primary tta-notice-url-btn" data-notice-id="<?php echo esc_attr( $notice_id ); ?>" data-dismiss-on-click="true" data-new-tab="true"
				   target="_blank"><?php esc_html_e( 'View Pricing', 'text-to-audio' ); ?></a>
			</p>
		</div>
		<?php
	}

	// =========================================================================
	// Message Callbacks (registered via message_callback parameter)
	// =========================================================================

	/**
	 * Get translation request message with current locale language.
	 *
	 * @return string
	 */
	public function get_translation_message() {
		$languages = function_exists( 'tta_get_default_languages' ) ? tta_get_default_languages() : array();
		global $locale;

		$language        = isset( $languages[ $locale ] ) ? $languages[ $locale ] : __( 'your local language', 'text-to-audio' );
		$language_string = ' in <b>' . esc_html( $language ) . '</b>.';
		$contact_link    = '<a href="https://atlasaidev.com/contact-us/" target="_blank" style="color:blue">' . esc_html__( 'here', 'text-to-audio' ) . '</a>';
		$plugin_name     = sprintf( '<b>%s</b>', esc_html__( 'AtlasVoice', 'text-to-audio' ) );

		return sprintf(
			/* translators: 1: Language string, 2: Contact link, 3: Plugin name */
			esc_html__( 'We are seeking contributors to help translate this plugin into %1$s. If you\'re interested in assisting, we\'d love to hear from you! Please reach out to us %2$s, and we\'ll provide all the necessary guidance. Thank you for choosing %3$s.', 'text-to-audio' ),
			$language_string,
			$contact_link,
			$plugin_name
		);
	}

	/**
	 * Get random pro features message.
	 *
	 * @return string
	 */
	public function get_features_message() {
		$features = array(
			__( 'Convert unlimited characters to MP3 in bulk.', 'text-to-audio' ),
			__( 'WPML, GTranslate, TranslatePress Plugins Support', 'text-to-audio' ),
			__( 'Works with ACF, SCF, and other popular plugins.', 'text-to-audio' ),
			__( 'Google Cloud Text-to-Speech & ChatGPT Text-to-Speech (usage fees apply)', 'text-to-audio' ),
			__( 'Live integration support + 14-day money-back guarantee (conditions apply).', 'text-to-audio' ),
			__( '50+ languages support in pro version.', 'text-to-audio' ),
			__( 'Download the audio file for offline listening.', 'text-to-audio' ),
			__( 'Improved UI and Responsive of the button.', 'text-to-audio' ),
			__( 'Multiple Audio Player Support.', 'text-to-audio' ),
			__( 'Customizable content selection with CSS selectors', 'text-to-audio' ),
			__( 'Exclude content by categories, tags, IDs', 'text-to-audio' ),
			__( 'Unlimited Download MP3 files', 'text-to-audio' ),
			__( '200+ Voices with Google Cloud TTS', 'text-to-audio' ),
			__( 'Advance analytics & Text Aliases support.', 'text-to-audio' ),
		);

		// Pick 5 random features.
		$start = wp_rand( 0, count( $features ) - 1 );
		$selected = array();
		for ( $i = 0; $i < 5; $i++ ) {
			$idx        = ( $start + $i ) % count( $features );
			$selected[] = '<strong>' . ( $i + 1 ) . '. ' . $features[ $idx ] . '</strong>';
		}

		return implode( '<br/>', $selected );
	}

	/**
	 * Get the "please update the Pro add-on" message (TTS-250).
	 *
	 * Names the installed add-on version and the version required to restore the
	 * UI that now lives inside the add-on.
	 *
	 * @return string
	 */
	public function get_pro_update_required_message() {
		$installed = defined( 'TTA_PRO_VERSION' ) ? TTA_PRO_VERSION : __( 'an older version', 'text-to-audio' );

		return sprintf(
			/* translators: 1: installed Pro add-on version, 2: required Pro add-on version */
			esc_html__( 'The Listening voice settings and the AI voice-provider integrations now run inside the AtlasVoice Pro add-on. Your installed add-on (%1$s) is older than %2$s, so those screens may appear empty or stop working. Please update AtlasVoice Pro to %2$s or later to restore full functionality.', 'text-to-audio' ),
			'<strong>' . esc_html( $installed ) . '</strong>',
			'<strong>' . esc_html( TTA_REQUIRED_PRO_VERSION ) . '</strong>'
		);
	}

	/**
	 * Get analytics features message.
	 *
	 * @return string
	 */
	public function get_analytics_message() {
		$features = array(
			__( 'Number of times the MP3 file downloaded.', 'text-to-audio' ),
			__( 'Number of times the player reached the end.', 'text-to-audio' ),
			__( 'Percentage of times the play button was clicked after initiation.', 'text-to-audio' ),
			__( 'Percentage of times users listened till the end.', 'text-to-audio' ),
			__( 'Average listening time per play.', 'text-to-audio' ),
			__( 'Average number of pauses per play.', 'text-to-audio' ),
		);

		return implode( ' <br/>', $features );
	}

	// =========================================================================
	// Click Action Callbacks (registered via click_action parameter)
	// =========================================================================

	/**
	 * Handle review notice button actions.
	 *
	 * @param string   $notice_id   Notice ID.
	 * @param string   $action_name Action name (given, later, done, never).
	 * @param \WP_User $user        Current user.
	 * @return array
	 */
	public function handle_review_action( $notice_id, $action_name, $user ) {
		$user_id = $user->ID;
		$result  = array( 'dismiss' => true );
		if ( ! in_array( $action_name, array( 'given', 'done', 'never', 'later', 'help' ), true ) ) {
			$action_name = 'later';
		}

		update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );
		update_user_meta( $user_id, 'tta_review_notice_dismissed', true );

		if ( in_array( $action_name, array( 'later', 'help' ), true ) ) {
			$next_time = time() + ( DAY_IN_SECONDS * TTA_Review_Prompt::SNOOZE_DAYS );
			update_option( 'tta_review_notice_next_show_time', $next_time, false );
			update_option( 'tta_reshow_' . $notice_id, $next_time, false );
		} else {
			// given, done, never: stop for good. The review link itself opened in
			// a new tab from the button, so nothing is redirected here.
			update_option( 'tta_review_notice_next_show_time', 0, false );
		}

		TTA_Review_Prompt::answer( $action_name );

		return $result;
	}

	/**
	 * The review message, quoting the site's own success.
	 *
	 * @param array $review Result of TTA_Review_Prompt::evaluate().
	 * @return string HTML.
	 */
	private function get_review_message( $review ) {
		$count = '<strong>' . esc_html( number_format_i18n( (int) $review['count'] ) ) . '</strong>';

		switch ( $review['proof'] ) {
			case 'plays':
				/* translators: %s: number of plays. */
				$lead = sprintf( esc_html__( 'Your visitors have played your audio %s times.', 'text-to-audio' ), $count );
				break;
			case 'audio':
				/* translators: %s: number of posts. */
				$lead = sprintf( esc_html__( 'AtlasVoice has made audio for %s of your posts.', 'text-to-audio' ), $count );
				break;
			default:
				$lead = esc_html__( 'Your AtlasVoice player is live and reading your posts aloud.', 'text-to-audio' );
		}

		return '<p>' . $lead . ' ' . esc_html__( 'If it helps your site, a short review on WordPress.org helps other site owners find it. If something is not working, tell us and we will help.', 'text-to-audio' ) . '</p>';
	}

	/**
	 * Handle feedback notice button actions.
	 *
	 * @param string   $notice_id   Notice ID.
	 * @param string   $action_name Action name (given, later, done, never).
	 * @param \WP_User $user        Current user.
	 * @return array
	 */
	public function handle_feedback_action( $notice_id, $action_name, $user ) {
		$user_id = $user->ID;
		$result  = array( 'dismiss' => true );

		switch ( $action_name ) {
			case 'given':
				update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );
				update_user_meta( $user_id, 'tta_feedback_notice_dismissed', true );
				update_option( 'tta_feedback_notice_next_show_time', 0, false );
				$result['redirect_url'] = 'https://atlasaidev.com/contact-us/';
				break;

			case 'later':
				update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );
				update_user_meta( $user_id, 'tta_feedback_notice_dismissed', true );
				$next_time = time() + ( DAY_IN_SECONDS * 30 );
				update_option( 'tta_feedback_notice_next_show_time', $next_time, false );
				update_option( 'tta_reshow_' . $notice_id, $next_time, false );
				break;

			case 'done':
			case 'never':
				update_user_meta( $user_id, 'tta_dismiss_' . $notice_id, true );
				update_user_meta( $user_id, 'tta_feedback_notice_dismissed', true );
				update_option( 'tta_feedback_notice_next_show_time', 0, false );
				break;
		}

		return $result;
	}

	// =========================================================================
	// Auto-Dismiss Condition Callbacks
	// =========================================================================

	// =========================================================================
	// Usage Milestone Celebrations
	// =========================================================================

	/**
	 * Milestone definitions: threshold => notice config.
	 *
	 * @return array
	 */
	private function get_milestones() {
		return array(
			100   => array(
				'id'      => 'milestone_100',
				'message' => __( '100 plays! Your accessibility efforts are paying off. Your visitors love listening.', 'text-to-audio' ),
			),
			500   => array(
				'id'      => 'milestone_500',
				'message' => __( '500 plays! Your audio content is making a real difference for your audience.', 'text-to-audio' ),
			),
			1000  => array(
				'id'      => 'milestone_1000',
				'message' => __( '1,000 plays! You\'re making a real impact with audio content.', 'text-to-audio' ),
			),
			5000  => array(
				'id'      => 'milestone_5000',
				'message' => __( '5,000 plays! Your content is reaching thousands of listeners. Amazing!', 'text-to-audio' ),
			),
			10000 => array(
				'id'      => 'milestone_10000',
				'message' => __( '10,000 plays! You\'re a true audio content champion. Incredible milestone!', 'text-to-audio' ),
			),
		);
	}

	/**
	 * Register milestone notices.
	 *
	 * Only registers the next unreached milestone to ensure max 1 is visible.
	 */
	private function register_milestone_notices() {
		$milestones      = $this->get_milestones();
		$reached         = (array) get_option( 'tta_milestones_reached', array() );
		$total_plays     = $this->get_cached_total_plays();
		$analytics_title = __( 'AtlasVoice', 'text-to-audio' );

		// Find the next unreached milestone that qualifies.
		foreach ( $milestones as $threshold => $config ) {
			if ( in_array( $config['id'], $reached, true ) ) {
				continue;
			}

			if ( $total_plays >= $threshold ) {
				// Register only this one milestone notice (max 1 at a time).
				$milestone_id = $config['id'];
				$message      = $config['message'];

				$this->register_notice( array(
					'id'          => $milestone_id,
					'title'       => '<h3>' . esc_html( $analytics_title ) . '</h3>',
					'message'     => '<p>' . esc_html( $message ) . '</p>',
					'type'        => 'success',
					'icon'        => '',
					'dismissible' => true,
					'condition'   => function() {
						return current_user_can( 'manage_options' );
					},
					'buttons'     => array(
						array(
							'text' => __( 'View Analytics', 'text-to-audio' ),
							'url'  => admin_url( 'admin.php?page=text-to-audio#/analytics' ),
							'type' => 'primary',
						),
					),
				) );

				// Only show one milestone at a time.
				break;
			}
		}
	}

	/**
	 * Get total play count with a day-long transient cache.
	 *
	 * TTS-236: Falls through a chain of increasingly expensive strategies:
	 *   1. Running counter (O(1) option read, updated on every play write)
	 *   2. SUM(play_count) via indexed column (O(rows) DB-side aggregation)
	 *   3. Row-count-guarded PHP scan (only on small tables)
	 *   4. Last-known fallback value (always safe, never crashes)
	 *
	 * @return int
	 */
	private function get_cached_total_plays() {
		$cache_key = 'tta_milestone_total_plays';
		$cached    = get_transient( $cache_key );

		if ( false !== $cached ) {
			return (int) $cached;
		}

		// TTS-236: Skip the expensive query entirely if every notice that
		// depends on the play count has already been dismissed or reached.
		if ( $this->all_play_count_notices_dismissed() ) {
			set_transient( $cache_key, 0, DAY_IN_SECONDS );
			return 0;
		}

		$total = $this->query_total_plays();
		// TTS-236: Longer TTL — counter writes invalidate it explicitly,
		// so we don't need hourly refresh.
		set_transient( $cache_key, $total, DAY_IN_SECONDS );

		return $total;
	}

	/**
	 * TTS-236: Check if all notices that depend on play count are already dismissed.
	 * If yes, we can skip the expensive total-plays query entirely.
	 *
	 * @return bool
	 */
	private function all_play_count_notices_dismissed() {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}

		// Review notice — check per-user dismiss (the review notice is dismissible).
		$review_dismissed = (bool) get_user_meta( $user_id, 'tta_dismiss_review', true );
		if ( ! $review_dismissed ) {
			return false;
		}

		// All milestones reached or dismissed globally?
		$milestones = $this->get_milestones();
		$reached    = (array) get_option( 'tta_milestones_reached', array() );
		foreach ( $milestones as $config ) {
			if ( ! in_array( $config['id'], $reached, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Query total plays from the atlasvoice_analytics table.
	 *
	 * TTS-236: Uses multiple strategies with progressive fallback. Never crashes.
	 *
	 * @return int
	 */
	private function query_total_plays() {
		global $wpdb;

		$table_name = $wpdb->prefix . 'atlasvoice_analytics';

		// Check if table exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
		$table_exists = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) )
		);

		if ( $table_exists !== $table_name ) {
			return 0;
		}

		// TTS-236 Priority 1: running counter (O(1) option read).
		if ( class_exists( '\\TTA\\TTA_Helper' ) ) {
			$running = TTA_Helper::get_total_plays_counter();
			if ( $running !== null ) {
				return (int) $running;
			}
		}

		// TTS-236 Priority 2: SUM(play_count) via indexed column (DB-side).
		if ( class_exists( '\\TTA\\TTA_Activator' ) && TTA_Activator::play_count_column_exists() ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$total = (int) $wpdb->get_var( "SELECT COALESCE(SUM(play_count), 0) FROM {$table_name}" );
			// Cache it as the running counter so next call is O(1).
			update_option( 'tta_total_plays_counter', $total, false );
			update_option( 'tta_total_plays_fallback', $total, false );
			return $total;
		}

		// TTS-236 Priority 3: Row-count-guarded PHP scan.
		// On large tables we skip the scan entirely to prevent memory exhaustion.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$row_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table_name}" );
		$max_rows  = (int) apply_filters( 'tta_total_plays_scan_row_limit', 5000 );

		if ( $row_count > $max_rows ) {
			// Schedule background migration to populate the counter/column.
			if ( ! wp_next_scheduled( 'tta_migrate_play_count_column' ) ) {
				wp_schedule_single_event( time() + 60, 'tta_migrate_play_count_column' );
			}
			// TTS-236 Priority 4: Last-known fallback value.
			return (int) get_option( 'tta_total_plays_fallback', 0 );
		}

		// Small site — safe to scan in PHP.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows  = $wpdb->get_col( "SELECT analytics FROM {$table_name}" );
		$total = 0;
		if ( $rows ) {
			foreach ( $rows as $raw ) {
				$analytics = maybe_unserialize( $raw );
				if ( is_array( $analytics ) && isset( $analytics['play']['count'] ) ) {
					$total += (int) $analytics['play']['count'];
				}
			}
		}

		// Persist for future fallbacks.
		update_option( 'tta_total_plays_counter', $total, false );
		update_option( 'tta_total_plays_fallback', $total, false );

		return $total;
	}

	/**
	 * AJAX handler for dismissing milestone notices.
	 *
	 * Adds the milestone ID to the tta_milestones_reached option
	 * in addition to the standard per-user dismiss behavior.
	 */
	public function ajax_dismiss_milestone() {
		check_ajax_referer( 'tta_notice_nonce', 'nonce' );

		$milestone_id = isset( $_POST['milestone_id'] ) ? sanitize_text_field( wp_unslash( $_POST['milestone_id'] ) ) : '';

		if ( empty( $milestone_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid milestone ID.', 'text-to-audio' ) ) );
		}

		// Add to global milestones reached list.
		$reached = (array) get_option( 'tta_milestones_reached', array() );
		if ( ! in_array( $milestone_id, $reached, true ) ) {
			$reached[] = $milestone_id;
			update_option( 'tta_milestones_reached', $reached, false );
		}

		// Also set per-user dismiss meta (standard notice system).
		$user_id = get_current_user_id();
		update_user_meta( $user_id, 'tta_dismiss_' . $milestone_id, true );

		wp_send_json_success( array( 'message' => __( 'Milestone dismissed.', 'text-to-audio' ) ) );
	}

	/**
	 * Check if user has customized the plugin (auto-dismiss onboarding).
	 *
	 * @return bool True to auto-dismiss.
	 */
	public function check_onboarding_auto_dismiss() {
		$settings  = (array) get_option( 'tta_settings_data', array() );
		$listening = (array) get_option( 'tta_listening_settings', array() );

		// Check if user changed post types from default ['post'].
		if ( ! empty( $settings['tta__settings_allow_listening_for_post_types'] )
			&& $settings['tta__settings_allow_listening_for_post_types'] !== array( 'post' ) ) {
			return true;
		}

		// Check if user changed voice from default.
		if ( ! empty( $listening['tta__listening_voice'] )
			&& $listening['tta__listening_voice'] !== 'Google UK English Female' ) {
			return true;
		}

		return false;
	}

	// =========================================================================
	// Translation Download Notice
	// =========================================================================

	/**
	 * Register a notice prompting users to download translations for their locale.
	 *
	 * Only shows on the plugin settings page when the current locale has
	 * translations available on GitHub but not yet downloaded locally.
	 */
	private function register_translation_download_notice() {
		$locale = get_locale();

		// English doesn't need translation files.
		if ( 'en_US' === $locale ) {
			return;
		}

		// Check against hardcoded available locales — no API call needed.
		if ( ! TTA_Translation_Downloader::is_locale_available( $locale ) ) {
			return;
		}

		// The downloader owns this test because it owns where packs are written
		// and what "up to date" means. Offer on two states only: nothing
		// installed, or installed but behind what the repo now publishes.
		$status = TTA_Translation_Downloader::get_locale_status( $locale );

		if ( 'missing' !== $status && 'stale' !== $status ) {
			return;
		}

		// TTS-296: key the dismissal to the pack being offered. A single flag
		// meant that dismissing one offer silenced every later one, so a site
		// that said "not now" in 2.1.8 was never told about any newer pack.
		$manifest = get_option( TTA_Translation_Downloader::MANIFEST_OPTION, array() );
		$stamp    = isset( $manifest[ $locale ]['po_md5'] )
			? substr( $manifest[ $locale ]['po_md5'], 0, 8 )
			: 'initial';

		$this->register_notice( array(
			'id'              => 'translation_download_' . $locale . '_' . $stamp,
			'type'            => 'info',
			'dismissible'     => true,
			'screens'         => array( 'toplevel_page_text-to-audio' ),
			'condition'       => function () {
				return current_user_can( 'manage_options' );
			},
			// display_notice() calls this as ( $notice_id, $notice ) — take both,
			// or the id arrives where the array is expected and the rendered
			// data-notice-id silently falls back to the wrong value, which is
			// what the dismiss handler posts back.
			'render_callback' => function ( $notice_id, $notice ) use ( $status ) {
				$this->render_translation_download_notice( $notice_id, $notice, $status );
			},
		) );
	}

	/**
	 * Render the translation download notice with a download button.
	 *
	 * @param array $notice The notice configuration.
	 */
	/**
	 * Get human-readable label for a locale.
	 *
	 * @param string $locale The locale code.
	 *
	 * @return string The locale label.
	 */
	private function get_locale_label( $locale ) {
		$labels = array(
			'es_ES' => 'Español (España)',
			'it_IT' => 'Italiano',
			'pt_PT' => 'Português (Portugal)',
			'pt_BR' => 'Português (Brasil)',
			'ja'    => '日本語',
			'ko_KR' => '한국어',
			'zh_CN' => '中文 (简体)',
			'fr_FR' => 'Français',
			'de_DE' => 'Deutsch',
			'nl_NL' => 'Nederlands',
			'pl_PL' => 'Polski',
			'ru_RU' => 'Русский',
			'tr_TR' => 'Türkçe',
			'vi'    => 'Tiếng Việt',
		);

		return isset( $labels[ $locale ] ) ? $labels[ $locale ] : $locale;
	}

	public function render_translation_download_notice( $notice_id, $notice = array(), $status = 'missing' ) {
		$locale       = get_locale();
		$locale_label = $this->get_locale_label( $locale );
		$is_update    = ( 'stale' === $status );
		$notice_id    = is_string( $notice_id ) && '' !== $notice_id ? $notice_id : 'translation_download';
		?>
		<div class="notice notice-info is-dismissible tta-notice" data-notice-id="<?php echo esc_attr( $notice_id ); ?>" style="padding: 15px 20px; border-left-color: #2271b1;">
			<div style="display: flex; align-items: center; gap: 15px;">
				<span style="font-size: 32px;">🌐</span>
				<div style="flex: 1;">
					<h3 style="margin: 0 0 5px;">
						<?php
						echo $is_update
							? esc_html__( 'AtlasVoice — Updated Translation Available', 'text-to-audio' )
							: esc_html__( 'AtlasVoice — Translation Available', 'text-to-audio' );
						?>
					</h3>
					<p style="margin: 0 0 10px; font-size: 14px;">
						<?php
						$body = $is_update
							/* translators: %s: language name with locale code */
							? esc_html__( 'A newer %s translation is available for AtlasVoice, with strings added since you last downloaded it. Click the button below to update it.', 'text-to-audio' )
							/* translators: %s: language name with locale code */
							: esc_html__( 'Your site language is set to %s. A translation pack is available for AtlasVoice. Click the button below to download and activate it.', 'text-to-audio' );

						// TTS-404: $body is already escaped; wp_kses() lets only the <strong> we add through.
						echo wp_kses( sprintf( $body, '<strong>' . esc_html( $locale_label ) . ' (' . esc_html( $locale ) . ')</strong>' ), array( 'strong' => array() ) );
						?>
					</p>
					<button type="button" class="button button-primary" id="tta-download-translations" data-locale="<?php echo esc_attr( $locale ); ?>">
						<?php
						$button_label = $is_update
							/* translators: %s: language name */
							? __( 'Update %s Translation', 'text-to-audio' )
							/* translators: %s: language name */
							: __( 'Download %s Translation', 'text-to-audio' );

						// TTS-404: escape once, after the language name is filled in.
						echo esc_html( sprintf( $button_label, $locale_label ) );
						?>
					</button>
					<span id="tta-download-status" style="margin-left: 10px; display: none;"></span>
				</div>
			</div>
		</div>
		<?php
		// TTS-249 (I3): the translation-download click handler moved into the
		// enqueued tta-admin-notice.js (strings via ttaNoticeData.translation).
		// No inline <script> is printed here.
	}

	/**
	 * AJAX handler: download translation files for the requested locale.
	 */
	public function ajax_download_translations() {
		check_ajax_referer( 'tta_notice_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'text-to-audio' ) ) );
		}

		$locale = isset( $_POST['locale'] ) ? sanitize_text_field( wp_unslash( $_POST['locale'] ) ) : '';

		if ( empty( $locale ) || 'en_US' === $locale ) {
			wp_send_json_error( array( 'message' => __( 'Invalid locale.', 'text-to-audio' ) ) );
		}

		$result = TTA_Translation_Downloader::download_locale( $locale );

		if ( $result ) {
			// Clear the file list cache.
			TTA_Cache::delete( 'translation_files_' . $locale );

			wp_send_json_success( array(
				'message' => sprintf(
					/* translators: %s: locale code */
					__( 'Translation files for %s downloaded successfully.', 'text-to-audio' ),
					$locale
				),
			) );
		} else {
			wp_send_json_error( array(
				'message' => __( 'Failed to download translation files. Please try again later.', 'text-to-audio' ),
			) );
		}
	}
}
