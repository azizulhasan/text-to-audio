<?php

namespace TTA;

// TTS-247: prevent direct file access (wp.org Plugin Check requirement).
defined( 'ABSPATH' ) || exit;

use TTA_Admin\TTA_Admin;
use TTA_Admin\TTA_Posts_List;

/**
 * The file that defines the core plugin class
 *
 * A class definition that includes attributes and functions used across both the
 * public-facing side of the site and the admin area.
 *
 * @link       http://azizulhasan.com
 * @since      1.0.0
 *
 * @package    TTA
 * @subpackage TTA/includes
 */

/**
 * The core plugin class.
 *
 * This is used to define internationalization, admin-specific hooks, and
 * public-facing site hooks.
 *
 * Also maintains the unique identifier of this plugin as well as the current
 * version of the plugin.
 *
 * @since      1.0.0
 * @package    TTA
 * @subpackage TTA/includes
 * @author     Azizul Hasan <azizulhasan.cr@gmail.com>
 */

class TTA {

    /**
     * The loader that's responsible for maintaining and registering all hooks that power
     * the plugin.
     *
     * @since    1.0.0
     * @access   protected
     * @var      TTA_Loader    $loader    Maintains and registers all hooks for the plugin.
     */
    protected $loader;

    /**
     * The unique identifier of this plugin.
     *
     * @since    1.0.0
     * @access   protected
     * @var      string    $plugin_name    The string used to uniquely identify this plugin.
     */
    protected $plugin_name;

    /**
     * The current version of the plugin.
     *
     * @since    1.0.0
     * @access   protected
     * @var      string    $version    The current version of the plugin.
     */
    protected $version;

    /**
     * Define the core functionality of the plugin.
     *
     * Set the plugin name and the plugin version that can be used throughout the plugin.
     * Load the dependencies, define the locale, and set the hooks for the admin area and
     * the public-facing side of the site.
     *
     * @since    1.0.0
     */
    public function __construct() {
        if (defined('TEXT_TO_AUDIO_VERSION')) {
            $this->version = TEXT_TO_AUDIO_VERSION;
        } else {
            $this->version = '1.0.0';
        }
        $this->plugin_name = 'text-to-audio';

        $this->load_dependencies();
        $this->define_hooks();
    }

    /**
     * Load the required dependencies for this plugin.
     *
     * @since    1.0.0
     * @access   private
     */
    private function load_dependencies() {

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/helpers.php';

        require_once plugin_dir_path(dirname(__FILE__)) . 'includes/TTA_Hooks.php';


        $this->loader = new TTA_Loader();

    }

