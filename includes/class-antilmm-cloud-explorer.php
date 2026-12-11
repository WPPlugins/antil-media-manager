<?php
/**
 * Antil Media Manager — Frontend Cloud Media Explorer
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ANTILMM_Cloud_Explorer {

	/** @var ANTILMM_Cloud_Explorer|null */
	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_antilmm_sync_cloud_explorer', array( $this, 'ajax_sync_cloud_explorer' ) );
		add_action( 'wp_ajax_antilmm_import_to_library', array( $this, 'ajax_import_to_library' ) );
		add_action( 'wp_ajax_antilmm_delete_cloud_file', array( $this, 'ajax_delete_cloud_file' ) );

		add_action( 'delete_attachment', array( $this, 'on_attachment_deleted' ) );
		add_action( 'trashed_post', array( $this, 'on_post_trashed' ) );
		add_action( 'untrashed_post', array( $this, 'on_post_untrashed' ) );
	}

	/**
	 * Remove cloud explorer index row when an attachment is permanently deleted from WordPress.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public function on_attachment_deleted( $post_id ) {
		if ( empty( $post_id ) || (int) $post_id <= 0 ) {
			return;
		}
		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$table,
			array( 'attachment_id' => (int) $post_id ),
			array( '%d' )
		);
	}

	/**
	 * Reset attachment_id when an attachment is moved to Trash in WordPress.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_post_trashed( $post_id ) {
		if ( 'attachment' === get_post_type( $post_id ) ) {
			$this->on_attachment_deleted( $post_id );
		}
	}

	/**
	 * Restore attachment link when an attachment is restored from Trash in WordPress.
	 *
	 * @param int $post_id Post ID.
	 */
	public function on_post_untrashed( $post_id ) {
		if ( 'attachment' === get_post_type( $post_id ) ) {
			$drive_id = get_post_meta( $post_id, '_antilmm_drive_file_id', true );
			if ( ! empty( $drive_id ) ) {
				global $wpdb;
				$table = self::get_table_name();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->update(
					$table,
					array( 'attachment_id' => (int) $post_id ),
					array( 'drive_id' => $drive_id )
				);
			}
		}
	}

	/**
	 * Return custom database table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'antilmm_media_files';
	}

	/**
	 * Ensure database table exists for cloud media tracking.
	 */
	public static function create_table() {
		global $wpdb;
		$table           = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 1,
			attachment_id bigint(20) unsigned DEFAULT 0,
			drive_id varchar(191) NOT NULL,
			file_name varchar(255) NOT NULL,
			file_type varchar(100) NOT NULL DEFAULT '',
			file_size bigint(20) unsigned NOT NULL DEFAULT 0,
			drive_url text,
			proxied_url text,
			source varchar(50) NOT NULL DEFAULT 'library',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY drive_id (drive_id),
			KEY user_id (user_id),
			KEY attachment_id (attachment_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Record an uploaded or synced file into the cloud media files table.
	 *
	 * @param array $data File record fields.
	 * @return int|false
	 */
	public static function record_file( $data ) {
		global $wpdb;
		self::create_table();
		$table = self::get_table_name();

		$drive_id = isset( $data['drive_id'] ) ? sanitize_text_field( $data['drive_id'] ) : '';
		if ( empty( $drive_id ) ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE drive_id = %s', $table, $drive_id ) );

		$payload = array(
			'user_id'       => isset( $data['user_id'] ) ? absint( $data['user_id'] ) : 1,
			'attachment_id' => isset( $data['attachment_id'] ) ? absint( $data['attachment_id'] ) : 0,
			'drive_id'      => $drive_id,
			'file_name'     => isset( $data['file_name'] ) ? sanitize_text_field( $data['file_name'] ) : '',
			'file_type'     => isset( $data['file_type'] ) ? sanitize_text_field( $data['file_type'] ) : '',
			'file_size'     => isset( $data['file_size'] ) ? absint( $data['file_size'] ) : 0,
			'drive_url'     => isset( $data['drive_url'] ) ? esc_url_raw( $data['drive_url'] ) : '',
			'proxied_url'   => isset( $data['proxied_url'] ) ? esc_url_raw( $data['proxied_url'] ) : '',
			'source'        => isset( $data['source'] ) ? sanitize_text_field( $data['source'] ) : 'library',
			'created_at'    => current_time( 'mysql' ),
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return $wpdb->update( $table, $payload, array( 'id' => $existing ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		return $wpdb->insert( $table, $payload );
	}

	/**
	 * Link newly created WordPress attachment ID to recorded cloud file.
	 *
	 * @param string $drive_id      Drive File ID.
	 * @param int    $attachment_id Attachment ID.
	 * @return int|false
	 */
	public static function link_attachment( $drive_id, $attachment_id ) {
		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return $wpdb->update(
			$table,
			array( 'attachment_id' => absint( $attachment_id ) ),
			array( 'drive_id' => sanitize_text_field( $drive_id ) )
		);
	}

	/**
	 * Classify file category for UI filtering.
	 *
	 * @param string $mime     MIME type.
	 * @param string $filename Filename.
	 * @return string
	 */
	public static function classify_file( $mime, $filename ) {
		$mime = strtolower( (string) $mime );
		$ext  = strtolower( pathinfo( (string) $filename, PATHINFO_EXTENSION ) );

		if ( 0 === strpos( $mime, 'image/' ) || in_array( $ext, array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico', 'avif' ), true ) ) {
			return 'image';
		}
		if ( 0 === strpos( $mime, 'video/' ) || in_array( $ext, array( 'mp4', 'm4v', 'webm', 'ogv', 'mov', 'avi', 'mkv', 'wmv', 'flv' ), true ) ) {
			return 'video';
		}
		if ( 0 === strpos( $mime, 'audio/' ) || in_array( $ext, array( 'mp3', 'm4a', 'ogg', 'wav', 'flac', 'aac', 'wma' ), true ) ) {
			return 'audio';
		}
		if ( in_array( $ext, array( 'xls', 'xlsx', 'csv', 'ods' ), true ) || false !== strpos( $mime, 'spreadsheet' ) || false !== strpos( $mime, 'excel' ) || false !== strpos( $mime, 'csv' ) ) {
			return 'spreadsheet';
		}
		if ( in_array( $ext, array( 'zip', 'rar', '7z', 'tar', 'gz', 'bz2' ), true ) || false !== strpos( $mime, 'zip' ) || false !== strpos( $mime, 'compressed' ) || false !== strpos( $mime, 'tar' ) ) {
			return 'archive';
		}
		return 'document';
	}

	/**
	 * AJAX handler to sync and index cloud files into database using fast bulk SQL.
	 */
	public function ajax_sync_cloud_explorer() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		global $wpdb;
		self::create_table();
		$table = self::get_table_name();

		// 1. Delete all ghost/orphan rows whose attachment is missing, trashed, or unlinked (attachment_id = 0).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$cleaned = (int) $wpdb->query(
			$wpdb->prepare(
				"DELETE f FROM %i f
				 LEFT JOIN %i p ON f.attachment_id = p.ID AND p.post_type = 'attachment' AND p.post_status != 'trash'
				 WHERE f.attachment_id = 0 OR p.ID IS NULL",
				$table,
				$wpdb->posts
			)
		);

		// 2. Normalize any legacy /antilmm-media/ proxy URLs and sync titles from Media Library.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET proxied_url = REPLACE(proxied_url, '/antilmm-media/', '/amm-media/') WHERE proxied_url LIKE %s",
				$table,
				'%/antilmm-media/%'
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i f
				 INNER JOIN %i p ON f.attachment_id = p.ID
				 SET f.file_name = p.post_title
				 WHERE p.post_type = 'attachment' AND p.post_title != ''",
				$table,
				$wpdb->posts
			)
		);

		// 3. Load existing drive_ids into an O(1) lookup map (avoids cross-table collation issues).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$existing_drive_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT drive_id FROM %i', $table ) );
		$existing_map       = ! empty( $existing_drive_ids ) ? array_flip( $existing_drive_ids ) : array();

		// 3. Fetch active cloud-offloaded attachments from wp_posts/wp_postmeta (same collation).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$attachments = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_author, p.post_title, p.post_mime_type, p.post_date,
				        pm1.meta_value AS drive_id, pm2.meta_value AS drive_url
				 FROM %i p
				 INNER JOIN %i pm1 ON p.ID = pm1.post_id AND pm1.meta_key = '_antilmm_drive_file_id'
				 LEFT JOIN %i pm2 ON p.ID = pm2.post_id AND pm2.meta_key = '_antilmm_drive_url'
				 WHERE p.post_type = 'attachment'
				   AND p.post_status != 'trash'
				   AND pm1.meta_value IS NOT NULL
				   AND pm1.meta_value != ''",
				$wpdb->posts,
				$wpdb->postmeta,
				$wpdb->postmeta
			)
		);

		$missing = array();
		if ( ! empty( $attachments ) ) {
			foreach ( $attachments as $att ) {
				if ( ! isset( $existing_map[ $att->drive_id ] ) ) {
					$existing_map[ $att->drive_id ] = true;
					$missing[]                      = $att;
				}
			}
		}

		$synced = 0;
		if ( ! empty( $missing ) ) {
			$batches = array_chunk( $missing, 500 );
			foreach ( $batches as $batch ) {
				$placeholders = array();
				$values       = array( $table );
				foreach ( $batch as $att ) {
					$user_id        = absint( $att->post_author ) ? absint( $att->post_author ) : 1;
					$proxied        = ANTILMM_Proxy::get_proxied_url( $user_id, $att->drive_id, 0, $att->post_title );
					$placeholders[] = '(%d, %d, %s, %s, %s, %d, %s, %s, %s, %s)';
					$values[]       = $user_id;
					$values[]       = (int) $att->ID;
					$values[]       = (string) $att->drive_id;
					$values[]       = (string) $att->post_title;
					$values[]       = (string) $att->post_mime_type;
					$values[]       = 0;
					$values[]       = (string) $att->drive_url;
					$values[]       = (string) $proxied;
					$values[]       = 'library';
					$values[]       = (string) $att->post_date;
					$synced++;
				}
				$sql = 'INSERT INTO %i (user_id, attachment_id, drive_id, file_name, file_type, file_size, drive_url, proxied_url, source, created_at) VALUES ' . implode( ', ', $placeholders );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->query( $wpdb->prepare( $sql, $values ) );
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_active = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(id) FROM %i', $table ) );

		wp_send_json_success(
			array(
				'synced'  => $synced,
				'cleaned' => $cleaned,
				'total'   => $total_active,
				'message' => sprintf(
					/* translators: 1: Newly synced items, 2: Cleaned ghost rows, 3: Total active cloud items */
					__( 'Resync complete: Synced %1$d, Cleaned %2$d ghost rows (Active: %3$d).', 'antil-media-manager' ),
					$synced,
					$cleaned,
					$total_active
				),
			)
		);
	}

	/**
	 * AJAX handler to add an offloaded cloud file to the WordPress Media Library.
	 */
	public function ajax_import_to_library() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		$drive_id = isset( $_POST['drive_id'] ) ? sanitize_text_field( wp_unslash( $_POST['drive_id'] ) ) : '';
		if ( empty( $drive_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing Google Drive File ID.', 'antil-media-manager' ) ) );
		}

		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$file = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE drive_id = %s', $table, $drive_id ) );

		if ( ! $file ) {
			wp_send_json_error( array( 'message' => __( 'File not found in cloud index.', 'antil-media-manager' ) ) );
		}

		if ( $file->attachment_id > 0 && get_post( $file->attachment_id ) ) {
			wp_send_json_success(
				array(
					'message'       => __( 'File already exists in WordPress Media Library.', 'antil-media-manager' ),
					'attachment_id' => $file->attachment_id,
				)
			);
		}

		$post_title = pathinfo( $file->file_name, PATHINFO_FILENAME );
		$post_data  = array(
			'post_mime_type' => $file->file_type ? $file->file_type : 'application/octet-stream',
			'post_title'     => $post_title,
			'post_content'   => '',
			'post_status'    => 'inherit',
			'post_author'    => $file->user_id ? $file->user_id : get_current_user_id(),
		);

		$attachment_id = wp_insert_attachment( $post_data, false );

		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			wp_send_json_error( array( 'message' => __( 'Failed to create WordPress attachment.', 'antil-media-manager' ) ) );
		}

		update_post_meta( $attachment_id, '_antilmm_drive_file_id', $drive_id );
		update_post_meta( $attachment_id, '_antilmm_drive_user_id', $file->user_id ? absint( $file->user_id ) : get_current_user_id() );
		update_post_meta( $attachment_id, '_antilmm_drive_url', $file->drive_url );
		update_post_meta( $attachment_id, '_antilmm_filesize', absint( $file->file_size ) );

		$fake_rel_path = gmdate( 'Y/m' ) . '/' . sanitize_file_name( $file->file_name );
		update_post_meta( $attachment_id, '_wp_attached_file', $fake_rel_path );

		$meta = array(
			'file'     => $fake_rel_path,
			'filesize' => absint( $file->file_size ),
		);

		$cat = self::classify_file( $file->file_type, $file->file_name );
		if ( 'image' === $cat ) {
			$meta['width']  = 1200;
			$meta['height'] = 800;
		}

		wp_update_attachment_metadata( $attachment_id, $meta );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$table,
			array( 'attachment_id' => $attachment_id ),
			array( 'id' => $file->id )
		);

		wp_send_json_success(
			array(
				'message'       => __( 'Successfully added to WordPress Media Library!', 'antil-media-manager' ),
				'attachment_id' => $attachment_id,
			)
		);
	}

	/**
	 * AJAX handler to permanently delete a file from Google Drive and clean cache.
	 */
	public function ajax_delete_cloud_file() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! current_user_can( 'delete_posts' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		$drive_id = isset( $_POST['drive_id'] ) ? sanitize_text_field( wp_unslash( $_POST['drive_id'] ) ) : '';
		if ( empty( $drive_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing Drive ID.', 'antil-media-manager' ) ) );
		}

		global $wpdb;
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$file = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE drive_id = %s', $table, $drive_id ) );

		$user_id      = ( $file && $file->user_id ) ? absint( $file->user_id ) : get_current_user_id();
		$access_token = ANTILMM_OAuth::get_valid_access_token( $user_id );

		if ( is_wp_error( $access_token ) || empty( $access_token ) ) {
			wp_send_json_error(
				array(
					'auth_required' => true,
					'message'       => __( 'Google Drive authentication session has expired. Click OK to reconnect your account.', 'antil-media-manager' ),
				)
			);
		}

		$res = wp_remote_request(
			'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $drive_id ),
			array(
				'method'  => 'DELETE',
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
				),
				'timeout' => 20,
			)
		);

		$code = wp_remote_retrieve_response_code( $res );
		if ( 401 === $code ) {
			wp_send_json_error(
				array(
					'auth_required' => true,
					'message'       => __( 'Google Drive authentication session has expired. Click OK to reconnect your account.', 'antil-media-manager' ),
				)
			);
		}

		ANTILMM_Proxy::invalidate_cache( $user_id, $drive_id );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, array( 'drive_id' => $drive_id ) );

		if ( $file && $file->attachment_id > 0 ) {
			wp_delete_attachment( $file->attachment_id, true );
		}

		wp_send_json_success( array( 'message' => __( 'File deleted successfully.', 'antil-media-manager' ) ) );
	}

	/**
	 * Render the Frontend Media Explorer UI tab.
	 */
	public function render_explorer_ui() {
		global $wpdb;
		self::create_table();
		$table           = self::get_table_name();
		$current_user_id = get_current_user_id();

		// Auto-reconcile and remove deleted or trashed attachments from WordPress Media Library.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE f FROM %i f
				 LEFT JOIN %i p ON f.attachment_id = p.ID AND p.post_type = 'attachment' AND p.post_status != 'trash'
				 WHERE f.attachment_id > 0 AND p.ID IS NULL",
				$table,
				$wpdb->posts
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$files = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY created_at DESC, id DESC LIMIT 500', $table ) );
		if ( ! is_array( $files ) ) {
			$files = array();
		}

		$months = array();
		foreach ( $files as $f ) {
			if ( ! empty( $f->created_at ) ) {
				$m_key            = gmdate( 'Y-m', strtotime( $f->created_at ) );
				$m_lbl            = gmdate( 'F Y', strtotime( $f->created_at ) );
				$months[ $m_key ] = $m_lbl;
			}
		}
		?>
		<div id="ammFrontendExplorerWrap" class="amm-explorer-wrap">

			<div class="media-toolbar wp-filter amm-toolbar">

				<div class="media-toolbar-secondary amm-toolbar-left">

					<div class="amm-view-switch">
						<button type="button" id="ammViewListBtn" class="amm-view-btn amm-view-btn-list" title="<?php esc_attr_e( 'List view', 'antil-media-manager' ); ?>">
							<span class="dashicons dashicons-list-view"></span>
						</button>
						<button type="button" id="ammViewGridBtn" class="amm-view-btn amm-view-btn-grid current" title="<?php esc_attr_e( 'Grid view', 'antil-media-manager' ); ?>">
							<span class="dashicons dashicons-grid-view"></span>
						</button>
					</div>

					<label for="media-attachment-filters" class="screen-reader-text"><?php esc_html_e( 'Filter by type', 'antil-media-manager' ); ?></label>
					<select id="media-attachment-filters" class="attachment-filters amm-filter-select">
						<option value="all"><?php esc_html_e( 'All media items', 'antil-media-manager' ); ?></option>
						<option value="image"><?php esc_html_e( 'Images', 'antil-media-manager' ); ?></option>
						<option value="audio"><?php esc_html_e( 'Audio', 'antil-media-manager' ); ?></option>
						<option value="video"><?php esc_html_e( 'Video', 'antil-media-manager' ); ?></option>
						<option value="document"><?php esc_html_e( 'Documents', 'antil-media-manager' ); ?></option>
						<option value="spreadsheet"><?php esc_html_e( 'Spreadsheets', 'antil-media-manager' ); ?></option>
						<option value="archive"><?php esc_html_e( 'Archives', 'antil-media-manager' ); ?></option>
						<option value="unattached"><?php esc_html_e( 'Unattached', 'antil-media-manager' ); ?></option>
						<option value="mine"><?php esc_html_e( 'Mine', 'antil-media-manager' ); ?></option>
						<option value="trash"><?php esc_html_e( 'Trash', 'antil-media-manager' ); ?></option>
					</select>

					<label for="media-attachment-date-filters" class="screen-reader-text"><?php esc_html_e( 'Filter by date', 'antil-media-manager' ); ?></label>
					<select id="media-attachment-date-filters" class="attachment-filters amm-filter-select">
						<option value="all"><?php esc_html_e( 'All dates', 'antil-media-manager' ); ?></option>
						<?php foreach ( $months as $key => $lbl ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $lbl ); ?></option>
						<?php endforeach; ?>
					</select>

					<label for="amm-user-status-filters" class="screen-reader-text"><?php esc_html_e( 'Filter by user', 'antil-media-manager' ); ?></label>
					<select id="amm-user-status-filters" class="attachment-filters amm-filter-select">
						<option value="all"><?php esc_html_e( 'All Users', 'antil-media-manager' ); ?></option>
						<option value="registered"><?php esc_html_e( 'Registered Users', 'antil-media-manager' ); ?></option>
						<option value="orphan"><?php esc_html_e( 'Orphan Media', 'antil-media-manager' ); ?></option>
					</select>

					<button type="button" id="ammBtnBulkSelect" class="amm-btn amm-btn-secondary">
						<span class="amm-btn-slide">
							<span class="amm-btn-label">
								<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path></svg>
								<span class="amm-bulk-btn-text"><?php esc_html_e( 'Bulk select', 'antil-media-manager' ); ?></span>
							</span>
							<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
								<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path></svg>
								<span class="amm-bulk-btn-text"><?php esc_html_e( 'Bulk select', 'antil-media-manager' ); ?></span>
							</span>
						</span>
					</button>

					<button type="button" id="ammBtnSyncExplorer" class="amm-btn amm-btn-secondary">
						<span class="amm-btn-slide">
							<span class="amm-btn-label">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
								<span><?php esc_html_e( 'Resync', 'antil-media-manager' ); ?></span>
							</span>
							<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
								<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
								<span><?php esc_html_e( 'Resync', 'antil-media-manager' ); ?></span>
							</span>
						</span>
					</button>

					<div id="ammBulkControls" class="amm-bulk-controls">
						<button type="button" id="ammBtnDeleteSelected" class="amm-btn amm-btn-danger">
							<span class="amm-btn-slide">
								<span class="amm-btn-label">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
									<span><?php esc_html_e( 'Delete Selected', 'antil-media-manager' ); ?></span>
								</span>
								<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
									<span><?php esc_html_e( 'Delete Selected', 'antil-media-manager' ); ?></span>
								</span>
							</span>
						</button>
						<span id="ammBulkCount" class="amm-bulk-count">0 <?php esc_html_e( 'selected', 'antil-media-manager' ); ?></span>
					</div>

				</div>

				<div class="media-toolbar-primary search-form amm-toolbar-right">
					<label for="ammExplorerSearch" class="media-search-input-label screen-reader-text">
						<?php esc_html_e( 'Search media', 'antil-media-manager' ); ?>
					</label>
					<div class="amm-search-wrap">
						<span class="dashicons dashicons-search amm-search-icon"></span>
						<input type="search" id="ammExplorerSearch" placeholder="<?php esc_attr_e( 'Search media...', 'antil-media-manager' ); ?>" class="search amm-search-input">
					</div>
				</div>

			</div>

			<div id="ammMediaGrid" class="amm-media-grid">
				<?php if ( empty( $files ) ) : ?>
					<div class="amm-empty-state">
						<span class="dashicons dashicons-cloud amm-empty-icon"></span>
						<h3 class="amm-empty-title"><?php esc_html_e( 'No Cloud Media Uploads Yet', 'antil-media-manager' ); ?></h3>
						<p class="amm-empty-desc"><?php esc_html_e( 'Media files offloaded to cloud storage will appear here.', 'antil-media-manager' ); ?></p>
					</div>
				<?php else : ?>
					<?php
					foreach ( $files as $file ) :
						$cat        = self::classify_file( $file->file_type, $file->file_name );
						$is_img     = 'image' === $cat;
						$file_month = ! empty( $file->created_at ) ? gmdate( 'Y-m', strtotime( $file->created_at ) ) : '';

						$size_formatted = $file->file_size > 0
							? ( $file->file_size < 1024 * 1024 ? round( $file->file_size / 1024 ) . ' KB' : number_format( $file->file_size / ( 1024 * 1024 ), 1 ) . ' MB' )
							: __( 'Cloud File', 'antil-media-manager' );

						$badge_label = ucfirst( $cat );
						$cat_class   = 'amm-badge-cat-' . $cat;
						$badge_icon  = 'dashicons-media-default';

						if ( 'image' === $cat ) {
							$badge_icon = 'dashicons-format-image';
						} elseif ( 'video' === $cat ) {
							$badge_icon = 'dashicons-video-alt3';
						} elseif ( 'audio' === $cat ) {
							$badge_icon = 'dashicons-format-audio';
						} elseif ( 'document' === $cat ) {
							$badge_icon = 'dashicons-media-document';
						} elseif ( 'spreadsheet' === $cat ) {
							$badge_icon = 'dashicons-media-spreadsheet';
						} elseif ( 'archive' === $cat ) {
							$badge_icon = 'dashicons-media-archive';
						}
						?>
						<div class="amm-file-card"
						     data-name="<?php echo esc_attr( strtolower( $file->file_name ) ); ?>"
						     data-category="<?php echo esc_attr( $cat ); ?>"
						     data-unattached="<?php echo ( $file->attachment_id <= 0 ) ? '1' : '0'; ?>"
						     data-user-id="<?php echo esc_attr( $file->user_id ); ?>"
						     data-is-mine="<?php echo ( (int) $file->user_id === (int) $current_user_id ) ? '1' : '0'; ?>"
						     data-date="<?php echo esc_attr( $file_month ); ?>"
						     id="amm-card-<?php echo esc_attr( $file->drive_id ); ?>">

							<div>
								<div class="amm-thumb-wrap">
									<input type="checkbox" class="amm-bulk-chk" data-drive-id="<?php echo esc_attr( $file->drive_id ); ?>" title="<?php esc_attr_e( 'Select', 'antil-media-manager' ); ?>">

									<?php if ( $is_img ) : ?>
										<img src="<?php echo esc_url( $file->proxied_url ); ?>" alt="<?php echo esc_attr( $file->file_name ); ?>" class="amm-thumb-img" loading="lazy">
									<?php else : ?>
										<div class="amm-thumb-placeholder">
											<span class="dashicons <?php echo esc_attr( $badge_icon ); ?> amm-placeholder-icon"></span>
											<span class="amm-placeholder-ext">
												<?php
												$ext_str = pathinfo( $file->file_name, PATHINFO_EXTENSION );
												echo esc_html( $ext_str ? $ext_str : $cat );
												?>
											</span>
										</div>
									<?php endif; ?>

									<span class="amm-badge-cat <?php echo esc_attr( $cat_class ); ?>">
										<span class="dashicons <?php echo esc_attr( $badge_icon ); ?>"></span>
										<span><?php echo esc_html( $badge_label ); ?></span>
									</span>

									<?php if ( $file->attachment_id > 0 ) : ?>
										<span class="amm-badge-lib">
											<span class="dashicons dashicons-yes-alt"></span>
											<span><?php esc_html_e( 'In WP Library', 'antil-media-manager' ); ?></span>
										</span>
									<?php endif; ?>
								</div>

								<div class="amm-card-info">
									<div class="amm-card-filename" title="<?php echo esc_attr( $file->file_name ); ?>">
										<?php echo esc_html( $file->file_name ); ?>
									</div>
									<div class="amm-card-meta">
										<span><?php echo esc_html( $size_formatted ); ?></span>
										<span><?php echo esc_html( gmdate( 'M j, Y', strtotime( $file->created_at ) ) ); ?></span>
									</div>
								</div>
							</div>

							<div class="amm-card-actions">

								<div class="amm-actions-left">
									<button type="button" class="amm-btn amm-btn-secondary amm-btn-sm amm-btn-copy-url" data-url="<?php echo esc_url( $file->proxied_url ); ?>" title="<?php esc_attr_e( 'Copy link', 'antil-media-manager' ); ?>" aria-label="<?php esc_attr_e( 'Copy link', 'antil-media-manager' ); ?>">
										<span class="amm-btn-slide">
											<span class="amm-btn-label">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
												<span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span>
											</span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="9" y="9" width="13" height="13" rx="2" ry="2"></rect><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"></path></svg>
												<span><?php esc_html_e( 'Copy', 'antil-media-manager' ); ?></span>
											</span>
										</span>
									</button>
									<a href="<?php echo esc_url( $file->proxied_url ); ?>" target="_blank" rel="noopener noreferrer" class="amm-btn amm-btn-secondary amm-btn-sm" title="<?php esc_attr_e( 'View file', 'antil-media-manager' ); ?>" aria-label="<?php esc_attr_e( 'View file', 'antil-media-manager' ); ?>">
										<span class="amm-btn-slide">
											<span class="amm-btn-label">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
												<span><?php esc_html_e( 'View', 'antil-media-manager' ); ?></span>
											</span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"></path><polyline points="15 3 21 3 21 9"></polyline><line x1="10" y1="14" x2="21" y2="3"></line></svg>
												<span><?php esc_html_e( 'View', 'antil-media-manager' ); ?></span>
											</span>
										</span>
									</a>
									<?php if ( $file->attachment_id <= 0 ) : ?>
										<button type="button" class="amm-btn amm-btn-secondary amm-btn-sm amm-btn-import-lib" data-drive-id="<?php echo esc_attr( $file->drive_id ); ?>" title="<?php esc_attr_e( 'Add to WordPress Media Library', 'antil-media-manager' ); ?>" aria-label="<?php esc_attr_e( 'Add to WordPress Media Library', 'antil-media-manager' ); ?>">
											<span class="amm-btn-slide">
												<span class="amm-btn-label">
													<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
													<span><?php esc_html_e( 'Lib', 'antil-media-manager' ); ?></span>
												</span>
												<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
													<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
													<span><?php esc_html_e( 'Lib', 'antil-media-manager' ); ?></span>
												</span>
											</span>
										</button>
									<?php endif; ?>
									<button type="button" class="amm-btn amm-btn-danger amm-btn-sm amm-btn-delete-drive" data-drive-id="<?php echo esc_attr( $file->drive_id ); ?>" data-name="<?php echo esc_attr( $file->file_name ); ?>" title="<?php esc_attr_e( 'Delete file', 'antil-media-manager' ); ?>" aria-label="<?php esc_attr_e( 'Delete file', 'antil-media-manager' ); ?>">
										<span class="amm-btn-slide">
											<span class="amm-btn-label">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
												<span><?php esc_html_e( 'Delete', 'antil-media-manager' ); ?></span>
											</span>
											<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
												<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
												<span><?php esc_html_e( 'Delete', 'antil-media-manager' ); ?></span>
											</span>
										</span>
									</button>
								</div>

								<div class="amm-actions-right">
									<?php
									$f_uid = (int) $file->user_id;
									if ( $f_uid > 0 ) :
										$f_user = get_userdata( $f_uid );
										$f_name = $f_user ? $f_user->display_name : 'User #' . $f_uid;
										?>
										<span class="amm-meta-author-tag" title="<?php echo esc_attr( $f_name ); ?>">ID: #<?php echo esc_html( $f_uid ); ?></span>
									<?php else : ?>
										<span class="amm-meta-orphan-tag" title="<?php esc_attr_e( 'Unassigned upload', 'antil-media-manager' ); ?>">Orphan (#0)</span>
									<?php endif; ?>
								</div>

							</div>

						</div>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>

			<table class="wp-list-table widefat fixed striped table-view-list amm-list-table" id="ammMediaListTable" style="display: none;">
				<thead>
					<tr>
						<td id="cb" class="manage-column column-cb check-column amm-list-th-cb">
							<input id="cb-select-all" type="checkbox">
						</td>
						<th scope="col" class="manage-column column-primary amm-list-th"><?php esc_html_e( 'File', 'antil-media-manager' ); ?></th>
						<th scope="col" class="manage-column amm-list-th-author"><?php esc_html_e( 'Author', 'antil-media-manager' ); ?></th>
						<th scope="col" class="manage-column amm-list-th-type"><?php esc_html_e( 'Type', 'antil-media-manager' ); ?></th>
						<th scope="col" class="manage-column amm-list-th-size"><?php esc_html_e( 'Size', 'antil-media-manager' ); ?></th>
						<th scope="col" class="manage-column amm-list-th-date"><?php esc_html_e( 'Date', 'antil-media-manager' ); ?></th>
						<th scope="col" class="manage-column amm-list-th-actions"><?php esc_html_e( 'Actions', 'antil-media-manager' ); ?></th>
					</tr>
				</thead>
				<tbody id="amm-list-rows">
					<?php if ( ! empty( $files ) ) : ?>
						<?php
						foreach ( $files as $file ) :
							$cat        = self::classify_file( $file->file_type, $file->file_name );
							$is_img     = 'image' === $cat;
							$file_month = ! empty( $file->created_at ) ? gmdate( 'Y-m', strtotime( $file->created_at ) ) : '';
							$file_uid   = (int) $file->user_id;

							$size_formatted = $file->file_size > 0
								? ( $file->file_size < 1024 * 1024 ? round( $file->file_size / 1024 ) . ' KB' : number_format( $file->file_size / ( 1024 * 1024 ), 1 ) . ' MB' )
								: __( 'Cloud File', 'antil-media-manager' );
							?>
							<tr class="amm-file-row amm-list-row"
							    data-name="<?php echo esc_attr( strtolower( $file->file_name ) ); ?>"
							    data-category="<?php echo esc_attr( $cat ); ?>"
							    data-unattached="<?php echo ( $file->attachment_id <= 0 ) ? '1' : '0'; ?>"
							    data-user-id="<?php echo esc_attr( $file->user_id ); ?>"
							    data-is-mine="<?php echo ( (int) $file->user_id === (int) $current_user_id ) ? '1' : '0'; ?>"
							    data-date="<?php echo esc_attr( $file_month ); ?>"
							    id="amm-row-<?php echo esc_attr( $file->drive_id ); ?>">

								<th scope="row" class="check-column amm-list-cb">
									<input type="checkbox" class="amm-bulk-chk" data-drive-id="<?php echo esc_attr( $file->drive_id ); ?>">
								</th>

								<td class="title column-title has-row-actions column-primary amm-list-file-cell">
									<div class="amm-list-file-wrap">
										<div class="amm-list-thumb">
											<?php if ( $is_img ) : ?>
												<img src="<?php echo esc_url( $file->proxied_url ); ?>" alt="<?php echo esc_attr( $file->file_name ); ?>" class="amm-list-thumb-img" loading="lazy">
											<?php else : ?>
												<span class="dashicons dashicons-media-document amm-list-thumb-icon"></span>
											<?php endif; ?>
										</div>
										<div>
											<strong class="amm-list-title">
												<a href="<?php echo esc_url( $file->proxied_url ); ?>" target="_blank" rel="noopener noreferrer">
													<?php echo esc_html( $file->file_name ); ?>
												</a>
											</strong>
											<div class="row-actions amm-row-actions">
												<span class="copy"><a href="#" class="amm-btn-copy-url" data-url="<?php echo esc_url( $file->proxied_url ); ?>"><?php esc_html_e( 'Copy Link', 'antil-media-manager' ); ?></a> | </span>
												<span class="view"><a href="<?php echo esc_url( $file->proxied_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'antil-media-manager' ); ?></a> | </span>
												<?php if ( $file->attachment_id <= 0 ) : ?>
													<span class="import"><a href="#" class="amm-btn-import-lib" data-drive-id="<?php echo esc_attr( $file->drive_id ); ?>"><?php esc_html_e( '+ Add to Media', 'antil-media-manager' ); ?></a> | </span>
												<?php else : ?>
													<span class="amm-badge-cat-spreadsheet"><?php esc_html_e( 'In Library', 'antil-media-manager' ); ?> | </span>
												<?php endif; ?>
												<span class="trash"><a href="#" class="amm-btn-delete-drive" data-drive-id="<?php echo esc_attr( $file->drive_id ); ?>" data-name="<?php echo esc_attr( $file->file_name ); ?>"><?php esc_html_e( 'Delete', 'antil-media-manager' ); ?></a></span>
											</div>
										</div>
									</div>
								</td>

								<td class="amm-list-meta-cell">
									<?php
									if ( $file_uid > 0 ) :
										$user        = get_userdata( $file_uid );
										$author_name = $user ? $user->display_name : 'User';
										?>
										<span class="amm-author-user"><span class="dashicons dashicons-admin-users"></span> <?php echo esc_html( $author_name ); ?> <span class="amm-author-id">(ID: #<?php echo esc_html( $file_uid ); ?>)</span></span>
									<?php else : ?>
										<span class="amm-badge-orphan"><span class="dashicons dashicons-warning"></span> <?php esc_html_e( 'Unassigned (ID: #0)', 'antil-media-manager' ); ?></span>
									<?php endif; ?>
								</td>

								<td class="amm-list-meta-cell">
									<span class="amm-type-pill">
										<?php
										$ext_lbl = pathinfo( $file->file_name, PATHINFO_EXTENSION );
										echo esc_html( $ext_lbl ? $ext_lbl : $cat );
										?>
									</span>
								</td>

								<td class="amm-list-meta-cell">
									<?php echo esc_html( $size_formatted ); ?>
								</td>

								<td class="amm-list-date-cell">
									<?php echo esc_html( gmdate( 'Y/m/d', strtotime( $file->created_at ) ) ); ?>
								</td>

								<td class="amm-list-actions-cell">
									<button type="button" class="amm-btn amm-btn-danger amm-btn-sm amm-btn-delete-drive" data-drive-id="<?php echo esc_attr( $file->drive_id ); ?>" data-name="<?php echo esc_attr( $file->file_name ); ?>">
										<span class="dashicons dashicons-trash"></span> <span><?php esc_html_e( 'Delete', 'antil-media-manager' ); ?></span>
									</button>
								</td>

							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<div id="ammDeleteModal" class="amm-modal-overlay">
				<div class="amm-modal-box">
					<div class="amm-modal-icon-circle amm-modal-icon-danger">
						<span class="dashicons dashicons-trash"></span>
					</div>
					<h3 class="amm-modal-title"><?php esc_html_e( 'Delete File?', 'antil-media-manager' ); ?></h3>
					<p class="amm-modal-desc">
						<?php esc_html_e( 'Are you sure you want to permanently delete', 'antil-media-manager' ); ?> <strong id="ammDeleteFileName"></strong> <?php esc_html_e( 'and clear server cache? This action cannot be undone.', 'antil-media-manager' ); ?>
					</p>
					<div class="amm-modal-actions-row">
						<button type="button" id="ammBtnCancelDelete" class="amm-btn amm-btn-secondary">
							<span class="amm-btn-slide">
								<span class="amm-btn-label">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
									<span><?php esc_html_e( 'Cancel', 'antil-media-manager' ); ?></span>
								</span>
								<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
									<span><?php esc_html_e( 'Cancel', 'antil-media-manager' ); ?></span>
								</span>
							</span>
						</button>
						<button type="button" id="ammBtnConfirmDelete" class="amm-btn amm-btn-danger">
							<span class="amm-btn-slide">
								<span class="amm-btn-label">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
									<span><?php esc_html_e( 'Yes, Delete', 'antil-media-manager' ); ?></span>
								</span>
								<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path></svg>
									<span><?php esc_html_e( 'Yes, Delete', 'antil-media-manager' ); ?></span>
								</span>
							</span>
						</button>
					</div>
				</div>
			</div>

			<div id="ammAuthModal" class="amm-modal-overlay">
				<div class="amm-modal-box">
					<div class="amm-modal-icon-circle amm-modal-icon-brand">
						<svg width="34" height="34" viewBox="0 0 87.3 78" xmlns="http://www.w3.org/2000/svg">
							<path d="m6.6 66.85 3.85 6.65c.8 1.4 1.9 2.5 3.2 3.3l12.3-21.3H1.45c0 1.55.4 3.1 1.2 4.5z" fill="#0066da"/>
							<path d="m43.65 25-12.3-21.3c-1.3.8-2.4 1.9-3.2 3.3l-24.3 42.1c-.8 1.4-1.2 2.95-1.2 4.5h24.5z" fill="#00ac47"/>
							<path d="m73.55 76.8c1.3-.8 2.4-1.9 3.2-3.3l1.6-2.75c.8-1.4 1.2-2.95 1.2-4.5H55.05l5.9 10.55h12.6z" fill="#ea4335"/>
							<path d="m43.65 25 12.3-21.3c-1.3-.8-2.4-1.9-3.2-3.3-1.3-.8-2.8-1.2-4.3-1.2h-9.5c-1.5 0-3 .4-4.3 1.2z" fill="#00832d"/>
							<path d="m59.8 55.5h26.05c0-1.55-.4-3.1-1.2-4.5l-19.1-33.1c-.8-1.4-1.9-2.5-3.2-3.3l-12.3 21.3 9.75 19.6z" fill="#ffba00"/>
							<path d="m25.95 55.5h33.85l-12.3-21.3h-19.15z" fill="#2684fc"/>
						</svg>
					</div>
					<h3 class="amm-modal-title"><?php esc_html_e( 'Google Drive Authorization Required', 'antil-media-manager' ); ?></h3>
					<p class="amm-modal-desc">
						<?php esc_html_e( 'Your Google Drive session has expired or is not connected. Click below to authorize Google Drive directly without leaving this page.', 'antil-media-manager' ); ?>
					</p>
					<div class="amm-modal-actions-col">
						<button type="button" id="ammBtnModalAuthDrive" class="amm-btn amm-btn-primary amm-btn-block">
							<span class="amm-btn-slide">
								<span class="amm-btn-label">
									<span class="amm-btn-google-badge">
										<svg width="14" height="14" viewBox="0 0 24 24">
											<path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
											<path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
											<path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z" fill="#FBBC05"/>
											<path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z" fill="#EA4335"/>
										</svg>
									</span>
									<span><?php esc_html_e( 'Connect Google Drive', 'antil-media-manager' ); ?></span>
								</span>
								<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
									<span class="amm-btn-google-badge">
										<svg width="14" height="14" viewBox="0 0 24 24">
											<path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
											<path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
											<path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.06H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.94l2.85-2.22.81-.63z" fill="#FBBC05"/>
											<path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.06l3.66 2.84c.87-2.6 3.3-4.52 6.16-4.52z" fill="#EA4335"/>
										</svg>
									</span>
									<span><?php esc_html_e( 'Connect Google Drive', 'antil-media-manager' ); ?></span>
								</span>
							</span>
						</button>
						<button type="button" id="ammBtnCloseAuthModal" class="amm-btn amm-btn-secondary amm-btn-block">
							<span class="amm-btn-slide">
								<span class="amm-btn-label">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
									<span><?php esc_html_e( 'Cancel', 'antil-media-manager' ); ?></span>
								</span>
								<span class="amm-btn-label amm-btn-label-hover" aria-hidden="true">
									<svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
									<span><?php esc_html_e( 'Cancel', 'antil-media-manager' ); ?></span>
								</span>
							</span>
						</button>
					</div>
				</div>
			</div>

		</div>
		<?php
	}

	/**
	 * Render the right-side helper cards for Frontend Media tab.
	 *
	 * @param bool $is_connected Whether Google Drive is connected.
	 */
	public function render_explorer_sidebar( $is_connected = false ) {
		global $wpdb;
		self::create_table();
		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$total_files = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(id) FROM %i', $table ) );
		?>
		<div class="amm-sidebar-card">
			<h3 class="amm-sidebar-title">
				<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/></svg></span> <?php esc_html_e( 'Cloud Media Hub', 'antil-media-manager' ); ?>
			</h3>
			<p class="amm-sidebar-desc">
				<?php esc_html_e( 'Real-time overview of media offloaded directly to your connected Google Drive storage.', 'antil-media-manager' ); ?>
			</p>

			<div class="amm-sidebar-tips-list">
				<div class="amm-sidebar-tip">
					<div class="amm-tip-title">
						<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2" ry="2"></rect><line x1="3" y1="9" x2="21" y2="9"></line><line x1="9" y1="21" x2="9" y2="9"></line></svg></span> <?php esc_html_e( 'Total Cloud Uploads', 'antil-media-manager' ); ?>
					</div>
					<div class="amm-tip-desc" style="margin-top: 4px;">
						<span style="font-size: 18px; font-weight: 700; color: #0f172a;"><?php echo esc_html( number_format_i18n( $total_files ) ); ?></span>
						<span style="font-size: 12px; color: #64748b; font-weight: 500; margin-left: 4px;"><?php esc_html_e( 'media items', 'antil-media-manager' ); ?></span>
					</div>
				</div>

				<div class="amm-sidebar-tip">
					<div class="amm-tip-title">
						<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="#10b981" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg></span> <?php esc_html_e( 'Storage Engine', 'antil-media-manager' ); ?>
					</div>
					<div class="amm-tip-desc" style="margin-top: 4px;">
						<span style="display: inline-flex; align-items: center; gap: 6px; font-weight: 600; font-size: 11.5px; color: #059669;">
							<span style="width: 7px; height: 7px; border-radius: 50%; background: #10b981;"></span>
							<?php echo $is_connected ? esc_html__( 'Google Drive Synced & Ready', 'antil-media-manager' ) : esc_html__( 'Awaiting Connection', 'antil-media-manager' ); ?>
						</span>
					</div>
				</div>
			</div>
		</div>

		<div class="amm-sidebar-card">
			<h3 class="amm-sidebar-title">
				<span class="amm-section-icon"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="#2563eb" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"></circle><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1 0 2.83 2 2 0 0 1-2.83 0l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-2 2 2 2 0 0 1-2-2v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83 0 2 2 0 0 1 0-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1-2-2 2 2 0 0 1 2-2h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 0-2.83 2 2 0 0 1 2.83 0l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 2-2 2 2 0 0 1 2 2v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 0 2 2 0 0 1 0 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 2 2 2 2 0 0 1-2 2h-.09a1.65 1.65 0 0 0-1.51 1z"></path></svg></span> <?php esc_html_e( 'Toolbar & Filters Guide', 'antil-media-manager' ); ?>
			</h3>
			<p class="amm-sidebar-desc">
				<?php esc_html_e( 'Quick reference for filters and management actions on this page:', 'antil-media-manager' ); ?>
			</p>

			<div class="amm-sidebar-tips-list">

				<div class="amm-sidebar-tip">
					<div class="amm-tip-title">
						<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="8.5" cy="7" r="4"></circle><line x1="20" y1="8" x2="20" y2="14"></line><line x1="23" y1="11" x2="17" y2="11"></line></svg></span> <?php esc_html_e( 'User & Orphan Filters', 'antil-media-manager' ); ?>
					</div>
					<div class="amm-tip-desc">
						<?php esc_html_e( 'Switch between "All Users", "Registered Users", or "Orphan Media" to easily identify unassigned uploads.', 'antil-media-manager' ); ?>
					</div>
				</div>

				<div class="amm-sidebar-tip">
					<div class="amm-tip-title">
						<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 11l3 3L22 4"></path><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"></path></svg></span> <?php esc_html_e( 'Bulk Selection & Delete', 'antil-media-manager' ); ?>
					</div>
					<div class="amm-tip-desc">
						<?php esc_html_e( 'Click "Bulk select" to reveal selection checkboxes on all cards, select items, and delete multiple files permanently in 1 click.', 'antil-media-manager' ); ?>
					</div>
				</div>

				<div class="amm-sidebar-tip">
					<div class="amm-tip-title">
						<span class="amm-tip-icon"><svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg></span> <?php esc_html_e( 'Instant Cloud Resync', 'antil-media-manager' ); ?>
					</div>
					<div class="amm-tip-desc">
						<?php esc_html_e( 'Hit "Resync" to automatically reconcile changes, clean ghost attachments, and refresh Google Drive index.', 'antil-media-manager' ); ?>
					</div>
				</div>

			</div>
		</div>
		<?php
	}
}
