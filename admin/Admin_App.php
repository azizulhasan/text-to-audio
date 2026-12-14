<?php
/**
 * Loads the new AtlasVoice admin app (TTS-347).
 *
 * @package TTA
 */

namespace TTA_Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether the new admin app is shown, and loads its files.
 *
 * The app is built from src/admin-app into build/admin-app with WordPress's
 * own React and components as dependencies, so nothing is bundled twice. The
 * classic dashboard and the new app read and write the same options; the
 * `tta_admin_ui` option only remembers which of the two is shown.
 */
class Admin_App {

	const HANDLE = 'atlasvoice-admin-app';

	/**
	 * The option that remembers which admin UI a site uses.
	 */
	const OPTION = 'tta_admin_ui';

	const UI_NEW     = 'new';
	const UI_CLASSIC = 'classic';

	/**
	 * What a site without a saved choice shows. It stays 'classic' while the
	 * new screens are being built, and becomes 'new' in the release that
	 * ships them, so no site meets a half-built screen.
	 */
	const DEFAULT_UI = self::UI_CLASSIC;

	/**
	 * Whether the new screens are offered to people at all. It stays false
	 * while they are being built: a site can still be switched by hand (WP-CLI,
	 * the option) for testing, but nobody is invited to placeholders.
	 */
	const AVAILABLE = false;

	/**
	 * Nonce action of the link that switches the UI from a classic screen.
	 */
	const SWITCH_ACTION = 'atlasvoice_switch_ui';

	/**
	 * Remembers the one-time welcome for sites that update: 'none' for a new
	 * install, 'seen' once it was closed. A site without the option was
	 * installed before the new screens existed, so its welcome is pending.
	 */
	const OPTION_WELCOME = 'tta_admin_ui_welcome';

	/**
	 * Whether this site shows the new app instead of the classic dashboard.
	 *
	 * The classic dashboard stays the default until the switch and the
	 * update-day welcome exist (TTS-374), so nobody meets a half-built screen.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		// One-request way out: "&atlasvoice_ui=classic" shows the classic screens
		// without changing what is saved. It only picks a view of a page that
		// already requires manage_options, so no nonce is needed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['atlasvoice_ui'] ) && self::UI_CLASSIC === sanitize_key( wp_unslash( $_GET['atlasvoice_ui'] ) ) ) {
			return false;
		}

		return self::UI_NEW === self::get_ui() && self::is_built() && self::pro_is_ready();
	}

	/**
	 * The admin UI this site has chosen, or the default when it never chose.
	 *
	 * @return string 'new' or 'classic'.
	 */
	public static function get_ui() {
		$ui = get_option( self::OPTION, self::DEFAULT_UI );

		/**
		 * Filters which admin UI is shown: 'new' or 'classic'.
		 *
		 * @param string $ui The stored choice.
		 */
		$ui = apply_filters( 'atlasvoice_admin_ui', $ui );

		return self::UI_NEW === $ui ? self::UI_NEW : self::UI_CLASSIC;
	}

	/**
	 * Saves which admin UI the site uses. Nothing else is touched: both UIs
	 * read and write the same settings, so switching is always safe.
	 *
	 * @param string $ui 'new' or 'classic'.
	 *
	 * @return bool False when the value is not one of the two words.
	 */
	public static function set_ui( $ui ) {
		if ( ! in_array( $ui, array( self::UI_NEW, self::UI_CLASSIC ), true ) ) {
			return false;
		}

		update_option( self::OPTION, $ui );

		return true;
	}

	/**
	 * Whether the active Pro plugin can show its screens in the new app.
	 *
	 * An older Pro mounts into the classic dashboard only, so with it the
	 * classic screens are kept: its settings must never become unreachable.
	 * Pro answers through the filter; a version number is not compared, so a
	 * renamed or patched Pro is judged by what it can do.
	 *
	 * @return bool
	 */
	public static function pro_is_ready() {
		if ( ! \TTA\TTA_Helper::is_atlasvoice_addon_functional() ) {
			return true;
		}

		/**
		 * Filters whether the active Pro plugin supports the new admin app.
		 *
		 * @param bool $ready False until Pro says it does.
		 */
		return (bool) apply_filters( 'atlasvoice_admin_app_pro_ready', false );
	}

