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
class TTA_Hooks {

	private static $excludable_js_arr = [];
	private static $excludable_js_string = '';
	private static $excludable_css_arr = [];
	private static $excludable_css_string = '';

	public function __construct() {
		// TODO it should work with new functionality
		// TTS-413: early, so the audio box comes before other plugins' top sidebar boxes.
		add_action( 'add_meta_boxes', array( $this, 'add_custom_meta_box' ), 1 );
		// Update hook
		add_action( 'upgrader_process_complete', [ $this, 'update_tts_default_data' ], 10, 2 );

		add_filter( 'tta_before_clean_content', [ $this, 'tta_before_clean_content_callback' ], 10 );
		add_filter( 'tta_after_clean_content', [ $this, 'tta_after_clean_content_callback' ], 10 );
		add_filter( 'tta__content_description', [ $this, 'tta__content_description_callback' ], 99, 4 );
		add_filter( 'tta_clean_content', [ $this, 'tta_clean_content_callback' ], 99 );

		// Cache data update.
		// Hook into category create, update, and delete actions
		add_action( 'create_category', [ 'TTA\TTA_Cache', 'update_cached_categories' ] );
		add_action( 'edit_category', [ 'TTA\TTA_Cache', 'update_cached_categories' ] );
		add_action( 'delete_category', [ 'TTA\TTA_Cache', 'update_cached_categories' ] );
		// Hook into tag create, update, and delete actions
		add_action( 'create_post_tag', [ 'TTA\TTA_Cache', 'update_cached_tags' ] );
		add_action( 'edit_post_tag', [ 'TTA\TTA_Cache', 'update_cached_tags' ] );
		add_action( 'delete_post_tag', [ 'TTA\TTA_Cache', 'update_cached_tags' ] );

		// Hook to update cache when any post is created or updated
		add_action( 'save_post', [ 'TTA\TTA_Cache', 'update_post_type_cache' ] );

		// Hook to update cache when any post is deleted
		add_action( 'delete_post', [ 'TTA\TTA_Cache', 'update_post_type_cache' ] );

		// Hook after any plugin is activated
		add_action( 'activated_plugin', [ $this, 'clear_necessary_cache' ], 10, 2 );

		// Hook after any plugin is deactivated
		add_action( 'deactivated_plugin', [ $this, 'clear_necessary_cache' ], 10, 2 );

		add_filter( 'tta__content_title', [ $this, 'tta__content_title_callback' ], 9999, 2 );

		// Cache/optimization plugin compatibility — single source for free + pro.
		$this->init_cache_compatibility();
	}

	/**
	 * Register exclusion filters for all known cache/optimization plugins.
	 *
	 * Pro plugin extends the exclusion arrays via 'tts_excludable_js_arr'
	 * and 'tts_excludable_css_arr' filters — no cache filters in Pro.
	 *
	 * @since 2.2.1
	 */
	private function init_cache_compatibility() {
		$this->register_cache_exclusion_filters();
	}

