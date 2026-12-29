<?php

namespace TTA;

// TTS-247: prevent direct file access (wp.org Plugin Check requirement).
defined( 'ABSPATH' ) || exit;

/**
 * Class TTA_Lib_AtlasAiDev
 */
final class TTA_Lib_AtlasAiDev {

    /**
     * Singleton instance
     *
     * @var TTA_Lib_AtlasAiDev
     */
    protected static $instance;

    /**
     * @var AtlasAiDev\AppService\Client
     */
    protected $client = null;

    /**
     * @var AtlasAiDev\AppService\Insights
     */
    protected $insights = null;

    /**
     * Promotions Class Instance
     *
     * @var AtlasAiDev\AppService\Promotions
     */
    public $promotion = null;

    /**
     * Initialize
     *
     * @return TTA_Lib_AtlasAiDev
     */
    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Class constructor
     *
     * @return void
     * @since 1.0.0
     */
    public function init() {
        if ( ! class_exists( '\AtlasAiDev\AppService\Client' ) ) {
            /** @noinspection PhpIncludeInspection */
            require_once TTA_LIBS_PATH . 'AtlasAiDev/Client.php';
        }
        // Load Client
        $this->client = new \AtlasAiDev\AppService\Client( 'dec06622-980f-4674-8b08-72e23cc9e70f', TEXT_TO_AUDIO_PLUGIN_NAME, TEXT_TO_AUDIO_ROOT_FILE );

        // TTS-262: remote promotions feed. Runs in BOTH states (Free-only AND
        // Pro-active) so per-promo audience targeting can reach Pro users too —
        // the audience filter below decides who actually sees each promo. Single
        // free-owned JSON; cached 12h, date-windowed, per-user dismissible.
        // Editing the JSON on GitHub publishes/retires notices without a release.
        $this->promotion = $this->client->promotions();
        $this->promotion->set_source( 'https://raw.githubusercontent.com/atlasaidev/plugins/main/text-to-audio-promotions.json' );
        $this->promotion->init();

        // Resolve the current audience for each promo's `audience` field
        // (free|pro|all, default free). Because Pro hard-depends on Free, the
        // only states are Free-only and Pro-active — so "is Pro loaded" is the
        // whole distinction. Evaluated lazily when promos are fetched.
        add_filter( $this->client->getSlug() . '_promo_audience', function () {
            return defined( 'TTA_PRO_PLUGIN_PATH' ) ? 'pro' : 'free';
        } );

        // TTS-266: a promo's `below_version` is about the product it advertises,
        // so a Pro-audience promo compares the Pro version ("join the Pro 3.5 beta"
        // must disappear once Pro 3.5 is installed).
        add_filter( $this->client->getSlug() . '_promo_version', function ( $version, $promo ) {
            if ( isset( $promo->audience ) && 'pro' === $promo->audience && defined( 'TTA_PRO_VERSION' ) ) {
                return TTA_PRO_VERSION;
            }
            return $version;
        }, 10, 2 );

        // TTS-389: one usage tracker per site, and it is always this free one.
        // Pro no longer starts its own; Free reports whether Pro is active instead.
        $this->carry_over_pro_consent();
        $this->insights = $this->client->insights();
        $this->insightInit();
        $this->keep_weekly_report_scheduled();

        // Filter updater api data
        add_filter(
            'AtlasAiDev_' . $this->client->getSlug() . '_plugin_api_info',
            array(
                $this,
                '__plugin_api_info',
            ),
            10,
            1
        );
    }

    /**
     * Use the yes a site already gave to AtlasVoice Pro's tracker (before TTS-389),
     * so moving tracking to the free plugin never asks the same person twice.
     * Only a 'yes' is carried; a missing or 'no' answer is left alone.
     *
     * @return void
     */
    /**
     * Make sure a site that said yes has its weekly report scheduled.
     *
     * TTS-266: the library schedules it only on the opt-in click or on
     * activation, and an update is neither. A yes carried over from Pro (whose
     * 3.5.0 removes its own schedule) therefore sent no report at all.
     * While Pro before 3.5.0 still has its own report scheduled, that one is
     * the site's report: one per week, not two.
     *
     * @return void
     */
    private function keep_weekly_report_scheduled() {
        if ( ! $this->insights->is_tracking_allowed() ) {
            return;
        }
        if ( defined( 'TTA_PRO_ROOT_FILE' ) && wp_next_scheduled( basename( dirname( TTA_PRO_ROOT_FILE ) ) . '_tracker_send_event' ) ) {
            return;
        }
        $hook = $this->client->getSlug() . '_tracker_send_event';
        if ( ! wp_next_scheduled( $hook ) ) {
            wp_schedule_event( time(), 'weekly', $hook );
        }
    }