    /**
     * Register all of the hooks related to the admin area functionality
     * of the plugin.
     *
     * @since    1.0.0
     * @access   private
     */
    private function define_hooks() {

        $plugin_admin = new TTA_Admin($this->get_plugin_name(), $this->get_version());

        $this->loader->add_action('admin_enqueue_scripts', $plugin_admin, 'enqueue_styles', 999999);
        $this->loader->add_action('admin_enqueue_scripts', $plugin_admin, 'enqueue_scripts', 99999);
        $this->loader->add_action('admin_menu', $plugin_admin, 'TTA_menu');
        // TTS-286: WordPress never fires `admin_menu` in Network Admin, so a
        // plugin registered only there is invisible to a super admin on a
        // multisite install. `network_admin_menu` only fires on multisite, so
        // single-site installs are untouched.
        $this->loader->add_action('network_admin_menu', $plugin_admin, 'TTA_network_menu');

        // Block registration and translations (following i18n-block-demo pattern)
        $this->loader->add_action('init', $plugin_admin, 'engueue_block_scripts');

        $this->loader->add_action('template_redirect', $plugin_admin, 'serve_player_1_until_ready');
        $this->loader->add_action('admin_init', 'TTA\TTA_AtlasVoice_Service', 'maybe_recheck_approval');
        // TTS-320: the Versions screen's admin-ajax handlers (Free and Pro).
        \TTA\TTA_Rollback::register_ajax();
        // TTS-320: remember the version change once, for the "updated — roll back?" notice.
        $this->loader->add_action('admin_init', 'TTA\TTA_Rollback', 'note_version', 5);
        // Publishes the one-time code while the site is being moved to another email.
        $this->loader->add_action('init', 'TTA\TTA_AtlasVoice_Service', 'serve_takeover_code', 1);
        $this->loader->add_action('wp_enqueue_scripts', $plugin_admin, 'enqueue_TTA', 99999);

        // Admin bar quick-toggle for AtlasVoice on front-end singular pages.
        $this->loader->add_action('admin_bar_menu', $plugin_admin, 'add_admin_bar_toggle', 999);
        // TTS-249 (I3): enqueue the admin-bar toggle CSS + JS as proper assets
        // (were inline <style>/<script> on wp_head/wp_footer).
        $this->loader->add_action('wp_enqueue_scripts', $plugin_admin, 'enqueue_admin_bar_assets', 999);

        // TTS-240/249: CORS/CDN failure detector — enqueued (was inline <script>).
        $this->loader->add_action('wp_enqueue_scripts', $plugin_admin, 'enqueue_cors_detector', 1);
        $this->loader->add_action('wp_ajax_tta_toggle_audio', $plugin_admin, 'ajax_toggle_audio');

        // TTS-320: "Roll back" on AtlasVoice's row (runs after the main file's own links).
        $basename = plugin_basename(TEXT_TO_AUDIO_ROOT_FILE);
        $this->loader->add_filter('plugin_action_links_' . $basename, $plugin_admin, 'add_rollback_action_link', 20);
        $this->loader->add_filter('network_admin_plugin_action_links_' . $basename, $plugin_admin, 'add_rollback_action_link', 20);

        // Deactivation rescue modal on plugins.php (shows quick-fix options on the first deactivate click).
        $this->loader->add_action('admin_footer', $plugin_admin, 'render_deactivation_rescue_modal');
        // TTS-249 (I3): modal behaviour as an enqueued script (was inline <script>).
        $this->loader->add_action('admin_enqueue_scripts', $plugin_admin, 'enqueue_deactivation_rescue_assets');

        // TTS-266: the post edit screen's audio panel (list / play / delete /
        // replace). Free owns the one panel; the MP3 players extend it via filters.
        $this->loader->add_action('admin_enqueue_scripts', $plugin_admin, 'enqueue_audio_panel_assets');

        // TTS-312: remember which content each stored MP3 was made from, so the
        // panel can say "Outdated". Hooked on the meta write every generation and
        // upload route already performs.
        add_action('added_post_meta', array(TTA_Helper::class, 'atlasvoice_track_audio_hash'), 10, 4);
        add_action('updated_post_meta', array(TTA_Helper::class, 'atlasvoice_track_audio_hash'), 10, 4);
        add_action('deleted_post_meta', array(TTA_Helper::class, 'atlasvoice_forget_audio_hashes'), 10, 3);
        add_filter('is_protected_meta', array(TTA_Helper::class, 'atlasvoice_protect_audio_meta'), 10, 2);

        // TTS-250: the AudioObject JSON-LD schema generator was removed from the
        // free plugin. It only ever produced output when an MP3 file existed
        // (a Pro-only feature — the free browser-SpeechSynthesis player has no
        // audio file / contentUrl), so it now lives entirely in AtlasVoice Pro,
        // which registers its own wp_head schema output.

        // Initialize Posts List customization
        if (is_admin()) {
            new TTA_Posts_List();
        }

        // Initialize Dashboard Widget
        new \TTA_Admin\TTA_Dashboard_Widget();

        // ─── GDPR / WordPress Privacy API integration ───
        $this->loader->add_action( 'admin_init', $this, 'register_privacy_policy_content' );
        add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_data_exporter' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_data_eraser' ) );
    }

    /**
     * Register suggested privacy policy content for AtlasVoice.
     *
     * Appears under Settings > Privacy > Privacy Policy page as suggested text.
     */
    public function register_privacy_policy_content() {
        // TTS-247: each paragraph / list item is its own gettext call so the
        // $text and $domain parameters stay single string literals (the
        // makepot extractor and wp.org Plugin Check both require this).
        $content =
            __( 'This site uses the AtlasVoice plugin to provide text-to-speech audio playback. When listening analytics are enabled, the plugin collects the following data:', 'text-to-audio' )
            . "\n\n"
            . '<strong>' . __( 'Analytics data (per visitor):', 'text-to-audio' ) . '</strong>'
            . "\n<ul>"
            . '<li>' . __( 'A pseudonymous browser fingerprint identifier (not your name, email, or IP address)', 'text-to-audio' ) . '</li>'
            . '<li>' . __( 'Which posts or pages you listened to', 'text-to-audio' ) . '</li>'
            . '<li>' . __( 'Playback events (play, pause, resume, completion)', 'text-to-audio' ) . '</li>'
            . '<li>' . __( 'Device type, browser, and operating system', 'text-to-audio' ) . '</li>'
            . '<li>' . __( 'Listening duration and timestamps', 'text-to-audio' ) . '</li>'
            . "</ul>\n"
            . __( "This data is stored in your site's database and is used solely to understand how visitors interact with the audio player. Because the identifier is a browser fingerprint (not tied to your email or account), it cannot be linked to you personally.", 'text-to-audio' )
            . "\n\n"
            . '<strong>' . __( 'Optional telemetry (opt-in only):', 'text-to-audio' ) . '</strong>'
            . "\n"
            . __( 'If the site administrator opts in to usage telemetry, anonymized plugin configuration data (e.g., which text-to-speech engine is selected, feature flags, active post types) is sent weekly to AtlasAiDev. No visitor data, post content, or personal information is included.', 'text-to-audio' )
            . "\n\n"
            . '<strong>' . __( 'Deactivation form:', 'text-to-audio' ) . '</strong>'
            . "\n"
            . __( 'If an administrator answers the form shown when the plugin is deactivated, the answer is sent to AtlasAiDev with the time the plugin was installed, details about the site and its server (including its public IP address), and that administrator\'s name and email address.', 'text-to-audio' )
            . "\n\n"
            . '<strong>' . __( 'Data retention:', 'text-to-audio' ) . '</strong>'
            . "\n"
            . __( 'Analytics data is stored indefinitely until the site administrator clears it via the plugin settings or uninstalls the plugin. All plugin data is permanently deleted on uninstall.', 'text-to-audio' );

        wp_add_privacy_policy_content(
            'AtlasVoice – Text to Speech',
            wp_kses_post( wpautop( $content ) )
        );
    }

    /**
     * Register the personal data exporter for AtlasVoice.
     *
     * Analytics data uses pseudonymous browser fingerprints that cannot be
     * matched to an email address, so this exporter returns no items.
     *
     * @param array $exporters Registered exporters.
     * @return array
     */
    public function register_data_exporter( $exporters ) {
        $exporters['atlasvoice'] = array(
            'exporter_friendly_name' => __( 'AtlasVoice Analytics Data', 'text-to-audio' ),
            'callback'               => array( $this, 'export_personal_data' ),
        );
        return $exporters;
    }

    /**
     * Export personal data callback.
     *
     * Returns empty because analytics uses browser fingerprints (not email).
     *
     * @param string $email_address The user's email address.
     * @param int    $page          Page number for batched exports.
     * @return array
     */
    public function export_personal_data( $email_address, $page = 1 ) {
        return array(
            'data' => array(),
            'done' => true,
        );
    }

    /**
     * Register the personal data eraser for AtlasVoice.
     *
     * @param array $erasers Registered erasers.
     * @return array
     */
    public function register_data_eraser( $erasers ) {
        $erasers['atlasvoice'] = array(
            'eraser_friendly_name' => __( 'AtlasVoice Analytics Data', 'text-to-audio' ),
            'callback'             => array( $this, 'erase_personal_data' ),
        );
        return $erasers;
    }

    /**
     * Erase personal data callback.
     *
     * Returns "no items found" because analytics uses pseudonymous browser
     * fingerprints that cannot be matched to an email address.
     *
     * @param string $email_address The user's email address.
     * @param int    $page          Page number for batched erasures.
     * @return array
     */
    public function erase_personal_data( $email_address, $page = 1 ) {
        return array(
            'items_removed'  => false,
            'items_retained' => false,
            'messages'       => array(
                __( 'AtlasVoice analytics uses pseudonymous browser fingerprints that cannot be linked to email addresses. No matching data found.', 'text-to-audio' ),
            ),
            'done'           => true,
        );
    }

    /**
     * Run the loader to execute all of the hooks with WordPress.
     *
     * @since    1.0.0
     */
    public function run() {
        $this->loader->run();
    }

    /**
     * The name of the plugin used to uniquely identify it within the context of
     * WordPress and to define internationalization functionality.
     *
     * @since     1.0.0
     * @return    string    The name of the plugin.
     */
    public function get_plugin_name() {
        return $this->plugin_name;
    }

    /**
     * The reference to the class that orchestrates the hooks with the plugin.
     *
     * @since     1.0.0
     * @return    TTA_Loader    Orchestrates the hooks of the plugin.
     */
    public function get_loader() {
        return $this->loader;
    }

    /**
     * Retrieve the version number of the plugin.
     *
     * @since     1.0.0
     * @return    string    The version number of the plugin.
     */
    public function get_version() {
        return $this->version;
    }

}
