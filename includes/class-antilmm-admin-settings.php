<?php
/**
 * Antil Media Manager — Admin Dashboard Settings & 1-Click Metadata Repair Tool
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ANTILMM_Admin_Settings {

	/** @var ANTILMM_Admin_Settings|null */
	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_settings_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'wp_ajax_antilmm_repair_metadata', array( $this, 'ajax_repair_metadata' ) );
		add_action( 'wp_ajax_antilmm_force_refresh_token', array( $this, 'ajax_force_refresh_token' ) );
		add_action( 'wp_ajax_antilmm_purge_all_caches', array( $this, 'ajax_purge_all_caches' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( ANTILMM_PLUGIN_FILE ), array( $this, 'add_plugin_action_links' ) );

		add_action( 'admin_init', array( $this, 'maybe_clear_browser_cache_on_upload' ) );

		// Enhance WordPress Users Table with User ID column.
		add_filter( 'manage_users_columns', array( $this, 'add_user_id_column' ) );
		add_filter( 'manage_users_custom_column', array( $this, 'render_user_id_column' ), 10, 3 );
		add_filter( 'manage_users_sortable_columns', array( $this, 'sortable_user_id_column' ) );
	}

	/**
	 * Enqueue Admin Styles and Scripts properly via WordPress APIs.
	 *
	 * @param string $hook Current admin screen hook.
	 */
	public function enqueue_admin_assets( $hook ) {
		// Users table ID column inline CSS attached to core 'list-tables' handle.
		if ( 'users.php' === $hook ) {
			$users_css = '.column-antilmm_user_id { width: 70px !important; text-align: center !important; vertical-align: middle !important; } th.column-antilmm_user_id a { justify-content: center !important; }';
			wp_add_inline_style( 'list-tables', $users_css );
			return;
		}

		// Media Library stale 404 thumbnail auto-recovery script on upload.php.
		if ( 'upload.php' === $hook ) {
			wp_enqueue_script(
				'antilmm-media-recovery',
				ANTILMM_PLUGIN_URL . 'assets/js/antilmm-media-recovery.js',
				array(),
				ANTILMM_VERSION,
				array(
					'strategy'  => 'defer',
					'in_footer' => true,
				)
			);
			return;
		}

		if ( false === strpos( $hook, 'antil-media-manager' ) ) {
			return;
		}

		wp_enqueue_style(
			'antilmm-admin-style',
			ANTILMM_PLUGIN_URL . 'assets/css/antilmm-admin.css',
			array( 'dashicons' ),
			ANTILMM_VERSION
		);

		wp_enqueue_script(
			'antilmm-google-gsi',
			'https://accounts.google.com/gsi/client',
			array(),
			null, // phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- Google GSI SDK strictly forbids query version parameters.
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		wp_enqueue_script(
			'antilmm-admin-script',
			ANTILMM_PLUGIN_URL . 'assets/js/antilmm-admin.js',
			array( 'jquery' ),
			ANTILMM_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		$client_id    = (string) ANTILMM_OAuth::get_setting( 'google_client_id', '' );
		$current_page = admin_url( 'options-general.php?page=antil-media-manager' );

		wp_localize_script(
			'antilmm-admin-script',
			'antilmmAdmin',
			array(
				'nonce'       => wp_create_nonce( 'antilmm_nonce' ),
				'client_id'   => $client_id,
				'api_tab_url' => add_query_arg( 'tab', 'api', $current_page ),
				'i18n'        => array(
					'missing_client_id'   => __( 'Please enter and save your Google OAuth Client ID in the Drive API Settings tab first.', 'antil-media-manager' ),
					'gsi_loading'         => __( 'Google Identity Services script is still loading. Please check your internet connection and reload.', 'antil-media-manager' ),
					'connecting'          => __( 'Connecting...', 'antil-media-manager' ),
					'connecting_drive'    => __( 'Connecting to Google Drive...', 'antil-media-manager' ),
					'auth_failed'         => __( 'Failed to authorize Google Drive.', 'antil-media-manager' ),
					'server_auth_err'     => __( 'Server error during authorization code exchange.', 'antil-media-manager' ),
					'token_save_failed'   => __( 'Failed to save token.', 'antil-media-manager' ),
					'confirm_disconnect'  => __( 'Disconnect Google Drive from this website?', 'antil-media-manager' ),
					'copied'              => __( 'Copied!', 'antil-media-manager' ),
					'syncing_repairing'   => __( 'Syncing & Repairing...', 'antil-media-manager' ),
					'repair_done'         => __( 'Metadata repair completed successfully.', 'antil-media-manager' ),
					'repair_failed'       => __( 'Failed to repair metadata.', 'antil-media-manager' ),
					'server_comm_err'     => __( 'Server communication error. Please try again.', 'antil-media-manager' ),
					'checking_disk'       => __( 'Checking disk...', 'antil-media-manager' ),
					'check_live_space'    => __( 'Check Live Space', 'antil-media-manager' ),
					'checking_counts'     => __( 'Checking...', 'antil-media-manager' ),
					'refresh_counts'      => __( 'Refresh Counts', 'antil-media-manager' ),
					'resume_migration'    => __( 'Resume Migration', 'antil-media-manager' ),
					'paused_by_user'      => __( 'Paused by user', 'antil-media-manager' ),
					'uploading_batch'     => __( 'Uploading batch to Cloud Storage...', 'antil-media-manager' ),
					'all_saved_cloud'     => __( 'All Files Saved in Cloud', 'antil-media-manager' ),
					'migration_complete'  => __( 'Migration Complete!', 'antil-media-manager' ),
					'all_securely_stored' => __( 'All files securely stored in Google Drive', 'antil-media-manager' ),
					'select_to_delete'    => __( 'Please select files to delete.', 'antil-media-manager' ),
					'confirm_bulk_delete' => __( 'Are you sure you want to permanently delete selected files?', 'antil-media-manager' ),
				),
			)
		);
	}

	/**
	 * Add Settings link on Plugins page.
	 *
	 * @param array $links Plugin action links.
	 * @return array
	 */
	public function add_plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=antil-media-manager' ) ) . '" class="amm-plugin-action-link">' . esc_html__( 'Settings', 'antil-media-manager' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	/**
	 * Register Antil Media Manager under WordPress Settings menu & Media menu.
	 */
	public function register_admin_menu() {
		add_options_page(
			__( 'Antil Media Manager', 'antil-media-manager' ),
			__( 'Antil Media Manager', 'antil-media-manager' ),
			'manage_options',
			'antil-media-manager',
			array( $this, 'render_settings_page' )
		);

		add_media_page(
			__( 'Frontend Media', 'antil-media-manager' ),
			__( 'Frontend Media', 'antil-media-manager' ),
			'upload_files',
			'options-general.php?page=antil-media-manager&tab=explorer'
		);
	}

	/**
	 * Handle saving settings securely with nonce and capability checks.
	 */
	public function handle_settings_save() {
		if ( ! isset( $_POST['antilmm_save_settings_nonce'] ) ) {
			return;
		}

		$nonce = sanitize_text_field( wp_unslash( $_POST['antilmm_save_settings_nonce'] ) );
		if ( ! wp_verify_nonce( $nonce, 'antilmm_save_settings_action' ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$uid = get_current_user_id();

		// Connection tab preferences save.
		if ( isset( $_POST['antilmm_save_connection_action'] ) ) {
			$sync_delete = isset( $_POST['antilmm_sync_delete_to_drive'] ) ? '1' : '0';
			$fallback_og = isset( $_POST['antilmm_fallback_opengraph'] ) ? '1' : '0';

			update_option( 'antilmm_sync_delete_to_drive', $sync_delete );
			update_option( 'antilmm_fallback_opengraph', $fallback_og );

			if ( isset( $_POST['antilmm_google_drive_folder_id'] ) ) {
				$folder_id = sanitize_text_field( wp_unslash( $_POST['antilmm_google_drive_folder_id'] ) );
				if ( preg_match( '#/folders/([a-zA-Z0-9_-]+)#', $folder_id, $matches ) ) {
					$folder_id = $matches[1];
				}
				ANTILMM_OAuth::update_setting( 'google_drive_folder_id', $folder_id );
			}

			set_transient( 'antilmm_flash_notice_' . $uid, 'conn', 30 );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page' => 'antil-media-manager',
						'tab'  => 'connection',
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		// Delivery Tab: Custom File Extension Save.
		if ( isset( $_POST['antilmm_custom_image_ext'] ) ) {
			$ext = sanitize_key( wp_unslash( $_POST['antilmm_custom_image_ext'] ) );
			$ext = ltrim( $ext, '.' );
			if ( empty( $ext ) ) {
				$ext = 'webp';
			}
			update_option( 'antilmm_custom_image_ext', $ext );

			set_transient( 'antilmm_flash_notice_' . $uid, 'delivery', 30 );
			wp_safe_redirect(
				add_query_arg(
					array(
						'page' => 'antil-media-manager',
						'tab'  => 'delivery',
					),
					admin_url( 'options-general.php' )
				)
			);
			exit;
		}

		// Main API Credentials Save.
		if ( isset( $_POST['antilmm_google_client_id'] ) ) {
			$client_id = sanitize_text_field( wp_unslash( $_POST['antilmm_google_client_id'] ) );
			ANTILMM_OAuth::update_setting( 'google_client_id', $client_id );
		}

		if ( isset( $_POST['antilmm_google_client_secret'] ) ) {
			$client_secret = sanitize_text_field( wp_unslash( $_POST['antilmm_google_client_secret'] ) );
			ANTILMM_OAuth::update_setting( 'google_client_secret', $client_secret );
		}

		if ( isset( $_POST['antilmm_google_drive_folder_id'] ) ) {
			$folder_id = sanitize_text_field( wp_unslash( $_POST['antilmm_google_drive_folder_id'] ) );
			if ( preg_match( '#/folders/([a-zA-Z0-9_-]+)#', $folder_id, $matches ) ) {
				$folder_id = $matches[1];
			}
			ANTILMM_OAuth::update_setting( 'google_drive_folder_id', $folder_id );
		}

		set_transient( 'antilmm_flash_notice_' . $uid, 'main', 30 );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'antil-media-manager',
					'tab'  => 'api',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	/**
	 * Scan and repair all offloaded WordPress media attachments.
	 *
	 * @return int Number of repaired attachments.
	 */
	public static function repair_all_offloaded_metadata() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$post_ids = $wpdb->get_col(
			"SELECT DISTINCT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_antilmm_drive_file_id' AND meta_value != ''"
		);

		if ( empty( $post_ids ) ) {
			return 0;
		}

		$repaired = 0;

		foreach ( $post_ids as $attachment_id ) {
			$attachment_id = absint( $attachment_id );
			$drive_id      = get_post_meta( $attachment_id, '_antilmm_drive_file_id', true );
			if ( empty( $drive_id ) ) {
				continue;
			}

			$current_meta = wp_get_attachment_metadata( $attachment_id );
			if ( ! is_array( $current_meta ) ) {
				$current_meta = array();
			}

			$mime_type    = get_post_mime_type( $attachment_id );
			$is_image     = ( 0 === strpos( (string) $mime_type, 'image/' ) );
			$needs_update = false;

			if ( empty( $current_meta['width'] ) || empty( $current_meta['height'] ) ) {
				if ( $is_image ) {
					$current_meta['width']  = 1200;
					$current_meta['height'] = 800;
					$needs_update           = true;
				}
			}

			if ( empty( $current_meta['file'] ) ) {
				$orig_file = get_post_meta( $attachment_id, '_wp_attached_file', true );
				if ( ! empty( $orig_file ) ) {
					$current_meta['file'] = $orig_file;
					$needs_update         = true;
				} else {
					$post = get_post( $attachment_id );
					if ( $post && ! empty( $post->post_name ) ) {
						$ext                  = $is_image ? 'webp' : 'bin';
						$clean_path           = gmdate( 'Y/m' ) . '/' . sanitize_file_name( $post->post_name ) . '.' . $ext;
						$current_meta['file'] = $clean_path;
						update_post_meta( $attachment_id, '_wp_attached_file', $clean_path );
						$needs_update = true;
					}
				}
			}

			if ( empty( $current_meta['filesize'] ) ) {
				$drive_bytes = get_post_meta( $attachment_id, '_antilmm_filesize', true );
				if ( ! empty( $drive_bytes ) ) {
					$current_meta['filesize'] = absint( $drive_bytes );
					$needs_update             = true;
				}
			}

			if ( $needs_update ) {
				wp_update_attachment_metadata( $attachment_id, $current_meta );
				$repaired++;
			}
		}

		return $repaired;
	}

	/**
	 * AJAX handler for repairing metadata.
	 */
	public function ajax_repair_metadata() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		$count = self::repair_all_offloaded_metadata();

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: Number of repaired cloud media items */
					__( 'Success! Repaired & synchronized metadata for %d cloud media items.', 'antil-media-manager' ),
					$count
				),
				'count'   => $count,
			)
		);
	}

	/**
	 * AJAX handler for manually force refreshing Google OAuth access token.
	 */
	public function ajax_force_refresh_token() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized access.', 'antil-media-manager' ) ) );
		}

		$user_id = get_current_user_id();
		$token   = ANTILMM_OAuth::get_valid_access_token( $user_id, true );

		if ( is_wp_error( $token ) ) {
			wp_send_json_error(
				array(
					'message' => $token->get_error_message(),
				)
			);
		}

		$info = ANTILMM_OAuth::get_google_account_info( $user_id, true );

		wp_send_json_success(
			array(
				'message'           => __( 'Connection refreshed successfully! Your website link to Google Drive is active.', 'antil-media-manager' ),
				'remaining_seconds' => 3600,
				'updated_time'      => current_time( 'mysql' ),
				'account'           => $info,
			)
		);
	}

	/**
	 * Purge WordPress object caches and supported page cache plugins via standard hooks.
	 */
	public static function purge_all_caches() {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}

		if ( class_exists( 'Nginx_Helper' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party Nginx Helper plugin action.
			do_action( 'rt_nginx_helper_purge_all' );
		}

		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}

		if ( class_exists( 'LiteSpeed_Cache_API' ) && method_exists( 'LiteSpeed_Cache_API', 'purge_all' ) ) {
			\LiteSpeed_Cache_API::purge_all();
		}

		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}

		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}

		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			\autoptimizeCache::clearall();
		}

		if ( class_exists( 'Cache_Enabler' ) && method_exists( 'Cache_Enabler', 'clear_total_cache' ) ) {
			\Cache_Enabler::clear_total_cache();
		}

		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}

		if ( class_exists( 'WP_Optimize' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party WP-Optimize plugin action.
			do_action( 'wpo_cache_flush' );
		}
	}

	/**
	 * AJAX handler for purging all caches and refreshing media state.
	 */
	public function ajax_purge_all_caches() {
		check_ajax_referer( 'antilmm_nonce', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		if ( ! headers_sent() ) {
			header( 'Clear-Site-Data: "cache"' );
		}

		self::purge_all_caches();
		self::repair_all_offloaded_metadata();

		wp_send_json_success(
			array(
				'message' => __( 'All caches cleared and media library refreshed successfully!', 'antil-media-manager' ),
			)
		);
	}

	/**
	 * Clear browser cache when user visits upload.php with nonce-verified purge flag.
	 */
	public function maybe_clear_browser_cache_on_upload() {
		global $pagenow;
		if ( 'upload.php' !== $pagenow || headers_sent() || ! current_user_can( 'upload_files' ) ) {
			return;
		}
		if ( isset( $_GET['antilmm_purge'], $_GET['_wpnonce'] ) &&
			wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'antilmm_purge_cache' ) ) {
			header( 'Clear-Site-Data: "cache"' );
		}
	}

	/**
	 * Render common developer & support footer card.
	 */
	public function render_developer_card() {
		?>
		<div class="amm-sidebar-dark">
			<div class="amm-dev-title">
				<span class="amm-section-icon"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#3b82f6" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"></path><path d="m12 15-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"></path></svg></span> Antil Media Manager
			</div>
			<p class="amm-dev-desc">
				<?php esc_html_e( 'Developed with ❤️ by Rajesh Antil. Designed for high performance, zero disk usage, and 100% Google Drive cloud integration.', 'antil-media-manager' ); ?>
			</p>
			<div class="amm-dev-footer">
				<span><?php esc_html_e( 'Version:', 'antil-media-manager' ); ?> <strong>v<?php echo esc_html( ANTILMM_VERSION ); ?></strong></span>
				<span><?php esc_html_e( 'Status:', 'antil-media-manager' ); ?> <strong><?php esc_html_e( 'Operational', 'antil-media-manager' ); ?></strong></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Render Antil Media Manager Admin Page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$client_id     = ANTILMM_OAuth::get_setting( 'google_client_id' );
		$client_secret = ANTILMM_OAuth::get_setting( 'google_client_secret' );
		$folder_id     = ANTILMM_OAuth::get_setting( 'google_drive_folder_id' );
		$sync_delete   = get_option( 'antilmm_sync_delete_to_drive', '1' );
		$fallback_og   = get_option( 'antilmm_fallback_opengraph', '1' );
		$is_connected  = ANTILMM_OAuth::is_connected( get_current_user_id() );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_offloaded = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta} WHERE meta_key = '_antilmm_drive_file_id' AND meta_value != ''"
		);

		$site_origin  = home_url();
		$redirect_uri = admin_url( 'options-general.php?page=antil-media-manager' );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation tab selection, strictly allowlisted below.
		$requested_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'connection';
		if ( 'settings' === $requested_tab ) {
			$requested_tab = 'api';
		}
		$allowed_tabs = array( 'connection', 'api', 'explorer', 'delivery', 'sync', 'migration' );
		$active_tab   = in_array( $requested_tab, $allowed_tabs, true ) ? $requested_tab : 'connection';
		$current_page = admin_url( 'options-general.php?page=antil-media-manager' );

		$flash_key    = 'antilmm_flash_notice_' . get_current_user_id();
		$flash_notice = get_transient( $flash_key );
		if ( false !== $flash_notice && function_exists( 'add_settings_error' ) ) {
			delete_transient( $flash_key );
			if ( 'delivery' === $flash_notice ) {
				add_settings_error( 'antilmm_messages', 'antilmm_saved', __( 'Media Delivery settings saved successfully.', 'antil-media-manager' ), 'updated' );
			} elseif ( 'conn' === $flash_notice ) {
				add_settings_error( 'antilmm_messages', 'antilmm_saved', __( 'Drive Connection preferences saved successfully.', 'antil-media-manager' ), 'updated' );
			} elseif ( 'main' === $flash_notice ) {
				add_settings_error( 'antilmm_messages', 'antilmm_saved', __( 'Drive API settings saved successfully.', 'antil-media-manager' ), 'updated' );
			}
		}
		?>
		<div class="wrap amm-wrap">

			<div class="amm-header">
				<div class="amm-header-left">
					<div class="amm-logo-box">
						<svg width="26" height="26" viewBox="0 0 24 24" fill="currentColor"><path d="M19.35 10.04C18.67 6.59 15.64 4 12 4 9.11 4 6.6 5.64 5.35 8.04 2.34 8.36 0 10.91 0 14c0 3.31 2.69 6 6 6h13c2.76 0 5-2.24 5-5 0-2.64-2.05-4.78-4.65-4.96z"/></svg>
					</div>
					<div>
						<h1 class="amm-header-title">
							<?php esc_html_e( 'Antil Media Manager', 'antil-media-manager' ); ?>
							<span class="amm-version-badge">v<?php echo esc_html( ANTILMM_VERSION ); ?></span>
						</h1>
						<p class="amm-header-desc">
							<?php esc_html_e( 'Advanced Cloud Storage & Media Management for WordPress.', 'antil-media-manager' ); ?>
						</p>
					</div>
				</div>
				<div>
					<?php if ( $is_connected ) : ?>
						<span class="amm-status-badge amm-status-connected">
							<span class="amm-status-dot"></span>
							<?php esc_html_e( 'Google Drive Connected', 'antil-media-manager' ); ?>
						</span>
					<?php else : ?>
						<span class="amm-status-badge amm-status-disconnected">
							<span class="amm-status-dot"></span>
							<?php esc_html_e( 'Google Drive Disconnected', 'antil-media-manager' ); ?>
						</span>
					<?php endif; ?>
				</div>
			</div>

			<hr class="wp-header-end" />

			<?php
			if ( function_exists( 'settings_errors' ) ) {
				settings_errors( 'antilmm_messages' );
			}
			?>

			<div class="amm-nav-tabs">
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'connection', $current_page ) ); ?>"
				   class="amm-nav-tab <?php echo 'connection' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-cloud"></span> <?php esc_html_e( 'Drive Connection Settings', 'antil-media-manager' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'api', $current_page ) ); ?>"
				   class="amm-nav-tab <?php echo 'api' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-admin-generic"></span> <?php esc_html_e( 'Drive API Settings', 'antil-media-manager' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'explorer', $current_page ) ); ?>"
				   class="amm-nav-tab <?php echo 'explorer' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-admin-media"></span> <?php esc_html_e( 'Frontend Media', 'antil-media-manager' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'delivery', $current_page ) ); ?>"
				   class="amm-nav-tab <?php echo 'delivery' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-admin-links"></span> <?php esc_html_e( 'URL Delivery Settings', 'antil-media-manager' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'sync', $current_page ) ); ?>"
				   class="amm-nav-tab <?php echo 'sync' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-update"></span> <?php esc_html_e( 'Metadata & SEO Sync', 'antil-media-manager' ); ?>
				</a>
				<a href="<?php echo esc_url( add_query_arg( 'tab', 'migration', $current_page ) ); ?>"
				   class="amm-nav-tab <?php echo 'migration' === $active_tab ? 'active' : ''; ?>">
					<span class="dashicons dashicons-database-export"></span> <?php esc_html_e( 'Bulk Media Migration', 'antil-media-manager' ); ?>
				</a>
			</div>

			<?php if ( 'connection' === $active_tab ) : ?>
				<?php
				$user_id       = get_current_user_id();
				$acc_info      = $is_connected ? ANTILMM_OAuth::get_google_account_info( $user_id, true ) : false;
				$user_name     = ! empty( $acc_info['name'] ) ? $acc_info['name'] : '';
				$user_email    = ! empty( $acc_info['email'] ) ? $acc_info['email'] : '';
				$quota_limit   = ! empty( $acc_info['quota_limit'] ) ? (float) $acc_info['quota_limit'] : 0;
				$quota_usage   = ! empty( $acc_info['quota_usage'] ) ? (float) $acc_info['quota_usage'] : 0;
				$quota_percent = $quota_limit > 0 ? min( 100, round( ( $quota_usage / $quota_limit ) * 100, 1 ) ) : 0;
				$free_space    = max( 0, $quota_limit - $quota_usage );

				$bar_color = '#10b981';
				if ( $quota_percent >= 90 ) {
					$bar_color = '#ef4444';
				} elseif ( $quota_percent >= 70 ) {
					$bar_color = '#f59e0b';
				}

				$folder_id = ANTILMM_OAuth::get_setting( 'google_drive_folder_id', '' );
				?>
				<div class="amm-grid-layout">
					<div class="amm-grid-col-main">
						<div class="amm-card">
							<div class="amm-card-header">
								<div class="amm-card-header-left">
									<span class="amm-card-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/></svg></span>
									<div>
										<h2 class="amm-card-title"><?php esc_html_e( 'Google Drive Connection', 'antil-media-manager' ); ?></h2>
										<p class="amm-card-subtitle"><?php esc_html_e( 'Connect your personal or business Google Drive account to power your WordPress media library with unlimited cloud storage.', 'antil-media-manager' ); ?></p>
									</div>
								</div>
							</div>

							<div class="amm-status-callout <?php echo $is_connected ? 'amm-status-callout-connected' : 'amm-status-callout-disconnected'; ?>">
								<div class="amm-status-callout-row">
									<div>
										<div class="amm-callout-label <?php echo $is_connected ? 'amm-callout-connected-label' : 'amm-callout-disconnected-label'; ?>">
											<?php esc_html_e( 'Connection Status', 'antil-media-manager' ); ?>
										</div>
										<div class="amm-callout-status-text <?php echo $is_connected ? 'amm-callout-connected-text' : 'amm-callout-disconnected-text'; ?>">
											<span class="amm-callout-dot <?php echo $is_connected ? 'amm-dot-green' : 'amm-dot-gray'; ?>"></span>
											<?php echo $is_connected ? esc_html__( 'Active — Google Drive Connected', 'antil-media-manager' ) : esc_html__( 'Not Connected — Setup Required', 'antil-media-manager' ); ?>
										</div>
									</div>
									<div class="amm-callout-actions">
										<button type="button" id="ammConnectDriveBtn" class="amm-btn amm-btn-primary">
											<span class="amm-btn-slide">
												<span class="amm-btn-label">
													<span class="amm-btn-google-badge">
														<svg width="13" height="13" viewBox="0 0 24 24">
															<path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
															<path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
															<path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z" fill="#FBBC05"/>
															<path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z" fill="#EA4335"/>
														</svg>
													</span>
													<span><?php echo $is_connected ? esc_html__( 'Connect / Reconnect', 'antil-media-manager' ) : esc_html__( 'Connect Google Drive', 'antil-media-manager' ); ?></span>
												</span>
												<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
													<span class="amm-btn-google-badge">
														<svg width="13" height="13" viewBox="0 0 24 24">
															<path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
															<path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
															<path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z" fill="#FBBC05"/>
															<path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z" fill="#EA4335"/>
														</svg>
													</span>
													<span><?php echo $is_connected ? esc_html__( 'Connect / Reconnect', 'antil-media-manager' ) : esc_html__( 'Connect Google Drive', 'antil-media-manager' ); ?></span>
												</span>
											</span>
										</button>
										<?php if ( $is_connected ) : ?>
											<button type="button" id="ammDisconnectDriveBtn" class="amm-btn amm-btn-danger">
												<span class="amm-btn-slide">
													<span class="amm-btn-label">
														<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M18.36 6.64a9 9 0 1 1-12.73 0"></path><line x1="12" y1="2" x2="12" y2="12"></line></svg>
														<span><?php esc_html_e( 'Disconnect', 'antil-media-manager' ); ?></span>
													</span>
													<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
														<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M18.36 6.64a9 9 0 1 1-12.73 0"></path><line x1="12" y1="2" x2="12" y2="12"></line></svg>
														<span><?php esc_html_e( 'Disconnect', 'antil-media-manager' ); ?></span>
													</span>
												</span>
											</button>
										<?php endif; ?>
									</div>
								</div>

								<?php if ( $is_connected ) : ?>
									<div style="margin-top: 18px; border-top: 1px solid var(--amm-border); padding-top: 14px;">
										<table class="amm-account-detail-table" style="background: transparent;">
											<tbody>
												<tr>
													<th style="padding: 8px 0; color: #475569; width: 180px;"><?php esc_html_e( 'Connected Email:', 'antil-media-manager' ); ?></th>
													<td id="ammAccountEmailAddress" style="padding: 8px 0; font-weight: 700; color: #2563eb; font-size: 14.5px;">
														<?php echo esc_html( ! empty( $user_email ) ? $user_email : __( 'Active Google Account', 'antil-media-manager' ) ); ?>
													</td>
												</tr>
												<tr>
													<th style="padding: 8px 0; color: #475569; width: 180px;"><?php esc_html_e( 'Account Name:', 'antil-media-manager' ); ?></th>
													<td id="ammAccountDisplayName" style="padding: 8px 0; font-weight: 600; color: #0f172a;">
														<?php echo esc_html( ! empty( $user_name ) ? $user_name : __( 'Google Account User', 'antil-media-manager' ) ); ?>
													</td>
												</tr>
												<tr>
													<th style="padding: 8px 0; color: #475569; width: 180px;"><?php esc_html_e( 'Connection State:', 'antil-media-manager' ); ?></th>
													<td style="padding: 8px 0;">
														<span class="amm-status-badge amm-status-connected" style="font-size: 12px; padding: 3px 10px; display: inline-flex; align-items: center; gap: 6px;"><span class="amm-status-dot"></span> <?php esc_html_e( 'Online & Ready for Uploads', 'antil-media-manager' ); ?></span>
													</td>
												</tr>
											</tbody>
										</table>
									</div>
								<?php endif; ?>

								<?php if ( empty( $client_id ) ) : ?>
									<div class="amm-warning-box">
										<span>⚠️</span>
										<span>
											<?php
											printf(
												wp_kses_post(
													/* translators: %s: Settings URL for Drive API Settings tab */
													__( 'Google OAuth Client ID is required before connecting. Please configure your Client ID in the <a href="%s" class="amm-warning-link">Drive API Settings</a> tab.', 'antil-media-manager' )
												),
												esc_url( add_query_arg( 'tab', 'api', $current_page ) )
											);
											?>
										</span>
									</div>
								<?php endif; ?>
							</div>

							<?php if ( $is_connected ) : ?>
								<div class="amm-storage-section" style="margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--amm-border-light);">
									<div class="amm-card-header">
										<div class="amm-card-header-left">
											<span class="amm-card-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg></span>
											<div>
												<h2 class="amm-card-title"><?php esc_html_e( 'Google Drive Storage Quota', 'antil-media-manager' ); ?></h2>
												<p class="amm-card-subtitle"><?php esc_html_e( 'Live disk usage and cloud capacity directly from your Google Drive account.', 'antil-media-manager' ); ?></p>
											</div>
										</div>
										<div>
											<span class="amm-stat-label" style="font-size:13px; font-weight:700; color:<?php echo esc_attr( $bar_color ); ?>;">
												<?php echo esc_html( $quota_percent ); ?>% <?php esc_html_e( 'USED', 'antil-media-manager' ); ?>
											</span>
										</div>
									</div>

									<div class="amm-storage-bar-wrap">
										<div class="amm-storage-progress-bg">
											<div class="amm-storage-progress-fill" style="width: <?php echo esc_attr( $quota_percent ); ?>%; background-color: <?php echo esc_attr( $bar_color ); ?>;"></div>
										</div>
									</div>

									<div class="amm-storage-stats-grid">
										<div class="amm-storage-stat-card">
											<div class="amm-storage-stat-label"><?php esc_html_e( 'TOTAL STORAGE LIMIT', 'antil-media-manager' ); ?></div>
											<div class="amm-storage-stat-val"><?php echo esc_html( size_format( $quota_limit, 2 ) ); ?></div>
										</div>
										<div class="amm-storage-stat-card">
											<div class="amm-storage-stat-label"><?php esc_html_e( 'TOTAL SPACE USED', 'antil-media-manager' ); ?></div>
											<div class="amm-storage-stat-val"><?php echo esc_html( size_format( $quota_usage, 2 ) ); ?></div>
										</div>
										<div class="amm-storage-stat-card">
											<div class="amm-storage-stat-label"><?php esc_html_e( 'FREE SPACE REMAINING', 'antil-media-manager' ); ?></div>
											<div class="amm-storage-stat-val"><?php echo esc_html( size_format( $free_space, 2 ) ); ?></div>
										</div>
									</div>

									<div style="margin-top: 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 10px;">
										<p style="margin: 0; font-size: 12px; color: var(--amm-muted);">
											<em>* <?php esc_html_e( 'Google Drive storage is shared across Google Drive, Gmail, and Google Photos.', 'antil-media-manager' ); ?></em>
										</p>
										<a href="https://drive.google.com" target="_blank" rel="noopener noreferrer" class="amm-btn" style="background:#ffffff; color:var(--amm-dark); border:1px solid var(--amm-border); font-size:12.5px; font-weight:600; padding:6px 14px; text-decoration:none; border-radius:var(--amm-radius-sm);">
											<?php esc_html_e( 'Open Google Drive ↗', 'antil-media-manager' ); ?>
										</a>
									</div>
								</div>
							<?php endif; ?>

							<div class="amm-benefits-section" style="margin-top: 20px; padding-top: 20px; border-top: 1px solid var(--amm-border-light);">
								<h3 class="amm-features-title"><?php esc_html_e( 'Why Connect Google Drive?', 'antil-media-manager' ); ?></h3>
								<div class="amm-features-list">
									<div class="amm-feature-row">
										<span class="amm-feature-check">✓</span>
										<div class="amm-feature-text">
											<strong><?php esc_html_e( 'Zero Hosting Storage Used:', 'antil-media-manager' ); ?></strong>
											<span><?php esc_html_e( 'All your uploaded photos, documents, and media files are stored safely in your Google Drive instead of filling up your web server disk.', 'antil-media-manager' ); ?></span>
										</div>
									</div>
									<div class="amm-feature-row">
										<span class="amm-feature-check">✓</span>
										<div class="amm-feature-text">
											<strong><?php esc_html_e( 'Faster Website Speed:', 'antil-media-manager' ); ?></strong>
											<span><?php esc_html_e( 'Keeps your hosting server lightweight and prevents your website from slowing down as your media library grows.', 'antil-media-manager' ); ?></span>
										</div>
									</div>
									<div class="amm-feature-row">
										<span class="amm-feature-check">✓</span>
										<div class="amm-feature-text">
											<strong><?php esc_html_e( '100% Data Ownership & Safety:', 'antil-media-manager' ); ?></strong>
											<span><?php esc_html_e( 'All files remain securely inside your own Google account — you have complete privacy and control over your assets.', 'antil-media-manager' ); ?></span>
										</div>
									</div>
								</div>
							</div>

							<div class="amm-form-section">
								<h3 class="amm-form-section-title">
									<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg></span> <?php esc_html_e( 'Media & Sync Preferences', 'antil-media-manager' ); ?>
								</h3>

								<form method="post" action="">
									<?php wp_nonce_field( 'antilmm_save_settings_action', 'antilmm_save_settings_nonce' ); ?>
									<input type="hidden" name="antilmm_save_connection_action" value="1" />

									<div class="amm-folder-config-card" style="background: #ffffff; border: none; padding: 0 0 16px 0; margin-bottom: 22px;">
										<div style="display: flex; align-items: center; gap: 10px; margin-bottom: 14px;">
											<span style="display: inline-flex; align-items: center; justify-content: center; width: 30px; height: 30px; background: #eff6ff; border-radius: 6px; color: #2563eb;">
												<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
											</span>
											<div>
												<h4 style="margin: 0; font-size: 14px; font-weight: 700; color: #0f172a;"><?php esc_html_e( 'Target Google Drive Folder Settings', 'antil-media-manager' ); ?></h4>
												<p style="margin: 2px 0 0; font-size: 12px; color: #64748b;"><?php esc_html_e( 'Specify the cloud folder in your Google Drive where all uploaded media files will be saved.', 'antil-media-manager' ); ?></p>
											</div>
										</div>

										<table class="form-table amm-form-table" style="margin: 0;">
											<tr>
												<th scope="row" style="width: 190px; padding: 8px 10px 8px 0; font-size: 13px; font-weight: 600; color: #334155;">
													<label for="antilmm_google_drive_folder_id"><?php esc_html_e( 'Google Drive Folder ID', 'antil-media-manager' ); ?></label>
												</th>
												<td style="padding: 8px 0;">
													<input type="text" id="antilmm_google_drive_folder_id" name="antilmm_google_drive_folder_id" value="<?php echo esc_attr( $folder_id ); ?>" class="large-text amm-form-input" placeholder="1Ugq-TXjzbqzu-Hb5uGKCiVNL2MRRxkr-" style="max-width: 520px; font-family: monospace; font-size: 13px;" />
													<p class="description" style="margin-top: 6px; font-size: 12px; color: #64748b; line-height: 1.5;">
														<?php esc_html_e( 'Paste your Google Drive Folder ID or full folder link (it will auto-extract). Leave empty for Root Drive.', 'antil-media-manager' ); ?>
													</p>
												</td>
											</tr>
										</table>
									</div>

									<div class="amm-checkbox-group">
										<div class="amm-checkbox-card" style="background: #ffffff; border: none; padding: 8px 0;">
											<label class="amm-checkbox-label">
												<input type="checkbox" name="antilmm_sync_delete_to_drive" value="1" <?php checked( '1', $sync_delete ); ?> class="amm-checkbox-input" />
												<div>
													<div class="amm-checkbox-title"><?php esc_html_e( 'Cloud Sync & Trash', 'antil-media-manager' ); ?></div>
													<div class="amm-checkbox-desc"><?php esc_html_e( 'Delete file from Google Drive when deleted from WordPress Media Library', 'antil-media-manager' ); ?></div>
												</div>
											</label>
										</div>

										<div class="amm-checkbox-card" style="background: #ffffff; border: none; padding: 8px 0;">
											<label class="amm-checkbox-label">
												<input type="checkbox" name="antilmm_fallback_opengraph" value="1" <?php checked( '1', $fallback_og ); ?> class="amm-checkbox-input" />
												<div>
													<div class="amm-checkbox-title"><?php esc_html_e( 'Social Media Link Previews', 'antil-media-manager' ); ?></div>
													<div class="amm-checkbox-desc"><?php esc_html_e( 'Automatically show high-quality image previews when sharing links on WhatsApp, Facebook, and Twitter.', 'antil-media-manager' ); ?></div>
												</div>
											</label>
										</div>
									</div>

									<button type="submit" class="amm-btn amm-btn-primary">
										<span class="amm-btn-slide">
											<span class="amm-btn-label">
												<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
												<span><?php esc_html_e( 'Save Settings', 'antil-media-manager' ); ?></span>
											</span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
												<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
												<span><?php esc_html_e( 'Save Settings', 'antil-media-manager' ); ?></span>
											</span>
										</span>
									</button>
								</form>
							</div>
						</div>
					</div>

					<div class="amm-grid-col-sidebar">
						<div class="amm-sidebar-card">
							<h3 class="amm-sidebar-title">
								<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="16" x2="12" y2="12"></line><line x1="12" y1="8" x2="12.01" y2="8"></line></svg></span> <?php esc_html_e( 'How This Button Works', 'antil-media-manager' ); ?>
							</h3>
							<div class="amm-sidebar-tips-list">
								<div class="amm-sidebar-tip">
									<div class="amm-tip-title">
										<span style="color:#2563eb; font-weight:700; font-size:14px;">"Connect / Reconnect"</span>
									</div>
									<div class="amm-tip-desc" style="margin-top:6px; line-height:1.5;">
										<strong><?php esc_html_e( 'Action:', 'antil-media-manager' ); ?></strong> <?php esc_html_e( 'Opens the official Google Account sign-in popup.', 'antil-media-manager' ); ?><br />
										<strong><?php esc_html_e( 'When to use:', 'antil-media-manager' ); ?></strong> <?php esc_html_e( 'Use when connecting for the first time, re-authorizing permissions, or switching to a different Google account / drive.', 'antil-media-manager' ); ?>
									</div>
								</div>
							</div>
						</div>

						<div class="amm-sidebar-card">
							<h3 class="amm-sidebar-title">
								<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg></span> <?php esc_html_e( 'Running Out of Storage?', 'antil-media-manager' ); ?>
							</h3>
							<div class="amm-sidebar-tips-list">
								<div class="amm-sidebar-tip">
									<div class="amm-tip-title"><span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg></span> <?php esc_html_e( 'Switch Drives Anytime for Free', 'antil-media-manager' ); ?></div>
									<div class="amm-tip-desc"><?php esc_html_e( 'When your 15 GB Google Drive fills up, simply click Disconnect, then connect another Google account to get an instant 15 GB free.', 'antil-media-manager' ); ?></div>
								</div>
								<div class="amm-sidebar-tip">
									<div class="amm-tip-title"><span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg></span> <?php esc_html_e( 'Old Media Remains 100% Safe', 'antil-media-manager' ); ?></div>
									<div class="amm-tip-desc"><?php esc_html_e( 'All photos and articles previously uploaded to your older drive will continue to load and display perfectly on your website with zero broken links.', 'antil-media-manager' ); ?></div>
								</div>
							</div>
						</div>

						<?php $this->render_developer_card(); ?>
					</div>
				</div>
			</div>
			<?php return; ?>
			<?php endif; ?>

			<?php if ( 'delivery' === $active_tab ) : ?>
				<div class="amm-grid-layout">
					<div class="amm-grid-col-main">
						<div class="amm-card">
							<div class="amm-card-header">
								<div class="amm-card-header-left">
									<span class="amm-card-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4.5 16.5c-1.5 1.26-2 5-2 5s3.74-.5 5-2c.71-.84.7-2.13-.09-2.91a2.18 2.18 0 0 0-2.91-.09z"></path><path d="m12 15-3-3a22 22 0 0 1 2-3.95A12.88 12.88 0 0 1 22 2c0 2.72-.78 7.5-6 11a22.35 22.35 0 0 1-4 2z"></path><path d="M9 12H4s.55-3.03 2-4c1.62-1.08 5 0 5 0"></path><path d="M12 15v5s3.03-.55 4-2c1.08-1.62 0-5 0-5"></path></svg></span>
									<div>
										<h2 class="amm-card-title"><?php esc_html_e( 'Image URL Delivery & Extension Settings', 'antil-media-manager' ); ?></h2>
										<p class="amm-card-subtitle"><?php esc_html_e( 'Customize the file extension displayed on all offloaded image URLs across your site, Media Library, and social shares.', 'antil-media-manager' ); ?></p>
									</div>
								</div>
							</div>

							<form method="post" action="">
								<?php wp_nonce_field( 'antilmm_save_settings_action', 'antilmm_save_settings_nonce' ); ?>

								<div class="amm-form-group">
									<label for="antilmm_custom_image_ext" class="amm-form-label"><?php esc_html_e( 'Image Delivery Extension', 'antil-media-manager' ); ?></label>
									<p class="amm-form-desc"><?php esc_html_e( 'Choose the file extension displayed on all cloud-hosted media URLs across your website. Images are automatically delivered fast, index cleanly on Google, and generate crisp social media previews.', 'antil-media-manager' ); ?></p>

									<div class="amm-ext-input-row">
										<label for="antilmm_custom_image_ext" class="amm-ext-input-label"><?php esc_html_e( 'Choose / Enter Desired Extension:', 'antil-media-manager' ); ?></label>
										<div class="amm-ext-input-box">
											<span class="amm-ext-prefix">.</span>
											<input type="text"
											       id="antilmm_custom_image_ext"
											       name="antilmm_custom_image_ext"
											       value="<?php echo esc_attr( get_option( 'antilmm_custom_image_ext', 'webp' ) ); ?>"
											       placeholder="webp"
											       class="amm-ext-input" />
										</div>
									</div>

									<ul class="amm-bullet-list">
										<li><strong><?php esc_html_e( 'Recommended (Images):', 'antil-media-manager' ); ?></strong> <span class="amm-ext-pill" data-ext="webp">webp</span> (<?php esc_html_e( 'Optimized for Google Core Web Vitals & ultra-fast loading', 'antil-media-manager' ); ?>).</li>
										<li><strong><?php esc_html_e( 'Supported Images:', 'antil-media-manager' ); ?></strong> <span class="amm-ext-pill" data-ext="webp">webp</span> <span class="amm-ext-pill" data-ext="png">png</span> <span class="amm-ext-pill" data-ext="jpg">jpg</span> <span class="amm-ext-pill" data-ext="jpeg">jpeg</span> <span class="amm-ext-pill" data-ext="avif">avif</span> <span class="amm-ext-pill" data-ext="gif">gif</span></li>
										<li><strong><?php esc_html_e( 'Documents & Archives:', 'antil-media-manager' ); ?></strong> <span class="amm-ext-pill amm-ext-pill-doc" data-ext="pdf">pdf</span> <span class="amm-ext-pill amm-ext-pill-doc" data-ext="docx">docx</span> <span class="amm-ext-pill amm-ext-pill-doc" data-ext="xlsx">xlsx</span> <span class="amm-ext-pill amm-ext-pill-doc" data-ext="zip">zip</span> (<?php esc_html_e( 'Auto-preserved original file formats', 'antil-media-manager' ); ?>).</li>
									</ul>
								</div>

								<?php
								$sample_base = '';
								$sample_ext  = get_option( 'antilmm_custom_image_ext', 'webp' );
								$sample_post = get_posts(
									array(
										'post_type'      => 'attachment',
										'post_status'    => 'inherit',
										'posts_per_page' => 1,
										// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
										'meta_query'     => array(
											array(
												'key'     => '_antilmm_drive_file_id',
												'compare' => 'EXISTS',
											),
										),
									)
								);

								if ( ! empty( $sample_post ) ) {
									$sample_url  = wp_get_attachment_url( $sample_post[0]->ID );
									$sample_base = preg_replace( '/\.[a-zA-Z0-9]+$/', '', (string) $sample_url ) . '.';
								}

								if ( empty( $sample_base ) ) {
									$cur_uid     = get_current_user_id() ? get_current_user_id() : 1;
									$sample_base = home_url( "/antilmm-media/{$cur_uid}/1SampleGoogleDriveFileId/sample-image." );
								}
								?>
								<div class="amm-preview-box">
									<div class="amm-preview-header">
										<div class="amm-preview-label">
											<span class="amm-section-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path></svg></span> <?php esc_html_e( 'Live URL Preview', 'antil-media-manager' ); ?>
										</div>
										<div class="amm-preview-actions">
											<button type="button" id="ammCopyPreviewBtn" class="amm-btn amm-btn-secondary amm-btn-sm">
												<span class="amm-btn-slide">
													<span class="amm-btn-label">
														<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
														<span><?php esc_html_e( 'Copy URL', 'antil-media-manager' ); ?></span>
													</span>
													<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
														<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
														<span><?php esc_html_e( 'Copy URL', 'antil-media-manager' ); ?></span>
													</span>
												</span>
											</button>
										</div>
									</div>
									<div class="amm-preview-content">
										<code class="amm-preview-code" id="ammLiveFullPreview"><span id="ammLiveBaseUrl"><?php echo esc_url( $sample_base ); ?></span><span id="ammLiveExtPreview" class="amm-preview-ext"><?php echo esc_html( $sample_ext ); ?></span></code>
									</div>
								</div>

								<div class="amm-form-actions">
									<button type="submit" class="amm-btn amm-btn-primary">
										<span class="amm-btn-slide">
											<span class="amm-btn-label">
												<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
												<span><?php esc_html_e( 'Save Settings', 'antil-media-manager' ); ?></span>
											</span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
												<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
												<span><?php esc_html_e( 'Save Settings', 'antil-media-manager' ); ?></span>
											</span>
										</span>
									</button>
								</div>
							</form>
						</div>
					</div>

					<div class="amm-grid-col-sidebar">
						<div class="amm-sidebar-card">
							<h3 class="amm-sidebar-title">
								<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#eab308" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"></polygon></svg></span> <?php esc_html_e( 'Speed & Server Setup Tips', 'antil-media-manager' ); ?>
							</h3>
							<div class="amm-sidebar-tips-list">
								<div class="amm-sidebar-tip">
									<div class="amm-tip-title"><?php esc_html_e( 'Apache / LiteSpeed / Shared Hosting', 'antil-media-manager' ); ?></div>
									<div class="amm-tip-desc"><?php esc_html_e( 'Works automatically out-of-the-box using standard WordPress rewrite rules.', 'antil-media-manager' ); ?></div>
								</div>
								<div class="amm-sidebar-tip">
									<div class="amm-tip-title"><?php esc_html_e( 'Custom Nginx Static Rules (Optional)', 'antil-media-manager' ); ?></div>
									<div class="amm-tip-desc">
										<?php esc_html_e( 'If your Nginx server intercepts image extensions before WordPress, add this block to your Nginx site config:', 'antil-media-manager' ); ?>
										<pre style="margin-top:6px; padding:8px; background:#0f172a; color:#e2e8f0; border-radius:6px; font-size:11px; overflow-x:auto;">location ^~ /antilmm-media/ {
    try_files $uri /index.php?$args;
}</pre>
									</div>
								</div>
							</div>
						</div>

						<?php $this->render_developer_card(); ?>
					</div>
				</div>
			</div>
			<?php return; ?>
			<?php endif; ?>

			<?php if ( 'explorer' === $active_tab ) : ?>
				<div class="amm-grid-layout">
					<div class="amm-grid-col-main">
						<?php
						if ( class_exists( 'ANTILMM_Cloud_Explorer' ) ) {
							ANTILMM_Cloud_Explorer::get_instance()->render_explorer_ui();
						}
						?>
					</div>
					<div class="amm-grid-col-sidebar">
						<?php
						if ( class_exists( 'ANTILMM_Cloud_Explorer' ) ) {
							ANTILMM_Cloud_Explorer::get_instance()->render_explorer_sidebar( $is_connected );
						}
						$this->render_developer_card();
						?>
					</div>
				</div>
			</div>
			<?php return; ?>
			<?php endif; ?>

			<?php if ( 'sync' === $active_tab ) : ?>
				<div class="amm-grid-layout">
					<div class="amm-grid-col-main">
						<div class="amm-card">
							<div class="amm-card-header">
								<div class="amm-card-header-left">
									<span class="amm-card-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12a9 9 0 0 0-9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"></path><path d="M3 3v5h5"></path><path d="M3 12a9 9 0 0 0 9 9 9.75 9.75 0 0 0 6.74-2.74L21 16"></path><path d="M16 16h5v5"></path></svg></span>
									<div>
										<h2 class="amm-card-title"><?php esc_html_e( 'Media Metadata & Social SEO Sync Tool', 'antil-media-manager' ); ?></h2>
										<p class="amm-card-subtitle"><?php esc_html_e( 'Ensure all cloud-offloaded files have accurate image dimensions, file size, and clean SEO filenames.', 'antil-media-manager' ); ?></p>
									</div>
								</div>
							</div>

							<div class="amm-stat-box">
								<div class="amm-stat-row">
									<div>
										<div class="amm-stat-label"><?php esc_html_e( 'Total Offloaded Media Items', 'antil-media-manager' ); ?></div>
										<div class="amm-stat-number">
											<span id="ammStatTotalOffload"><?php echo esc_html( number_format_i18n( $total_offloaded ) ); ?></span> <span class="amm-stat-sub"><?php esc_html_e( 'items in database', 'antil-media-manager' ); ?></span>
										</div>
									</div>
									<div>
										<button type="button" id="ammRepairMetaBtn" class="amm-btn amm-btn-primary">
											<span class="amm-btn-slide">
												<span class="amm-btn-label">
													<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
													<span><?php esc_html_e( 'Sync & Repair All Media Metadata', 'antil-media-manager' ); ?></span>
												</span>
												<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
													<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
													<span><?php esc_html_e( 'Sync & Repair All Media Metadata', 'antil-media-manager' ); ?></span>
												</span>
											</span>
										</button>
									</div>
								</div>
								<div id="ammRepairResult" class="amm-repair-result"></div>
							</div>

							<h3 class="amm-features-title"><?php esc_html_e( 'How This Tool Works:', 'antil-media-manager' ); ?></h3>
							<ul class="amm-bullet-list">
								<li><strong><?php esc_html_e( 'Image Dimensions & Sizes:', 'antil-media-manager' ); ?></strong> <?php esc_html_e( 'Automatically fixes width and height details for all images so responsive mobile layouts and thumbnails load perfectly.', 'antil-media-manager' ); ?></li>
								<li><strong><?php esc_html_e( 'Social Media Previews:', 'antil-media-manager' ); ?></strong> <?php esc_html_e( 'Ensures WhatsApp, Facebook, and Twitter instantly show large, crisp preview cards when your post links are shared.', 'antil-media-manager' ); ?></li>
								<li><strong><?php esc_html_e( '100% Safe & Non-Destructive:', 'antil-media-manager' ); ?></strong> <?php esc_html_e( 'Only repairs missing image details. Your Google Drive files, links, and website media remain completely safe and untouched.', 'antil-media-manager' ); ?></li>
							</ul>
						</div>
					</div>

					<div class="amm-grid-col-sidebar">
						<div class="amm-sidebar-card">
							<h3 class="amm-sidebar-title">
								<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 6 13.5 15.5 8.5 10.5 1 18"></polyline><polyline points="17 6 23 6 23 12"></polyline></svg></span> <?php esc_html_e( 'SEO & Social Cards Guide', 'antil-media-manager' ); ?>
							</h3>
							<div class="amm-sidebar-tips-list">
								<div class="amm-sidebar-tip">
									<div class="amm-tip-title"><?php esc_html_e( 'Faster Page Loading (Zero Layout Shift)', 'antil-media-manager' ); ?></div>
									<div class="amm-tip-desc"><?php esc_html_e( 'When image dimensions are stored correctly, browsers reserve the exact space before loading. This stops page content from jumping and improves Google SEO scores.', 'antil-media-manager' ); ?></div>
								</div>
								<div class="amm-sidebar-tip">
									<div class="amm-tip-title"><?php esc_html_e( 'Crisp WhatsApp & Social Cards', 'antil-media-manager' ); ?></div>
									<div class="amm-tip-desc"><?php esc_html_e( 'Social networks need image dimensions to show high-resolution preview banners instead of small thumbnails.', 'antil-media-manager' ); ?></div>
								</div>
							</div>
						</div>
						<?php $this->render_developer_card(); ?>
					</div>
				</div>
			</div>
			<?php return; ?>
			<?php endif; ?>

			<?php if ( 'migration' === $active_tab ) : ?>
				<?php
				if ( class_exists( 'ANTILMM_Migrator' ) ) {
					ANTILMM_Migrator::get_instance()->render_tab_ui();
				}
				?>
			</div>
			<?php return; ?>
			<?php endif; ?>

			<!-- Tab 2: Drive API Settings -->
			<div class="amm-grid-layout">
				<div class="amm-grid-col-main">
					<div class="amm-card">
						<div class="amm-card-header">
							<div class="amm-card-header-left">
								<span class="amm-card-icon"><svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg></span>
								<div>
									<h2 class="amm-card-title"><?php esc_html_e( 'API Credentials & Storage Settings', 'antil-media-manager' ); ?></h2>
								</div>
							</div>
						</div>

						<form method="post" action="">
							<?php wp_nonce_field( 'antilmm_save_settings_action', 'antilmm_save_settings_nonce' ); ?>

							<table class="form-table amm-form-table" role="presentation">
								<tr>
									<th scope="row" class="amm-form-th">
										<label for="antilmm_google_client_id"><?php esc_html_e( 'Google OAuth Client ID', 'antil-media-manager' ); ?> <span class="amm-required">*</span></label>
									</th>
									<td class="amm-form-td">
										<input type="text" id="antilmm_google_client_id" name="antilmm_google_client_id" value="<?php echo esc_attr( $client_id ); ?>" class="large-text amm-form-input" placeholder="123456789-abcdefg.apps.googleusercontent.com" required />
										<p class="description amm-form-help"><?php esc_html_e( 'Created in Google Cloud Console > APIs & Services > Credentials.', 'antil-media-manager' ); ?></p>
									</td>
								</tr>

								<tr>
									<th scope="row" class="amm-form-th">
										<label for="antilmm_google_client_secret"><?php esc_html_e( 'Google OAuth Client Secret', 'antil-media-manager' ); ?> <span class="amm-required">*</span></label>
									</th>
									<td class="amm-form-td">
										<input type="password" id="antilmm_google_client_secret" name="antilmm_google_client_secret" value="<?php echo esc_attr( $client_secret ); ?>" class="large-text amm-form-input" placeholder="GOCSPX-xxxxxx" required />
										<p class="description amm-form-help"><?php esc_html_e( 'Used for secure background connection so media uploads are never interrupted.', 'antil-media-manager' ); ?></p>
									</td>
								</tr>

								<tr>
									<td colspan="2" style="padding-top: 15px;">
										<div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 6px; padding: 12px 16px; font-size: 13px; color: #475569; display: flex; align-items: center; justify-content: space-between;">
											<span>
												📁 <strong><?php esc_html_e( 'Target Cloud Folder Settings:', 'antil-media-manager' ); ?></strong>
												<?php esc_html_e( 'Configure your Google Drive Folder ID directly on the', 'antil-media-manager' ); ?>
												<a href="<?php echo esc_url( add_query_arg( 'tab', 'connection', $current_page ) ); ?>" style="color: #2563eb; font-weight: 600; text-decoration: none;"><?php esc_html_e( 'Drive Connection Settings tab →', 'antil-media-manager' ); ?></a>
											</span>
										</div>
									</td>
								</tr>
							</table>

							<div class="amm-form-actions">
								<button type="submit" class="amm-btn amm-btn-primary">
									<span class="amm-btn-slide">
										<span class="amm-btn-label">
											<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
											<span><?php esc_html_e( 'Save Settings', 'antil-media-manager' ); ?></span>
										</span>
										<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
											<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z"></path><polyline points="17 21 17 13 7 13 7 21"></polyline><polyline points="7 3 7 8 15 8"></polyline></svg>
											<span><?php esc_html_e( 'Save Settings', 'antil-media-manager' ); ?></span>
										</span>
									</span>
								</button>
							</div>
						</form>
					</div>
				</div>

				<div class="amm-grid-col-sidebar">
					<div class="amm-sidebar-card">
						<h3 class="amm-sidebar-title">
							<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"></path><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"></path></svg></span> <?php esc_html_e( 'How to Get Google Client ID', 'antil-media-manager' ); ?>
						</h3>
						<p class="amm-sidebar-desc"><?php esc_html_e( 'Follow these 4 simple steps to connect your own Google Cloud Console project in less than 2 minutes:', 'antil-media-manager' ); ?></p>

						<div class="amm-console-btn-wrap">
							<a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener noreferrer" class="amm-btn amm-btn-primary amm-btn-block">
								<span class="amm-btn-slide">
									<span class="amm-btn-label">
										<span><?php esc_html_e( 'Open Google Cloud Console', 'antil-media-manager' ); ?></span>
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
									</span>
									<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
										<span><?php esc_html_e( 'Open Google Cloud Console', 'antil-media-manager' ); ?></span>
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
									</span>
								</span>
							</a>
						</div>

						<div class="amm-guide-steps">
							<div class="amm-guide-step">
								<div class="amm-guide-step-title">1. <?php esc_html_e( 'Enable Google Drive API', 'antil-media-manager' ); ?></div>
								<div class="amm-guide-step-desc">
									<?php esc_html_e( 'In Google Cloud, go to Enabled APIs & Services > + ENABLE APIS, search for Google Drive API and click Enable.', 'antil-media-manager' ); ?>
									<div>
										<a href="https://console.cloud.google.com/apis/library/drive.googleapis.com" target="_blank" rel="noopener noreferrer" class="amm-guide-step-link"><?php esc_html_e( 'Direct Drive API Link ↗', 'antil-media-manager' ); ?></a>
									</div>
								</div>
							</div>

							<div class="amm-guide-step">
								<div class="amm-guide-step-title">2. <?php esc_html_e( 'Configure OAuth Consent Screen', 'antil-media-manager' ); ?></div>
								<div class="amm-guide-step-desc"><?php esc_html_e( 'Choose External, enter your App Name & Email, and add this required scope:', 'antil-media-manager' ); ?></div>
								<div class="amm-copy-box">
									<input type="text" readonly value="https://www.googleapis.com/auth/drive.file" id="ammScopeUrl" class="amm-copy-input" />
									<button type="button" class="amm-btn amm-btn-secondary amm-btn-sm amm-copy-btn" data-target="ammScopeUrl">
										<span class="amm-btn-slide">
											<span class="amm-btn-label"><span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span></span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true"><span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span></span>
										</span>
									</button>
								</div>
							</div>

							<div class="amm-guide-step">
								<div class="amm-guide-step-title">3. <?php esc_html_e( 'Authorized JavaScript Origins', 'antil-media-manager' ); ?></div>
								<div class="amm-guide-step-desc"><?php esc_html_e( 'In Create OAuth client ID > Web application, add this under Authorized JavaScript origins:', 'antil-media-manager' ); ?></div>
								<div class="amm-copy-box">
									<input type="text" readonly value="<?php echo esc_url( $site_origin ); ?>" id="ammOriginUrl" class="amm-copy-input" />
									<button type="button" class="amm-btn amm-btn-secondary amm-btn-sm amm-copy-btn" data-target="ammOriginUrl">
										<span class="amm-btn-slide">
											<span class="amm-btn-label"><span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span></span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true"><span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span></span>
										</span>
									</button>
								</div>
							</div>

							<div class="amm-guide-step">
								<div class="amm-guide-step-title">4. <?php esc_html_e( 'Authorized Redirect URI', 'antil-media-manager' ); ?></div>
								<div class="amm-guide-step-desc"><?php esc_html_e( 'Add this exact URL under Authorized redirect URIs:', 'antil-media-manager' ); ?></div>
								<div class="amm-copy-box">
									<input type="text" readonly value="<?php echo esc_url( $redirect_uri ); ?>" id="ammRedirectUrl" class="amm-copy-input" />
									<button type="button" class="amm-btn amm-btn-secondary amm-btn-sm amm-copy-btn" data-target="ammRedirectUrl">
										<span class="amm-btn-slide">
											<span class="amm-btn-label"><span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span></span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true"><span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span></span>
										</span>
									</button>
								</div>
							</div>
						</div>
					</div>

					<?php $this->render_developer_card(); ?>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Add User ID column to WordPress Users table.
	 *
	 * @param array $columns Columns array.
	 * @return array
	 */
	public function add_user_id_column( $columns ) {
		$new_columns = array();
		foreach ( $columns as $key => $title ) {
			$new_columns[ $key ] = $title;
			if ( 'cb' === $key ) {
				$new_columns['antilmm_user_id'] = esc_html__( 'ID', 'antil-media-manager' );
			}
		}
		if ( ! isset( $new_columns['antilmm_user_id'] ) ) {
			$new_columns['antilmm_user_id'] = esc_html__( 'ID', 'antil-media-manager' );
		}
		return $new_columns;
	}

	/**
	 * Render User ID column in WordPress Users table.
	 *
	 * @param string $value       Column value.
	 * @param string $column_name Column key.
	 * @param int    $user_id     User ID.
	 * @return string
	 */
	public function render_user_id_column( $value, $column_name, $user_id ) {
		if ( 'antilmm_user_id' === $column_name ) {
			$edit_url = get_edit_user_link( $user_id );
			return sprintf(
				'<span class="amm-user-id-badge" style="display:inline-block; font-weight:700; color:#2271b1; background:#f0f6fc; border:1px solid #c8d7e1; padding:2px 7px; border-radius:4px; font-size:12px; font-family:monospace;"><a href="%s" style="text-decoration:none; color:inherit;" title="%s">#%d</a></span>',
				esc_url( $edit_url ),
				esc_attr__( 'Edit user profile', 'antil-media-manager' ),
				absint( $user_id )
			);
		}
		return $value;
	}

	/**
	 * Make User ID column sortable.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function sortable_user_id_column( $columns ) {
		$columns['antilmm_user_id'] = 'ID';
		return $columns;
	}
}