    private function carry_over_pro_consent() {
        if ( ! defined( 'TTA_PRO_ROOT_FILE' ) ) {
            return;
        }
        $free_slug = $this->client->getSlug();
        if ( false !== get_option( $free_slug . '_allow_tracking', false ) ) {
            return;
        }
        $pro_slug = basename( dirname( TTA_PRO_ROOT_FILE ) );
        if ( 'yes' === get_option( $pro_slug . '_allow_tracking', 'no' ) ) {
            update_option( $free_slug . '_allow_tracking', 'yes', false );
            update_option( $free_slug . '_tracking_notice', 'hide', false );
        }
    }

    /**
     * Exclude License data from option dropdown
     *
     * @param $exclude
     *
     * @return array
     */
    public function __exclude_license_option( $exclude ) {
        $exclude[] = 'AtlasAiDev_%_manage_license';

        return $exclude;
    }

    /**
     * Cloning is forbidden.
     *
     * @since 1.0.2
     */
    public function __clone() {
        _doing_it_wrong( __FUNCTION__, esc_html__( 'Cloning is forbidden.', 'text-to-audio' ), '1.0.2' );
    }

    /**
     * Initialize Insights
     *
     * @return void
     */
    private function insightInit() {

        $projectSlug = $this->client->getSlug();
        add_filter( $projectSlug . '_what_tracked', array( $this, 'data_we_collect' ), 10, 1 );
        add_filter(
            "AtlasAiDev_{$projectSlug}_Support_Ticket_Recipient_Email",
            function () {
                return 'contact.atlasaidev@gmail.com';
            },
            10
        );
        add_filter(
            "AtlasAiDev_{$projectSlug}_Support_Ticket_Email_Template",
            array(
                $this,
                'supportTicketTemplate',
            ),
            10
        );
        add_filter(
            "AtlasAiDev_{$projectSlug}_Support_Request_Ajax_Success_Response",
            array(
                $this,
                'supportResponse',
            ),
            10
        );
        add_filter(
            "AtlasAiDev_{$projectSlug}_Support_Request_Ajax_Error_Response",
            array(
                $this,
                'supportErrorResponse',
            ),
            10
        );
        add_filter(
            "AtlasAiDev_{$projectSlug}_Support_Page_URL",
            function () {
                return 'https://atlasaidev.com/contact-us/';
            },
            10
        );

        // Enrich tracking payload with plugin-specific usage telemetry.
        add_filter( $projectSlug . '_tracker_data', array( $this, 'get_plugin_telemetry' ), 10, 1 );
        add_filter( $projectSlug . '_uninstall_reason_data', array( $this, 'add_install_time' ), 10, 1 );

        $this->insights->init();
    }

    /**
     * Generate Support Ticket Email Template
     *
     * @return string
     */
    public function supportTicketTemplate() {
        /** @noinspection HtmlUnknownTarget */
        $template  = sprintf( '<div style="margin: 10px auto;"><p>Website : <a href="__WEBSITE__">__WEBSITE__</a><br>Plugin : %s (v%s)</p></div>', $this->client->getName(), $this->client->getProjectVersion() );
        $template .= '<div style="margin: 10px auto;"><hr></div>';
        $template .= '<div style="margin: 10px auto;"><h3>__SUBJECT__</h3></div>';
        $template .= '<div style="margin: 10px auto;">__MESSAGE__</div>';
        $template .= '<div style="margin: 10px auto;"><hr></div>';
        $template .= sprintf(
            '<div style="margin: 50px auto 10px auto;"><p style="font-size: 12px;color: #009688">%s</p></div>',
            'Message Processed With AtlasAiDev Service Library (v.' . $this->client->getClientVersion() . ')'
        );

        return $template;
    }