	/**
	 * Whether the new screens are offered on this site.
	 *
	 * @return bool
	 */
	public static function is_available() {
		/**
		 * Filters whether the new admin screens are offered to the site's admins.
		 *
		 * @param bool $available Default: the plugin's own setting.
		 */
		return (bool) apply_filters( 'atlasvoice_admin_app_available', self::AVAILABLE ) && self::is_built() && self::pro_is_ready();
	}

	/**
	 * A link that switches the UI when clicked. It changes what is saved, so
	 * it carries a nonce and is only honoured for an administrator.
	 *
	 * @param string $ui 'new' or 'classic'.
	 *
	 * @return string
	 */
	public static function switch_url( $ui ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'page'                 => 'text-to-audio',
					'atlasvoice_switch_ui' => $ui,
				),
				admin_url( 'admin.php' )
			),
			self::SWITCH_ACTION
		);
	}

	/**
	 * Handles a click on a switch link, then reloads without the link's
	 * arguments so a refresh or a bookmark cannot switch again. Runs on admin_init.
	 */
	public static function handle_switch_link() {
		if ( ! isset( $_GET['atlasvoice_switch_ui'], $_GET['page'] ) || 'text-to-audio' !== $_GET['page'] ) {
			return;
		}

		check_admin_referer( self::SWITCH_ACTION );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'text-to-audio' ), 403 );
		}

		self::set_ui( sanitize_key( wp_unslash( $_GET['atlasvoice_switch_ui'] ) ) );

		wp_safe_redirect( admin_url( 'admin.php?page=text-to-audio' ) );
		exit;
	}

	/**
	 * On the classic AtlasVoice screen: one notice with the way to the new
	 * screens. Runs on admin_notices; prints nothing anywhere else.
	 */
	public static function classic_screen_notice() {
		if ( ! \TTA\TTA_Helper::is_text_to_audio_page() || ! self::is_available() || self::UI_NEW === self::get_ui() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p><strong>%1$s</strong> %2$s <a class="button button-secondary" href="%3$s">%4$s</a></p></div>',
			esc_html__( 'AtlasVoice has new screens.', 'text-to-audio' ),
			esc_html__( 'They use the same saved settings, so you can switch back at any time.', 'text-to-audio' ),
			esc_url( self::switch_url( self::UI_NEW ) ),
			esc_html__( 'Try the new screens', 'text-to-audio' )
		);
	}

	/**
	 * Whether the one-time welcome for updated sites is still to be shown.
	 *
	 * @return bool
	 */
	public static function welcome_pending() {
		return 'pending' === get_option( self::OPTION_WELCOME, 'pending' );
	}

	/**
	 * Records that the welcome was closed, so it is shown once per site.
	 */
	public static function mark_welcome_seen() {
		update_option( self::OPTION_WELCOME, 'seen', false );
	}

	/**
	 * Called on a first activation: a new install never used the old screens,
	 * so it gets no "what moved" welcome.
	 */
	public static function mark_new_install() {
		add_option( self::OPTION_WELCOME, 'none', '', false );
	}

	/**
	 * Whether the built app is present. A site must never get a blank screen
	 * because a build file is missing, so without it the classic UI is used.
	 *
	 * @return bool
	 */
	public static function is_built() {
		return is_readable( self::build_path( 'index.asset.php' ) ) && is_readable( self::build_path( 'index.js' ) );
	}

	/**
	 * The admin menu icon: the small one-colour "Voice A".
	 *
	 * WordPress recolours a menu icon by rewriting the `fill` of a base64 SVG,
	 * so the three strokes of the logo are drawn here as filled rounded bars
	 * in the same places (v3/logo/atlasvoice-mark-mono-small.svg).
	 *
	 * @return string A data URI for add_menu_page().
	 */
	public static function menu_icon() {
		$svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 256 256">'
			. '<rect fill="black" x="-17" y="-17" width="192.4" height="34" rx="17" transform="translate(62 202) rotate(-65.38)"/>'
			. '<rect fill="black" x="-17" y="-17" width="192.4" height="34" rx="17" transform="translate(128 58) rotate(65.38)"/>'
			. '<rect fill="black" x="115" y="119" width="26" height="74" rx="13"/>'
			. '</svg>';

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the format add_menu_page() documents for SVG icons.
		return 'data:image/svg+xml;base64,' . base64_encode( $svg );
	}

	/**
	 * Marks our screen on <body>, so the few rules the frame needs outside its
	 * own root (wp-admin's padding and footer) can never reach another screen.
	 *
	 * @param string $classes Space-separated body classes.
	 *
	 * @return string
	 */
	public static function body_class( $classes ) {
		return $classes . ' atlasvoice-app-page';
	}

	/**
	 * Prints the element the app mounts on.
	 *
	 * WordPress moves admin notices to just after `.wp-header-end`. Without it
	 * they are pushed in after the first heading, which would be inside the app.
	 */
	public static function render_root() {
		echo '<div class="atlasvoice-page"><hr class="wp-header-end"><div id="atlasvoice-app"></div></div>';
	}

	/**
	 * Enqueues the app's script, style, translations and boot data.
	 * Call it only on the AtlasVoice admin page.
	 */
	public static function enqueue() {
		add_filter( 'admin_body_class', array( __CLASS__, 'body_class' ) );

		$asset = require self::build_path( 'index.asset.php' );

		$script_deps = isset( $asset['dependencies'] ) ? (array) $asset['dependencies'] : array();
		$style_deps  = array( 'wp-components' );

		// WordPress 7.0+ has design tokens and ThemeProvider in wp-theme. On
		// older sites the fallbacks in the app's own stylesheet carry the look.
		if ( wp_script_is( 'wp-theme', 'registered' ) ) {
			$script_deps[] = 'wp-theme';
		}
		if ( wp_style_is( 'wp-theme', 'registered' ) ) {
			$style_deps[] = 'wp-theme';
		}

		$script_deps = self::with_extension_scripts( $script_deps );

		// The version is a hash of the built file, so a new build is never served from cache.
		$version = isset( $asset['version'] ) ? $asset['version'] : TEXT_TO_AUDIO_VERSION;

		wp_enqueue_script( self::HANDLE, self::build_url( 'index.js' ), $script_deps, $version, true );
		wp_set_script_translations( self::HANDLE, 'text-to-audio' );

		// Data reaches the app through an inline script on our own handle only.
		wp_add_inline_script(
			self::HANDLE,
			'window.atlasvoiceBoot = ' . wp_json_encode( self::boot_data() ) . ';',
			'before'
		);

		if ( is_readable( self::build_path( 'index.css' ) ) ) {
			wp_enqueue_style( self::HANDLE, self::build_url( 'index.css' ), $style_deps, $version );
			wp_style_add_data( self::HANDLE, 'rtl', 'replace' );
		}
	}

	/**
	 * Adds the scripts of extensions to the scripts the app waits for.
	 *
	 * An extension (AtlasVoice Pro) adds its screens with a script that must
	 * run before the app draws its first screen. It registers that script
	 * and names its handle here; WordPress then loads it first. A handle
	 * that is not registered is left out, so it can never stop the app.
	 *
	 * @param string[] $deps The handles the app already waits for.
	 *
	 * @return string[]
	 */
	public static function with_extension_scripts( array $deps ) {
		/**
		 * Filters the handles of extension scripts that run before the admin app.
		 *
		 * @param string[] $handles Registered script handles. Default none.
		 */
		$handles = (array) apply_filters( 'atlasvoice_admin_app_extension_scripts', array() );

		foreach ( $handles as $handle ) {
			if ( is_string( $handle ) && self::HANDLE !== $handle && wp_script_is( $handle, 'registered' ) && ! in_array( $handle, $deps, true ) ) {
				$deps[] = $handle;
			}
		}

		return $deps;
	}

	/**
	 * TTS-347: the saved natural-voice usage for the app. Character counts only.
	 *
	 * @return array
	 */
	private static function usage_for_app() {
		$usage = \TTA\TTA_AtlasVoice_Service::usage_summary();

		return array(
			'band'      => $usage['band'],
			'used'      => $usage['used'],
			'limit'     => $usage['limit'],
			'left'      => $usage['left'],
			'resets_at' => $usage['resets_at'],
		);
	}

	/**
	 * The data the app needs before its first request. No secret belongs here:
	 * everything in it is visible in the page source.
	 *
	 * @return array
	 */
	public static function boot_data() {
		$data = array(
			'version'       => TEXT_TO_AUDIO_VERSION,
			'restUrl'       => esc_url_raw( \TTA\TTA_Cache::get_rest_api_url() ),
			'restNonce'     => wp_create_nonce( 'wp_rest' ),
			// TTS-347: renews an expired REST nonce (core's "rest-nonce" action) and
			// sends a signed-out admin to log in, so a long-open tab keeps working.
			'ajaxUrl'       => esc_url_raw( admin_url( 'admin-ajax.php' ) ),
			'loginUrl'      => esc_url_raw( wp_login_url( admin_url( 'admin.php?page=text-to-audio' ) ) ),
			'logoUrl'       => esc_url_raw( plugins_url( 'admin/images/brand/atlasvoice-icon.svg', TEXT_TO_AUDIO_ROOT_FILE ) ),
			'classicUrl'    => esc_url_raw( admin_url( 'admin.php?page=text-to-audio&atlasvoice_ui=classic' ) ),
			// Whether Pro's screens exist on this site. It decides what is shown,
			// never whether a feature of the free plugin works.
			'isPro'         => (bool) \TTA\TTA_Helper::is_atlasvoice_addon_functional(),
			'proVersion'    => defined( 'TTA_PRO_VERSION' ) ? (string) TTA_PRO_VERSION : '',
			'mode'          => \TTA\AtlasVoice\Mode::get(),
			'setupFinished' => (bool) get_option( 'tta_onboarding_completed' ),
			'helpTopics'    => \TTA\Help\Help_Topics::all(),
			'docsUrl'       => \TTA\Help\Help_Topics::DOCS_BASE,
			'supportUrl'    => 'https://atlasaidev.com/contact-us/',
			'whatsNew'      => \TTA\Help\Whats_New::all(),
			'changelogUrl'  => \TTA\Help\Whats_New::CHANGELOG_URL,
			// TTS-347: the header's "View your newest post" and the help menu's voice demo.
			'visitorUrl'    => esc_url_raw( (string) \TTA\TTA_Helper::get_latest_post_preview_url() ),
			'demoUrl'       => esc_url_raw( \TTA\TTA_Helper::get_pro_url( 'admin', 'help_menu', 'demo' ) ),
			// TTS-403: the site's own date, so day charts count days in the site's time zone, not the browser's.
			'siteToday'     => wp_date( 'Y-m-d' ),
			'showWelcome'   => self::welcome_pending(),
			// TTS-347: the free natural-voice allowance; one source, never written into a string.
			'freeChars'     => \TTA\TTA_AtlasVoice_Service::free_monthly_chars(),
			// TTS-347: the saved natural-voice usage (no call to the service) and
			// the upgrade link, for the status-bar meter and the 95%/100% warnings.
			'usage'         => self::usage_for_app(),
			'upgrade'       => \TTA\TTA_AtlasVoice_Service::upgrade_cta(),
		);

		/**
		 * Filters the data printed for the admin app. Pro adds its own keys here.
		 *
		 * @param array $data Boot data. Never add a key, token or password.
		 */
		return (array) apply_filters( 'atlasvoice_admin_app_boot_data', $data );
	}

	/**
	 * Absolute path of a file in the built app.
	 *
	 * @param string $file File name inside build/admin-app.
	 *
	 * @return string
	 */
	private static function build_path( $file ) {
		return plugin_dir_path( TEXT_TO_AUDIO_ROOT_FILE ) . 'build/admin-app/' . $file;
	}

	/**
	 * URL of a file in the built app.
	 *
	 * @param string $file File name inside build/admin-app.
	 *
	 * @return string
	 */
	private static function build_url( $file ) {
		return plugins_url( 'build/admin-app/' . $file, TEXT_TO_AUDIO_ROOT_FILE );
	}
}
