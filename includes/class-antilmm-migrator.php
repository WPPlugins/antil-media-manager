<?php
/**
 * Bulk Media Cloud Migration Controller
 *
 * Handles moving existing WordPress media files to Google Drive
 * in managed batches with live UI progress, smart wildcard thumbnail
 * cleanup, and real-time hosting space savings reporting.
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ANTILMM_Migrator {

	/** @var ANTILMM_Migrator|null */
	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_antilmm_get_migration_stats', array( $this, 'ajax_get_stats' ) );
		add_action( 'wp_ajax_antilmm_process_migration_batch', array( $this, 'ajax_process_batch' ) );
		add_action( 'wp_ajax_antilmm_reset_migration_skipped', array( $this, 'ajax_reset_skipped' ) );
		add_action( 'wp_ajax_antilmm_recalculate_storage', array( $this, 'ajax_recalculate_storage' ) );
	}

	/**
	 * Get aggregate stats for media items: total, offloaded, skipped, pending.
	 *
	 * @return array
	 */
	public static function get_stats() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total = (int) $wpdb->get_var(
			"SELECT COUNT(ID) FROM {$wpdb->posts} WHERE post_type = 'attachment' AND post_status != 'trash'"
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$offloaded = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT pm.post_id)
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON (p.ID = pm.post_id)
			 WHERE p.post_type = 'attachment'
			   AND p.post_status != 'trash'
			   AND pm.meta_key = '_antilmm_drive_file_id'
			   AND pm.meta_value != ''"
		);
		$offloaded = min( $total, $offloaded );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$skipped = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT pm.post_id)
			 FROM {$wpdb->postmeta} pm
			 INNER JOIN {$wpdb->posts} p ON (p.ID = pm.post_id)
			 WHERE p.post_type = 'attachment'
			   AND p.post_status != 'trash'
			   AND pm.meta_key = '_antilmm_migration_skipped'
			   AND pm.meta_value != ''"
		);

		$pending = max( 0, $total - $offloaded - $skipped );

		return array(
			'total'     => $total,
			'offloaded' => $offloaded,
			'skipped'   => $skipped,
			'pending'   => $pending,
		);
	}

	/**
	 * Calculate total physical size of wp_upload_dir()['basedir'] (excluding plugin proxy cache).
	 *
	 * @return float
	 */
	public static function get_uploads_storage_size() {
		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) || empty( $upload_dir['basedir'] ) ) {
			return 0;
		}

		$basedir = trailingslashit( $upload_dir['basedir'] );
		if ( ! is_dir( $basedir ) ) {
			return 0;
		}

		$cache_prefix = wp_normalize_path( $basedir . ANTILMM_Proxy::CACHE_DIR );
		$total_size   = 0;

		try {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $basedir, FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( $file->isFile() ) {
					$norm = wp_normalize_path( $file->getPathname() );
					if ( 0 === strpos( $norm, $cache_prefix ) ) {
						continue;
					}
					$total_size += (float) $file->getSize();
				}
			}
		} catch ( Exception $e ) {
			return $total_size;
		}

		return $total_size;
	}

	/**
	 * Get hosting storage metrics: current size, initial size, saved size, percentage.
	 *
	 * @param bool $force_refresh Force disk scan.
	 * @return array
	 */
	public static function get_hosting_storage_stats( $force_refresh = false ) {
		$cached = get_transient( 'antilmm_hosting_storage_stats' );
		if ( false !== $cached && ! $force_refresh && is_array( $cached ) ) {
			return $cached;
		}

		$current_bytes = self::get_uploads_storage_size();
		$initial_bytes = (float) get_option( 'antilmm_initial_hosting_storage', 0 );

		if ( $initial_bytes <= 0 ) {
			$initial_bytes = $current_bytes;
			update_option( 'antilmm_initial_hosting_storage', $initial_bytes );
		}

		$saved_bytes   = max( 0, $initial_bytes - $current_bytes );
		$saved_percent = ( $initial_bytes > 0 && $saved_bytes > 0 ) ? round( ( $saved_bytes / $initial_bytes ) * 100, 1 ) : 0;

		$stats = array(
			'current_bytes'     => $current_bytes,
			'initial_bytes'     => $initial_bytes,
			'saved_bytes'       => $saved_bytes,
			'saved_percent'     => $saved_percent,
			'formatted_current' => size_format( $current_bytes, 2 ),
			'formatted_initial' => size_format( $initial_bytes, 2 ),
			'formatted_saved'   => size_format( $saved_bytes, 2 ),
		);

		set_transient( 'antilmm_hosting_storage_stats', $stats, 600 );
		return $stats;
	}

	/**
	 * AJAX: Force real-time recalculation of hosting storage.
	 */
	public function ajax_recalculate_storage() {
		check_ajax_referer( 'antilmm_nonce', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		delete_transient( 'antilmm_hosting_storage_stats' );
		$stats = self::get_hosting_storage_stats( true );
		wp_send_json_success( $stats );
	}

	/**
	 * AJAX: Get current migration stats & hosting storage metrics.
	 */
	public function ajax_get_stats() {
		check_ajax_referer( 'antilmm_nonce', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		$stats            = self::get_stats();
		$stats['storage'] = self::get_hosting_storage_stats();
		wp_send_json_success( $stats );
	}

	/**
	 * AJAX: Reset skipped / failed media items so they can be retried.
	 */
	public function ajax_reset_skipped() {
		check_ajax_referer( 'antilmm_nonce', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		delete_post_meta_by_key( '_antilmm_migration_skipped' );
		$stats            = self::get_stats();
		$stats['storage'] = self::get_hosting_storage_stats();
		wp_send_json_success(
			array(
				'message' => __( 'Incomplete files reset successfully. They will now be retried.', 'antil-media-manager' ),
				'stats'   => $stats,
			)
		);
	}

	/**
	 * AJAX: Process a batch of media attachments and migrate them to Google Drive.
	 */
	public function ajax_process_batch() {
		check_ajax_referer( 'antilmm_nonce', 'security' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		$user_id = get_current_user_id();
		if ( ! ANTILMM_OAuth::is_connected( $user_id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Cloud Storage is not connected. Please connect your account in Drive Connection Settings first.', 'antil-media-manager' ),
				)
			);
		}

		$access_token = ANTILMM_OAuth::get_valid_access_token( $user_id );
		if ( is_wp_error( $access_token ) || empty( $access_token ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Could not obtain a valid Cloud Storage connection token. Please reconnect your account.', 'antil-media-manager' ),
				)
			);
		}

		$batch_size       = isset( $_POST['batch_size'] ) ? max( 1, min( 25, absint( wp_unslash( $_POST['batch_size'] ) ) ) ) : 5;
		$delete_local_raw = isset( $_POST['delete_local'] ) ? sanitize_text_field( wp_unslash( $_POST['delete_local'] ) ) : '';
		$delete_local     = ( '1' === $delete_local_raw || 'true' === $delete_local_raw );

		$initial_bytes = (float) get_option( 'antilmm_initial_hosting_storage', 0 );
		if ( $initial_bytes <= 0 ) {
			$cur_size = self::get_uploads_storage_size();
			update_option( 'antilmm_initial_hosting_storage', $cur_size );
		}

		global $wpdb;
		$target_folder_id = (string) ANTILMM_OAuth::get_setting( 'google_drive_folder_id', '' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$attachment_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 WHERE p.post_type = 'attachment'
				   AND p.post_status != 'trash'
				   AND p.ID NOT IN (
				       SELECT post_id FROM {$wpdb->postmeta}
				       WHERE meta_key IN ('_antilmm_drive_file_id', '_antilmm_migration_skipped')
				         AND meta_value != ''
				   )
				 ORDER BY p.ID DESC
				 LIMIT %d",
				$batch_size
			)
		);

		if ( empty( $attachment_ids ) ) {
			delete_transient( 'antilmm_hosting_storage_stats' );
			$fresh_stats            = self::get_stats();
			$fresh_stats['storage'] = self::get_hosting_storage_stats( true );
			wp_send_json_success(
				array(
					'done'      => true,
					'processed' => 0,
					'items'     => array(),
					'stats'     => $fresh_stats,
					'storage'   => $fresh_stats['storage'],
				)
			);
		}

		$results = array();

		foreach ( $attachment_ids as $att_id ) {
			$att_id    = (int) $att_id;
			$file_path = get_attached_file( $att_id );

			if ( ! $file_path || ! file_exists( $file_path ) ) {
				$already_drive_id = get_post_meta( $att_id, '_antilmm_drive_file_id', true );
				if ( $already_drive_id ) {
					$results[] = array(
						'id'       => $att_id,
						'name'     => wp_basename( $file_path ? $file_path : ( 'Attachment #' . $att_id ) ),
						'size'     => '0 B',
						'status'   => 'success',
						'is_reuse' => true,
					);
					continue;
				}

				update_post_meta( $att_id, '_antilmm_migration_skipped', 'File not found on hosting server.' );
				$results[] = array(
					'id'      => $att_id,
					'name'    => $file_path ? wp_basename( $file_path ) : ( 'Attachment #' . $att_id ),
					'status'  => 'skipped',
					'message' => __( 'File not found on hosting server.', 'antil-media-manager' ),
				);
				continue;
			}

			$file_name = wp_basename( $file_path );
			$file_size = (int) filesize( $file_path );
			$file_type = wp_check_filetype( $file_path );
			$file_type = ! empty( $file_type['type'] ) ? $file_type['type'] : 'application/octet-stream';

			// 1. Check if file already exists in cloud folder to prevent duplicates.
			$existing_id   = ANTILMM_Uploader::find_file_in_drive( $file_name, $target_folder_id, $access_token );
			$already_saved = false;

			if ( ! empty( $existing_id ) ) {
				$file_id       = $existing_id;
				$already_saved = true;
			} else {
				// 2. Upload file to Google Drive.
				$upload_res = ANTILMM_Uploader::upload_file_to_drive( $file_path, $file_name, $file_type, $user_id, $access_token, $target_folder_id );

				if ( is_wp_error( $upload_res ) || empty( $upload_res ) ) {
					$err_msg = is_wp_error( $upload_res ) ? $upload_res->get_error_message() : __( 'Upload failed.', 'antil-media-manager' );
					update_post_meta( $att_id, '_antilmm_migration_skipped', $err_msg );
					$results[] = array(
						'id'      => $att_id,
						'name'    => $file_name,
						'status'  => 'error',
						'message' => $err_msg,
					);
					continue;
				}

				$file_id = $upload_res;
			}

			// 3. Update attachment postmeta.
			$proxy_url = ANTILMM_Proxy::build_proxy_url( $file_id, $file_name, $user_id );
			update_post_meta( $att_id, '_antilmm_drive_file_id', $file_id );
			update_post_meta( $att_id, '_antilmm_drive_user_id', $user_id );
			update_post_meta( $att_id, '_antilmm_drive_proxy_url', $proxy_url );
			update_post_meta( $att_id, '_antilmm_filesize', $file_size );
			delete_post_meta( $att_id, '_antilmm_migration_skipped' );

			// 4. Record in cloud explorer index table.
			if ( class_exists( 'ANTILMM_Cloud_Explorer' ) ) {
				ANTILMM_Cloud_Explorer::record_file(
					array(
						'user_id'       => $user_id,
						'attachment_id' => $att_id,
						'drive_id'      => $file_id,
						'file_name'     => $file_name,
						'file_type'     => $file_type,
						'file_size'     => $file_size,
						'proxied_url'   => $proxy_url,
						'source'        => 'library',
					)
				);
			}

			// 5. Smart Wildcard Thumbnail Cleanup: removes main file + all thumbnail variants from web hosting.
			if ( $delete_local ) {
				if ( file_exists( $file_path ) && is_file( $file_path ) ) {
					wp_delete_file( $file_path );
				}

				$info     = pathinfo( $file_path );
				$dirname  = ! empty( $info['dirname'] ) ? $info['dirname'] : '';
				$filename = ! empty( $info['filename'] ) ? $info['filename'] : '';

				if ( is_dir( $dirname ) && ! empty( $filename ) ) {
					$matches = glob( $dirname . '/' . $filename . '*' );
					if ( ! empty( $matches ) && is_array( $matches ) ) {
						foreach ( $matches as $match_file ) {
							if ( is_file( $match_file ) ) {
								wp_delete_file( $match_file );
							}
						}
					}
				}

				update_post_meta( $att_id, '_antilmm_local_deleted', 1 );
			}

			$results[] = array(
				'id'       => $att_id,
				'name'     => $file_name,
				'size'     => size_format( $file_size ),
				'status'   => 'success',
				'is_reuse' => $already_saved,
			);
		}

		delete_transient( 'antilmm_hosting_storage_stats' );
		$fresh_stats            = self::get_stats();
		$fresh_stats['storage'] = self::get_hosting_storage_stats( true );
		$is_done                = ( $fresh_stats['pending'] <= 0 );

		wp_send_json_success(
			array(
				'done'      => $is_done,
				'processed' => count( $results ),
				'items'     => $results,
				'stats'     => $fresh_stats,
				'storage'   => $fresh_stats['storage'],
			)
		);
	}

	/**
	 * Render the Bulk Media Migration Tab in Admin Settings.
	 */
	public function render_tab_ui() {
		$stats           = self::get_stats();
		$storage_stats   = self::get_hosting_storage_stats();
		$user_id         = get_current_user_id();
		$is_connected    = ANTILMM_OAuth::is_connected( $user_id );
		$is_all_migrated = ( $stats['pending'] <= 0 );
		$media_lib_url   = wp_nonce_url( admin_url( 'upload.php?antilmm_purge=1' ), 'antilmm_purge_cache' );
		?>
		<div class="amm-grid-layout" id="antilmmMigrationRoot" data-pending="<?php echo esc_attr( (int) $stats['pending'] ); ?>">

			<div class="amm-grid-col-main">
				<div class="amm-card">

					<div class="amm-card-header">
						<div class="amm-card-header-left">
							<span class="amm-card-icon">
								<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
									<path d="M4 14.899A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242"></path>
									<path d="m12 12 4 4m0 0-4 4m4-4H4"></path>
								</svg>
							</span>
							<div>
								<h2 class="amm-card-title">
									<?php esc_html_e( 'Bulk Media Cloud Migration', 'antil-media-manager' ); ?>
								</h2>
								<p class="amm-card-subtitle">
									<?php esc_html_e( 'Move your existing media files to cloud storage to free up hosting space. All images will continue loading smoothly on your website without broken links.', 'antil-media-manager' ); ?>
								</p>
							</div>
						</div>
					</div>

					<div class="amm-migration-stats-grid">

						<div class="amm-storage-stat-card" style="border-left: 3px solid #6366f1;">
							<div class="amm-storage-stat-label" style="color: #4f46e5;">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#6366f1" stroke-width="2" style="vertical-align: -2px; margin-right: 4px;"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><line x1="3" y1="9" x2="21" y2="9"></line><line x1="9" y1="21" x2="9" y2="9"></line></svg>
								<?php esc_html_e( 'Total Media Files', 'antil-media-manager' ); ?>
							</div>
							<div class="amm-storage-stat-val" style="color: #4f46e5;">
								<span id="ammStatTotal"><?php echo esc_html( number_format_i18n( $stats['total'] ) ); ?></span>
							</div>
						</div>

						<div class="amm-storage-stat-card" style="border-left: 3px solid #10b981;">
							<div class="amm-storage-stat-label" style="color: #059669;">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2" style="vertical-align: -2px; margin-right: 4px;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
								<?php esc_html_e( 'Saved in Cloud', 'antil-media-manager' ); ?>
							</div>
							<div class="amm-storage-stat-val" style="color: #059669;">
								<span id="ammStatOffloaded"><?php echo esc_html( number_format_i18n( $stats['offloaded'] ) ); ?></span>
							</div>
						</div>

						<div class="amm-storage-stat-card" style="border-left: 3px solid #2563eb;">
							<div class="amm-storage-stat-label" style="color: #2563eb;">
								<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" style="vertical-align: -2px; margin-right: 4px;"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
								<?php esc_html_e( 'Ready to Move', 'antil-media-manager' ); ?>
							</div>
							<div class="amm-storage-stat-val" style="color: #2563eb;">
								<span id="ammStatPending"><?php echo esc_html( number_format_i18n( $stats['pending'] ) ); ?></span>
							</div>
						</div>

					</div>

					<div class="amm-hosting-savings-banner" style="margin-top: 18px; padding: 16px 20px; background: linear-gradient(135deg, #f0fdf4 0%, #ecfdf5 100%); border: 1.5px solid #a7f3d0; border-radius: 10px; box-shadow: 0 1px 3px rgba(0,0,0,0.03);">
						<div style="display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 16px;">
							<div style="display: flex; align-items: center; gap: 14px;">
								<div style="display: flex; align-items: center; justify-content: center; width: 42px; height: 42px; background: #d1fae5; border-radius: 10px; color: #059669;">
									<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect><rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect><line x1="6" y1="6" x2="6.01" y2="6"></line><line x1="6" y1="18" x2="6.01" y2="18"></line></svg>
								</div>
								<div>
									<div style="font-size: 11px; text-transform: uppercase; letter-spacing: 0.05em; font-weight: 700; color: #047857;">
										<?php esc_html_e( 'Your Server Storage Cleaned', 'antil-media-manager' ); ?>
									</div>
									<div style="font-size: 19px; font-weight: 800; color: #065f46; display: flex; align-items: baseline; gap: 8px;">
										<span id="ammStorageSavedVal"><?php echo esc_html( $storage_stats['formatted_saved'] ); ?></span>
										<span id="ammStorageSavedPercent" style="font-size: 12.5px; font-weight: 700; background: #059669; color: #fff; padding: 2px 8px; border-radius: 20px;">
											<?php echo esc_html( $storage_stats['saved_percent'] ); ?>% <?php esc_html_e( 'Freed', 'antil-media-manager' ); ?>
										</span>
									</div>
									<div style="font-size: 12px; color: #047857; opacity: 0.9; margin-top: 2px;">
										<?php esc_html_e( 'Space on Server Now:', 'antil-media-manager' ); ?>
										<strong id="ammStorageCurrentVal"><?php echo esc_html( $storage_stats['formatted_current'] ); ?></strong>
										<span id="ammStorageInitialWrap" <?php echo ( $storage_stats['saved_bytes'] > 0 ) ? '' : 'style="display:none;"'; ?>>
											(<?php esc_html_e( 'Reduced from', 'antil-media-manager' ); ?> <span id="ammStorageInitialVal"><?php echo esc_html( $storage_stats['formatted_initial'] ); ?></span>)
										</span>
									</div>
								</div>
							</div>
							<div>
								<button type="button" id="ammBtnRecalculateStorage" class="button" style="display: inline-flex; align-items: center; gap: 6px; font-size: 12px; font-weight: 600; padding: 6px 14px; border-radius: 6px; background: #ffffff; border: 1px solid #6ee7b7; color: #047857; cursor: pointer; transition: all 0.2s;" title="<?php esc_attr_e( 'Scan uploads folder and refresh real disk usage', 'antil-media-manager' ); ?>">
									<svg class="amm-spin-icon" style="display:none;" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
									<span class="amm-btn-text">🔄 <?php esc_html_e( 'Check Live Space', 'antil-media-manager' ); ?></span>
								</button>
							</div>
						</div>
					</div>

					<?php
					$target_folder_id   = ANTILMM_OAuth::get_setting( 'google_drive_folder_id', '' );
					$site_name          = get_bloginfo( 'name' );
					$clean_name         = trim( str_replace( array( '®', '™', '©' ), '', $site_name ) );
					$target_folder_name = ( ! empty( $clean_name ) ? $clean_name : 'Website' ) . ' Cloud Media';
					?>
					<div style="margin-top: 16px; display: flex; align-items: center; justify-content: space-between; background: #f8fafc; border: 1px solid #e2e8f0; padding: 12px 18px; border-radius: 8px;">
						<div style="display: flex; align-items: center; gap: 10px;">
							<span style="display: inline-flex; align-items: center; justify-content: center; width: 32px; height: 32px; background: #eff6ff; border-radius: 6px; color: #2563eb;">
								<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path></svg>
							</span>
							<div>
								<div style="font-size: 13px; font-weight: 600; color: #1e293b;">
									<?php esc_html_e( 'Target Cloud Folder:', 'antil-media-manager' ); ?>
									<?php if ( ! empty( $target_folder_id ) ) : ?>
										<span style="color: #2563eb; font-weight: 700;"><?php echo esc_html( $target_folder_name ); ?></span>
									<?php else : ?>
										<span style="color: #64748b;"><?php esc_html_e( 'Main Google Drive (Root)', 'antil-media-manager' ); ?></span>
									<?php endif; ?>
								</div>
								<div style="font-size: 12px; color: #64748b; margin-top: 2px;">
									<?php if ( ! empty( $target_folder_id ) ) : ?>
										<span>Folder ID: <code style="background: #e2e8f0; padding: 1px 5px; border-radius: 3px; font-size: 11px;"><?php echo esc_html( $target_folder_id ); ?></code></span>
										<span style="color: #10b981; font-weight: 600; margin-left: 6px;">● <?php esc_html_e( 'Locked & Active', 'antil-media-manager' ); ?></span>
									<?php else : ?>
										<span><?php esc_html_e( 'No folder configured. Files will be saved in root Drive.', 'antil-media-manager' ); ?></span>
									<?php endif; ?>
								</div>
							</div>
						</div>
						<a href="<?php echo esc_url( admin_url( 'options-general.php?page=antil-media-manager&tab=connection' ) ); ?>" style="font-size: 12px; color: #2563eb; text-decoration: none; font-weight: 500;">
							<?php esc_html_e( 'Change Folder →', 'antil-media-manager' ); ?>
						</a>
					</div>

					<div class="amm-migration-controls-box" style="margin-top: 24px; padding: 18px 20px; background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px;">

						<div style="display: flex; flex-wrap: wrap; gap: 20px; align-items: center; justify-content: space-between;">

							<div style="display: flex; align-items: center; gap: 10px;">
								<label for="ammBatchSizeSelect" style="font-size: 13px; font-weight: 600; color: #334155;">
									<?php esc_html_e( 'Upload Speed:', 'antil-media-manager' ); ?>
								</label>
								<select id="ammBatchSizeSelect" style="padding: 6px 12px; border-radius: 6px; border: 1px solid #cbd5e1; font-size: 13px; background: #fff; font-weight: 500;">
									<option value="5" selected>5 <?php esc_html_e( 'files at a time (Recommended)', 'antil-media-manager' ); ?></option>
									<option value="10">10 <?php esc_html_e( 'files at a time (Faster)', 'antil-media-manager' ); ?></option>
									<option value="20">20 <?php esc_html_e( 'files at a time (Super Fast)', 'antil-media-manager' ); ?></option>
								</select>
							</div>

							<div>
								<label style="display: inline-flex; align-items: center; gap: 8px; font-size: 13px; font-weight: 600; color: #1e293b; cursor: pointer;">
									<input type="checkbox" id="ammDeleteLocalCheckbox" value="1" checked style="width: 17px; height: 17px; border-radius: 4px; border: 1.5px solid #94a3b8; cursor: pointer;">
									<span><?php esc_html_e( 'Keep Hosting 100% Free: Automatically remove media files from your web hosting once saved in Google Drive', 'antil-media-manager' ); ?></span>
								</label>
							</div>

						</div>

						<div style="display: flex; gap: 12px; align-items: center; margin-top: 20px; padding-top: 16px; border-top: 1px solid #e2e8f0;">

							<button type="button" id="ammStartMigrateBtn" class="amm-btn amm-btn-primary" <?php echo ( ! $is_connected || $is_all_migrated ) ? 'disabled' : ''; ?>>
								<span class="amm-btn-slide">
									<span class="amm-btn-label">
										<?php if ( $is_all_migrated ) : ?>
											<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
											<span><?php esc_html_e( 'All Files Saved in Cloud', 'antil-media-manager' ); ?></span>
										<?php else : ?>
											<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
											<span><?php esc_html_e( 'Start Cloud Migration', 'antil-media-manager' ); ?></span>
										<?php endif; ?>
									</span>
									<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
										<?php if ( $is_all_migrated ) : ?>
											<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2.5"><polyline points="20 6 9 17 4 12"></polyline></svg>
											<span><?php esc_html_e( 'All Files Saved in Cloud', 'antil-media-manager' ); ?></span>
										<?php else : ?>
											<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
											<span><?php esc_html_e( 'Start Cloud Migration', 'antil-media-manager' ); ?></span>
										<?php endif; ?>
									</span>
								</span>
							</button>

							<button type="button" id="ammPauseMigrateBtn" class="amm-btn amm-btn-secondary amm-btn-hidden">
								<span class="amm-btn-slide">
									<span class="amm-btn-label">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="6" y="4" width="4" height="16"></rect><rect x="14" y="4" width="4" height="16"></rect></svg>
										<span><?php esc_html_e( 'Pause Migration', 'antil-media-manager' ); ?></span>
									</span>
									<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
										<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="6" y="4" width="4" height="16"></rect><rect x="14" y="4" width="4" height="16"></rect></svg>
										<span><?php esc_html_e( 'Pause Migration', 'antil-media-manager' ); ?></span>
									</span>
								</span>
							</button>

							<button type="button" id="ammRefreshStatsBtn" class="amm-btn amm-btn-secondary" title="<?php esc_attr_e( 'Refresh Counts', 'antil-media-manager' ); ?>">
								<span class="amm-btn-slide">
									<span class="amm-btn-label">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
										<span><?php esc_html_e( 'Refresh Counts', 'antil-media-manager' ); ?></span>
									</span>
									<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>
										<span><?php esc_html_e( 'Refresh Counts', 'antil-media-manager' ); ?></span>
									</span>
								</span>
							</button>

							<?php if ( $stats['skipped'] > 0 ) : ?>
							<button type="button" id="ammResetSkippedBtn" class="amm-btn amm-btn-secondary" style="border-color: #f59e0b; color: #d97706;" title="<?php esc_attr_e( 'Retry Incomplete Files', 'antil-media-manager' ); ?>">
								<span class="amm-btn-slide">
									<span class="amm-btn-label">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 4v6h6M23 20v-6h-6"/><path d="M20.49 9A9 9 0 0 0 5.64 5.64L1 10m22 4l-4.64 4.36A9 9 0 0 1 3.51 15"/></svg>
										<span><?php esc_html_e( 'Retry Incomplete Files', 'antil-media-manager' ); ?> (<?php echo esc_html( $stats['skipped'] ); ?>)</span>
									</span>
									<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 4v6h6M23 20v-6h-6"/><path d="M20.49 9A9 9 0 0 0 5.64 5.64L1 10m22 4l-4.64 4.36A9 9 0 0 1 3.51 15"/></svg>
										<span><?php esc_html_e( 'Retry Incomplete Files', 'antil-media-manager' ); ?> (<?php echo esc_html( $stats['skipped'] ); ?>)</span>
									</span>
								</span>
							</button>
							<?php endif; ?>

						</div>

					</div>

					<div id="ammProgressBox" style="margin-top: 24px; display: none;">

						<div style="display: flex; justify-content: space-between; align-items: flex-end; margin-bottom: 8px;">
							<div>
								<span id="ammProgressStatusText" style="font-size: 13.5px; font-weight: 700; color: #0f172a;">
									<?php esc_html_e( 'Ready to start...', 'antil-media-manager' ); ?>
								</span>
								<div id="ammProgressFilePill" style="margin-top: 4px; display: inline-flex; align-items: center; gap: 6px; font-size: 12px; color: #475569; background: #e2e8f0; padding: 2px 10px; border-radius: 20px;">
									<span class="amm-spin" style="display: inline-block; width: 8px; height: 8px; border-radius: 50%; border: 2px solid #2563eb; border-top-color: transparent;"></span>
									<span id="ammCurrentFileLabel"><?php esc_html_e( 'Connecting and preparing files...', 'antil-media-manager' ); ?></span>
								</div>
							</div>
							<div style="text-align: right;">
								<span id="ammProgressPercent" style="font-size: 22px; font-weight: 800; color: #2563eb;">0%</span>
								<div id="ammProgressCounter" style="font-size: 12px; color: #64748b; font-weight: 500;">
									0 / 0
								</div>
							</div>
						</div>

						<div style="width: 100%; height: 12px; background: #e2e8f0; border-radius: 8px; overflow: hidden; position: relative;">
							<div id="ammProgressBarFill" style="width: 0%; height: 100%; background: linear-gradient(90deg, #2563eb 0%, #3b82f6 50%, #10b981 100%); transition: width 0.3s cubic-bezier(0.4, 0, 0.2, 1); border-radius: 8px;"></div>
						</div>

						<div style="margin-top: 18px;">
							<div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
								<span style="font-size: 11.5px; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.5px;">
									<?php esc_html_e( 'Live Transfer Details', 'antil-media-manager' ); ?>
								</span>
								<span id="ammLogClearBtn" style="font-size: 11.5px; color: #2563eb; cursor: pointer; font-weight: 500;">
									<?php esc_html_e( 'Clear Details', 'antil-media-manager' ); ?>
								</span>
							</div>
							<div id="ammLogConsole" style="background: #0f172a; color: #e2e8f0; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; line-height: 1.6; padding: 12px 14px; border-radius: 8px; max-height: 180px; overflow-y: auto;">
								<div style="color: #94a3b8;">[System] Ready. Click "Start Cloud Migration" to begin.</div>
							</div>
						</div>

					</div>

					<div id="ammCompleteBox" style="margin-top: 24px; display: <?php echo $is_all_migrated ? 'block' : 'none'; ?>; background: #f0fdf4; border: 1.5px solid #86efac; padding: 20px; border-radius: 10px; text-align: center;">
						<div style="width: 48px; height: 48px; margin: 0 auto 12px; border-radius: 50%; background: #dcfce7; display: flex; align-items: center; justify-content: center;">
							<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#16a34a" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"></polyline></svg>
						</div>
						<h3 style="margin: 0; font-size: 18px; font-weight: 700; color: #166534;">
							<?php esc_html_e( 'All Media Files Successfully Moved to Cloud Storage!', 'antil-media-manager' ); ?>
						</h3>
						<p style="margin: 6px 0 0; font-size: 13.5px; color: #15803d;">
							<?php esc_html_e( 'Your files are safely stored in Cloud Storage and loading smoothly on your website. Your hosting storage is free!', 'antil-media-manager' ); ?>
						</p>
						<div style="margin-top: 16px;">
							<a href="<?php echo esc_url( $media_lib_url ); ?>" class="amm-btn amm-btn-primary" style="text-decoration: none; display: inline-flex; align-items: center; gap: 8px; padding: 9px 22px; font-size: 13.5px; border-radius: 6px; font-weight: 600;">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
									<rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect>
									<circle cx="8.5" cy="8.5" r="1.5"></circle>
									<polyline points="21 15 16 10 5 21"></polyline>
								</svg>
								<span><?php esc_html_e( 'View in Media Library →', 'antil-media-manager' ); ?></span>
							</a>
						</div>
					</div>

				</div>
			</div>

			<div class="amm-grid-col-sidebar">

				<div class="amm-sidebar-card">
					<h3 class="amm-sidebar-title">
						<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path></svg></span> <?php esc_html_e( 'How This Works', 'antil-media-manager' ); ?>
					</h3>
					<p class="amm-sidebar-desc">
						<?php esc_html_e( 'Simple, automatic, and 100% safe for your website:', 'antil-media-manager' ); ?>
					</p>

					<div class="amm-sidebar-tips-list">

						<div class="amm-sidebar-tip">
							<div class="amm-tip-title">
								<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71"></path><path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71"></path></svg></span>
								<?php esc_html_e( 'Zero Broken Images (100% Safe)', 'antil-media-manager' ); ?>
							</div>
							<div class="amm-tip-desc">
								<?php esc_html_e( 'Your website visitors will not see any broken images. WordPress automatically loads them directly from Cloud Storage without changing any of your posts or articles.', 'antil-media-manager' ); ?>
							</div>
						</div>

						<div class="amm-sidebar-tip">
							<div class="amm-tip-title">
								<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="8" rx="2" ry="2"></rect><rect x="2" y="14" width="20" height="8" rx="2" ry="2"></rect><line x1="6" y1="6" x2="6.01" y2="6"></line><line x1="6" y1="18" x2="6.01" y2="18"></line></svg></span>
								<?php esc_html_e( 'Free Up Website Hosting Space', 'antil-media-manager' ); ?>
							</div>
							<div class="amm-tip-desc">
								<?php esc_html_e( 'Checking "Keep Hosting 100% Free" removes heavy files and hidden thumbnails from your web hosting server so your hosting storage never gets full.', 'antil-media-manager' ); ?>
							</div>
						</div>

						<div class="amm-sidebar-tip">
							<div class="amm-tip-title">
								<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg></span>
								<?php esc_html_e( 'Pause & Resume Anytime', 'antil-media-manager' ); ?>
							</div>
							<div class="amm-tip-desc">
								<?php esc_html_e( 'Files are uploaded in small batches. You can pause the process or close your browser; you can resume anytime from where you left off!', 'antil-media-manager' ); ?>
							</div>
						</div>

					</div>
				</div>

				<?php
				if ( class_exists( 'ANTILMM_Admin_Settings' ) ) {
					ANTILMM_Admin_Settings::get_instance()->render_developer_card();
				}
				?>

			</div>

		</div>
		<?php
	}
}
