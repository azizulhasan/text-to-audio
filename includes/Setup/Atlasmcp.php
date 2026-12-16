<?php
/**
 * AtlasMCP, the free sister plugin offered at the end of the setup (TTS-347).
 *
 * @package TTA
 */

namespace TTA\Setup;

use TTA\TTA_Helper;

defined( 'ABSPATH' ) || exit;

/**
 * Whether AtlasMCP is on this site, and adding it when the owner asks.
 *
 * Adding only ever happens on the owner's own click in the setup ("Install
 * and go to Home", with the box ticked in view). It installs one fixed plugin,
 * from WordPress.org, through WordPress's own installer, and only for a user
 * who may install and activate plugins (wp.org Guidelines 8 and 11).
 */
class Atlasmcp {

	/**
	 * The plugin's slug on WordPress.org.
	 */
	const SLUG = 'ai-workflow-automation-ai-agent-hub';

	/**
	 * The plugin's main file.
	 */
	const FILE = self::SLUG . '/' . self::SLUG . '.php';

	/**
	 * Where AtlasMCP stands on this site.
	 *
	 * @return array{status:string, can_add:bool, wporg_url:string, connect_url:string}
	 *               status: missing|installed|active. can_add: the current user
	 *               may install (missing) or activate (installed) it. connect_url:
	 *               AtlasMCP's Connections screen, where an AI app is connected.
	 */
	public static function state() {
		$promo  = TTA_Helper::get_atlasmcp_promo();
		$status = isset( $promo['status'] ) ? (string) $promo['status'] : 'missing';

		$can_add = false;
		if ( 'missing' === $status ) {
			$can_add = current_user_can( 'install_plugins' ) && current_user_can( 'activate_plugins' );
		} elseif ( 'installed' === $status ) {
			$can_add = current_user_can( 'activate_plugins' );
		}

		return array(
			'status'      => $status,
			'can_add'     => $can_add,
			'wporg_url'   => 'https://wordpress.org/plugins/' . self::SLUG . '/',
			'connect_url' => admin_url( 'admin.php?page=' . self::SLUG . '&tab=connections' ),
		);
	}

	/**
	 * Installs AtlasMCP from WordPress.org when it is missing, then activates it.
	 *
	 * @return array|\WP_Error state() after the change, or why it could not be added.
	 */
	public static function add() {
		$state = self::state();
		if ( 'active' === $state['status'] ) {
			return $state;
		}
		if ( ! $state['can_add'] ) {
			return new \WP_Error(
				'atlasvoice_cannot_add_plugin',
				__( 'Your account may not add plugins on this site. An administrator can.', 'text-to-audio' ),
				array( 'status' => 403 )
			);
		}

		if ( 'missing' === $state['status'] ) {
			$installed = self::install();
			if ( is_wp_error( $installed ) ) {
				return $installed;
			}
		}

		$activated = activate_plugin( self::FILE );
		if ( is_wp_error( $activated ) ) {
			return $activated;
		}

		return self::state();
	}

	/**
	 * Installs the plugin the way WordPress's own "Install Now" button does.
	 *
	 * @return true|\WP_Error
	 */
	private static function install() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/plugin-install.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$api = plugins_api(
			'plugin_information',
			array(
				'slug'   => self::SLUG,
				'fields' => array( 'sections' => false ),
			)
		);
		if ( is_wp_error( $api ) ) {
			return $api;
		}

		$skin     = new \WP_Ajax_Upgrader_Skin();
		$upgrader = new \Plugin_Upgrader( $skin );
		$result   = $upgrader->install( $api->download_link );

		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( is_wp_error( $skin->result ) ) {
			return $skin->result;
		}
		if ( $skin->get_errors()->has_errors() ) {
			return new \WP_Error( 'atlasvoice_plugin_not_installed', $skin->get_error_messages() );
		}
		if ( ! $result ) {
			// WordPress needs FTP details on this server and cannot ask for them here.
			return new \WP_Error(
				'atlasvoice_plugin_not_installed',
				__( 'WordPress could not write the plugin files on this server. Add AtlasMCP from Plugins › Add New Plugin.', 'text-to-audio' )
			);
		}

		return true;
	}
}