	/**
	 * TTS-317: build the exclusion arrays on first use, not at file load.
	 * This file loads before Pro, so building them in the constructor ran
	 * 'tts_excludable_js_arr' before Pro had added its scripts — WP Rocket
	 * then delayed plyr.min.js and the Pro button on every site.
	 */
	private static function build_exclusion_arrays() {
		static $built = false;
		if ( $built ) {
			return;
		}
		$built = true;

		self::$excludable_js_arr = apply_filters( 'tts_excludable_js_arr', [
			'TextToSpeech.min.js',
			'text-to-audio-button.min.js',
			'text-to-audio-dashboard-ui.min.js',
			// TTS-249 (T2): text-to-audio-pro-button.min.js now ships from Pro,
			// which adds it to this list via the tts_excludable_js_arr filter.
			'tts-welcome-wizard.min.js',
			'tts-bulk-mp3-file.min.js',
			'tts-css-selectors.min.js',
			'AtlasVoiceAnalytics.min.js',
			'AtlasVoicePlayerInsights.min.js',
			'tts-extractor-engine.min.js',
			'tts-picker.min.js',
			'tts_button_settings',
			'tts_button_settings_1',
			'tts_button_settings_2',
			'tts_button_settings_3',
			'tts_button_settings_4',
			'NoSleep.min.js',
			// TTS-290: the inline hydrator + wp_localize_script payloads. Excluding
			// the bundle but not these is what let WP Rocket delay one half of the
			// pair, leaving window.TTS undefined when the element upgraded.
			'text-to-audio-button-js-before',
			'text-to-audio-button-js-extra',
			'AtlasVoicePayload',
			'atlasvoice-payload',
			// TTS-290: front-end helpers that were being minified/delayed as well.
			'tta-cors-detector.js',
			'countries-and-timezones.min.js',
			// TTS-317: core scripts the player needs before it runs. Excluding
			// our bundle but delaying these threw "wp is not defined", so no
			// player rendered for logged-out visitors under WP Rocket.
			'wp-includes/js/dist/hooks.min.js',
			'wp-includes/js/dist/i18n.min.js',
			'wp-i18n-js-after',
			// TTS-319: pronunciation filters are registered inline after wp-hooks
			// (see the Pro developer guide). If an optimizer delayed that inline
			// block but not the player, custom rules were silently skipped.
			'wp-hooks-js-after',
		] );

		self::$excludable_js_string = apply_filters(
			'tts_excludable_js_string',
			implode( ',', self::$excludable_js_arr )
		);

		self::$excludable_css_arr = apply_filters( 'tts_excludable_css_arr', [
			'plyr.min.css',
			'text-to-audio-pro.css',
		] );

		self::$excludable_css_string = apply_filters(
			'tts_excludable_css_string',
			implode( ',', self::$excludable_css_arr )
		);
	}

	/** @return array JS exclusions (built on first use). */
	private static function js_exclusions() {
		self::build_exclusion_arrays();
		return self::$excludable_js_arr;
	}

	/** @return string Comma-separated JS exclusions. */
	private static function js_exclusions_string() {
		self::build_exclusion_arrays();
		return self::$excludable_js_string;
	}

	/** @return array CSS exclusions (built on first use). */
	private static function css_exclusions() {
		self::build_exclusion_arrays();
		return self::$excludable_css_arr;
	}

	/** @return string Comma-separated CSS exclusions. */
	private static function css_exclusions_string() {
		self::build_exclusion_arrays();
		return self::$excludable_css_string;
	}

