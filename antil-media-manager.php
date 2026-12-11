<?php
/**
 * Plugin Name:       Antil Media Manager
 * Description:       Advanced Cloud Storage and Media Management for WordPress.
 * Version:           1.0.2.5
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Rajesh Antil
 * Author URI:        https://www.placementstore.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       antil-media-manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ANTILMM_VERSION', '1.0.2.5' );
define( 'ANTILMM_PLUGIN_FILE', __FILE__ );
define( 'ANTILMM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'ANTILMM_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Load core classes.
require_once ANTILMM_PLUGIN_DIR . 'includes/class-antilmm-oauth.php';
require_once ANTILMM_PLUGIN_DIR . 'includes/class-antilmm-proxy.php';
require_once ANTILMM_PLUGIN_DIR . 'includes/class-antilmm-uploader.php';
require_once ANTILMM_PLUGIN_DIR . 'includes/class-antilmm-media-hooks.php';
require_once ANTILMM_PLUGIN_DIR . 'includes/class-antilmm-admin-settings.php';
require_once ANTILMM_PLUGIN_DIR . 'includes/class-antilmm-cloud-explorer.php';
require_once ANTILMM_PLUGIN_DIR . 'includes/class-antilmm-migrator.php';

/**
 * Main Antil Media Manager Bootstrap Class.
 */
final class ANTILMM_Core {

	/** @var ANTILMM_Core|null */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return ANTILMM_Core
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		ANTILMM_OAuth::get_instance();
		ANTILMM_Proxy::get_instance();
		ANTILMM_Uploader::get_instance();
		ANTILMM_Media_Hooks::get_instance();
		ANTILMM_Admin_Settings::get_instance();
		ANTILMM_Cloud_Explorer::get_instance();
		ANTILMM_Migrator::get_instance();

		// Register universal URL formatting filter.
		add_filter( 'antilmm_format_media_url', array( $this, 'filter_format_media_url' ), 10, 3 );
	}

	/**
	 * Convert any raw Google Drive URL into a clean local proxied URL.
	 *
	 * @param string $url      Raw URL.
	 * @param int    $user_id  User ID.
	 * @param string $filename Optional filename.
	 * @return string
	 */
	public function filter_format_media_url( $url, $user_id = 0, $filename = '' ) {
		return antilmm_format_media_url( $url, $user_id, $filename );
	}
}

/**
 * Global helper to convert any Google Drive file/view/thumbnail URL or ID into a proxied URL.
 *
 * @param string $url      Google Drive URL.
 * @param int    $user_id  Owner user ID.
 * @param string $filename Optional filename.
 * @return string
 */
function antilmm_format_media_url( $url, $user_id = 0, $filename = '' ) {
	if ( empty( $url ) || ! is_string( $url ) ) {
		return '';
	}
	if ( preg_match( '#(?:drive\.google\.com/(?:file/d/|open\?id=|thumbnail\?id=)|docs\.google\.com/uc\?id=|lh3\.googleusercontent\.com/d/)([a-zA-Z0-9_-]+)#', $url, $m ) ) {
		$uid = ( $user_id > 0 ) ? absint( $user_id ) : ( get_current_user_id() ? get_current_user_id() : 1 );
		return ANTILMM_Proxy::get_proxied_url( $uid, $m[1], 0, $filename );
	}
	return $url;
}

/**
 * Activation hook: initialize cloud table, repair existing offloaded attachments, and flush rewrite rules.
 */
function antilmm_activate_plugin() {
	ANTILMM_Cloud_Explorer::create_table();
	ANTILMM_Proxy::get_instance()->register_rewrite_rules();
	ANTILMM_Admin_Settings::repair_all_offloaded_metadata();
	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'antilmm_activate_plugin' );

/**
 * Deactivation hook: flush rewrite rules cleanly.
 */
function antilmm_deactivate_plugin() {
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'antilmm_deactivate_plugin' );

// Initialize plugin.
ANTILMM_Core::get_instance();