    /**
     * Generate Support Ticket Ajax Response
     *
     * @return string
     */
    public function supportResponse() {
        $response        = '';
        $response       .= sprintf( '<h3>%s</h3>', esc_html__( 'Thank you -- Support Ticket Submitted.', 'text-to-audio' ) );
        $ticketSubmitted = esc_html__( 'Your ticket has been successfully submitted.', 'text-to-audio' );
        $twenty4Hours    = sprintf( '<strong>%s</strong>', esc_html__( '24 hours', 'text-to-audio' ) );
        /* translators: %s: Approx. time to response after ticket submission. */
        $notification = sprintf( esc_html__( 'You will receive an email notification from "contact.atlasaidev@gmail.com" in your inbox within %s.', 'text-to-audio' ), $twenty4Hours );
        $followUp     = esc_html__( 'Please Follow the email and AtlasAiDev Support Team will get back with you shortly.', 'text-to-audio' );
        $response    .= sprintf( '<p>%s %s %s</p>', $ticketSubmitted, $notification, $followUp );
        $docLink      = sprintf( '<a class="button button-primary" href="https://atlasaidev.helpscoutdocs.com/" target="_blank"><span class="dashicons dashicons-media-document" aria-hidden="true"></span> %s</a>', esc_html__( 'Documentation', 'text-to-audio' ) );
        $vidLink      = sprintf( '<a class="button button-primary" href="https://www.youtube.com/@atlasaidev" target="_blank"><span class="dashicons dashicons-video-alt3" aria-hidden="true"></span> %s</a>', esc_html__( 'Video Tutorials', 'text-to-audio' ) );
        $response    .= sprintf( '<p>%s %s</p>', $docLink, $vidLink );
        $response    .= '<br><br><br>';
        $toc          = sprintf( '<a href="https://atlasaidev.com/terms-and-conditions/" target="_blank">%s</a>', esc_html__( 'Terms & Conditions', 'text-to-audio' ) );
        $pp           = sprintf( '<a href="https://atlasaidev.com/privacy-policy/" target="_blank">%s</a>', esc_html__( 'Privacy Policy', 'text-to-audio' ) );
        /* translators: 1: Link to the Trams And Condition Page, 2: Link to the Privacy Policy Page */
        $policy    = sprintf( esc_html__( 'Please read our %1$s and %2$s', 'text-to-audio' ), $toc, $pp );
        $response .= sprintf( '<p style="font-size: 12px;">%s</p>', $policy );

        return $response;
    }

    /**
     * Set Error Response Message For Support Ticket Request
     *
     * @return string
     */
    public function supportErrorResponse() {
        return sprintf(
            '<div class="mui-error"><p>%s</p><p>%s</p><br><br><p style="font-size: 12px;">%s</p></div>',
            esc_html__( 'Something Went Wrong. Please Try The Support Ticket Form On Our Website.', 'text-to-audio' ),
            sprintf( '<a class="button button-primary" href="https://atlasaidev.com/contact-us/" target="_blank">%s</a>', esc_html__( 'Get Support', 'text-to-audio' ) ),
            esc_html__( 'Support Ticket form will open in new tab in 5 seconds.', 'text-to-audio' )
        );
    }

    /**
     * Set Data Collection description for the tracker
     *
     * @param $data
     *
     * @return array
     */
    public function data_we_collect( $data ) {
        $data = array_merge(
            $data,
            array(
                esc_html__( 'Site name, language and url.', 'text-to-audio' ),
                esc_html__( 'Number of active and inactive plugins.', 'text-to-audio' ),
                esc_html__( 'Your name and email address.', 'text-to-audio' ),
                esc_html__( 'Which text-to-speech engine and voice settings are selected.', 'text-to-audio' ),
                esc_html__( 'Feature usage flags (analytics, aliases, download, CSS selectors — no content data).', 'text-to-audio' ),
                esc_html__( 'The time the plugin was installed (only when you answer the deactivation form).', 'text-to-audio' ),
            )
        );

        return $data;
    }

