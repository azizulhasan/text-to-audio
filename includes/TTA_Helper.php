<?php

namespace TTA;

// TTS-247: prevent direct file access (wp.org Plugin Check requirement).
defined( 'ABSPATH' ) || exit;

/**
 * Fired during plugin activation
 *
 * @link       http://azizulhasan.com
 * @since      1.0.0
 *
 * @package    TTA
 * @subpackage TTA/includes
 */

/**
 * Fired during plugin activation.
 *
 * This class defines all code necessary to run during the plugin's activation.
 *
 * @since      1.0.0
 * @package    TTA
 * @subpackage TTA/includes
 * @author     Azizul Hasan <azizulhasan.cr@gmail.com>
 */
class TTA_Helper
{

    /**
     * TTS-236: Atomically increment the running total plays counter.
     *
     * Used as the source of truth for notices/dashboards instead of scanning
     * the analytics table. Uses direct SQL for atomicity under concurrent writes.
     *
     * @param int $delta Number of new plays to add to the total.
     * @return void
     */
    public static function increment_total_plays_counter( $delta ) {
        $delta = (int) $delta;
        if ( $delta <= 0 ) {
            return;
        }

        global $wpdb;
        $option_name = 'tta_total_plays_counter';

        // Check if the option exists.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $exists = $wpdb->get_var( $wpdb->prepare(
            "SELECT option_id FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            $option_name
        ) );

        if ( $exists === null ) {
            // First write — initialize. Migration will reconcile later.
            add_option( $option_name, (string) $delta, '', 'no' );
        } else {
            // Atomic increment via direct SQL. This is safe under concurrent writes
            // because MySQL guarantees atomicity of a single UPDATE statement.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $wpdb->query( $wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + %d WHERE option_name = %s",
                $delta,
                $option_name
            ) );
            // Bust the WP object cache so get_option() reads the fresh value.
            wp_cache_delete( $option_name, 'options' );
            wp_cache_delete( 'alloptions', 'options' );
        }

        // Invalidate the notice transient so the next admin load sees the fresh value.
        delete_transient( 'tta_milestone_total_plays' );
    }

    /**
     * TTS-236: Read the current running total plays counter.
     *
     * @return int|null Counter value, or null if not initialized yet.
     */
    public static function get_total_plays_counter() {
        $value = get_option( 'tta_total_plays_counter', null );
        if ( $value === null || $value === false ) {
            return null;
        }
        return (int) $value;
    }

    /**
     * TTS-236: Run a potentially-expensive query with memory and row-count guards.
     *
     * If the table is larger than $max_rows, or PHP is already using > 50% of its
     * memory limit, returns $fallback instead of running $callback.
     *
     * @param string   $table    Full table name (with prefix).
     * @param callable $callback Function that runs the actual query.
     * @param mixed    $fallback Value to return if guards trip.
     * @param int      $max_rows Maximum row count allowed before skipping.
     * @return mixed
     */
    public static function safe_large_query( $table, $callback, $fallback = null, $max_rows = 10000 ) {
        global $wpdb;

        // Memory guard — don't start if we're already at 50% of the limit.
        $limit_raw = ini_get( 'memory_limit' );
        if ( $limit_raw && function_exists( 'wp_convert_hr_to_bytes' ) ) {
            $limit_bytes = wp_convert_hr_to_bytes( $limit_raw );
            if ( $limit_bytes > 0 && memory_get_usage( true ) > ( $limit_bytes * 0.5 ) ) {
                return $fallback;
            }
        }

        // Row-count guard.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
        if ( $count > $max_rows ) {
            return $fallback;
        }

        try {
            return $callback();
        } catch ( \Throwable $e ) {
            // TTS-247: log only when WP_DEBUG is on; production sites stay quiet.
            if ( defined( 'WP_DEBUG' ) && WP_DEBUG && function_exists( 'error_log' ) ) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
                error_log( 'TTA safe_large_query failed: ' . $e->getMessage() );
            }
            return $fallback;
        }
    }

    /**
     * Check whether a post has any of the excluded tags or categories.
     *
     * @param WP_Term[]|false $post_terms     Terms attached to the post.
     * @param string[]        $excluded_terms Excluded term slugs from the settings.
     * @param string          $term_type      'tag' or 'category', passed to the filter.
     * @return bool True when at least one term is excluded.
     */
    public static function is_exluded_by_terms($post_terms, $excluded_terms, $term_type = 'tag')
    {
        $terms = [];
        $is_exclude = false;

        if (is_array($post_terms) && is_array($excluded_terms)) {
            foreach ($post_terms as $term) {
                array_push($terms, $term->slug);
            }


            foreach ($terms as $term) {
                if (in_array($term, $excluded_terms)) {
                    $is_exclude = true;
                    break;
                }
            }
        }

        return apply_filters('tts_is_exluded_by_terms', $is_exclude, $term_type);
    }

    /**
     * Decide whether the player should be shown for a post.
     *
     * Checks the single-view context, excluded posts, tags, categories, post types
     * and post statuses from the settings. Filter: `tta_should_load_button`.
     *
     * @param WP_Post|int|string $current_post Post object or ID; defaults to the global post.
     * @param string             $called_from  Caller name, passed to the filter.
     * @param string|null        $reason       Out-parameter: why the player was not shown.
     * @return bool True when the player should be shown.
     */
    public static function should_load_button($current_post = '', $called_from = 'default', &$reason = null)
    {
        // TTS-305: $reason is an optional out-parameter. The shortcode returns
        // an empty string when a page fails these checks, which left site
        // owners unable to tell "the plugin said no" from "the theme never ran
        // the shortcode" - a support ticket we could not answer without it.
        $reason             = '';
        $should_load_button = false;
        if(!$current_post) {
            global $post;
            $current_post = $post;
        }
        if (is_numeric($current_post) && $current_post > 0) {
            $current_post = get_post((int) $current_post);
        }
        // TTS-261: is_single() needs a scalar (ID/slug), never a WP_Post object.
        // Formidable stores style/action posts whose post_content is an array;
        // casting such an object inside is_single() throws "Array to string
        // conversion" at class-wp-query.php. Pass the post ID instead.
        $current_post_id = ($current_post instanceof \WP_Post) ? $current_post->ID : $current_post;
        if (\is_single($current_post_id) || apply_filters('tts_force_check_is_singular', is_singular() , $current_post)) {
            $should_load_button = true;
        } else {
            $reason = __('this is an archive, search or blog index; the player renders on single posts and pages only', 'text-to-audio');
        }

        $settings = self::tts_get_settings('settings');
        $ids = [];
        if (isset($settings['tta__settings_exclude_post_ids']) && is_array($settings['tta__settings_exclude_post_ids'])) {
            $ids = $settings['tta__settings_exclude_post_ids'];
        }

        $excluded_tags = [];
        if (isset($settings['tta__settings_exclude_wp_tags']) && is_array($settings['tta__settings_exclude_wp_tags'])) {
            $excluded_tags = $settings['tta__settings_exclude_wp_tags'];
        }
        $post_tags = [];
        if (isset($current_post->ID)) {
            $post_tags = get_the_terms($current_post->ID, 'post_tag');
        }
        $is_exclude_by_tags = self::is_exluded_by_terms($post_tags, $excluded_tags);


        $excluded_categories = [];
        if (isset($settings['tta__settings_exclude_categories']) && is_array($settings['tta__settings_exclude_categories'])) {
            $excluded_categories = $settings['tta__settings_exclude_categories'];
        }

        $post_categories = [];
        if (isset($current_post->ID)) {
            $post_categories = get_the_terms($current_post->ID, 'category');
        }
        $is_exclude_by_cagories = self::is_exluded_by_terms($post_categories, $excluded_categories, 'category');


        if (!function_exists('is_user_logged_in')) {
            include_once WPINC . '/pluggable.php';
        }

        $tta__settings_allow_listening_for_posts_status = false;
        if (isset($settings['tta__settings_allow_listening_for_posts_status']) && $settings['tta__settings_allow_listening_for_posts_status']) {
            if (!in_array(self::tts_post_status(), $settings['tta__settings_allow_listening_for_posts_status'])) {
                $tta__settings_allow_listening_for_posts_status = true;
            }
        }

        // Display player settings from customization menu
        $display_player_to = self::display_player_based_on_user_role();
        $display_player_based_on_date_range = self::display_player_based_on_date_range($current_post);

        if (
            !isset($settings['tta__settings_allow_listening_for_post_types'])
            || count($settings['tta__settings_allow_listening_for_post_types']) === 0
            || !is_array($settings['tta__settings_allow_listening_for_post_types'])
            || !in_array(self::tts_post_type(), $settings['tta__settings_allow_listening_for_post_types'])
            || in_array($current_post->ID, $ids)
            || $is_exclude_by_tags
            || $is_exclude_by_cagories
            || $tta__settings_allow_listening_for_posts_status
            || $display_player_to
            || !$display_player_based_on_date_range
        ) {
            $should_load_button = false;
            $reason             = self::button_skip_reason(
                $settings,
                $current_post,
                $ids,
                $is_exclude_by_tags,
                $is_exclude_by_cagories,
                $tta__settings_allow_listening_for_posts_status,
                $display_player_to,
                $display_player_based_on_date_range
            );
        }

        if (TTA_Helper::is_edit_page()) {
            $should_load_button = true;
            if (
                !isset($settings['tta__settings_allow_listening_for_post_types'])
                || count($settings['tta__settings_allow_listening_for_post_types']) === 0
                || !is_array($settings['tta__settings_allow_listening_for_post_types'])
                || !in_array(self::tts_post_type(), $settings['tta__settings_allow_listening_for_post_types'])
                || in_array($current_post->ID, $ids)
                || $is_exclude_by_tags
                || $is_exclude_by_cagories
                || $tta__settings_allow_listening_for_posts_status
                || $display_player_to
                || !$display_player_based_on_date_range
            ) {
                $should_load_button = false;
            }
        }

        $should_load_button = apply_filters('tta_should_load_button', $should_load_button, $current_post);

        // TTS-247 — staging/live gate. Applied AFTER the filter so it is the
        // final word and overrides Pro's tta_should_load_button callback
        // (which can force true). Until the admin verifies content and clicks
        // "Go Live", the site stays in staging: the player is hidden from
        // visitors and Pro does not enqueue its generation scripts for them.
        // Exceptions (the player still renders):
        //   - logged-in admins (manage_options) — so they can preview the real
        //     player and confirm the right content is read / audio generates
        //     correctly before going live;
        //   - the post edit screen;
        //   - the step-rail picker launches via ?atlasvoice_picker=1 (forced)
        //     and bypasses this path entirely, so verification still works.
        if (
            $should_load_button
            && ! self::is_edit_page()
            && ! current_user_can('manage_options')
            && class_exists('\\TTA\\AtlasVoice\\Mode')
            && ! \TTA\AtlasVoice\Mode::is_production()
            // TTS-351: the admin's private phone-preview link shows the staging player.
            && ! \TTA\AtlasVoice\Mode::is_preview_request()
        ) {
            $should_load_button = false;
            $reason             = __('the site is still in Staging, so only logged-in admins see the player', 'text-to-audio');
        }

        if ($should_load_button) {
            $reason = '';
        }

        return $should_load_button;
    }

    /**
     * TTS-305: name the check that rejected this post, for the admin-only
     * comment the shortcode prints. Mirrors the condition block above, so keep
     * the two in step when a new exclusion is added.
     *
     * @return string Human-readable reason, already translated.
     */
    protected static function button_skip_reason($settings, $current_post, $ids, $by_tags, $by_categories, $by_status, $by_role, $in_date_range)
    {
        $allowed = isset($settings['tta__settings_allow_listening_for_post_types']) && is_array($settings['tta__settings_allow_listening_for_post_types'])
            ? $settings['tta__settings_allow_listening_for_post_types']
            : array();

        if (!$allowed || !in_array(self::tts_post_type(), $allowed, true)) {
            /* translators: %s: post type name. */
            return sprintf(__('post type "%s" is not enabled in AtlasVoice > Settings', 'text-to-audio'), self::tts_post_type());
        }
        if (isset($current_post->ID) && in_array($current_post->ID, $ids)) {
            return __('this post is in the excluded posts list', 'text-to-audio');
        }
        if ($by_tags) {
            return __('one of the tags on this post is excluded', 'text-to-audio');
        }
        if ($by_categories) {
            return __('one of the categories on this post is excluded', 'text-to-audio');
        }
        if ($by_status) {
            return __('this post status is not enabled for listening', 'text-to-audio');
        }
        if ($by_role) {
            return __('the player is hidden from your user role', 'text-to-audio');
        }
        if (!$in_date_range) {
            return __('this post falls outside the configured date range', 'text-to-audio');
        }

        return __('this post is excluded by your AtlasVoice settings', 'text-to-audio');
    }


    /**
     * Whether the current the_content render is a SECONDARY loop — a Post Cards
     * item, related-posts entry, widget, etc. — rather than the main queried object.
     *
     * AtlasVoice emission (markers/wrapper) and the player button are skipped for
     * secondary loops so they never leak into host-theme grids (e.g. Avada Post
     * Cards). Override per context with the `tts_is_secondary_loop` filter — e.g.
     * return false to force emission inside a specific secondary loop.
     *
     * @return bool True when the loop post is not the queried object.
     */
    public static function is_secondary_loop()
    {
        $current_id   = (int) get_the_ID();
        $queried_id   = (int) get_queried_object_id();
        $is_secondary = ( $current_id !== $queried_id );

        return (bool) apply_filters( 'tts_is_secondary_loop', $is_secondary, $current_id, $queried_id );
    }

    /**
     * Whether the current render will actually reach the page.
     *
     * TTS-303: `the_content` and shortcodes also run for text nothing displays -
     * a theme calling get_the_excerpt() before the_content(), an SEO plugin
     * building og:description in wp_head, a plugin reading the content in
     * wp_footer. A player built there is thrown away but its payload is still
     * printed, and a "render once" lock claimed there hid the real player.
     * Override with the `tts_is_display_content_pass` filter.
     *
     * @return bool False when the output of this pass is discarded.
     */
    public static function is_display_content_pass()
    {
        $is_throwaway = doing_filter( 'get_the_excerpt' )
            || doing_action( 'wp_head' )
            || ( doing_action( 'wp_footer' ) && doing_filter( 'the_content' ) );

        return (bool) apply_filters( 'tts_is_display_content_pass', ! $is_throwaway, get_post() );
    }


    /**
     * Get post type
     *
     * @see
     */

    public static function tts_post_type()
    {
        global $post;

        return isset($post->post_type) ? $post->post_type : '';
    }

    /**
     * Get the status of the global post.
     *
     * @return string Post status, or an empty string when there is no post.
     */
    public static function tts_post_status()
    {
        global $post;

        return isset($post->post_status) ? $post->post_status : '';
    }

    /**
     * TTS-247: the post types the admin enabled in "Allow Listening For
     * Post Type". Used to scope the picker's sample/verify post pickers so
     * they only ever surface a post type the player actually runs on (never
     * a Page or unrelated CPT). Defaults to ['post'] when the setting is
     * empty, matching the activation default.
     *
     * @return string[]
     */
    public static function get_listening_post_types()
    {
        $settings = self::tts_get_settings('settings');
        $types = (is_array($settings)
            && !empty($settings['tta__settings_allow_listening_for_post_types'])
            && is_array($settings['tta__settings_allow_listening_for_post_types']))
            ? array_values(array_filter(array_map('strval', $settings['tta__settings_allow_listening_for_post_types'])))
            : array();

        return !empty($types) ? $types : array('post');
    }

    /**
     * TTS-255: whether the front-end on-page selector (Step Rail) may render.
     * OFF by default; even when enabled it renders only via
     * ?atlasvoice_picker=1 (see StepRail::maybe_activate), never on a plain
     * post URL. Filterable so developers can force it on/off, e.g.
     * add_filter('tts_enable_steprail', '__return_false').
     *
     * @return bool
     */
    public static function is_steprail_enabled()
    {
        $settings = self::tts_get_settings('settings');
        $val = (is_array($settings) && !empty($settings['tta__settings_enable_steprail']));

        return (bool) apply_filters('tts_enable_steprail', $val);
    }

    /**
     * TTS-255: whether the admin-bar AtlasVoice production/staging indicator
     * shows. ON by default (TTS-258); only an explicit off setting hides it.
     * Callers may still show it in other contexts (e.g. while the Step Rail
     * picker is open). Filter: tts_show_atlasvoice_mode_bar.
     *
     * @return bool
     */
    public static function show_mode_bar()
    {
        $settings = self::tts_get_settings('settings');
        // TTS-258: default ON when the setting was never saved; honor an
        // explicit false once the user toggles it off.
        $val = ( ! is_array($settings) || ! array_key_exists('tta__settings_show_mode_bar', $settings) )
            ? true
            : ! empty($settings['tta__settings_show_mode_bar']);

        return (bool) apply_filters('tts_show_atlasvoice_mode_bar', $val);
    }


    /**
     *
     */
    public static function remove_shortcodes($content)
    {
        if ($content === '') {
            return '';
        }

        // Covers all kinds of shortcodes
        $expression = '/\[\/*[a-zA-Z1-90_| -=\'"\{\}]*\/*\]/m';
        $content = preg_replace($expression, '', $content);


        return strip_shortcodes($content);
    }


    /**
     * The title of a post as plain text, for data that is not a web page.
     *
     * @param int|\WP_Post $post The post.
     *
     * @return string
     */
    public static function atlasvoice_plain_title( $post ) {
        // TTS-347: WordPress writes a title for a web page, with characters such
        // as an apostrophe as an entity (&#8217;). A title sent as data (REST,
        // WP-CLI, read aloud) is plain text, so the entities are turned back.
        return trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title( $post ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
    }

    /**
     * Extends wp_strip_all_tags to fix WP_Error object passing issue
     *
     * @param string | WP_Error $string
     *
     * @return string
     * @since 4.5.10
     * */
    public static function tts_strip_all_tags($string)
    {

        if ($string instanceof \WP_Error) {
            return '';
        }

        return wp_strip_all_tags($string);
    }


    /**
     * Get Output
     *
     * @param $output
     * @param $outputTypes
     *
     * @return array|false|int|mixed|string|string[]|null
     */
    public static function sazitize_content($output, $should_clean_content = false, $content_type = '')
    {

        if ($should_clean_content) {
            $output = \tta_clean_content($output);
            if ($content_type === 'title') {
                // TTS-280: renamed helper; delimiter resolved in one place.
                $output = \tta_append_delimiter($output, \TTA\TTA_Speech::default_delimiter());
            }
        }
        // Format Output According to output type
        $output = self::tts_strip_all_tags(html_entity_decode($output));

        // Remove ShortCodes
        $output = self::remove_shortcodes($output);

        /**
         * Remove the url
         * @see https://gist.github.com/madeinnordeste/e071857148084da94891
         */
        $output = preg_replace('/\b(https?|ftp|file):\/\/[-A-Z0-9+&@#\/%?=~_|$!:,.;]*[A-Z0-9+&@#\/%=~_|$]/i', '', $output);


        return $output;
    }

    /**
     * Collect settings for active translation plugins the player supports (GTranslate, WPML and others).
     *
     * @return array Data keyed by plugin file, only for active plugins.
     */
    public static function get_compatible_plugins_data()
    {
        $compatible_plugins_data = [];

        $GTranslate = get_option('GTranslate');
        $allowed_languages = [];
        $gtranslate_data = [];
        if (!empty($GTranslate) && isset($GTranslate['widget_look'], $GTranslate['incl_langs'], $GTranslate['fincl_langs'])) {
            if ($GTranslate['widget_look'] == 'float' or $GTranslate['widget_look'] == 'flags' or $GTranslate['widget_look'] == 'float' or $GTranslate['widget_look'] == 'dropdown_with_flags' or $GTranslate['widget_look'] == 'flags_name' or $GTranslate['widget_look'] == 'flags_code' or $GTranslate['widget_look'] == 'popup') {
                $allowed_languages = $GTranslate['fincl_langs'];
            } elseif ($GTranslate['widget_look'] == 'flags_dropdown') {
                $allowed_languages = array_values(array_unique(array_merge($GTranslate['fincl_langs'], $GTranslate['incl_langs'])));
            } else {
                $allowed_languages = $GTranslate['incl_langs'];
            }

            if (isset($GTranslate['wrapper_selector']) && $GTranslate['wrapper_selector']) {
                array_push($gtranslate_data, $GTranslate['wrapper_selector']);
            } else {
                $gtranslate_data = [
                    '.gt_options',
                    '.gt_languages',
                    '.gt_switcher_wrapper',
                    '.gt_selector',
                    '.gtranslate_wrapper',
                    '.gtranslate-dropdown'
                ];
            }
        }

        /* var WPML_Language_Switcher $wpml_language_switcher */
        global $sitepress, $sitepress_settings, $wpdb, $wpml_language_switcher;
        $active_languages = [];
        if ($sitepress) {
            $active_languages = $sitepress->get_active_languages();
        }

        $acf_fields = [];
        // TODO: moved to api instead of init. because it giving error. Because it's is calling too early.

        // Translatepress multilingual plugin.
        $trp_languages = [];
        if (class_exists('TRP_Settings')) {
            $TRP_languages = new \TRP_Settings();
            // Get the available languages
            $trp_settings = $TRP_languages->get_settings();
            $trp_languages = ( is_array( $trp_settings ) && isset( $trp_settings['translation-languages'] ) ) ? $trp_settings['translation-languages'] : [];
        }

        // Polylang multilingual plugin.
        $polylang_languages = array();
        if ( function_exists( 'pll_languages_list' ) ) {
            $pll_langs = pll_languages_list( array( 'fields' => '' ) );
            if ( is_array( $pll_langs ) ) {
                foreach ( $pll_langs as $lang ) {
                    $polylang_languages[ $lang->slug ] = array(
                        'english_name' => $lang->name,
                        'locale'       => $lang->locale,
                    );
                }
            }
        }

        $datas = \apply_filters('tts_pro_plugins_data', [
            'gtranslate/gtranslate.php' => [
                'type' => 'class',
                'data' => $gtranslate_data,
                //  'gt_selector',], // 'gt_white_content', 'gtranslate_wrapper'],
                'plugin' => 'gtranslate',
                'allowed_languages' => $allowed_languages,
                'enterprise_version' => isset($GTranslate['enterprise_version']) ? $GTranslate['enterprise_version'] : '',
                'pro_version' => isset($GTranslate['pro_version']) ? $GTranslate['pro_version'] : '',
            ],
            'sitepress-multilingual-cms/sitepress.php' => [
                'type' => 'class',
                'data' => [],
                'plugin' => 'sitepress',
                'active_languages' => $active_languages,
            ],
            'advanced-custom-fields/acf.php' => [
                'type' => 'class',
                'data' => $acf_fields,
                'plugin' => 'acf',
            ],
            'advanced-custom-fields-pro/acf.php' => [
                'type' => 'class',
                'data' => $acf_fields,
                'plugin' => 'acf',
            ],
            'translatepress-multilingual/index.php' => [
                'type' => 'class',
                'data' => $trp_languages,
                'plugin' => 'translatepress',
            ],
            'polylang/polylang.php' => array(
                'type'             => 'class',
                'data'             => array(),
                'plugin'           => 'polylang',
                'active_languages' => $polylang_languages,
            ),
        ]);

        if (!function_exists('is_plugin_active')) {
            require_once \ABSPATH . 'wp-admin/includes/plugin.php';
        }

        foreach ($datas as $plugin_name => $data) {
            if (is_plugin_active($plugin_name)) {
                $compatible_plugins_data[$plugin_name] = $data;
            }
        }

        // TTS-361: Polylang Pro runs from another folder, so detect Polylang by its
        // API. Free and Pro read this one key, so they need no second entry.
        if ( isset( $datas['polylang/polylang.php'] ) && function_exists( 'pll_languages_list' ) ) {
            $compatible_plugins_data['polylang/polylang.php'] = $datas['polylang/polylang.php'];
        }


        return \apply_filters('tts_compatible_plugins_data', $compatible_plugins_data, TTA_Cache::all_plugins());
    }

    /**
     * Get the listening language saved in the settings.
     *
     * @param array $plugin_all_settings All plugin settings.
     * @return string Language code, filtered by `tts_site_language`.
     */
    public static function tts_site_language($plugin_all_settings)
    {

        $default_language = '';
        if (isset($plugin_all_settings['listening']['tta__listening_lang'])) {
            $default_language = $plugin_all_settings['listening']['tta__listening_lang'];
            // $default_language = str_replace(['-', ' '], '_', $default_language);
        }

        return apply_filters('tts_site_language', $default_language);
    }

    /**
     * Normalize deprecated ISO-639 language codes to their modern equivalents.
     *
     * Google / GTranslate still emit legacy codes (iw, in, ji, jw) that browser
     * speechSynthesis and provider TTS (he-IL, etc.) don't recognise. We map only
     * the primary subtag and preserve any region/script suffix, so "iw" -> "he"
     * and "iw-IL" -> "he-IL". The matching side (tta__multilingualActiveLanguages,
     * keyed to the GTranslate cookie) is left untouched — we normalize on output only.
     *
     * @param string $language A BCP-47-ish code (e.g. "iw", "iw-IL", "en-us").
     * @return string Normalized code.
     */
    public static function tts_normalize_language_code($language)
    {
        if (!is_string($language) || $language === '') {
            return $language;
        }

        $legacy_map = array(
            'iw' => 'he', // Hebrew
            'in' => 'id', // Indonesian
            'ji' => 'yi', // Yiddish
            'jw' => 'jv', // Javanese
        );

        // Split primary subtag from any region/script suffix ("iw-IL", "iw_IL").
        $rest = '';
        if (preg_match('/^([A-Za-z]+)([-_].*)$/', $language, $m)) {
            $primary = $m[1];
            $rest    = $m[2];
        } else {
            $primary = $language;
        }

        $primary_lower = strtolower($primary);
        if (isset($legacy_map[$primary_lower])) {
            $primary = $legacy_map[$primary_lower];
        }

        return apply_filters('tts_normalize_language_code', $primary . $rest, $language);
    }

    /**
     * Build the key an MP3 file URL is stored under for a language and voice.
     *
     * @param string $language Language code.
     * @param string $voice    Voice name; added to the key for players above 3.
     * @return string The file URL key.
     */
    public static function tts_get_file_url_key($language, $voice = '')
    {
        // Normalize here too: some callers (e.g. Pro generation) pass a saved
        // language straight in without going through resolution.
        $language = self::tts_normalize_language_code($language);

        $file_url_key = $language;
        if ((get_player_id() > 3) && $voice) {
            // For ElevenLabs (player 6), voice is "voice_id::FirstName" — use only FirstName.
            $voice_for_key = $voice;
            if (get_player_id() == 6 && strpos($voice, '::') !== false) {
                $voice_for_key = explode('::', $voice)[1];
            }
            $file_url_key .= '--voice--' . $voice_for_key;
        }

        return apply_filters('tts_get_file_url_key', $file_url_key, $language, $voice);
    }

    /**
     * Get the listening voice saved in the settings (players 4 to 6 only).
     *
     * @param array $plugin_all_settings All plugin settings.
     * @return string Voice name with spaces and brackets replaced by underscores.
     */
    public static function tts_get_voice($plugin_all_settings)
    {
        $default_voice = '';
        // TTS-266: player 7 stores one file per language+voice like players 4-6.
        // Leaving it out made the server key its files on language alone while the
        // player writes language+voice, so nothing server-side found its audio.
        if (isset($plugin_all_settings['listening']['tta__listening_voice']) && (get_player_id() == 4 || get_player_id() == 5 || get_player_id() == 6 || get_player_id() == 7)) {
            $default_voice = $plugin_all_settings['listening']['tta__listening_voice'];
        }

        $voice = apply_filters('tts_get_voice', $default_voice);

        $voice = str_replace([' ', '(', ')', '%20'], '_', $voice);

        return $voice;
    }

    /**
     * Build the MP3 file name for a post, language and voice.
     *
     * @param string         $title        Title to use; falls back to the post title, then the post ID.
     * @param string         $selectedLang Language code.
     * @param string         $voice        Voice name (players 4 to 6).
     * @param int|string     $post_id      Post ID; defaults to the post's ID.
     * @param WP_Post|string $post         Post object; defaults to the global post.
     * @return string File name without extension, filtered by `tts_file_name`.
     */
    public static function tts_file_name($title, $selectedLang, $voice = '', $post_id = '', $post = '')
    {
        if(!$post) {
            global $post;
        }
        /**
         * When title is not added to readble content by UI
         * option of settings page. Then post title of the post
         * will be the file name.
         */
        if (!$title && $post) {
            $title = $post->post_title;
        }
        /**
         * TTS-191
         * When title is empty file name will be post id
         */
        if (!$post_id && $post) { // TODO: must add post ID to file name.
            $post_id = $post->ID;
        }

        if(!$title) {
            $title = $post_id;
        }

        $title = trim($title);

        $lang_code = explode('-', str_replace(['_', ' '], '-', $selectedLang));

        if (array_shift($lang_code) == 'en') {
            $title .= "__lang__" . $selectedLang;
            $title = str_replace([' ', '-'], '_', $title);
            $title = preg_replace("/[^\p{L}a-z0-9_-]/ui", "", $title);
        } else {
            $md5_hash = md5($title);
            $title = $md5_hash . '__lang__' . $selectedLang;
        }

        // Player 3 (gTTS) and 7 (AtlasVoice Cloud): truncate long filenames to avoid
        // ENAMETOOLONG on Linux (255 byte limit). Keep first 100 chars + md5 hash.
        if ((get_player_id() == 3 || get_player_id() == 7) && strlen($title) > 200) {
            $hash = md5($title);
            $title = substr($title, 0, 100) . '_' . $hash;
        }

        // TTS-266: player 7 added — one post can hold one audio per language+voice,
        // so the voice must be part of the file name exactly as for players 4-6.
        if ((get_player_id() == 4 || get_player_id() == 5 || get_player_id() == 6 || get_player_id() == 7) && $voice) {
            // For ElevenLabs (player 6), voice is "voice_id::FirstName" — use only FirstName.
            $voice_for_name = $voice;
            if (get_player_id() == 6 && strpos($voice, '::') !== false) {
                $voice_for_name = explode('::', $voice)[1];
            }
            $voice_for_name = str_replace([' ', '(', ')', '%20'], '_', $voice_for_name);

            $title .= '__voice__' . $voice_for_name;
        }

        return apply_filters('tts_file_name', $title, $selectedLang, $voice, $post);
    }


    /**
     * @param $all_settings_keys
     *
     * @return array
     */
    private static function set_tts_transient($all_settings_keys)
    {
        $all_settings_data = [];
        foreach ($all_settings_keys as $identifier => $settings_key) {
            $settings = get_option($settings_key);
            $settings = !$settings ? false : (array)$settings;
            $all_settings_data[$identifier] = $settings;
        }
        $cache_key = TTA_Cache::get_key('tts_get_settings');
        TTA_Cache::set($cache_key, $all_settings_data);

        return $all_settings_data;
    }

    /**
     * TTS-316: replace one alias on whole words only (mirrors
     * TextToSpeech.replaceAliases in JS). Falls back to str_replace if the
     * text is not valid UTF-8, so a bad byte never blanks the content.
     *
     * TTS-319: with $apply_to_numbers, the numbers in the example become "any
     * number" and are reused in the spoken text ("5k" -> "5 thousand" also
     * reads "250k" as "250 thousand").
     *
     * @param string $text             Content to change.
     * @param string $find             Alias text as typed by the site owner.
     * @param string $replace          What the alias should be read as.
     * @param bool   $apply_to_numbers Treat the example's numbers as any number.
     *
     * @return string
     */
    public static function replace_alias( $text, $find, $replace, $apply_to_numbers = false )
    {
        $find    = (string) $find;
        $replace = (string) $replace;
        if ( '' === $find ) {
            return $text;
        }

        $number  = '\p{Nd}+(?:[.,\'\x{00A0}\x{202F}]\p{Nd}+)*';
        $numbers = array();
        if ( $apply_to_numbers && preg_match_all( '/' . $number . '/u', $find, $found ) ) {
            $numbers = $found[0];
        }
        // Reuse the numbers only when every one is in the spoken text too.
        $generalize = ! empty( $numbers );
        foreach ( $numbers as $n ) {
            if ( false === strpos( $replace, $n ) ) {
                $generalize = false;
                break;
            }
        }

        $source   = preg_quote( $find, '/' );
        $template = addcslashes( $replace, '\\$' );
        if ( $generalize ) {
            $source = '';
            $rest   = $find;
            foreach ( $numbers as $i => $n ) {
                $at       = strpos( $rest, $n );
                $source  .= preg_quote( substr( $rest, 0, $at ), '/' ) . '(' . $number . ')';
                $rest     = substr( $rest, $at + strlen( $n ) );
                // Letter-only placeholder: a digit here could be matched by the next number.
                $pos      = strpos( $template, $n );
                $template = substr_replace( $template, "\x00" . chr( 65 + $i ) . "\x00", $pos, strlen( $n ) );
            }
            $source  .= preg_quote( $rest, '/' );
            $template = preg_replace_callback( '/\x00([A-Z])\x00/', function ( $m ) {
                return '${' . ( ord( $m[1] ) - 64 ) . '}';
            }, $template );
        }

        // Whole words only, except in scripts written without spaces.
        $no_space = '\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}';
        $before   = preg_match( '/^(?![' . $no_space . '])[\p{L}\p{N}]/u', $find ) ? '(?<![\p{L}\p{N}])' : '';
        $after    = preg_match( '/(?![' . $no_space . '])[\p{L}\p{N}]$/u', $find ) ? '(?![\p{L}\p{N}])' : '';
        $result   = preg_replace( '/' . $before . $source . $after . '/u', $template, $text );

        return null === $result ? str_replace( $find, $replace, $text ) : $result;
    }

    /**
     * @param $identifier
     * @param $post_id
     *
     * @return mixed|null
     */
    public static function tts_get_settings($identifier = '', $post_id = '')
    {
        $all_settings_data = [];
        $all_settings_keys = [
            'listening' => 'tta_listening_settings',
            'settings' => 'tta_settings_data',
            'recording' => 'tta_record_settings',
            'customize' => 'tta_customize_settings',
            'analytics' => 'tta_analytics_settings',
            'compatible' => 'tta_compatible_data',
            'aliases' => 'tts_text_aliases',
            // TTS-256: read-along highlight settings (players 1 & 2).
            'highlight' => 'tta_highlight_settings',
        ];
        $cache_key = TTA_Cache::get_key('tts_get_settings');
        $cached_settings = TTA_Cache::get($cache_key);
        if (!$cached_settings) {
            $all_settings_data = self::set_tts_transient($all_settings_keys);
        } else {

            foreach ($all_settings_keys as $identifier_key => $settings_key) {
                if (!isset($cached_settings[$identifier_key])) {
                    $cached_settings = self::set_tts_transient($all_settings_keys);
                    break;
                }
            }

            $all_settings_data = $cached_settings;
        }

        if ($post_id) {
            $css_fields = array(
                'tta__settings_css_selectors',
                'tta__settings_exclude_content_by_css_selectors',
                'tta__settings_exclude_texts',
                'tta__settings_exclude_tags',
            );

            $settings = isset( $all_settings_data['settings'] ) && is_array( $all_settings_data['settings'] )
                ? $all_settings_data['settings']
                : array();

            // TTS-238 D26.3 — Tier 2: per-post-type override (Pro). Whole-entry
            // replace gated by non-empty include selector. Read from
            // tta__settings_atlasvoice_per_type_overrides[<post_type>].
            $post_type = get_post_type( $post_id );
            if ( $post_type
                 && isset( $settings['tta__settings_atlasvoice_per_type_overrides'] )
                 && is_array( $settings['tta__settings_atlasvoice_per_type_overrides'] )
                 && isset( $settings['tta__settings_atlasvoice_per_type_overrides'][ $post_type ] )
                 && is_array( $settings['tta__settings_atlasvoice_per_type_overrides'][ $post_type ] )
            ) {
                $type_override = $settings['tta__settings_atlasvoice_per_type_overrides'][ $post_type ];
                $gate          = isset( $type_override['tta__settings_css_selectors'] )
                    ? trim( (string) $type_override['tta__settings_css_selectors'] )
                    : '';
                if ( $gate !== '' ) {
                    foreach ( $css_fields as $field ) {
                        if ( array_key_exists( $field, $type_override ) ) {
                            $settings[ $field ] = $type_override[ $field ];
                        }
                    }
                }
            }

            // Tier 1: per-post override (Pro, existing field-by-field merge
            // gated by tta__settings_use_own_css_selectors).
            $post_css_selectors = get_post_meta($post_id, 'tts_pro_custom_css_selectors');
            if (isset($post_css_selectors[0])) {
                $post_css_selectors = json_decode(json_encode($post_css_selectors[0]), true);
            }

            if (!empty($post_css_selectors) && isset($post_css_selectors['tta__settings_use_own_css_selectors']) && $post_css_selectors['tta__settings_use_own_css_selectors']) {

                if (self::check_all_properties_are_empty($post_css_selectors)) {
                    foreach ( $css_fields as $field ) {
                        if ( isset( $post_css_selectors[ $field ] ) && ! empty( $post_css_selectors[ $field ] ) ) {
                            $settings[ $field ] = $post_css_selectors[ $field ];
                        }
                    }
                }
            }

            $all_settings_data['settings'] = $settings;
        }


        if ($identifier) {
            $specified_identifier_data = isset($all_settings_data[$identifier]) ? $all_settings_data[$identifier] : $all_settings_data;
            $all_settings_data = $specified_identifier_data;
        }

        global $post;

        return \apply_filters('tts_get_settings', $all_settings_data, $post);
    }

    /**
     * Check if all properties in an array are empty.
     *
     * @param array $array The array to check.
     *
     * @return bool True if any property is not empty, false if all properties are empty.
     */
    public static function check_all_properties_are_empty($array)
    {
        // Iterate over each property in the array
        foreach ($array as $key => $value) {
            // Check if the property value is not empty
            if (!empty($value)) {
                return true; // Return true if any property is not empty
            }
        }

        return false; // Return false if all properties are empty
    }

    /**
     * TTS-250: MP3 file URLs are a Pro-only feature — the free browser-
     * SpeechSynthesis player produces no audio file. The resolver (post-meta
     * read, GCS backup, signed-URL refresh) was removed from the free plugin and
     * now lives in AtlasVoice Pro, which registers the `tts_mp3_file_urls` filter.
     * With Pro absent there is no listener, so this returns an empty array — there
     * is no Pro/license check and no premium code in the free plugin.
     *
     * @param string      $file_url_key Language/voice file key.
     * @param int|WP_Post  $post         Post (defaults to global).
     * @param string      $date         Optional date.
     * @param string      $file_name    Optional file name.
     * @return array
     */
    public static function get_mp3_file_urls($file_url_key, $post = '', $date = '', $file_name = '')
    {
        if (!$post) {
            global $post;
        }

        // TTS-314: Free stores player 3's files itself, so it reads them itself.
        // Pro's filter replaces this with its own list (signed Cloud Storage URLs).
        $urls = array();
        if ($post && self::player_makes_mp3(self::get_player_id())) {
            $urls = self::append_cache_buster_to_urls(
                self::atlasvoice_normalise_urls(get_post_meta($post->ID, 'tts_mp3_file_urls', true))
            );
        }

        return (array) apply_filters('tts_mp3_file_urls', $urls, $post, $file_url_key, $date, $file_name);
    }

    /**
     * TTS-239: Append a `?v={filemtime}` cache-busting query to local MP3 URLs
     * so CDNs (e.g. Cloudflare) re-fetch when the plugin regenerates the file
     * at the same path. Without this, Cloudflare can serve a stale edge-cached
     * copy for up to a year (origin Cache-Control: max-age=31536000), producing
     * the symptom where the in-page player and the file-manager download differ.
     * Remote URLs (GCS signed URLs and anything outside wp-uploads) pass through
     * unchanged since they manage their own cache/expiry.
     *
     * @param mixed $urls
     *
     * @return mixed
     */
    public static function append_cache_buster_to_urls($urls)
    {
        if (!is_array($urls) || empty($urls)) {
            return $urls;
        }
        $upload  = wp_upload_dir();
        $baseurl = isset($upload['baseurl']) ? $upload['baseurl'] : '';
        $basedir = isset($upload['basedir']) ? $upload['basedir'] : '';
        if (!$baseurl || !$basedir) {
            return $urls;
        }
        foreach ($urls as $key => $url) {
            if (!is_string($url) || !$url) {
                continue;
            }
            if (strpos($url, 'storage.googleapis.com') !== false) {
                continue;
            }
            if (strpos($url, $baseurl) !== 0) {
                continue;
            }
            $clean_url = strtok($url, '?');
            $path      = str_replace($baseurl, $basedir, $clean_url);
            if (!file_exists($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if (!$mtime) {
                continue;
            }
            $sep        = (strpos($url, '?') !== false) ? '&' : '?';
            $urls[$key] = $url . $sep . 'v=' . $mtime;
        }
        return $urls;
    }

    /**
     * TTS-407: whether each local MP3 has its read-along timing file ({name}.json).
     * The player fetched that file for every page view, and audio made by a job
     * has none, so each view cost a full WordPress 404 page. A file outside this
     * site's uploads (Cloud Storage) is left out: the player keeps asking for it.
     *
     * @param array $urls File key => MP3 URL (TTS.fileURLs).
     * @return array File key => true when the timing file exists, false when not.
     */
    public static function timing_files($urls)
    {
        $known = array();
        if (!is_array($urls) || empty($urls)) {
            return $known;
        }
        $upload  = wp_upload_dir();
        $baseurl = isset($upload['baseurl']) ? set_url_scheme($upload['baseurl']) : '';
        $basedir = isset($upload['basedir']) ? $upload['basedir'] : '';
        if (!$baseurl || !$basedir) {
            return $known;
        }
        foreach ($urls as $key => $url) {
            if (!is_string($url) || !$url) {
                continue;
            }
            $clean_url = set_url_scheme(strtok($url, '?#'));
            if (strpos($clean_url, $baseurl . '/') !== 0 || !preg_match('/\.mp3$/i', $clean_url)) {
                continue;
            }
            $path        = $basedir . substr($clean_url, strlen($baseurl));
            $known[$key] = file_exists(substr($path, 0, -4) . '.json');
        }
        return $known;
    }

    /**
     * @param $url
     *
     * @return string
     */
    public static function get_path_from_url($url)
    {
        // TTS-314: player 3 files made by Free live in uploads/TTA/gtts/, whatever
        // player is active now. Older ones stay under Pro's folder, handled below.
        $gtts_url = TTA_AtlasVoice_Service::audio_dir_url();
        $plain    = strtok((string) $url, '?');
        if (0 === strpos(set_url_scheme($plain), $gtts_url)) {
            return TTA_AtlasVoice_Service::audio_dir() . substr(set_url_scheme($plain), strlen($gtts_url));
        }

        $player_id = self::get_player_id();

        /**
         * TTS-266: every folder below is defined by Pro. Read each through
         * defined(): an undefined constant is a fatal on PHP 8, and this helper can
         * be reached while Pro is inactive (a stored URL from an earlier player).
         */
        $audio_dir     = defined('TTA_PRO_GTTS_DIR') ? TTA_PRO_GTTS_DIR : '';
        $audio_dir_url = defined('TTA_PRO_GTTS_DIR_URL') ? TTA_PRO_GTTS_DIR_URL : '';

        if ($player_id == 7 && defined('TTA_PRO_ATLASVOICE_DIR')) {
            $audio_dir     = TTA_PRO_ATLASVOICE_DIR;
            $audio_dir_url = TTA_PRO_ATLASVOICE_DIR_URL;
        }

        if ($player_id == 4 && defined('TTA_PRO_AUDIO_DIR')) {

            if (strpos($url, 'gtts') !== false) {
                $url = str_replace('gtts/', '', $url);
            }

            if (strpos($url, 'chat_gpt_tts') !== false) {
                $url = str_replace('chat_gpt_tts/', '', $url);
            }

            $audio_dir = TTA_PRO_AUDIO_DIR;
            $audio_dir_url = TTA_PRO_AUDIO_DIR_URL;
        }

        if ($player_id == 5 && defined('TTA_PRO_CHAT_GPT_TTS_DIR')) {
            $audio_dir = TTA_PRO_CHAT_GPT_TTS_DIR;
            $audio_dir_url = TTA_PRO_CHAT_GPT_TTS_DIR_URL;
        }


        $log_data = apply_filters('tts_get_path_from_url', array(
            'url' => $url,
            'path' => $audio_dir,
        ));


        // Extract the relative path from the full URL
        $relative_path = str_replace($audio_dir_url, '', $log_data['url']);

        // Construct the full path
        return rtrim($log_data['path'], '/') . '/' . $relative_path;
    }


    /**
     * TTS-250: Whether the AtlasVoice companion add-on plugin is active
     * (presence check, not a license gate). Renamed from is_pro_active().
     */
    public static function is_atlasvoice_addon_functional()
    {
        return is_atlasvoice_addon_functional();
    }

    /**
     * @deprecated TTS-250 Use is_atlasvoice_addon_functional(). Backward-compatible alias.
     */
    public static function is_pro_active()
    {
        return self::is_atlasvoice_addon_functional();
    }

    /**
     * TTS-405: the one address of our website behind every Buy, Upgrade,
     * Compare, Demo and refund link in Free and Pro. The new site is built on
     * staging first; before the release this line becomes https://atlasaidev.com
     * (release checklist in atlasvoice/plan/tickets/TTS-405-link-contract.md).
     */
    const MARKETING_SITE = 'https://staging.atlasaidev.com';

    /**
     * TTS-405: hosts the site address may point to, so a filter cannot send a
     * buyer anywhere else.
     */
    const MARKETING_HOSTS = array('atlasaidev.com', 'staging.atlasaidev.com');

    /**
     * TTS-405: the plans a Buy link can name (sites-cycle). The pricing page
     * opens this plan's buy popup when the link carries plan=<id>. Values are
     * a contract with the website: only ever add to this list.
     */
    const PLAN_IDS = array('1-yearly', '1-lifetime', '5-yearly', '5-lifetime', '10-yearly', '10-lifetime');

    /**
     * TTS-405: our website's address, without a trailing slash.
     *
     * @return string
     */
    public static function get_marketing_site()
    {
        $site = apply_filters('tts_marketing_site', self::MARKETING_SITE);
        $host = is_string($site) ? strtolower((string) wp_parse_url($site, PHP_URL_HOST)) : '';
        $safe = is_string($site)
            && 'https' === wp_parse_url($site, PHP_URL_SCHEME)
            && in_array($host, self::MARKETING_HOSTS, true);

        return untrailingslashit($safe ? $site : self::MARKETING_SITE);
    }

    /**
     * TTS-258: Campaign config for Pro marketing links. `medium` differs by
     * context so the setup wizard and the rest of the admin are attributable
     * separately in analytics. Localized to JS (window.tta_obj.pro /
     * window.ttsWizardData.pro) so the React proUrl() helper can build links
     * with the same scheme PHP uses.
     *
     * TTS-405: the pages hang off one site address, and the 'pro' context is
     * Pro's own upsells (more sites, lifetime), told apart in analytics.
     *
     * @param string $context 'wizard' | 'admin' | 'pro'
     * @return array
     */
    public static function get_pro_url_config($context = 'admin')
    {
        $site = self::get_marketing_site();

        return array(
            'source'   => ('pro' === $context) ? 'text-to-audio-pro' : 'text-to-audio',
            'medium'   => ('wizard' === $context) ? 'onboarding' : 'plugin_admin',
            'campaign' => ('pro' === $context) ? 'pro_upgrade' : 'free_to_pro',
            'bases'    => array(
                'pricing' => $site . '/plugins/text-to-speech-pro/pricing/',
                'product' => $site . '/plugins/text-to-speech-pro/',
                'demo'    => $site . '/plugins/text-to-speech-pro/demo/',
                'refund'  => $site . '/refund-policy/',
            ),
            'plans'    => self::PLAN_IDS,
        );
    }

    /**
     * TTS-258: Build a Pro marketing URL with the campaign UTM scheme. Single
     * source of truth for PHP-rendered links (notices, dashboard widget,
     * step-rail). React uses the JS proUrl() helper fed by get_pro_url_config().
     *
     * @param string $context 'wizard' | 'admin' | 'pro'
     * @param string $content utm_content slug identifying the exact call site.
     * @param string $page    'pricing' | 'product' | 'demo' | 'refund'
     * @param string $plan    TTS-405: one of PLAN_IDS; the pricing page opens
     *                        that plan's buy popup. Ignored when unknown.
     * @return string
     */
    public static function get_pro_url($context = 'admin', $content = '', $page = 'pricing', $plan = '')
    {
        $cfg  = self::get_pro_url_config($context);
        $base = isset($cfg['bases'][$page]) ? $cfg['bases'][$page] : $cfg['bases']['pricing'];
        $args = array(
            'utm_source'   => $cfg['source'],
            'utm_medium'   => $cfg['medium'],
            'utm_campaign' => $cfg['campaign'],
        );
        if ('' !== $content) {
            $args['utm_content'] = sanitize_key($content);
        }
        if (in_array($plan, self::PLAN_IDS, true)) {
            $args['plan'] = $plan;
        }
        return apply_filters('tts_pro_url', add_query_arg($args, $base), $context, $content, $page, $plan);
    }

    /**
     * Check whether the uploads folder can be written to.
     *
     * @return bool True when the folder is writable.
     */
    public static function is_audio_folder_writable()
    {
        $upload_dir = wp_upload_dir();
        $base_dir = $upload_dir['basedir'];

        if (wp_is_writable($base_dir)) {
            return true;
        }

        return false;
    }

    /**
     * Get the active player ID. Wrapper for the global get_player_id().
     *
     * @return int Player ID.
     */
    public static function get_player_id()
    {
        return get_player_id();
    }

    /**
     * TTS-249: registry of players the site can actually deliver.
     *
     * Free ships only player 1 (browser speechSynthesis). Pro registers ids 2-6
     * via the `tts_available_players` filter. This is a capability registry — NOT
     * a license gate — used to (a) populate the player selector and (b) let
     * get_player_id() fall back to 1 when a saved id has no implementation present
     * (e.g. Pro was deactivated). Keys are player ids.
     *
     * @return array<int,array>
     */
    public static function get_available_players()
    {
        $players = array(
            1 => array(
                'id'     => 1,
                'name'   => __( 'Default', 'text-to-audio' ),
                'object' => 'TextToSpeech',
                'pro'    => false,
                // TTS-312: reads in the browser, so it stores no audio files.
                'mp3'    => false,
            ),
            // TTS-314: the Google Translate voice through the AtlasVoice service,
            // saved once per post as an MP3 so every device plays the same audio.
            // Pro before TTS-314 re-registers id 3 with 'pro' => true; Free then
            // leaves rendering and generation to that Pro (version handshake).
            3 => array(
                'id'     => 3,
                'name'   => __( 'AtlasVoice TTS', 'text-to-audio' ),
                'object' => 'AtlasVoiceMp3Player',
                'pro'    => false,
                'mp3'    => true,
            ),
        );

        return (array) apply_filters( 'tts_available_players', $players );
    }

    /**
     * TTS-312: does this player store its audio as MP3 files?
     *
     * Declared once, on the player's registry entry (`'mp3' => true`), by the
     * plugin that registers the player. Screens ask this instead of testing
     * player numbers.
     *
     * @param int $player_id
     * @return bool
     */
    public static function player_makes_mp3($player_id)
    {
        $players = self::get_available_players();

        return !empty($players[(int) $player_id]['mp3']);
    }

    /**
     * TTS-312: should the post editor show the audio panel?
     *
     * Wherever AtlasVoice runs, plus any post of a type allowed for listening
     * whatever its status, so a draft explains that audio comes from the
     * published page. Pro's legacy markup (`tts_pro_regenerate_mp3_old_ui`)
     * switches it off through `atlasvoice_render_audio_panel`.
     *
     * @return bool
     */
    public static function atlasvoice_show_audio_panel()
    {
        if (!apply_filters('atlasvoice_render_audio_panel', true)) {
            return false;
        }

        if (self::should_load_button() || apply_filters('atlas_voice_display_metabox', false)) {
            return true;
        }

        $screen   = function_exists('get_current_screen') ? get_current_screen() : null;
        $settings = (array) self::tts_get_settings('settings');
        $types    = isset($settings['tta__settings_allow_listening_for_post_types'])
            ? (array) $settings['tta__settings_allow_listening_for_post_types']
            : array();

        return $screen && !empty($screen->post_type) && in_array($screen->post_type, $types, true);
    }

    /**
     * TTS-312: `tts_mp3_file_urls` as a flat key => URL map. Legacy rows stored
     * the map wrapped in a numeric array.
     *
     * @param mixed $urls
     * @return array<string,string>
     */
    public static function atlasvoice_normalise_urls($urls)
    {
        if (!is_array($urls)) {
            return array();
        }

        if (isset($urls[0]) && is_array($urls[0])) {
            $urls = $urls[0];
        }

        $clean = array();
        foreach ($urls as $key => $url) {
            if (is_string($url) && '' !== $url) {
                $clean[(string) $key] = $url;
            }
        }

        return $clean;
    }

    /**
     * TTS-312: fingerprint of what a post says, used to tell whether stored audio
     * was made before the last content change.
     *
     * @param \WP_Post $post
     * @return string
     */
    public static function atlasvoice_content_hash($post)
    {
        return md5((string) $post->post_title . "\n" . (string) $post->post_content);
    }

    /**
     * TTS-312: remember the content fingerprint each audio file was made from.
     *
     * Hooked to the post-meta write of `tts_mp3_file_urls`, which every
     * generation route (Free and Pro) and the upload route already perform, so
     * no player has to call anything. A file keeps its fingerprint while its
     * name is unchanged, which also survives the Cloud Storage move and signed
     * URL refreshes; a regenerated local file (newer on disk) takes the current
     * fingerprint.
     *
     * @param int    $meta_id
     * @param int    $post_id
     * @param string $meta_key
     * @param mixed  $meta_value
     * @return void
     */
    public static function atlasvoice_track_audio_hash($meta_id, $post_id, $meta_key, $meta_value)
    {
        if ('tts_mp3_file_urls' !== $meta_key) {
            return;
        }

        $post = get_post($post_id);
        if (!$post) {
            return;
        }

        $urls    = self::atlasvoice_normalise_urls(maybe_unserialize($meta_value));
        $records = get_post_meta($post_id, '_atlasvoice_audio_hashes', true);
        $records = is_array($records) ? $records : array();
        $hash    = self::atlasvoice_content_hash($post);
        $next    = array();

        foreach ($urls as $key => $url) {
            $key  = strtolower($key);
            $file = basename((string) strtok($url, '?'));
            $path = self::atlasvoice_path_from_url((string) strtok($url, '?'));
            $old  = isset($records[$key]) ? $records[$key] : null;

            $same_file   = $old && isset($old['file']) && $old['file'] === $file;
            $regenerated = $same_file && $path && file_exists($path)
                && (int) filemtime($path) > (int) (isset($old['time']) ? $old['time'] : 0);

            $next[$key] = ($same_file && !$regenerated)
                ? $old
                : array('file' => $file, 'hash' => $hash, 'time' => time());
        }

        if ($next === $records) {
            return;
        }

        if (empty($next)) {
            delete_post_meta($post_id, '_atlasvoice_audio_hashes');
        } else {
            update_post_meta($post_id, '_atlasvoice_audio_hashes', $next);
        }
    }

    /**
     * TTS-312: the stored URLs are gone, so the fingerprints go with them.
     *
     * @param array  $meta_ids
     * @param int    $post_id
     * @param string $meta_key
     * @return void
     */
    public static function atlasvoice_forget_audio_hashes($meta_ids, $post_id, $meta_key)
    {
        if ('tts_mp3_file_urls' === $meta_key) {
            delete_post_meta($post_id, '_atlasvoice_audio_hashes');
        }
    }

    /**
     * TTS-312: a hand-uploaded file replaces the audio, so it matches the current
     * content by definition, even when it kept the previous file name.
     *
     * @param int    $post_id
     * @param string $key
     * @param string $file_name
     * @return void
     */
    /**
     * TTS-314: record a finished MP3 for a post under its file URL key.
     *
     * The same `tts_mp3_file_urls` meta every MP3 player uses; the audio panel
     * fingerprints it through the meta hooks, so no extra bookkeeping is needed.
     *
     * @param int    $post_id
     * @param string $key  File URL key (language, or language--voice--name).
     * @param string $url
     */
    public static function atlasvoice_store_audio_url($post_id, $key, $url)
    {
        $urls = self::atlasvoice_normalise_urls(get_post_meta($post_id, 'tts_mp3_file_urls', true));
        $urls[(string) $key] = (string) $url;

        update_post_meta($post_id, 'tts_mp3_file_urls', $urls);
        update_post_meta($post_id, 'tts_is_mp3_file_url_exists', true);
    }

    /**
     * The stored audio URL for one language/voice key, exactly as a freshly
     * rendered page would get it (so Pro's filter still signs Cloud Storage
     * URLs). Empty when there is none.
     *
     * Generation routes ask this before making audio: with Cloud Storage backup
     * the local file is deleted after upload, so a "does the file exist?" check
     * alone missed finished audio and a visitor whose page was rendered earlier
     * (or served from a page cache) generated — and paid for — it again.
     *
     * @param int    $post_id
     * @param string $file_url_key
     * @return string
     */
    public static function atlasvoice_stored_audio_url($post_id, $file_url_key)
    {
        $post = get_post($post_id);
        if (!$post || '' === (string) $file_url_key) {
            return '';
        }

        foreach ((array) self::get_mp3_file_urls($file_url_key, $post) as $key => $url) {
            if ($url && strtolower((string) $key) === strtolower((string) $file_url_key)) {
                return (string) $url;
            }
        }

        return '';
    }

    public static function atlasvoice_mark_audio_current($post_id, $key, $file_name)
    {
        $post = get_post($post_id);
        if (!$post) {
            return;
        }

        $records = get_post_meta($post_id, '_atlasvoice_audio_hashes', true);
        $records = is_array($records) ? $records : array();

        $records[strtolower($key)] = array(
            'file' => $file_name,
            'hash' => self::atlasvoice_content_hash($post),
            'time' => time(),
        );

        update_post_meta($post_id, '_atlasvoice_audio_hashes', $records);
    }

    /**
     * TTS-312: everything the post editor audio panel shows, built in one place.
     *
     * Free produces the whole panel: one row per language the active player
     * would use, plus any other stored file so it can still be removed. Pro
     * extends it only through `atlasvoice_audio_panel_languages` (mapped
     * languages and voices) and `atlasvoice_audio_panel_state` (Bulk MP3 link,
     * provider notices, storage labels). The REST routes return the same state
     * after a change, so the panel never rebuilds it in the browser.
     *
     * @param \WP_Post $post
     * @return array<string,mixed>
     */
    public static function atlasvoice_panel_state($post)
    {
        $player_id = (int) get_player_id();
        $players   = self::get_available_players();
        $player    = isset($players[$player_id]) ? (array) $players[$player_id] : array();
        $makes_mp3 = self::player_makes_mp3($player_id);
        $pro       = is_atlasvoice_addon_functional();

        $stored   = self::atlasvoice_normalise_urls(get_post_meta($post->ID, 'tts_mp3_file_urls', true));
        $by_lower = array();
        foreach (array_keys($stored) as $stored_key) {
            $by_lower[strtolower($stored_key)] = $stored_key;
        }

        $records = get_post_meta($post->ID, '_atlasvoice_audio_hashes', true);
        $records = is_array($records) ? $records : array();
        $hash    = self::atlasvoice_content_hash($post);

        $languages = $makes_mp3 ? self::atlasvoice_panel_languages($post, $player_id) : array();

        $rows = array();
        $seen = array();

        foreach ($languages as $language) {
            $lang  = isset($language['language']) ? (string) $language['language'] : '';
            $voice = isset($language['voice']) ? (string) $language['voice'] : '';
            if ('' === $lang) {
                continue;
            }

            $key = self::tts_get_file_url_key($lang, $voice);
            if (isset($seen[strtolower($key)])) {
                continue;
            }
            $seen[strtolower($key)] = true;

            $stored_key = isset($by_lower[strtolower($key)]) ? $by_lower[strtolower($key)] : '';
            $title      = self::sazitize_content($post->post_title, true, 'title');
            $url        = $stored_key ? $stored[$stored_key] : '';

            // TTS-400: a file the post no longer lists still blocks a remake (the
            // generate route finds it by name), so show it and let it be deleted.
            if ('' === $url) {
                $expected = self::atlasvoice_expected_audio_file($post, $lang, $voice);
                if ($expected && file_exists($expected['path'])) {
                    $url        = $expected['url'];
                    $stored_key = $key;
                }
            }

            $rows[] = self::atlasvoice_panel_row(array(
                'key'        => $key,
                'storedKey'  => $stored_key,
                'url'        => $url,
                'language'   => $lang,
                'voice'      => $voice,
                'thisPost'   => !empty($language['thisPost']),
                'expected'   => true,
                'fileName'   => (string) self::tts_file_name($title, $lang, $voice, $post->ID, $post),
            ), $records, $hash);
        }

        // Files made by another player or language setting stay visible, so they
        // can still be heard and removed.
        foreach ($stored as $stored_key => $url) {
            if (isset($seen[strtolower($stored_key)])) {
                continue;
            }

            $parts = explode('--voice--', $stored_key, 2);

            $rows[] = self::atlasvoice_panel_row(array(
                'key'       => $stored_key,
                'storedKey' => $stored_key,
                'url'       => $url,
                'language'  => $parts[0],
                'voice'     => isset($parts[1]) ? $parts[1] : '',
                'thisPost'  => false,
                'expected'  => false,
                'fileName'  => '',
            ), $records, $hash);
        }

        $notes = array();

        if ($makes_mp3 && !$pro) {
            $post_locale = self::atlasvoice_post_locale($post);
            $site_locale = get_locale();

            if ($post_locale && strtolower(str_replace('_', '-', $post_locale)) !== strtolower(str_replace('_', '-', $site_locale))) {
                $notes[] = sprintf(
                    /* translators: 1: language of this post, 2: language of the site. */
                    __('This post is in %1$s. AtlasVoice reads every post in the site language (%2$s).', 'text-to-audio'),
                    self::atlasvoice_language_name($post_locale),
                    self::atlasvoice_language_name($site_locale)
                );
            }

            $notes[] = __('Bulk generation and audio per language are available in AtlasVoice Pro.', 'text-to-audio');
        }

        $state = array(
            'postId'      => (int) $post->ID,
            'path'        => self::get_post_date($post),
            'playerId'    => $player_id,
            'playerName'  => isset($player['name']) ? (string) $player['name'] : '',
            'makesMp3'    => $makes_mp3,
            'isPublished' => 'publish' === $post->post_status,
            'rows'        => $rows,
            'notices'     => self::atlasvoice_tts_panel_notices($post, $player_id, $makes_mp3, $rows),
            'notes'       => $notes,
            'canGenerate' => false,
            'generateUrl' => '',
        );

        /**
         * The audio panel state, after Free built it.
         *
         * Pro adds the Bulk MP3 link, provider notices and storage labels here.
         *
         * @param array    $state
         * @param \WP_Post $post
         */
        return (array) apply_filters('atlasvoice_audio_panel_state', $state, $post);
    }

    /**
     * TTS-320: what the site's voice means for this post, in the editor's
     * AtlasVoice audio box. Status and a link to Listening only — upgrade
     * buttons stay on AtlasVoice's own screens (wp.org Guideline 11).
     *
     * @param \WP_Post $post
     * @param int      $player_id
     * @param bool     $makes_mp3
     * @param array    $rows
     * @return array[] {type, text, link?}
     */
    private static function atlasvoice_tts_panel_notices($post, $player_id, $makes_mp3, $rows)
    {
        $service  = TTA_AtlasVoice_Service::class;
        $listening = admin_url('admin.php?page=text-to-audio#/listening');

        if (1 === $player_id && !$service::is_connected() && !is_atlasvoice_addon_functional()) {
            return array(array(
                'type' => 'info',
                'text' => __('Want one natural voice for every visitor? Make an MP3 of this post for free with AtlasVoice TTS.', 'text-to-audio'),
                'link' => array('url' => $listening . '?setup=atlasvoice-tts', 'label' => __('Set it up', 'text-to-audio')),
            ));
        }

        if ($service::PLAYER_ID !== $player_id || !$makes_mp3) {
            return array();
        }

        if ($service::is_pending_approval()) {
            return array(array(
                'type' => 'muted',
                'text' => __('Waiting for your email confirmation. Audio is made once you click the link we sent.', 'text-to-audio'),
            ));
        }

        $missing = false;
        foreach ($rows as $row) {
            if (!empty($row['expected']) && empty($row['url'])) {
                $missing = true;
                break;
            }
        }

        $usage = $service::usage_summary();
        if (!$missing || !in_array($usage['band'], array('low', 'out'), true)) {
            return array();
        }

        $reset = date_i18n(get_option('date_format'), $usage['resets_at']);
        $link  = array('url' => $listening, 'label' => __('See usage and options', 'text-to-audio'));

        if ('out' === $usage['band']) {
            return array(array(
                'type' => 'warning',
                /* translators: %s: date the monthly allowance resets. */
                'text' => sprintf(__('This month’s AtlasVoice TTS allowance is used up. Visitors hear the browser voice on this post until %s; then it gets natural audio automatically.', 'text-to-audio'), $reset),
                'link' => $link,
            ));
        }

        // A rough size: what the post will cost once its audio is made.
        $chars = (int) mb_strlen(trim(wp_strip_all_tags((string) $post->post_title . ' ' . strip_shortcodes((string) $post->post_content))));
        if ($chars <= (int) $usage['left']) {
            return array();
        }

        return array(array(
            'type' => 'warning',
            /* translators: 1: characters in this post, 2: characters left this month, 3: date the allowance resets. */
            'text' => sprintf(__('This post needs about %1$s characters and %2$s are left this month. Visitors hear the browser voice on this post until %3$s.', 'text-to-audio'), number_format_i18n($chars), number_format_i18n((int) $usage['left']), $reset),
            'link' => $link,
        ));
    }

    /**
     * TTS-312: one panel row, resolved against the file on disk.
     *
     * @param array  $row
     * @param array  $records Content fingerprints per lower-cased key.
     * @param string $hash    Current content fingerprint.
     * @return array<string,mixed>
     */
    private static function atlasvoice_panel_row($row, $records, $hash)
    {
        $url       = (string) $row['url'];
        $clean_url = $url ? (string) strtok($url, '?') : '';
        $path      = $clean_url ? self::atlasvoice_path_from_url($clean_url) : '';
        $remote    = $clean_url && '' === $path;
        $exists    = $remote || ($path && file_exists($path));
        $record    = $row['storedKey'] && isset($records[strtolower($row['storedKey'])]) ? $records[strtolower($row['storedKey'])] : null;

        if (!$url) {
            $status = 'missing';
        } elseif (!$exists) {
            $status = 'gone';
        } elseif (!empty($row['expected']) && $record && isset($record['hash']) && $record['hash'] !== $hash) {
            $status = 'outdated';
        } else {
            $status = 'ready';
        }

        $local = $exists && !$remote;
        $size  = $local ? (int) filesize($path) : 0;
        $lang  = str_replace('_', '-', (string) $row['language']);

        return array_merge($row, array(
            'code'         => strtoupper((string) strtok($lang, '-')),
            'name'         => self::atlasvoice_language_name($lang),
            'voiceLabel'   => '' !== $row['voice'] ? self::atlasvoice_voice_label($row['voice']) : '',
            'status'       => $status,
            'remote'       => $remote,
            'storageLabel' => $remote ? __('Stored off-site', 'text-to-audio') : '',
            'sizeText'     => $size ? size_format($size, 1) : '',
            'dateText'     => $local ? date_i18n(get_option('date_format'), (int) filemtime($path)) : '',
            'duration'     => $local ? self::atlasvoice_duration($path) : 0,
            'canReplace'   => (bool) $row['expected'],
        ));
    }

    /**
     * TTS-312: the language a multilingual plugin assigned to this post, as a
     * locale, or '' when no plugin says.
     *
     * @param \WP_Post $post
     * @return string
     */
    public static function atlasvoice_post_locale($post)
    {
        if (function_exists('pll_get_post_language')) {
            $locale = pll_get_post_language($post->ID, 'locale');
            if ($locale) {
                return (string) $locale;
            }
        }

        $details = apply_filters('wpml_post_language_details', null, $post->ID);
        if (is_array($details) && !empty($details['locale'])) {
            return (string) $details['locale'];
        }

        return '';
    }

    /**
     * TTS-312: "es-ES" becomes "Spanish (Spain)", in the admin's own language when
     * the intl extension is available, otherwise the language's native name.
     *
     * @param string $language
     * @return string
     */
    public static function atlasvoice_language_name($language)
    {
        $language = str_replace('_', '-', (string) $language);

        if (class_exists('Locale')) {
            $name = \Locale::getDisplayName($language, get_user_locale());
            if ($name && strtolower($name) !== strtolower($language)) {
                return function_exists('mb_convert_case')
                    ? mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1)
                    : ucfirst($name);
            }
        }

        if (function_exists('tta_get_default_languages')) {
            $names   = tta_get_default_languages();
            $as_wp   = str_replace('-', '_', $language);
            $primary = strtolower((string) strtok($language, '-'));

            foreach (array($as_wp, $primary) as $candidate) {
                if (isset($names[$candidate])) {
                    return $names[$candidate];
                }
            }
        }

        return $language;
    }

    /**
     * Local filesystem path for an uploads URL, or '' when the URL is not ours
     * (a signed cloud link, for instance — those are remote and always "present").
     *
     * Also the guard the delete and upload routes rely on: a path this returns is
     * always inside the uploads directory.
     *
     * @param string $url
     * @return string
     */
    public static function atlasvoice_path_from_url($url)
    {
        $uploads = wp_upload_dir();

        if (empty($uploads['baseurl']) || empty($uploads['basedir'])) {
            return '';
        }

        // TTS-400: a URL saved before a switch to https or to/from "www" is still
        // this site's file. Treating it as remote made delete drop the record and
        // leave the MP3 behind, which then blocked every remake.
        $base = self::atlasvoice_comparable_url($uploads['baseurl']);
        $own  = self::atlasvoice_comparable_url($url);
        if ('' === $base || 0 !== strpos($own, $base)) {
            return '';
        }

        $path = $uploads['basedir'] . substr($own, strlen($base));

        // Never let ".." in a stored URL walk out of uploads.
        if (false !== strpos($path, '..')) {
            return '';
        }

        return $path;
    }

    /**
     * The languages (and voices) the active player makes audio in for this post:
     * the rows the audio panel expects.
     *
     * @param \WP_Post $post
     * @param int      $player_id
     * @return array List of array( 'language', 'voice', 'thisPost' ).
     */
    public static function atlasvoice_panel_languages($post, $player_id)
    {
        $settings = self::tts_get_settings();
        $resolved = self::get_player_language_and_player_voice(
            self::tts_site_language($settings),
            self::tts_get_voice($settings),
            $settings,
            $post
        );

        $languages = array(
            array(
                'language' => (string) $resolved['language'],
                'voice'    => (string) $resolved['voice'],
                'thisPost' => false,
            ),
        );

        /**
         * The languages the active player produces audio in for this post.
         *
         * Free lists the site language. Pro replaces it with the languages
         * mapped in Listening when a multilingual plugin is active.
         *
         * @param array    $languages List of array( 'language', 'voice', 'thisPost' ).
         * @param \WP_Post $post
         * @param int      $player_id
         */
        return (array) apply_filters('atlasvoice_audio_panel_languages', $languages, $post, $player_id);
    }

    /**
     * TTS-400: the file the active player would make for this audio key when the
     * post does not list it, if that file exists. Null otherwise.
     *
     * @param \WP_Post $post
     * @param string   $key Audio key, e.g. "en-US--voice--supertonic-en-M4".
     * @return array{path:string,url:string}|null
     */
    public static function atlasvoice_unlisted_audio_file($post, $key)
    {
        $player_id = (int) get_player_id();
        if (!$post || !self::player_makes_mp3($player_id)) {
            return null;
        }

        foreach (self::atlasvoice_panel_languages($post, $player_id) as $language) {
            $lang  = isset($language['language']) ? (string) $language['language'] : '';
            $voice = isset($language['voice']) ? (string) $language['voice'] : '';
            if ('' === $lang || 0 !== strcasecmp(self::tts_get_file_url_key($lang, $voice), (string) $key)) {
                continue;
            }

            $file = self::atlasvoice_expected_audio_file($post, $lang, $voice);

            return $file && file_exists($file['path']) ? $file : null;
        }

        return null;
    }

    /**
     * TTS-400: a URL without its scheme and leading "www.", so the same file is
     * recognised whichever of those it was saved with. Other hosts (a CDN or
     * cloud storage) stay different, so their files are never touched here.
     *
     * @param string $url
     * @return string
     */
    private static function atlasvoice_comparable_url($url)
    {
        $url = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#i', '', trim((string) $url));

        return (string) preg_replace('#^www\.#i', '', $url);
    }

    /**
     * TTS-400: the folder a player saves its MP3 files in, or '' for a player
     * that makes none. Players 4-7 use Pro's folders, read through defined() so
     * this is safe while Pro is inactive.
     *
     * @param int    $player_id
     * @param string $base 'path' or 'url'.
     * @return string With a trailing slash, or ''.
     */
    public static function atlasvoice_player_audio_dir($player_id, $base = 'path')
    {
        $url = 'url' === $base;

        if (3 === (int) $player_id) {
            return $url ? TTA_AtlasVoice_Service::audio_dir_url() : TTA_AtlasVoice_Service::audio_dir();
        }

        $constants = array(
            4 => 'TTA_PRO_AUDIO_DIR',
            5 => 'TTA_PRO_CHAT_GPT_TTS_DIR',
            6 => 'TTA_PRO_ELEVENLABS_TTS_DIR',
            7 => 'TTA_PRO_ATLASVOICE_DIR',
        );
        if (!isset($constants[(int) $player_id])) {
            return '';
        }

        $name = $constants[(int) $player_id] . ($url ? '_URL' : '');

        return defined($name) ? trailingslashit((string) constant($name)) : '';
    }

    /**
     * TTS-400: the MP3 the active player makes for this post in a language and
     * voice, built the way every generate route builds it (player folder, post
     * date, file name). Used to find a file the post no longer lists, which the
     * generate routes would otherwise keep returning as "already made".
     *
     * @param \WP_Post $post
     * @param string   $language
     * @param string   $voice
     * @return array{path:string,url:string}|null
     */
    public static function atlasvoice_expected_audio_file($post, $language, $voice = '')
    {
        $player_id = (int) get_player_id();
        $dir       = self::atlasvoice_player_audio_dir($player_id);
        $dir_url   = self::atlasvoice_player_audio_dir($player_id, 'url');
        if (!$post || '' === $dir || '' === $dir_url || '' === (string) $language) {
            return null;
        }

        $title = self::sazitize_content($post->post_title, true, 'title');
        // safe_name() and safe_date_path() are what the generate routes apply to
        // the title and folder the page sends, so the result names the same file.
        $name = TTA_Audio_Storage::safe_name(self::tts_file_name($title, $language, $voice, $post->ID, $post));
        $date = TTA_Audio_Storage::safe_date_path(self::get_post_date($post));
        if ('' === $name || '' === $date) {
            return null;
        }

        return array(
            'path' => $dir . $date . '/' . $name . '.mp3',
            'url'  => $dir_url . $date . '/' . $name . '.mp3',
        );
    }

    /**
     * Duration in seconds, cached against the file's own mtime and size.
     *
     * getID3 has to read the file to answer this, and the edit screen would
     * otherwise pay that cost for every file on every load. The cache key changes
     * whenever the file does, so a replaced MP3 is re-measured automatically.
     *
     * @param string $path
     * @return int Seconds, or 0 when the duration could not be read.
     */
    private static function atlasvoice_duration($path)
    {
        $key   = 'atlasvoice_dur_' . md5($path . '|' . filemtime($path) . '|' . filesize($path));
        $known = get_transient($key);

        if (false !== $known) {
            return (int) $known;
        }

        if (!function_exists('wp_read_audio_metadata')) {
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }

        $seconds = 0;
        if (function_exists('wp_read_audio_metadata')) {
            $meta = wp_read_audio_metadata($path);
            if (is_array($meta) && !empty($meta['length'])) {
                $seconds = (int) round($meta['length']);
            }
        }

        set_transient($key, $seconds, WEEK_IN_SECONDS);

        return $seconds;
    }

    /**
     * Voice ids are engine-shaped ("en_US-amy-medium", "af_heart", "voice_id::Bianca",
     * "en-US-Chirp3-HD-Achernar-FEMALE"). Pull out the part a human recognises.
     *
     * @param string $voice
     * @return string
     */
    private static function atlasvoice_voice_label($voice)
    {
        if (false !== strpos($voice, '::')) {
            $parts = explode('::', $voice);
            $voice = end($parts);
        }

        // Piper: "en_US-amy-medium" -> "Amy".
        if (preg_match('/^[a-z]{2}_[A-Z]{2}-([a-z0-9]+)-/', $voice, $m)) {
            return ucfirst($m[1]);
        }

        // Kokoro: "af_heart" -> "Heart".
        if (preg_match('/^[a-z]{2}_([a-z]+)$/', $voice, $m)) {
            return ucfirst($m[1]);
        }

        // Google: "en-US-Chirp3-HD-Achernar-FEMALE" -> "Achernar", but
        // "es-ES-Neural2-F-MALE" -> "Neural2 F": a one-letter name needs its family.
        if (preg_match('/^[a-z]{2,3}-[A-Z]{2}-(.+?)(?:-(?:FEMALE|MALE|NEUTRAL))?$/', $voice, $m)) {
            $parts = explode('-', $m[1]);
            $last  = end($parts);

            return strlen($last) > 1 ? $last : implode(' ', $parts);
        }

        return ucfirst(str_replace(array('_', '-'), ' ', $voice));
    }

    /**
     * Save the default settings when they have not been saved yet.
     *
     * @return void
     */
    public static function set_default_settings()
    {
        $settings = (array)get_option('tta_settings_data');
        if (!isset($settings['tta__settings_enable_button_add'])) {
            TTA_Activator::activate(true);
        }
    }

    /**
     * Check whether an MP3 file is missing, so it must be made again.
     *
     * @param string $url       File URL.
     * @param string $date      Post date folder (Y/m/d).
     * @param string $file_name Expected file name.
     * @return bool True when the file is missing or does not match.
     */
    public static function is_file_url_not_exists_and_is_file_empty($url, $date, $file_name)
    {

        // If file backup is not enabled then check if file exists and file has content.
        $backup_status = (int) get_option('tts_is_backup_mp3_file', false);

        /**
         * TTS-184
         */
        if (!$backup_status) {
            $full_path = self::get_path_from_url($url);
            if (file_exists($full_path) || (file_exists($full_path) && filesize($full_path) > 0)) {
                // Check if the file is exist in proper folder also check if the file name is same?
                if ($date && $file_name) {
                    $url_file_name = explode($date, $url);
                    $url_file_name = isset($url_file_name[1]) ? trim($url_file_name[1], "/\\") : false;

                    if (!$url_file_name) {
                        return true;
                    }

                    // TODO: create documentation for this filter.
                    if (apply_filters('tts_should_match_filename_with_post_title', false,  $file_name, $date, $url)) {
                        $url_file_basename = explode('__lang__', $url_file_name);
                        $url_file_basename = isset($url_file_basename[0]) ? trim($url_file_basename[0]) : false;
                        $current_post_basename = explode('__lang__', $file_name);
                        $current_post_basename = isset($current_post_basename[0]) ? trim($current_post_basename[0]) : false;
                        if (!is_string($url_file_basename) || !is_string($current_post_basename) || $url_file_basename != $current_post_basename) {
                            return true;
                        }
                    }
                }

                return false;
            }
        }

        // TTS-314: a file in this site's uploads is answered by the disk, not by an
        // HTTP request to ourselves (loopback requests fail on many hosts). Mapped
        // from the uploads root, so files in another player's folder count too.
        $uploads  = wp_get_upload_dir();
        $plain    = set_url_scheme(strtok((string) $url, '?'));
        $base_url = untrailingslashit(set_url_scheme($uploads['baseurl']));
        if (0 === strpos($plain, $base_url . '/')) {
            $local = $uploads['basedir'] . rawurldecode(substr($plain, strlen($base_url)));

            return !(file_exists($local) && filesize($local) > 0);
        }

        // TTS-247: prefer wp_remote_head() over raw get_headers/curl (Plugin
        // Check guideline -- core HTTP API handles timeouts, SSL, redirects).
        $response = wp_remote_head( $url, array( 'timeout' => 5, 'redirection' => 3 ) );
        if ( is_wp_error( $response ) ) {
            // TTS-314: a Cloud Storage copy that did not answer (timeout, network) is
            // not gone: dropping its link made the next visitor pay to generate it
            // again. Only a "not found" removes it. Other hosts keep the old rule, so
            // a site moved to a new domain still replaces links to the old one.
            return !self::is_cloud_storage_url($url);
        }
        $code = (int) wp_remote_retrieve_response_code( $response );
        return ( 404 === $code || 410 === $code || ( $code === 0 && !self::is_cloud_storage_url($url) ) );
    }

    /**
     * Is this a Google Cloud Storage URL (Pro's MP3 backup)?
     *
     * @param string $url
     * @return bool
     */
    private static function is_cloud_storage_url($url)
    {
        $host = (string) wp_parse_url((string) $url, PHP_URL_HOST);

        return 'storage.googleapis.com' === $host || '.storage.googleapis.com' === substr($host, -23);
    }

    /**
     * Function to check if a signed URL has expired.
     */
    public static function is_signed_url_expired($signedUrl)
    {
        // Parse the URL to get the query string
        $urlComponents = wp_parse_url($signedUrl);
        if(!isset($urlComponents['query'])) {
            return false;
        }
        parse_str($urlComponents['query'], $queryParameters);

        if(!isset($queryParameters['X-Goog-Date']) || !isset($queryParameters['X-Goog-Expires'])) {
            return false;
        }

        // Convert the expiration time to a Unix timestamp
        $expirationTimestamp = strtotime($queryParameters['X-Goog-Date']) + $queryParameters['X-Goog-Expires'];


        // Get the current Unix timestamp
        $currentTimestamp = time();

        // Compare the expiration time with the current time
        return $expirationTimestamp < $currentTimestamp;
    }


    /**
     * Get all categories in a specific format.
     *
     * @return array An associative array with category slugs as keys and category names as values.
     */
    public static function get_all_categories()
    {

        $cache_key = TTA_Cache::get_key('get_all_categories');
        $cache_value = TTA_Cache::get($cache_key);
        if ($cache_value) {
            return $cache_value;
        }

        if (!function_exists('get_categories')) {
            require_once ABSPATH . 'wp-includes/category.php';
        }

        // Fetch all categories.
        $categories = get_categories();
        // Initialize an empty array to hold the formatted categories.
        $formatted_categories = array();

        // Loop through each category and format the output.
        foreach ($categories as $category) {
            $formatted_categories[$category->slug] = $category->name;
        }
        /**
         * TTS-174
         */
        $formatted_categories += self::tts_get_all_wc_categories($formatted_categories);

        $formatted_categories = apply_filters('tts_get_all_categories', $formatted_categories);

        TTA_Cache::set($cache_key, $formatted_categories);


        return $formatted_categories;
    }

    /**
     * Get all tags in a specific format.
     *
     * @return array An associative array with tag slugs as keys and tag names as values.
     */
    public static function get_all_tags()
    {

        $cache_key = TTA_Cache::get_key('get_all_tags');
        $cache_value = TTA_Cache::get($cache_key);
        if ($cache_value) {
            return $cache_value;
        }

        if (!function_exists('get_tags')) {
            require_once ABSPATH . 'wp-includes/category.php';
        }
        // Fetch all tags.
        $tags = get_tags(array(
            'hide_empty' => false
        ));

        // Initialize an empty array to hold the formatted tags.
        $formatted_tags = array();

        // Loop through each tag and format the output.
        foreach ($tags as $tag) {
            $formatted_tags[$tag->slug] = $tag->name;
        }

        /**
         * TTS-174
         */
        $formatted_tags += self::tts_get_all_wc_tags($formatted_tags);

        $formatted_tags = apply_filters('tts_get_all_tags', $formatted_tags);

        TTA_Cache::set($cache_key, $formatted_tags);

        return $formatted_tags;

    }

    private static function tts_get_all_wc_categories($formatted_categories) {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return $formatted_categories;
        }
        $terms = get_terms([
            'taxonomy' => 'product_cat',
            'hide_empty' => false,
        ]);


        $categories = [];
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                $categories[$term->slug] = $term->name;
            }
        }

        return $formatted_categories + $categories;
    }

    private static function tts_get_all_wc_tags($formatted_tags) {
        if ( ! class_exists( 'WooCommerce' ) ) {
            return $formatted_tags;
        }
        $terms = get_terms([
            'taxonomy' => 'product_tag',
            'hide_empty' => false,
        ]);

        $tags = [];
        if (!is_wp_error($terms)) {
            foreach ($terms as $term) {
                $tags[$term->slug] = $term->name;
            }
        }

        return $formatted_tags + $tags;
    }

    /**
     * Cleans up the input string by removing double delimiters,
     * extra spaces, and extra newlines.
     *
     * @param string $inputString The input string to process.
     * @param string $delimiter The delimiter to check for doubles.
     *
     * @return string The cleaned-up string.
     */
    /**
     * TTS-235: Strip HTML elements matching the exclude CSS selectors setting.
     * Supports .class, #id, and tag.class selectors.
     * Uses balanced tag matching to correctly handle nested elements of the same tag type.
     * Works in the PHP path (DOM reading off) to match JS behavior (DOM reading on).
     *
     * @param string $html The HTML content to process.
     * @return string The HTML with matching elements removed.
     */
    public static function strip_elements_by_css_selectors($html)
    {
        $settings = self::tts_get_settings('settings');
        $selectors_raw = isset($settings['tta__settings_exclude_content_by_css_selectors'])
            ? $settings['tta__settings_exclude_content_by_css_selectors']
            : '';

        if (empty($selectors_raw)) {
            return $html;
        }

        // Split by newline — selectors are newline-separated in the setting.
        $selectors = preg_split('/[\r\n]+/', $selectors_raw);

        foreach ($selectors as $selector) {
            $selector = trim($selector);
            if (empty($selector)) {
                continue;
            }

            $attr_pattern = '';

            if (strpos($selector, '#') === 0) {
                // ID selector: #some-id
                $id = preg_quote(substr($selector, 1), '/');
                $attr_pattern = 'id=["\'][^"\']*' . $id . '[^"\']*["\']';
            } elseif (strpos($selector, '.') !== false) {
                // Class selector: .some-class or tag.some-class
                $parts = explode('.', $selector, 2);
                $class = preg_quote($parts[1], '/');
                $attr_pattern = 'class=["\'][^"\']*' . $class . '[^"\']*["\']';
            }

            if ($attr_pattern) {
                $html = self::remove_elements_by_attribute($html, $attr_pattern);
            }
        }

        return $html;
    }

    /**
     * TTS-235: Remove all HTML elements whose opening tag matches the given attribute pattern.
     * Handles nested tags by counting open/close pairs to find the correct closing tag.
     *
     * @param string $html            The HTML string.
     * @param string $attr_pattern    Regex pattern to match the attribute (e.g., class="...").
     * @return string The HTML with matched elements removed.
     */
    private static function remove_elements_by_attribute($html, $attr_pattern)
    {
        // Find all opening tags that match the attribute pattern.
        // We process from last to first so that removing content doesn't shift positions
        // of earlier matches.
        $open_pattern = '/<([a-z][a-z0-9]*)\b[^>]*' . $attr_pattern . '[^>]*>/is';
        $matches = [];
        preg_match_all($open_pattern, $html, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        // Process in reverse order to maintain correct offsets.
        $matches = array_reverse($matches);

        foreach ($matches as $match) {
            $tag_name  = strtolower($match[1][0]); // The tag name (e.g., "div")
            $start_pos = $match[0][1];              // Position of the opening tag
            $open_tag  = $match[0][0];              // Full opening tag string

            // Self-closing tags — just remove the tag itself.
            if (preg_match('/\/\s*>$/', $open_tag)) {
                $html = substr_replace($html, '', $start_pos, strlen($open_tag));
                continue;
            }

            // Walk forward from after the opening tag, counting nested open/close of same tag.
            $search_start = $start_pos + strlen($open_tag);
            $depth = 1;
            $pos = $search_start;

            while ($depth > 0 && $pos < strlen($html)) {
                // Find next opening or closing tag of the same name.
                $next_open  = stripos($html, '<' . $tag_name, $pos);
                $next_close = stripos($html, '</' . $tag_name, $pos);

                if ($next_close === false) {
                    // No closing tag found — malformed HTML, stop.
                    break;
                }

                if ($next_open !== false && $next_open < $next_close) {
                    // Check it's actually an opening tag (not a different tag starting with same letters)
                    $char_after = isset($html[$next_open + strlen($tag_name) + 1]) ? $html[$next_open + strlen($tag_name) + 1] : '';
                    if ($char_after === ' ' || $char_after === '>' || $char_after === '/' || $char_after === "\n" || $char_after === "\r" || $char_after === "\t") {
                        $depth++;
                    }
                    $pos = $next_open + 1;
                } else {
                    $depth--;
                    if ($depth === 0) {
                        // Found the matching closing tag. Find its end (after ">").
                        $close_end = strpos($html, '>', $next_close);
                        if ($close_end !== false) {
                            $close_end++; // Include the ">"
                            $html = substr_replace($html, '', $start_pos, $close_end - $start_pos);
                        }
                        break;
                    }
                    $pos = $next_close + 1;
                }
            }
        }

        return $html;
    }

    /**
     * Clean text before it is read aloud.
     *
     * Removes symbols that cannot be spoken, repeated punctuation, spacer dots and
     * extra white space.
     *
     * @param string $inputString Text to clean.
     * @return string Cleaned text.
     */
    public static function clean_string($inputString)
    {
        $delimiter = \apply_filters('tts_sentence_delimiter', '.');

        // TTS-235: Ensure valid UTF-8 before applying Unicode-aware regex.
        // Invalid byte sequences cause preg_replace with /u flag to return null.
        if (!$inputString) {
            return '';
        }
        $cleanedString = mb_convert_encoding($inputString, 'UTF-8', 'UTF-8');

        // TTS-235: Remove non-speech special characters that TTS engines cannot pronounce.
        // These are visual formatting symbols (e.g., "§ Footnotes §") that produce
        // gibberish or errors in audio output. The /u flag ensures multibyte chars
        // (Hebrew, Arabic, etc.) are treated as whole characters, not individual bytes.
        $cleanedString = preg_replace('/[§†‡※♦♣♠♥◆●■▲►☆★]+/u', '', $cleanedString);

        // TTS-235: Remove multiple consecutive delimiters with optional spaces between them.
        // Handles patterns like "..", ".?" etc. Uses /u flag for multibyte delimiter chars.
        $delimiterChars = preg_quote('.', '/') . preg_quote(',', '/') . preg_quote('?', '/') . '!'
            . preg_quote('|', '/') . ';:' . preg_quote('¿', '/') . preg_quote('¡', '/')
            . preg_quote('،', '/') . preg_quote('؟', '/');
        $cleanedString = preg_replace(
            '/([' . $delimiterChars . '])\s*[' . $delimiterChars . ']+\s*/u',
            '$1 ',
            $cleanedString
        );

        // TTS-235: Remove visual spacer dots — standalone dots separated by spaces that
        // authors use as section dividers (e.g., '. . . Matthew 8:17. . .').
        // These cause TTS to say "dot dot" or produce awkward pauses.
        // Process from longest pattern to shortest to avoid partial matches.
        $cleanedString = preg_replace('/\s+\.\s+\.\s+\.\s+/', ' ', $cleanedString);  // ". . . "
        $cleanedString = preg_replace('/\s+\.\s+\.\s+/', ' ', $cleanedString);        // ". . "
        $cleanedString = preg_replace('/\s+\.\s+(?=[A-Z])/', ' ', $cleanedString);    // ". " before capital

        // TTS-235: Remove dot after closing quote+dot: ."." or ." . → ."
        $cleanedString = preg_replace('/([.!?])(["\'""])\s*\.\s*/', '$1$2 ', $cleanedString);

        // TTS-235: Remove standalone dot before a letter (visual separator, not sentence ender):
        // " .American" → " American"
        $cleanedString = preg_replace('/\s+\.(?=[A-Za-z])/', ' ', $cleanedString);

        // TTS-235: Remove space before punctuation caused by tag stripping.
        // "diseases ." → "diseases.", "suffering ," → "suffering,"
        $cleanedString = preg_replace('/\s+([.,!?;:])/', '$1', $cleanedString);

        // Remove extra spaces (more than one space)
        $cleanedString = preg_replace('/\s{2,}/', ' ', $cleanedString);

        // Remove extra newlines (more than one newline)
        $cleanedString = preg_replace('/\n{2,}/', "\n", $cleanedString);

        // Trim leading and trailing whitespace
        $cleanedString = trim($cleanedString);

        return $cleanedString;
    }


    /**
     * Get the language and voice the player uses for a post.
     *
     * @param string  $language            Language from the settings.
     * @param string  $voice               Voice from the settings.
     * @param array   $plugin_all_settings All plugin settings.
     * @param WP_Post $post                Current post.
     * @return array { language: string, voice: string }, filtered by `tts_player_language_and_player_voice`.
     */
    public static function get_player_language_and_player_voice($language, $voice, $plugin_all_settings, $post)
    {
        $language_and_voice = apply_filters('tts_player_language_and_player_voice', [
            'language' => $language,
            'voice' => $voice
        ], $plugin_all_settings, $post);

        // Normalize deprecated codes (iw->he, etc.) on the resolved language so
        // file_url_key, MP3 generation and the front-end all use the modern code.
        if (isset($language_and_voice['language'])) {
            $language_and_voice['language'] = self::tts_normalize_language_code($language_and_voice['language']);
        }

        return $language_and_voice;
    }

    /**
     * Check whether the current admin screen is the post editor.
     *
     * @return bool True on post.php or post-new.php.
     */
    public static function is_edit_page()
    {
        global $pagenow;

        // Check if we are in the admin area and on the edit post/page screen
        if (is_admin()) {
            if ($pagenow === 'post.php' || $pagenow === 'post-new.php') {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether the current admin screen is the AtlasVoice dashboard.
     *
     * @return bool|null True on the dashboard, false on other admin screens, null outside the admin.
     */
    public static function is_text_to_audio_page()
    {
        // Ensure we are in the admin area
        if (is_admin()) {
            // Get the current screen object
            $screen = get_current_screen();
            // Check if we are on the "text-to-audio" page
            if ($screen && $screen->id === 'toplevel_page_text-to-audio') {
                return true;
            }

            return false;
        }
    }

    /**
     * Get the text value based on the given attributes and saved texts.
     *
     * TTS-247: dropped the `$text_domain` parameter and the internal `__($default,
     * $text_domain)` call. The WP.org review (HelpScout #293) flagged that call
     * because both arguments were variables, which prevents gettext-extraction
     * tools (makepot, wp-cli) from discovering the translatable strings. Callers
     * now pass an already-translated literal default (e.g. `__('Listen',
     * 'text-to-audio')`) so the extractor sees the string and domain literally
     * at the call site. This helper just decides which of (attr override / saved
     * setting / default) to return — no translation here.
     *
     * @param array  $atts        The attributes array.
     * @param array  $saved_texts The saved texts array.
     * @param string $key         The key to look for in both arrays.
     * @param string $default     The default (already-translated) text if neither
     *                            $atts nor $saved_texts has the value.
     *
     * @return string The final text value.
     */
    public static function get_text_value($atts, $saved_texts, $key, $default)
    {
        if (isset($atts[$key]) && strlen($atts[$key])) {
            return esc_html(sanitize_text_field($atts[$key]));
        } elseif (isset($saved_texts[$key])) {
            return esc_html(sanitize_text_field($saved_texts[$key]));
        }
        return $default;
    }

    /**
     * Get all ACF fields including subfields.
     *
     * @return array An associative array of all ACF fields with field names as keys and "name::label" as values.
     */
    public static function get_all_acf_fields()
    {
        // Ensure the ACF API is loaded
        if (!function_exists('acf_get_field_groups') || !function_exists('acf_get_fields')) {
            return [];
        }

        // Get all field groups
        $field_groups = acf_get_field_groups();
        $all_acf_fields = [];

        if ($field_groups) {
            foreach ($field_groups as $field_group) {
                // Attempt to get fields for the current field group
                $fields = acf_get_fields($field_group);
                foreach ($fields as $field) {
                    // Skip fields with empty name
                    if ( empty( $field['name'] ) ) {
                        continue;
                    }
                    // Add the field to the result array
                    $all_acf_fields[$field['name']] = $field['name'] . '::' . $field['label'];
                }
            }
        }

        return $all_acf_fields;
    }

    /**
     * Recursive helper function to process ACF fields and subfields.
     *
     * @param array $fields List of fields to process.
     * @param array &$all_acf_fields Reference to the result array.
     */
    public static function process_acf_fields($fields, &$all_acf_fields)
    {
        foreach ($fields as $field) {
            // Add the field to the result array
            $all_acf_fields[$field['name']] = $field['name'] . '::' . $field['label'];

            // Check if the field has subfields and process them recursively
            if (isset($field['sub_fields']) && is_array($field['sub_fields'])) {
                self::process_acf_fields($field['sub_fields'], $all_acf_fields);
            }
        }
    }

    /**
     * Check whether Advanced Custom Fields (free or Pro) is active.
     *
     * @return bool True when ACF is active.
     */
    public static function is_acf_active()
    {

        $pro_plugins = [
            'advanced-custom-fields/acf.php',
            'advanced-custom-fields-pro/acf.php',
            'advanced-custom-fields-pro/acf-pro.php'
        ];

        $status = false;

        foreach ($pro_plugins as $plugin) {
            if (is_plugin_active($plugin)) {
                $status = true;
                break; // Exit loop as soon as one active plugin is found
            }
        }


        return $status;
    }

    /**
     * Get the post statuses shown in the admin, cached.
     *
     * @return array Status labels keyed by status name.
     */
    public static function all_post_status()
    {

        $cache_key = TTA_Cache::get_key('all_post_status');
        $cache_value = TTA_Cache::get($cache_key);
        if ($cache_value) {
            return $cache_value;
        }

        $post_statuses = get_post_stati(['show_in_admin_status_list' => true], 'objects');
        $status_array = [];

        foreach ($post_statuses as $status) {
            $status_array[$status->name] = $status->label;
        }

        TTA_Cache::set($cache_key, $status_array);

        return $status_array;
    }

    /**
     * Retrieves and displays player settings based on user roles and customization options.
     *
     * This function checks if the current user has permission to view the player button
     * based on the settings retrieved from the customization menu. It first loads the
     * settings for the player button, and then verifies whether the user belongs to
     * one of the allowed roles. If no roles are specified, it defaults to displaying
     * the player button to all users.
     *
     * @return bool True if the player button should be displayed, false otherwise.
     */
    public static function display_player_based_on_user_role()
    {
        // Retrieve customization settings for the player
        $customize = (array)self::tts_get_settings('customize');
        $display_player_to = false;

        // Check if button settings exist
        if (isset($customize['buttonSettings'])) {
            // Get current user and their roles
            $user = wp_get_current_user();
            $user_role = !empty($user->roles) ? $user->roles : [];

            // Safely retrieve button settings, avoid key error
            $button_settings = (array)$customize['buttonSettings'];
            $display_player_to_roles = isset($button_settings['display_player_to'])
                ? (array)$button_settings['display_player_to']
                : [];

            // If user roles are restricted and the 'all' role is not allowed
            if (!empty($user_role) && !in_array('all', $display_player_to_roles)) {
                $has_any_role = false;
                // Check if the user has any of the allowed roles
                foreach ($display_player_to_roles as $role) {
                    if (in_array($role, $user_role)) {
                        $has_any_role = true;
                        break; // Stop checking once a matching role is found
                    }
                }

                // If no matching role is found, prevent player display
                if (!$has_any_role) {
                    $display_player_to = true;
                }
            } else {
                $display_player_to = true;
            }

            // If 'all' is included in the allowed roles display player.
            // or this "who_can_download_mp3_file" not exists to support already installed plugins.
            if (in_array('all', $display_player_to_roles)
                || !isset($button_settings['display_player_to'])
                || empty($button_settings['display_player_to'])
            ) {
                $display_player_to = false;
            }
        }

        return $display_player_to;
    }

    /**
     * Get the public post types, cached.
     *
     * @return array Post type labels keyed by name, filtered by `tts_get_post_types`.
     */
    public static function get_post_types()
    {
        $cache_key = TTA_Cache::get_key('get_post_types');
        $cache_value = TTA_Cache::get($cache_key);
        if ($cache_value) {
            return apply_filters('tts_get_post_types', $cache_value);
        }
        $post_types = get_post_types(array(
            'public' => 1, // Only get public post types
        ), 'array');

        $post_types_arr = [];

        foreach ($post_types as $post_type) {
            $post_types_arr[$post_type->name] = $post_type->label;
        }

        TTA_Cache::set($cache_key, $post_types_arr);

        return apply_filters('tts_get_post_types', $post_types_arr);
    }


    /**
     * Retrieves and applies custom CSS styles for a block.
     *
     * This function takes in attributes and existing customization settings,
     * then determines the final values for background color, text color, and width.
     * If attributes are provided, they override existing customization settings;
     * otherwise, defaults are applied.
     *
     * @param array $atts Attributes passed to the block (e.g., background color, text color, width).
     * @param array $customize Existing customization settings.
     *
     * @return array Filtered array of CSS styles for the block.
     */
    public static function get_block_css($atts, $customize)
    {
        if (isset($atts['backgroundColor'])) {
            $customize['backgroundColor'] = $atts['backgroundColor'];
        } elseif (isset($customize['backgroundColor'])) {
            $customize['backgroundColor'] = $customize['backgroundColor'];
        } else {
            $customize['backgroundColor'] = '#184c53';
        }

        if (isset($atts['color'])) {
            $customize['color'] = $atts['color'];
        } elseif (isset($customize['color'])) {
            $customize['color'] = $customize['color'];
        } else {
            $customize['color'] = '#ffffff';
        }

        if (isset($atts['width'])) {
            $customize['width'] = $atts['width'];
        } elseif (isset($customize['width'])) {
            $customize['width'] = $customize['width'];
        } else {
            $customize['width'] = '100';
        }

        return apply_filters('get_block_css', $customize);
    }


    /**
     * Determines whether the player should generate an MP3 file based on a date range.
     *
     * This function retrieves the customization settings, checks if the button settings contain
     * the `generate_mp3_date_from` and `generate_mp3_date_to` values, and determines whether
     * the current date falls within the specified date range.
     *
     * @param object $post post object.
     *
     * @return bool True if the MP3 should be generated based on the date range, false otherwise.
     */
    public static function display_player_based_on_date_range($post)
    {
        // Retrieve customization settings for the player
        $customize = (array)self::tts_get_settings('customize');

        // TTS-287: default TRUE. "No date range configured" must mean ALLOW, not
        // block -- this gate exists to NARROW playback to a date window, so its
        // absence cannot be a reason to hide the player.
        //
        // It was initialised false with every assignment living inside the
        // isset($customize['buttonSettings']) branch below, so an install with no
        // tta_customize_settings row returned false and should_load_button() hit
        // `|| !$display_player_based_on_date_range`. That is any subsite created
        // after network activation: TTA_Activator::activate() runs only for the
        // site that activates, so a later subsite never gets the option and
        // NOTHING rendered there -- not auto-insert, not the shortcode, in either
        // mode, for admins or visitors.
        //
        // Renamed from $should_generate_mp3: this decides whether the PLAYER
        // renders, and Free generates no MP3 at all. The option keys keep their
        // original generate_mp3_* names -- those are stored data.
        $is_within_date_range = true;

        if (!isset($customize['buttonSettings']) || !isset($post->post_date)) {
            return $is_within_date_range;
        }

        $button_settings = (array)$customize['buttonSettings'];

        $generate_mp3_date_from = isset($button_settings['generate_mp3_date_from'])
            ? (string)$button_settings['generate_mp3_date_from']
            : '';

        $generate_mp3_date_to = isset($button_settings['generate_mp3_date_to'])
            ? (string)$button_settings['generate_mp3_date_to']
            : '';

        $has_from = self::validate_date($generate_mp3_date_from);
        $has_to   = self::validate_date($generate_mp3_date_to);

        // Only a CONFIGURED bound can narrow anything. Neither set -> stay true.
        if (!$has_from && !$has_to) {
            return $is_within_date_range;
        }

        // Get the post date in YYYY-MM-DD format
        $post_date = explode(' ', $post->post_date);
        $post_date = isset($post_date[0]) ? $post_date[0] : '';

        if ($has_from && $has_to) {
            $is_within_date_range = ($post_date >= $generate_mp3_date_from && $post_date <= $generate_mp3_date_to);
        } elseif ($has_from) {
            $is_within_date_range = ($post_date >= $generate_mp3_date_from);
        } else {
            $is_within_date_range = ($post_date <= $generate_mp3_date_to);
        }

        return $is_within_date_range;
    }

    /**
     * Validates a date string to ensure it follows the YYYY-MM-DD format.
     *
     * @param string $date The date string to validate.
     *
     * @return bool True if valid, false otherwise.
     */
    private static function validate_date($date)
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
    }


    /**
     * Get a post's date as the Y/m/d folder used for its MP3 files.
     *
     * @param WP_Post $post Post object.
     * @return string Date in Y/m/d format.
     */
    public static function get_post_date($post)
    {
        $post_date = get_post_field('post_date', $post->ID);
        $date = gmdate('Y/m/d', strtotime($post_date));

        return $date;
    }

    /**
     * Check whether the listening language or voice differs from the saved settings.
     *
     * @param array|object $current_data Listening settings about to be saved.
     * @return bool True when a value changed or is missing.
     */
    public static function is_listening_lang_or_voice_changed($current_data)
    {
        $previous_data = get_option('tta_listening_settings');


        if ( !is_object($previous_data) ) {
            $previous_data = (object) $previous_data;
        }

        if ( !is_object($current_data) ) {
            $current_data = (object) $current_data;
        }

        $keys_to_check = [
            'tta__listening_lang',
            'tta__listening_voice',
            'tta__available_currentPlayerVoices',
            'tta__currentPlayerLanguages',
        ];

        foreach ($keys_to_check as $key) {
            if (!property_exists($previous_data, $key) || !property_exists($current_data, $key)) {
                return true; // key missing in one of the datasets
            }

            $prev_value = $previous_data->$key;
            $curr_value = $current_data->$key;

            // Use json_encode for deep comparison of arrays/objects
            if (json_encode($prev_value) !== json_encode($curr_value)) {
                return true; // Value changed
            }
        }

        return false; // No changes detected
    }

    /**
     * Check whether the chosen player differs from the saved one.
     *
     * @param array|object $current_data Customize settings about to be saved.
     * @return bool True when the player changed.
     */
    public static function is_player_number_changed($current_data)
    {
        $current_data = (array)$current_data;
        $previous_data = (array)TTA_Helper::tts_get_settings('customize');

        // TTS-247: guard missing keys — after a data reset the customize option
        // is gone, so buttonSettings may be unset (caused an "undefined array key" warning).
        $previous_data['buttonSettings'] = isset( $previous_data['buttonSettings'] ) ? (array) $previous_data['buttonSettings'] : array();
        $current_data['buttonSettings']  = isset( $current_data['buttonSettings'] ) ? (array) $current_data['buttonSettings'] : array();

        $previous_player_id = isset($previous_data['buttonSettings']['id']) ? $previous_data['buttonSettings']['id'] : 1;
        $current_player_id = isset($current_data['buttonSettings']['id']) ? $current_data['buttonSettings']['id'] : 1;

        return  $previous_player_id == $current_player_id ? false : true;
    }

    /**
     * Delete a meta key from every post.
     *
     * @param string $meta_key Meta key to delete.
     * @return int|bool Number of rows deleted, or false on error.
     */
    public static function delete_post_meta($meta_key = 'tts_is_mp3_file_url_exists')
    {
        global $wpdb;

        $table = $wpdb->postmeta;

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $deleted = $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM $table WHERE meta_key = %s",
                $meta_key
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching


        return $deleted;
    }

    /**
     * Strip HTML, scripts and styles from content and clean it for reading aloud.
     *
     * @param string $content Raw content.
     * @return string Plain text.
     */
    public static function clean_content($content) {

        $content = wp_strip_all_tags($content, true);

        $content = preg_replace('/\\\\{2,}"/', '\"', $content);

        $content = preg_replace("/\\\\{2,}'/", "\'", $content);

        $content = self::clean_string($content);

        $content = self::remove_js_and_css_from_content($content);

        return $content;
    }

    /**
     * Remove a post from the duplicate-post list and clear its saved MP3 URLs.
     *
     * @param int $post_id Post ID.
     * @return void
     */
    public static function  delete_duplicate_post_ids_if_have( $post_id ){
        $duplicate_post_ids = get_option('tts_duplicate_post_ids', array());
        if(in_array($post_id, $duplicate_post_ids)) {
            // Search for the index
            $key = array_search($post_id, $duplicate_post_ids);

            if(is_numeric($key)) {
                unset($duplicate_post_ids[$key]);

                update_option('tts_duplicate_post_ids', $duplicate_post_ids, false);

                update_post_meta( $post_id, 'tts_mp3_file_urls', [] );
            };
        }
    }

    /**
     * Remove script, style and stylesheet tags from content.
     *
     * @param string $content HTML content.
     * @return string Content without scripts and styles.
     */
    public static function remove_js_and_css_from_content($content) {
        // Remove <script>...</script>
        $content = preg_replace('#<script\b[^>]*>(.*?)</script>#is', '', $content);
    
        // Remove <style>...</style>
        $content = preg_replace('#<style\b[^>]*>(.*?)</style>#is', '', $content);
    
        // Remove external CSS <link rel="stylesheet">
        $content = preg_replace('#<link\b[^>]*rel=["\']stylesheet["\'][^>]*>#i', '', $content);
    
        // Remove external JS <script src="..."></script>
        $content = preg_replace('#<script\b[^>]*src=["\'].*?["\'][^>]*></script>#i', '', $content);
    
        return $content;
    }
    
    /**
     * Check whether a post's content contains an AtlasVoice shortcode.
     *
     * @param WP_Post|object $post Post object.
     * @return bool True when [tta_listen_btn] or [atlasvoice] is used.
     */
    public static function tts_has_shortcode($post) {
        // TTS-261: has_shortcode() runs str_contains() on the content — a non-string
        // post_content (Formidable style/action objects hold an array) fatals on PHP 8.
        return isset($post->post_content) && is_string($post->post_content)
            && (has_shortcode($post->post_content, 'tta_listen_btn') || has_shortcode($post->post_content, 'atlasvoice'));
    }

    /**
     * Detect the visitor's browser from the user agent.
     *
     * @return string firefox, chrome, safari, edge, opera or unknown.
     */
    public  static  function detect_browser() {
        $user_agent = isset( $_SERVER['HTTP_USER_AGENT'] )
            ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) )
            : '';

        $browser = 'unknown';
        if (strpos($user_agent, 'firefox') !== false) {
            $browser = 'firefox';
        } elseif (strpos($user_agent, 'chrome') !== false) {
            $browser = 'chrome';
        } elseif (strpos($user_agent, 'safari') !== false) {
            $browser = 'safari';
        } elseif (strpos($user_agent, 'edge') !== false) {
            $browser = 'edge';
        } elseif (strpos($user_agent, 'opr') !== false || strpos($user_agent, 'opera') !== false) {
            $browser = 'opera';
        }

        return $browser;
    }

    /**
     * Get the visitor's IP address, checking proxy and Cloudflare headers first.
     *
     * @return string IP address, or UNKNOWN.
     */
    public static  function get_user_ip_address() {
        $ip_keys = [
            'HTTP_CF_CONNECTING_IP', // Cloudflare
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'HTTP_CLIENT_IP',
            'REMOTE_ADDR'
        ];

        foreach ( $ip_keys as $key ) {
            if ( ! empty( $_SERVER[ $key ] ) ) {
                $ip = sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) );

                // Handle multiple IPs (e.g. "116.206.88.143, 10.0.0.1")
                if ( strpos( $ip, ',' ) !== false ) {
                    $ip = explode( ',', $ip )[0];
                }

                return sanitize_text_field( trim( $ip ) );
            }
        }

        return 'UNKNOWN';
    }

    /**
     * Detect caching/optimization plugins and their compatibility status.
     *
     * Returns an array of known caching plugins with:
     *  - name: Human-readable plugin name
     *  - slug: Plugin directory slug
     *  - installed: Whether the plugin is installed
     *  - active: Whether the plugin is currently active
     *  - handled: Whether TTA_Hooks has JS exclusion filters for it
     *
     * @since 2.2.0
     * @return array
     */
    public static function get_detected_caching_plugins() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all_plugins = array_keys( get_plugins() );

        $known_plugins = [
            [
                'name'     => __( 'Autoptimize', 'text-to-audio' ),
                'slug'     => 'autoptimize',
                'basename' => 'autoptimize/autoptimize.php',
                'handled'  => true,
            ],
            [
                'name'     => __( 'LiteSpeed Cache', 'text-to-audio' ),
                'slug'     => 'litespeed-cache',
                'basename' => 'litespeed-cache/litespeed-cache.php',
                'handled'  => true,
            ],
            [
                'name'     => __( 'WP Rocket', 'text-to-audio' ),
                'slug'     => 'wp-rocket',
                'basename' => 'wp-rocket/wp-rocket.php',
                'handled'  => true,
            ],
            [
                'name'     => __( 'W3 Total Cache', 'text-to-audio' ),
                'slug'     => 'w3-total-cache',
                'basename' => 'w3-total-cache/w3-total-cache.php',
                'handled'  => true,
            ],
            [
                'name'     => __( 'WP-Optimize', 'text-to-audio' ),
                'slug'     => 'wp-optimize',
                'basename' => 'wp-optimize/wp-optimize.php',
                'handled'  => true,
            ],
            [
                'name'     => __( 'SG Optimizer', 'text-to-audio' ),
                'slug'     => 'sg-cachepress',
                'basename' => 'sg-cachepress/sg-cachepress.php',
                'handled'  => true,
            ],
        ];

        $result = [];
        foreach ( $known_plugins as $plugin ) {
            $installed = in_array( $plugin['basename'], $all_plugins, true );
            $active    = $installed && \is_plugin_active( $plugin['basename'] );

            $result[] = [
                'name'      => $plugin['name'],
                'slug'      => $plugin['slug'],
                'installed' => $installed,
                'active'    => $active,
                'handled'   => $plugin['handled'],
            ];
        }

        return $result;
    }

    /**
     * TTS-240: Is a CDN/optimizer likely active on this site?
     *
     * Used to gate the front-end CORS detector — no point running it on
     * sites that don't have a CDN rewriting asset URLs. Filterable for
     * hosts/plugins we don't detect natively.
     *
     * @since 2.1.16
     * @return bool
     */
    public static function is_cdn_likely_active() {
        if ( ! function_exists( 'is_plugin_active' ) ) {
            include_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $triggers = array(
            defined( 'WP_ROCKET_VERSION' ),
            defined( 'LSCWP_V' ),
            defined( 'W3TC' ),
            defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ),
            \is_plugin_active( 'wp-rocket/wp-rocket.php' ),
            \is_plugin_active( 'cloudflare/cloudflare.php' ),
            \is_plugin_active( 'bunnycdn/bunnycdn.php' ),
            \is_plugin_active( 'cdn-enabler/cdn-enabler.php' ),
            \is_plugin_active( 'sg-cachepress/sg-cachepress.php' ),
            \is_plugin_active( 'litespeed-cache/litespeed-cache.php' ),
            \is_plugin_active( 'w3-total-cache/w3-total-cache.php' ),
            \is_plugin_active( 'wp-optimize/wp-optimize.php' ),
        );

        $active = in_array( true, $triggers, true );

        return (bool) apply_filters( 'tts_is_cdn_active', $active );
    }

    /**
     * TTS-352: AtlasMCP promotion data for the dashboard sidebar and the setup
     * wizards (Free and Pro read the same source). Nothing installs itself: the
     * button opens WordPress's own plugin screen and the owner clicks Install
     * (wp.org Guidelines 8 and 11).
     *
     * @return array { status: 'missing'|'installed'|'active', action_url: string, wporg_url: string }
     */
    public static function get_atlasmcp_promo() {
        $slug = 'ai-workflow-automation-ai-agent-hub';
        $file = $slug . '/' . $slug . '.php';

        if ( ! function_exists( 'is_plugin_active' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        if ( is_plugin_active( $file ) ) {
            $status = 'active';
        } else {
            $status = ( 0 === validate_plugin( $file ) ) ? 'installed' : 'missing';
        }

        // Test mode only (`wp atlasvoice test atlasmcp <status>`): pretend another
        // state, so the wizard box can be checked without removing the plugin.
        $forced = TTA_Review_Prompt::test_overrides( 'atlasmcp' );
        if ( isset( $forced['status'] ) && in_array( $forced['status'], array( 'missing', 'installed', 'active' ), true ) ) {
            $status = $forced['status'];
        }

        // On multisite only the network admin can install or activate plugins.
        $admin = is_multisite() ? 'network_admin_url' : 'admin_url';
        $url   = '';
        if ( 'missing' === $status && current_user_can( 'install_plugins' ) ) {
            $url = $admin( 'plugin-install.php?tab=plugin-information&plugin=' . $slug );
        } elseif ( 'installed' === $status && current_user_can( 'activate_plugins' ) ) {
            $url = $admin( 'plugins.php?s=AtlasMCP' );
        }

        // The setup wizard's step 6 box installs/activates in place through core's
        // wp/v2/plugins route. Single site only: on multisite the network admin
        // manages plugins, so the finish screen keeps its link there.
        $inline = '';
        if ( ! is_multisite() ) {
            if ( 'missing' === $status && current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' ) ) {
                $inline = 'install';
            } elseif ( 'installed' === $status && current_user_can( 'activate_plugins' ) ) {
                $inline = 'activate';
            }
        }

        return apply_filters( 'tts_atlasmcp_promo', array(
            'status'        => $status,
            'action_url'    => $url,
            'wporg_url'     => 'https://wordpress.org/plugins/' . $slug . '/',
            'slug'          => $slug,
            // wp/v2/plugins/<plugin> takes the basename without ".php".
            'plugin'        => $slug . '/' . $slug,
            'inline_action' => $inline,
        ) );
    }

    /**
     * Get the URL of the most recently published post for the enabled post types.
     *
     * @since 2.2.0
     * @return string The permalink of the most recent post, or home_url() as fallback.
     */
    public static function get_latest_post_preview_url() {
        $settings   = self::tts_get_settings( 'settings' );
        $post_types = isset( $settings['tta__settings_allow_listening_for_post_types'] )
            ? (array) $settings['tta__settings_allow_listening_for_post_types']
            : [ 'post' ];

        if ( empty( $post_types ) ) {
            $post_types = [ 'post' ];
        }

        $recent = get_posts( [
            'numberposts' => 1,
            'post_status' => 'publish',
            'post_type'   => $post_types,
            'orderby'     => 'date',
            'order'       => 'DESC',
        ] );

        if ( ! empty( $recent ) ) {
            return get_permalink( $recent[0]->ID );
        }

        return home_url();
    }
}