	/**
	 * Register exclusion filters for all known cache/optimization plugins.
	 */
	private function register_cache_exclusion_filters() {
		// ----- LiteSpeed Cache -----
		// @see https://docs.litespeedtech.com/lscache/lscwp/api/
		add_filter( 'litespeed_optimize_js_excludes', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'litespeed_optimize_css_excludes', [ $this, 'cache_exclude_css_text_to_speech' ] );
		add_filter( 'litespeed_optm_js_defer_exc', [ $this, 'cache_exclude_js_text_to_speech' ] );

		// ----- WP Rocket -----
		// @see https://docs.wp-rocket.me/
		add_filter( 'rocket_exclude_js', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'rocket_minify_excluded_external_js', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'rocket_delay_js_exclusions', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'rocket_exclude_defer_js', [ $this, 'rocket_defer_inline_exclusions_callback' ], 1000, 1 );
		add_filter( 'rocket_defer_inline_exclusions', [ $this, 'rocket_defer_inline_exclusions_callback' ], 1000, 1 );
		add_filter( 'rocket_excluded_inline_js_content', [ $this, 'rocket_defer_inline_exclusions_callback' ], 1000, 1 );
		add_filter( 'rocket_exclude_css', [ $this, 'cache_exclude_css_text_to_speech' ] );

		// ----- Autoptimize -----
		// @see https://wordpress.org/plugins/autoptimize/
		add_filter( 'autoptimize_filter_js_exclude', [ $this, 'autoptimize_filter_js_exclude_callback' ] );
		add_filter( 'autoptimize_filter_css_exclude', [ $this, 'autoptimize_filter_css_exclude_callback' ] );

		// ----- W3 Total Cache -----
		// @see https://wordpress.org/plugins/w3-total-cache/
		add_filter( 'w3tc_minify_js_do_tag_minification', [ $this, 'w3tc_minify_js_do_tag_minification_callback' ], 10, 3 );

		// ----- WP-Optimize -----
		// @see https://wordpress.org/plugins/wp-optimize/
		add_filter( 'wp-optimize-minify-default-exclusions', [ $this, 'cache_exclude_js_text_to_speech' ], 10, 1 );

		// ----- SiteGround SG Optimizer -----
		// @see https://www.siteground.com/tutorials/wordpress/speed-optimizer/custom-filters/
		add_filter( 'sgo_js_minify_exclude', [ $this, 'sgo_js_minify_exclude_callback' ], 10, 1 );
		add_filter( 'sgo_javascript_combine_exclude', [ $this, 'sgo_js_minify_exclude_callback' ], 10, 1 );
		add_filter( 'sgo_javascript_combine_excluded_external_paths', [ $this, 'sgo_js_minify_exclude_callback' ], 10, 1 );
		add_filter( 'sgo_js_async_exclude', [ $this, 'sgo_js_minify_exclude_callback' ], 10, 1 );
		add_filter( 'sgo_css_minify_exclude', [ $this, 'sgo_css_minify_exclude_callback' ], 10, 1 );
		add_filter( 'sgo_css_combine_exclude', [ $this, 'sgo_css_minify_exclude_callback' ], 10, 1 );

		// ----- Perfmatters -----
		// @see https://perfmatters.io/docs/filters/
		add_filter( 'perfmatters_minify_js_exclusions', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'perfmatters_defer_js_exclusions', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'perfmatters_delay_js_exclusions', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'perfmatters_minify_css_exclusions', [ $this, 'cache_exclude_css_text_to_speech' ] );
		// TTS-250: Perfmatters' "Remove Unused CSS" (RUCSS) feature rewrites
		// our stylesheets' `href` to `data-pmdelayedstyle` and only swaps
		// the real href back after the first user interaction. The Plyr
		// player widget has zero styles in the meantime, so it appears
		// blank/invisible and the user perceives "only renders after first
		// mouse movement" even when the JS has already initialized Plyr.
		// `perfmatters_rucss_excluded_stylesheets` (array of basenames) keeps
		// our two CSS files as real <link href="..."> tags at page load.
		// @see https://perfmatters.io/docs/filters/#perfmatters_rucss_excluded_stylesheets
		add_filter( 'perfmatters_rucss_excluded_stylesheets', [ $this, 'cache_exclude_css_text_to_speech' ] );

		// ----- Flying Press -----
		// @see https://docs.flyingpress.com/
		add_filter( 'flying_press_delay_js_exclude', [ $this, 'cache_exclude_js_text_to_speech' ] );
		add_filter( 'flying_press_defer_js_exclude', [ $this, 'cache_exclude_js_text_to_speech' ] );
	}

	/**
	 * Exclude JS files from cache/optimization (array-based).
	 * Used by: LiteSpeed, WP Rocket, WP-Optimize, Perfmatters, Flying Press.
	 *
	 * @param array|mixed $excluded_js_files Existing exclusions.
	 *
	 * @return array Merged exclusions.
	 */
	public function cache_exclude_js_text_to_speech( $excluded_js_files ) {
		if ( is_array( $excluded_js_files ) ) {
			return array_merge( $excluded_js_files, self::js_exclusions() );
		}

		return self::js_exclusions();
	}

	/**
	 * Exclude CSS files from cache/optimization (array-based).
	 * Used by: LiteSpeed, WP Rocket, Perfmatters.
	 *
	 * @param array|mixed $excluded_css_files Existing exclusions.
	 *
	 * @return array Merged exclusions.
	 */
	public function cache_exclude_css_text_to_speech( $excluded_css_files ) {
		if ( is_array( $excluded_css_files ) ) {
			return array_merge( $excluded_css_files, self::css_exclusions() );
		}

		return self::css_exclusions();
	}