    /**
     * TTS-432: send the install time with the answer to the deactivation form.
     *
     * Someone who picks no reason, or "I rather wouldn't say", sends what they did before.
     *
     * @param array $data The answer being sent.
     *
     * @return array
     */
    public function add_install_time( $data ) {
        $reason       = isset( $data['reason_id'] ) ? $data['reason_id'] : '';
        $installed_at = (int) get_option( 'tta_activated_at', 0 );

        if ( $installed_at > 0 && ! in_array( $reason, array( '', 'none', 'no-comment' ), true ) ) {
            $data['installed_at'] = $installed_at;
        }

        return $data;
    }

    /**
     * Enrich tracking payload with plugin-specific usage telemetry.
     *
     * All fields are opt-in (user must allow tracking) and contain no personal
     * or content data — only anonymized counts, boolean flags, and setting values.
     *
     * @param array $data Existing tracking data from AtlasAiDev Insights.
     *
     * @return array
     */
    public function get_plugin_telemetry( $data ) {
        $settings   = (array) get_option( 'tta_settings_data', array() );
        $customize  = (array) get_option( 'tta_customize_settings', array() );
        $listening  = (array) get_option( 'tta_listening_settings', array() );
        $analytics  = (array) get_option( 'tta_analytics_settings', array() );
        $aliases    = (array) get_option( 'tts_text_aliases', array() );
        $btn        = isset( $customize['buttonSettings'] ) ? (array) $customize['buttonSettings'] : array();

        /*
         * ─── Group 1: Core Engagement ────────────────────────────────────
         * "Is the plugin actually working for users?"
         *
         * Business benefit: Identifies silent failures (installed but never
         * used) and measures real adoption depth. If av_has_audio_plays is
         * false for most sites, the onboarding or default config is broken.
         */
        $player_id = 1; // Default free browser TTS.
        if ( function_exists( 'get_player_id' ) ) {
            $player_id = get_player_id();
        }

        // Which TTS engine is active (1=free default, 2=Pro Browser, 3=GTTS,
        // 4=Google Cloud, 5=OpenAI, 6=ElevenLabs). Reveals provider popularity.
        $data['av_player_id'] = (int) $player_id;

        // Whether any listening event has been recorded. Detects "installed but
        // never used" — the most important signal for onboarding improvements.
        $data['av_has_audio_plays'] = ! empty( $analytics['tts_enable_analytics'] );

        // Count of post types where the button is enabled. Measures content coverage.
        $post_types = isset( $settings['tta__settings_allow_listening_for_post_types'] )
            ? (array) $settings['tta__settings_allow_listening_for_post_types']
            : array();
        $data['av_total_posts_with_btn'] = count( $post_types );

        // Whether the analytics dashboard is turned on. Measures analytics feature adoption.
        $data['av_analytics_enabled'] = ! empty( $analytics['tts_enable_analytics'] );

        /*
         * ─── Group 2: Feature Adoption ───────────────────────────────────
         * "Which features matter?"
         *
         * Business benefit: Drives roadmap prioritization. If 80% of sites
         * use aliases, invest in a better alias UI. If nobody uses CSS
         * selectors, don't spend time improving that feature.
         */

        // Comma-separated list of enabled post types (e.g. "post,page,product").
        // Shows which content types use TTS — helps target documentation and demos.
        $data['av_enabled_post_types'] = implode( ',', $post_types );

        // Button placement preference. Reveals whether users prefer above or below content.
        $data['av_button_position'] = isset( $btn['button_position'] ) ? $btn['button_position'] : 'after_content';

        // Whether text aliases (pronunciation corrections) are configured.
        // Measures how many users need custom pronunciation — drives alias UX investment.
        $data['av_has_aliases'] = ! empty( $aliases );

        // Whether custom CSS selectors are set for content targeting.
        // Measures advanced usage — high adoption means the default content
        // detection needs improvement.
        $data['av_uses_css_selectors'] = ! empty( $settings['tta__settings_css_selectors'] );

        // Whether any exclude rules are set (excluded posts, categories, or tags).
        // High adoption means users need granular control over where TTS appears.
        $has_excluded_posts = ! empty( $settings['tta__settings_exclude_post_ids'] );
        $has_excluded_cats  = ! empty( $settings['tta__settings_exclude_categories'] );
        $has_excluded_tags  = ! empty( $settings['tta__settings_exclude_wp_tags'] );
        $data['av_uses_exclude_rules'] = $has_excluded_posts || $has_excluded_cats || $has_excluded_tags;

        // "Read content from DOM" setting. When true, content is parsed client-side
        // instead of server-side. Affects compatibility with page builders.
        $data['av_reads_from_dom'] = ! empty( $settings['tta__settings_read_content_from_dom'] );

        // "Add post title to read" setting. Measures whether users want the title
        // included in audio playback.
        $data['av_includes_title'] = ! empty( $settings['tta__settings_add_post_title_to_read'] );

        // Whether MP3 download is allowed for visitors. Measures demand for
        // downloadable audio — influences Pro upsell and feature gating.
        $download_roles = isset( $btn['who_can_download_mp3_file'] ) ? (array) $btn['who_can_download_mp3_file'] : array();
        $data['av_download_enabled'] = ! empty( $download_roles );

        // Whether custom CSS is added to the button. High adoption means
        // the default button design doesn't meet user needs.
        $data['av_has_custom_css'] = ! empty( $customize['custom_css'] );

        // Whether the onboarding setup wizard was completed. Low completion
        // rate signals the wizard is too long or confusing.
        $data['av_onboarding_completed'] = (bool) get_option( 'tta_onboarding_completed', false );

        // TTS-389: Free is the only tracker, so it says whether Pro runs beside it.
        $data['av_is_pro']   = defined( 'TTA_PRO_PLUGIN_PATH' );
        $data['av_pro_version'] = defined( 'TTA_PRO_VERSION' ) ? TTA_PRO_VERSION : '';

        return $data;
    }