	/**
	 * Upgrader process complete.
	 *
	 * @param \WP_Upgrader $upgrader_object
	 * @param array $hook_extra
	 *
	 * @see \WP_Upgrader::run() (wp-admin/includes/class-wp-upgrader.php)
	 * @see https://wordpress.stackexchange.com/questions/144870/wordpress-update-plugin-hook-action-since-3-9
	 */
	public function update_settings_data( \WP_Upgrader $upgrader_object, $hook_extra ) {
		// get current plugin version. ( https://wordpress.stackexchange.com/a/18270/41315 )
		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once( ABSPATH . 'wp-admin/includes/plugin.php' );
		}
		// https://developer.wordpress.org/reference/functions/get_plugin_data/
		$plugin_data    = get_plugin_data( TEXT_TO_AUDIO_ROOT_FILE );
		$plugin_version = ( $plugin_data['Version'] ?? 'unknown.version' );
		unset( $plugin_data );

		if (
			is_array( $hook_extra ) &&
			array_key_exists( 'action', $hook_extra ) &&
			$hook_extra['action'] == 'update'
		) {
			if (
				array_key_exists( 'type', $hook_extra ) &&
				$hook_extra['type'] == 'plugin'
			) {
				// if updated the plugins.
				$this_plugin         = plugin_basename( TEXT_TO_AUDIO_ROOT_FILE );
				$this_plugin_updated = false;
				if ( array_key_exists( 'plugins', $hook_extra ) ) {
					// if bulk plugin update (in update page)
					foreach ( $hook_extra['plugins'] as $each_plugin ) {
						if ( $each_plugin === $this_plugin ) {
							$this_plugin_updated = true;
							break;
						}
					}// endforeach;
					unset( $each_plugin );
				} elseif ( array_key_exists( 'plugin', $hook_extra ) ) {
					// if normal plugin update or via auto update.
					if ( $this_plugin === $hook_extra['plugin'] ) {
						$this_plugin_updated = true;
					}
				}
				if ( $this_plugin_updated === true ) {
					// if this plugin is just updated.
					// do your task here.
					// DON'T process anything from new version of code here, because it will work on old version of the plugin.
					// please read again!! the code run here is not new (just updated) version but the version before that.

					//

					$settings = (array) get_option( 'tta_settings_data', [] );
					$data     = (object) array_merge( $settings, array(
						'tta__settings_enable_button_add'              => true,
						"tta__settings_allow_listening_for_post_types" => [ 'post' ],
						"tta__settings_display_btn_icon"               => '',
					) );

					update_option( 'tta_settings_data', $data );
				}
			} elseif (
				array_key_exists( 'type', $hook_extra ) &&
				$hook_extra['type'] == 'theme'
			) {
				// if updated the themes.
				// same as plugin, the bulk theme update will be set the name in $hook_extra['themes'] as 'theme1', 'theme2'.
				// normal update or via auto update will be set the name in $hook_extra['theme'] as 'theme1'.
			}
		}// endif; $hook_extra
	}

	/**
	 * Upgrader process complete.
	 *
	 * @param \WP_Upgrader $upgrader_object
	 * @param array $hook_extra
	 *
	 * @see \WP_Upgrader::run() (wp-admin/includes/class-wp-upgrader.php)
	 * @see https://wordpress.stackexchange.com/questions/144870/wordpress-update-plugin-hook-action-since-3-9
	 */
	public function update_tts_default_data( $upgrader_object, $options ) {
		$text_to_audio = 'text-to-audio';
		// If an update has taken place and the updated type is plugins and the plugins element exists
		if ( $options['action'] == 'update' && $options['type'] == 'plugin' && isset( $options['plugins'] ) ) {
			foreach ( $options['plugins'] as $plugin ) {
				// Check to ensure it's my plugin
				if ( $plugin == $text_to_audio ) {
					TTA_Cache::delete( 'tts_rest_api_url' );
					TTA_Activator::create_analytics_table_if_not_exists();
					// TTS-249 (A1): migrate any saved Custom CSS to WP core's
					// Additional CSS now that the raw field is removed.
					TTA_Activator::migrate_custom_css_to_additional_css();
					break;
				}
			}
		}

		if ( $options['type'] == 'plugin' ) {
			TTA_Cache::update_transient_during_plugins_crud();
		}

	}

	/**
	 * Short Description. (use period)
	 *
	 * Long Description.
	 *
	 * @since    1.0.0
	 */
	public static function activate() {
		// do something here
	}

	/**
	 * Register MetaBox to add PDF Download Button
	 */
	public function add_custom_meta_box() {
		$plugin_name = __( 'AtlasVoice', 'text-to-audio' );
		if ( \is_atlasvoice_addon_functional() ) {
			$plugin_name = __( 'AtlasVoice Pro', 'text-to-audio' );
		}

		// TODO: make UI for this to display matabox widget.
		if ( TTA_Helper::should_load_button() || apply_filters( 'atlas_voice_display_metabox', false ) ) {
			add_meta_box(
				'atlasVoice-meta-box',
				$plugin_name,
				array(
					$this,
					'atlasVoice_meta_box',
				),
				get_current_screen()->post_type,
				'advanced',
				'high',
				null
			);
		}

		/**
		 * TTS-312: the audio panel sits in the post sidebar, in the block editor
		 * and the classic editor alike. Free renders it for every player; Pro
		 * extends it through filters. Unlike the box above it also shows on drafts,
		 * where it explains that audio is made from the published page.
		 */
		if ( TTA_Helper::atlasvoice_show_audio_panel() ) {
			add_meta_box(
				'atlasvoice-audio',
				__( 'AtlasVoice audio', 'text-to-audio' ),
				array( $this, 'atlasvoice_audio_meta_box' ),
				get_current_screen()->post_type,
				'side',
				'high', // TTS-413: first of the sidebar boxes, so Delete/Replace are easy to find.
				null
			);
		}
	}

	/**
	 * Add meta box for record, re-record, listen content with loud.
	 */
	public function atlasVoice_meta_box() {

		$customize = (array) get_option( 'tta_customize_settings' );

		// Button style.
		if ( isset( $customize ) && count( $customize ) ) {
			$btn_style = 'background-color:#184c53;color:#fff;border:0;border-radius:3px;';
		}
		$short_code = '[atlasvoice]';
		if ( isset( $customize['tta_play_btn_shortcode'] ) && '' != $customize['tta_play_btn_shortcode'] ) {
			$short_code = $customize['tta_play_btn_shortcode'];
		}
		\do_action( 'tts_before_metabox_content' );
		?>
        <div class="tta_metabox">

            <input
                    type="text"
                    name="tta_play_btn_shortcode"
                    id="tta_play_btn_shortcode"
                    value="<?php echo esc_attr( $short_code ) ?>"
                    title="Short code"
            />

            <!-- Copy Button -->
            <button type="button" id="tta_play_btn_shortcode_copy_button"
                    style='<?php echo esc_attr( $btn_style ); ?>;cursor: copy;margin-top:10px;padding:6px;'>
                <span class="dashicons dashicons-admin-page"></span>
            </button>
            <div id="atlasVoice_analytics"></div>
        </div>
		<?php
		\do_action( 'tts_after_metabox_content' );
	}

	/**
	 * TTS-312: mount point for the audio panel (src/metabox/index.js).
	 */
	public function atlasvoice_audio_meta_box() {
		echo '<div id="atlasvoice-metabox-root" class="atlasvoice-metabox"></div>';
	}


	/**
	 * Autoptimize JS exclusion (comma-separated string).
	 *
	 * @param string $excluded_js_files Existing comma-separated exclusions.
	 *
	 * @return string
	 */
	public function autoptimize_filter_js_exclude_callback( $excluded_js_files ) {
		$excluded_js_files .= ', ' . self::js_exclusions_string();

		return $excluded_js_files;
	}

	/**
	 * Autoptimize CSS exclusion (comma-separated string).
	 *
	 * @param string $excluded_css_files Existing comma-separated exclusions.
	 *
	 * @return string
	 */
	public function autoptimize_filter_css_exclude_callback( $excluded_css_files ) {
		$excluded_css_files .= ', ' . self::css_exclusions_string();

		return $excluded_css_files;
	}

	/**
	 * WP Rocket inline script exclusions (array-based).
	 *
	 * @param array|mixed $excluded_patterns Existing exclusions.
	 *
	 * @return array Merged exclusions.
	 */
	public function rocket_defer_inline_exclusions_callback( $excluded_patterns ) {
		if ( is_array( $excluded_patterns ) ) {
			return array_merge( $excluded_patterns, self::js_exclusions() );
		}

		return self::js_exclusions();
	}

	/**
	 * W3 Total Cache — skip minification for our JS files.
	 *
	 * @param bool   $do_tag_minification Whether to minify.
	 * @param string $script_tag          The script tag.
	 * @param string $file                The file path.
	 *
	 * @return bool|mixed
	 */
	public function w3tc_minify_js_do_tag_minification_callback( $do_tag_minification, $script_tag, $file ) {
		$basename = basename( $file );
		if ( in_array( $basename, self::js_exclusions() ) ) {
			return false;
		}

		return $do_tag_minification;
	}

	/**
	 * SG Optimizer JS exclusion (handle-based).
	 *
	 * @param array|mixed $excluded_js Existing exclusions.
	 *
	 * @return array|mixed
	 */
	public function sgo_js_minify_exclude_callback( $excluded_js ) {
		if ( ! is_array( $excluded_js ) ) {
			return $excluded_js;
		}

		return array_merge( $excluded_js, self::js_exclusions() );
	}

	/**
	 * SG Optimizer CSS exclusion (handle-based).
	 *
	 * @param array|mixed $excluded_css Existing exclusions.
	 *
	 * @return array|mixed
	 */
	public function sgo_css_minify_exclude_callback( $excluded_css ) {
		if ( ! is_array( $excluded_css ) ) {
			return $excluded_css;
		}

		return array_merge( $excluded_css, self::css_exclusions() );
	}

	/**
	 * Add a delimiter after specific tags in the HTML string.
	 *
	 * @param string $htmlString The input HTML string.
	 * @param array $tags The array of tags to add delimiter after.
	 * @param string $delimiter The delimiter to add.
	 *
	 * @return string The modified HTML string.
	 */
	public function tta_before_clean_content_callback( $htmlString ) {
		// TTS-280: this used to insert block-boundary delimiters with its own tag
		// list, its own delimiter lookup and its own regex-lookahead "already
		// punctuated" test — while tta_clean_content() did the same job a few lines
		// later with a DIFFERENT tag list, and TTSProHelper.js did it a third way.
		//
		// Boundary insertion now happens once, inside tta_clean_content(), after
		// exclusions have been applied. Doing it here as well would double-insert.
		// The filter below is kept: it is a public extension point.
		return apply_filters( 'tta_pro_before_clean_content', $htmlString );
	}

	/**
	 * removing only the last delimiter in a sequence of two or more delimiters (with or without spaces between them),
	 * while preserving the first one and ensuring a space after it
	 *
	 * @return string The modified HTML string.
	 */
	public function tta_after_clean_content_callback( $content ) {
		// TTS-280: this used to build a BYTE-based character class from a literal
		// list that included '¿', '¡', '،' and '؟'. Those are two bytes each, so the
		// class matched their halves, so "M9 ¿Es una pregunta" came out with a U+FFFD
		// replacement character in place of the inverted mark, corrupting Spanish and
		// Arabic content. The /u modifier and preg_quote() per character fix it, and the
		// list now comes from TTA_Speech so it covers all 81 supported languages
		// instead of Latin plus two Arabic marks.
		$chars = array();

		foreach ( TTA_Speech::delimiter_characters() as $char ) {
			if ( '' !== $char ) {
				$chars[] = preg_quote( $char, '/' );
			}
		}

		if ( empty( $chars ) ) {
			return $content;
		}

		$class = '[' . implode( '', $chars ) . ']';

		// Collapse a run of delimiters to the first one, followed by a single space.
		$collapsed = preg_replace( '/(' . $class . ')(?:\s*' . $class . ')+\s*/u', '$1 ', $content );

		// preg_replace returns null on a UTF-8 failure — never hand back null.
		return null === $collapsed ? $content : $collapsed;
	}


	public function tta__content_description_callback( $description_sanitized, $description, $post_id, $post ) {
		// ACF plugin compatible.
		// TTS-250: NOT a feature lock. This is the free plugin DOING the ACF read
		// itself when running standalone; when the Pro add-on is active it performs
		// its own (richer) ACF handling, so we step aside here to avoid reading the
		// fields twice. The free feature is fully functional without Pro.
		$compatible_data = TTA_Helper::tts_get_settings( 'compatible' );
		if ( TTA_Helper::is_acf_active() && ! TTA_Helper::is_atlasvoice_addon_functional() && isset( $compatible_data['tts_acf_fields'] ) && count( $compatible_data['tts_acf_fields'] ) ) {
			$selected_acf_fields = $compatible_data['tts_acf_fields'];

			$fields = get_field_objects( $post_id );

			// Check if there are any fields
			if ( $fields && $selected_acf_fields ) {
				// Display the fields
				$counter = 0;
				foreach ( $fields as $field_name => $field ) {
					if ( in_array( $field_name, $selected_acf_fields ) ) {
						if ( is_string( $field['value'] ) ) {
							$description_sanitized .= ' ' . wp_strip_all_tags( $field['value'] );
							$counter ++;
						} elseif ( is_array( $field['value'] ) ) {
							$texts = array();
							array_walk_recursive( $field['value'], function( $value ) use ( &$texts ) {
								if ( is_string( $value ) && ! empty( trim( $value ) ) ) {
									$texts[] = wp_strip_all_tags( $value );
								}
							} );
							if ( ! empty( $texts ) ) {
								$description_sanitized .= ' ' . implode( '. ', $texts );
								$counter ++;
							}
						}
					}
					if ( $counter > 0 ) {
						break;
					}
				}
			}
		}

		// TTS-250: NOT a feature lock — the free plugin cleans the description
		// itself when standalone; Pro runs its own cleaning when active (avoids
		// double-processing). Fully functional without Pro.
		if ( ! TTA_Helper::is_atlasvoice_addon_functional() && ! empty( $compatible_data ) && count( $compatible_data ) ) {
			$description_sanitized = $this->tta_clean_content_callback( $description_sanitized );
		}

		return $description_sanitized;
	}

	public function tta_clean_content_callback( $content_sanitized ) {
		// Aliases
		// TTS-250: NOT a feature lock — the free plugin applies pronunciation
		// aliases itself when standalone; Pro applies them itself when active
		// (avoids applying twice). The alias feature works fully without Pro.
		if ( TTA_Helper::is_atlasvoice_addon_functional() ) {
			return $content_sanitized;
		}

		// The free plugin reads one saved alias; code added through the filter
		// below is a developer extension and is applied in full.
		$saved = array();
		foreach ( (array) TTA_Helper::tts_get_settings( 'aliases' ) as $alias ) {
			$alias = (array) $alias;
			if ( isset( $alias['actual_text'], $alias['to_read'] ) ) {
				$saved[] = $alias;
				break;
			}
		}

		// TTS-319: same filters as TextToSpeech.replaceAliases() in JS, so one
		// snippet works for every player, multilingual page and Bulk MP3.
		$rules = (array) apply_filters( 'tts_text_aliases', $saved, $content_sanitized );
		foreach ( $rules as $alias ) {
			$alias = (array) $alias;
			if ( isset( $alias['actual_text'], $alias['to_read'] ) ) {
				$content_sanitized = TTA_Helper::replace_alias( $content_sanitized, $alias['actual_text'], $alias['to_read'], ! empty( $alias['apply_to_numbers'] ) );
			}
		}

		return apply_filters( 'tts_pronunciation_text', $content_sanitized, $rules );
	}

    public function clear_necessary_cache($plugin, $network) {
		    TTA_Cache::update_transient_during_plugins_crud();
    }

	public function tta__content_title_callback($title, $post) {
		$settings = TTA_Helper::tts_get_settings( 'settings' );

		if(isset($settings['tta__settings_add_post_title_to_read']) && !$settings['tta__settings_add_post_title_to_read'] ) {
			$title = '';
		}

		return $title;
	}

}

new TTA_Hooks();