    /**
     * Get Tracker Data Collection Description Array
     *
     * @return array
     */
    public function get_data_collection_description() {
        return $this->insights->get_data_collection_description();
    }

    /**
     * Add Missing Info for plugin details after fetching through api
     *
     * @param $data
     *
     * @return array
     */
    public function __plugin_api_info( $data ) {
        // house keeping
        if ( isset( $data['homepage'], $data['author'] ) && false === strpos( $data['author'], '<a' ) ) {
            /** @noinspection HtmlUnknownTarget */
            $data['author'] = sprintf( '<a href="%s">%s</a>', $data['homepage'], $data['author'] );
        }
        if ( ! isset( $data['contributors'] ) ) {
            $data['contributors'] = array(
                'hasanazizul' => array(
                    'profile'      => 'https://atlasaidev.com/',
                    'avatar'       => 'https://en.gravatar.com/userimage/227637086/c835cfe932588050eec49c4e0d0e017b.jpeg',
                    'display_name' => 'Azizul Hasan',
                ),
            );
        }
        $sections = array( 'description', 'installation', 'faq', 'screenshots', 'changelog', 'reviews', 'other_notes' );
        foreach ( $sections as $section ) {
            if ( isset( $data['sections'][ $section ] ) && empty( $data['sections'][ $section ] ) ) {
                unset( $data['sections'][ $section ] );
            }
        }

        return $data;
    }

    /**
     * Update Tracker OptIn
     *
     * @param bool $override optional. ignore last send datetime settings if true.
     *
     * @see Insights::send_tracking_data()
     * @return void
     */
    public function trackerOptIn( $override = false ) {
        $this->insights->optIn( $override );
    }

    /**
     * Update Tracker OptOut
     *
     * @return void
     */
    public function trackerOptOut() {
        $this->insights->optOut();
    }

    /**
     * Check if tracking is enable
     *
     * @return bool
     */
    public function is_tracking_allowed() {
        return $this->insights->is_tracking_allowed();
    }

    /**
     * TTS-314: may the AtlasVoice TTS connect form offer the tracking opt-in?
     * Same rules as the admin notice: Free-only installs (Pro ships its own
     * tracker), not on a local server, and only while the owner has not yet
     * answered (Allow or No thanks), so an earlier "No thanks" is never re-asked.
     *
     * @return bool
     */
    public function can_offer_tracking() {
        if ( null === $this->insights || null === $this->client ) {
            return false;
        }
        if ( 'hide' === get_option( $this->client->getSlug() . '_tracking_notice', 'no' ) ) {
            return false;
        }

        return ! $this->insights->__is_local_server();
    }

}

