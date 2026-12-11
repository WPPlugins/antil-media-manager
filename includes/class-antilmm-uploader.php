<?php
/**
 * Antil Media Manager — WordPress Media Library Cloud Uploader & Metadata Generator
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ANTILMM_Uploader {

	/** @var ANTILMM_Uploader|null */
	private static $instance = null;

	/** @var array Runtime store of uploaded file stats keyed by local file path */
	private $pending_uploads = array();

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'wp_handle_upload', array( $this, 'handle_media_upload_to_drive' ), 10, 2 );
		add_filter( 'wp_handle_sideload', array( $this, 'handle_media_upload_to_drive' ), 10, 2 );
		add_filter( 'intermediate_image_sizes_advanced', array( $this, 'filter_intermediate_image_sizes' ), 10, 3 );
		add_filter( 'wp_generate_attachment_metadata', array( $this, 'finalize_attachment_metadata_and_cleanup' ), 999, 3 );
		add_action( 'delete_attachment', array( $this, 'handle_delete_attachment' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	/**
	 * Upload binary file directly to Google Drive via multipart API.
	 *
	 * @param string $file_path        Local temporary file path.
	 * @param string $file_name        Target filename.
	 * @param string $file_type        MIME type.
	 * @param int    $user_id          User ID.
	 * @param string $passed_token     Optional OAuth access token.
	 * @param string $target_folder_id Optional Google Drive Folder ID.
	 * @return string|WP_Error Google Drive file ID on success.
	 */
	public static function upload_file_to_drive( $file_path, $file_name, $file_type, $user_id = 0, $passed_token = '', $target_folder_id = '' ) {
		if ( ! file_exists( $file_path ) ) {
			return new WP_Error( 'file_not_found', __( 'Temporary upload file does not exist.', 'antil-media-manager' ) );
		}

		$access_token = ! empty( $passed_token ) ? $passed_token : ANTILMM_OAuth::get_valid_access_token( $user_id );
		if ( is_wp_error( $access_token ) || empty( $access_token ) ) {
			return $access_token;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading local temporary upload payload.
		$file_data = file_get_contents( $file_path );
		if ( false === $file_data ) {
			return new WP_Error( 'file_read_error', __( 'Could not read temporary file.', 'antil-media-manager' ) );
		}

		$boundary  = '---------------' . md5( uniqid( '', true ) );
		$folder_id = ! empty( $target_folder_id ) ? trim( $target_folder_id ) : trim( (string) ANTILMM_OAuth::get_setting( 'google_drive_folder_id', '' ) );

		$meta = array(
			'name'     => $file_name,
			'mimeType' => $file_type,
		);

		if ( ! empty( $folder_id ) ) {
			$meta['parents'] = array( $folder_id );
		}

		$body  = "--{$boundary}\r\n";
		$body .= "Content-Type: application/json; charset=UTF-8\r\n\r\n";
		$body .= wp_json_encode( $meta ) . "\r\n";
		$body .= "--{$boundary}\r\n";
		$body .= "Content-Type: {$file_type}\r\n\r\n";
		$body .= $file_data . "\r\n";
		$body .= "--{$boundary}--";

		$response = wp_remote_post(
			'https://www.googleapis.com/upload/drive/v3/files?uploadType=multipart',
			array(
				'timeout' => 90,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'multipart/related; boundary=' . $boundary,
				),
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code     = wp_remote_retrieve_response_code( $response );
		$res_body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ( 200 === $code || 201 === $code ) && ! empty( $res_body['id'] ) ) {
			$file_id = sanitize_text_field( $res_body['id'] );
			self::set_drive_file_public( $file_id, $access_token );
			return $file_id;
		}

		$err = isset( $res_body['error']['message'] ) ? sanitize_text_field( $res_body['error']['message'] ) : __( 'Google Drive upload failed.', 'antil-media-manager' );
		return new WP_Error( 'drive_error', $err );
	}

	/**
	 * Check if a file already exists in Google Drive by name and optional parent folder.
	 *
	 * @param string $file_name    File name.
	 * @param string $folder_id    Optional Drive folder ID.
	 * @param string $access_token Optional OAuth access token.
	 * @return string|false Google Drive file ID if found, false otherwise.
	 */
	public static function find_file_in_drive( $file_name, $folder_id = '', $access_token = '' ) {
		if ( empty( $access_token ) ) {
			$access_token = ANTILMM_OAuth::get_valid_access_token();
			if ( is_wp_error( $access_token ) || empty( $access_token ) ) {
				return false;
			}
		}

		$escaped_name = str_replace( "'", "\\'", $file_name );
		$query        = "name = '{$escaped_name}' and trashed = false";
		if ( ! empty( $folder_id ) ) {
			$escaped_folder = str_replace( "'", "\\'", trim( $folder_id ) );
			$query         .= " and '{$escaped_folder}' in parents";
		}

		$url      = 'https://www.googleapis.com/drive/v3/files?pageSize=1&fields=files(id,name)&q=' . rawurlencode( $query );
		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return false;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! empty( $body['files'][0]['id'] ) ) {
			return sanitize_text_field( $body['files'][0]['id'] );
		}

		return false;
	}

	/**
	 * Grant public reader permission to a Google Drive file so proxy & embeds can stream it.
	 *
	 * @param string $file_id      Google Drive File ID.
	 * @param string $access_token Access token.
	 * @return bool
	 */
	public static function set_drive_file_public( $file_id, $access_token ) {
		if ( empty( $file_id ) || empty( $access_token ) ) {
			return false;
		}

		$perm_res = wp_remote_post(
			'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file_id ) . '/permissions',
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization' => 'Bearer ' . $access_token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode(
					array(
						'role' => 'reader',
						'type' => 'anyone',
					)
				),
			)
		);

		return ! is_wp_error( $perm_res ) && 200 === wp_remote_retrieve_response_code( $perm_res );
	}

	/**
	 * Intercept WordPress Media uploads and offload to Google Drive.
	 *
	 * @param array  $upload  Upload result array from WordPress.
	 * @param string $context Upload context.
	 * @return array
	 */
	public function handle_media_upload_to_drive( $upload, $context ) {
		if ( empty( $upload['file'] ) || ! file_exists( $upload['file'] ) ) {
			return $upload;
		}

		// Never intercept plugin or theme zip uploads in WordPress admin upgrader screens.
		global $pagenow;
		if ( ! empty( $pagenow ) && in_array( $pagenow, array( 'update.php', 'plugin-install.php', 'theme-install.php' ), true ) ) {
			return $upload;
		}

		$user_id   = (int) get_current_user_id();
		$file_path = $upload['file'];
		$file_name = wp_basename( $file_path );
		$file_type = ! empty( $upload['type'] ) ? $upload['type'] : 'application/octet-stream';
		$file_size = (int) filesize( $file_path );

		// Capture real image dimensions BEFORE offloading.
		$img_width  = 0;
		$img_height = 0;
		if ( 0 === strpos( $file_type, 'image/' ) && 'image/svg+xml' !== $file_type ) {
			$dims = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $file_path ) : getimagesize( $file_path );
			if ( is_array( $dims ) && ! empty( $dims[0] ) && ! empty( $dims[1] ) ) {
				$img_width  = (int) $dims[0];
				$img_height = (int) $dims[1];
			}
		}

		// Resolve token: nonce-verified client token, user token, or admin CLI/cron token.
		$token = '';
		if ( isset( $_POST['antilmm_upload_nonce'], $_POST['antilmm_provided_token'] ) &&
			wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['antilmm_upload_nonce'] ) ), 'antilmm_nonce' ) &&
			current_user_can( 'upload_files' ) ) {
			$token = sanitize_text_field( wp_unslash( $_POST['antilmm_provided_token'] ) );
			if ( $user_id > 0 && ! empty( $token ) ) {
				ANTILMM_OAuth::save_user_token( $user_id, $token );
			}
		} elseif ( $user_id > 0 ) {
			$token = ANTILMM_OAuth::get_valid_access_token( $user_id );
		} else {
			$token = ANTILMM_OAuth::get_valid_access_token( 0 );
		}

		// If Google Drive is not configured yet (no Client ID and no token), allow normal local upload without breaking WP.
		$configured_client_id = trim( (string) ANTILMM_OAuth::get_setting( 'google_client_id', '' ) );
		if ( empty( $configured_client_id ) && ( is_wp_error( $token ) || empty( $token ) ) ) {
			return $upload;
		}

		if ( is_wp_error( $token ) || empty( $token ) ) {
			if ( file_exists( $file_path ) ) {
				wp_delete_file( $file_path );
			}
			return array(
				'error' => __( 'Your Google Drive session expired: Please refresh the page and try uploading again.', 'antil-media-manager' ),
			);
		}

		$file_id = self::upload_file_to_drive( $file_path, $file_name, $file_type, $user_id, $token );

		if ( is_wp_error( $file_id ) || empty( $file_id ) ) {
			ANTILMM_OAuth::clear_user_token( $user_id, false );

			if ( file_exists( $file_path ) ) {
				wp_delete_file( $file_path );
			}

			$err_msg   = is_wp_error( $file_id ) ? $file_id->get_error_message() : __( 'Unknown upload error.', 'antil-media-manager' );
			$lower_err = strtolower( $err_msg );
			if ( false !== strpos( $lower_err, 'authentication credentials' ) || false !== strpos( $lower_err, 'oauth' ) || false !== strpos( $lower_err, 'token' ) || false !== strpos( $lower_err, '401' ) ) {
				$friendly_error = __( 'Your Google Drive session expired: Please refresh the page and try uploading again.', 'antil-media-manager' );
			} else {
				$friendly_error = 'Google Drive upload failed: ' . $err_msg;
			}
			return array(
				'error' => $friendly_error,
			);
		}

		$effective_uid = $user_id > 0 ? $user_id : 1;
		$proxy_url     = ANTILMM_Proxy::get_proxied_url( $effective_uid, $file_id, 0, $file_name );

		// Prime local SSD cache immediately inside uploads/antil-media-manager.
		$cache_dir = ANTILMM_Proxy::get_cache_dir();
		if ( $cache_dir ) {
			$hash = ANTILMM_Proxy::get_cache_hash( $effective_uid, $file_id );
			$ext  = isset( ANTILMM_Proxy::MIME_EXT_MAP[ $file_type ] ) ? ANTILMM_Proxy::MIME_EXT_MAP[ $file_type ] : pathinfo( $file_name, PATHINFO_EXTENSION );
			if ( empty( $ext ) ) {
				$ext = 'bin';
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			$raw_bytes = file_get_contents( $file_path );
			if ( false !== $raw_bytes ) {
				ANTILMM_Proxy::write_cache_file( $cache_dir . '/' . $hash . '.' . $ext, $raw_bytes );
			}
		}

		$this->pending_uploads[ $file_path ] = array(
			'file_id'   => $file_id,
			'user_id'   => $effective_uid,
			'proxy_url' => $proxy_url,
			'file_name' => $file_name,
			'file_type' => $file_type,
			'filesize'  => $file_size,
			'width'     => $img_width,
			'height'    => $img_height,
		);

		add_action(
			'add_attachment',
			function ( $attachment_id ) use ( $file_id, $effective_uid, $proxy_url, $file_size ) {
				update_post_meta( $attachment_id, '_antilmm_drive_file_id', $file_id );
				update_post_meta( $attachment_id, '_antilmm_drive_user_id', $effective_uid );
				update_post_meta( $attachment_id, '_antilmm_drive_proxy_url', $proxy_url );
				update_post_meta( $attachment_id, '_antilmm_filesize', $file_size );

				if ( class_exists( 'ANTILMM_Cloud_Explorer' ) ) {
					ANTILMM_Cloud_Explorer::link_attachment( $file_id, $attachment_id );
				}
			},
			10,
			1
		);

		$upload_source = is_admin() ? 'library' : 'frontend';

		if ( class_exists( 'ANTILMM_Cloud_Explorer' ) ) {
			ANTILMM_Cloud_Explorer::record_file(
				array(
					'drive_id'    => $file_id,
					'user_id'     => $effective_uid,
					'file_name'   => $file_name,
					'file_type'   => $file_type,
					'file_size'   => $file_size,
					'proxied_url' => $proxy_url,
					'source'      => $upload_source,
				)
			);
		}

		$upload['url'] = $proxy_url;
		return $upload;
	}

	/**
	 * Build complete _wp_attachment_metadata for offloaded media and delete temporary local upload file.
	 *
	 * @param array  $metadata      Metadata generated by WordPress Core.
	 * @param int    $attachment_id Attachment ID.
	 * @param string $context       Context ('create' or 'update').
	 * @return array
	 */
	public function finalize_attachment_metadata_and_cleanup( $metadata, $attachment_id, $context = 'create' ) {
		$drive_file_id = get_post_meta( $attachment_id, '_antilmm_drive_file_id', true );
		if ( empty( $drive_file_id ) ) {
			return $metadata;
		}

		if ( ! is_array( $metadata ) ) {
			$metadata = array();
		}

		$attached_rel = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$upload_dir   = wp_upload_dir();
		$local_path   = ! empty( $attached_rel ) ? trailingslashit( $upload_dir['basedir'] ) . ltrim( $attached_rel, '/' ) : '';

		$pending = ( ! empty( $local_path ) && isset( $this->pending_uploads[ $local_path ] ) ) ? $this->pending_uploads[ $local_path ] : null;
		$user_id = (int) get_post_meta( $attachment_id, '_antilmm_drive_user_id', true );
		if ( $user_id <= 0 ) {
			$user_id = 1;
		}
		$mime = get_post_mime_type( $attachment_id );

		if ( empty( $metadata['file'] ) && ! empty( $attached_rel ) ) {
			$metadata['file'] = $attached_rel;
		}

		if ( empty( $metadata['filesize'] ) ) {
			if ( $pending && ! empty( $pending['filesize'] ) ) {
				$metadata['filesize'] = (int) $pending['filesize'];
			} elseif ( ! empty( $local_path ) && file_exists( $local_path ) ) {
				$metadata['filesize'] = (int) filesize( $local_path );
			} else {
				$cached = ANTILMM_Proxy::find_cached_file( $user_id, $drive_file_id );
				if ( $cached && file_exists( $cached['path'] ) ) {
					$metadata['filesize'] = (int) filesize( $cached['path'] );
				}
			}
		}

		if ( wp_attachment_is_image( $attachment_id ) || ( ! empty( $mime ) && 0 === strpos( $mime, 'image/' ) ) ) {
			if ( empty( $metadata['width'] ) || empty( $metadata['height'] ) ) {
				if ( $pending && ! empty( $pending['width'] ) && ! empty( $pending['height'] ) ) {
					$metadata['width']  = (int) $pending['width'];
					$metadata['height'] = (int) $pending['height'];
				} elseif ( ! empty( $local_path ) && file_exists( $local_path ) ) {
					$dims = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $local_path ) : getimagesize( $local_path );
					if ( is_array( $dims ) && ! empty( $dims[0] ) && ! empty( $dims[1] ) ) {
						$metadata['width']  = (int) $dims[0];
						$metadata['height'] = (int) $dims[1];
					}
				} else {
					$cached = ANTILMM_Proxy::find_cached_file( $user_id, $drive_file_id );
					if ( $cached && file_exists( $cached['path'] ) ) {
						$dims = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $cached['path'] ) : getimagesize( $cached['path'] );
						if ( is_array( $dims ) && ! empty( $dims[0] ) && ! empty( $dims[1] ) ) {
							$metadata['width']  = (int) $dims[0];
							$metadata['height'] = (int) $dims[1];
						}
					}
				}
			}

			if ( empty( $metadata['width'] ) ) {
				$metadata['width'] = 1200;
			}
			if ( empty( $metadata['height'] ) ) {
				$metadata['height'] = 675;
			}

			$metadata['sizes'] = self::build_virtual_image_sizes(
				(int) $metadata['width'],
				(int) $metadata['height'],
				wp_basename( ! empty( $metadata['file'] ) ? $metadata['file'] : 'image.webp' ),
				$mime ? $mime : 'image/webp'
			);

			if ( empty( $metadata['image_meta'] ) ) {
				$metadata['image_meta'] = array(
					'aperture'          => '0',
					'credit'            => '',
					'camera'            => '',
					'caption'           => '',
					'created_timestamp' => '0',
					'copyright'         => '',
					'focal_length'      => '0',
					'iso'               => '0',
					'shutter_speed'     => '0',
					'title'             => '',
					'orientation'       => '0',
					'keywords'          => array(),
				);
			}
		}

		// Delete temporary local upload file so web hosting disk stays free.
		if ( ! empty( $local_path ) && file_exists( $local_path ) ) {
			wp_delete_file( $local_path );
			update_post_meta( $attachment_id, '_antilmm_local_deleted', 1 );
			unset( $this->pending_uploads[ $local_path ] );
		}

		return $metadata;
	}

	/**
	 * Build standard WordPress virtual sub-sizes array proportionally from original image width & height.
	 *
	 * @param int    $orig_w    Original width.
	 * @param int    $orig_h    Original height.
	 * @param string $filename  Base filename.
	 * @param string $mime_type MIME type.
	 * @return array
	 */
	public static function build_virtual_image_sizes( $orig_w, $orig_h, $filename, $mime_type ) {
		$sizes          = array();
		$standard_boxes = array(
			'thumbnail'    => array( 150, 150, true ),
			'medium'       => array( 300, 300, false ),
			'medium_large' => array( 768, 0, false ),
			'large'        => array( 1024, 1024, false ),
			'full'         => array( $orig_w, $orig_h, false ),
		);

		foreach ( $standard_boxes as $size_name => $box ) {
			list( $max_w, $max_h, $crop ) = $box;
			if ( 'full' === $size_name ) {
				$w = $orig_w;
				$h = $orig_h;
			} elseif ( $crop ) {
				$w = min( $orig_w, $max_w );
				$h = min( $orig_h, $max_h );
			} else {
				list( $w, $h ) = wp_constrain_dimensions( $orig_w, $orig_h, $max_w, $max_h );
			}

			$sizes[ $size_name ] = array(
				'file'      => $filename,
				'width'     => (int) $w,
				'height'    => (int) $h,
				'mime-type' => $mime_type,
			);
		}

		return $sizes;
	}

	/**
	 * Disable physical sub-size creation on server disk during upload.
	 *
	 * @param array $sizes         Registered image sizes.
	 * @param array $image_meta    Image metadata.
	 * @param int   $attachment_id Attachment ID.
	 * @return array
	 */
	public function filter_intermediate_image_sizes( $sizes, $image_meta, $attachment_id = 0 ) {
		if ( $attachment_id && get_post_meta( $attachment_id, '_antilmm_drive_file_id', true ) ) {
			return array();
		}
		return $sizes;
	}

	/**
	 * Delete local cache and optionally delete file from Google Drive when attachment is removed.
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public function handle_delete_attachment( $attachment_id ) {
		$drive_file_id = get_post_meta( $attachment_id, '_antilmm_drive_file_id', true );
		if ( empty( $drive_file_id ) ) {
			return;
		}

		$user_id = (int) get_post_meta( $attachment_id, '_antilmm_drive_user_id', true );
		if ( $user_id <= 0 ) {
			$user_id = 1;
		}

		ANTILMM_Proxy::invalidate_cache( $user_id, $drive_file_id );

		$sync_delete = get_option( 'antilmm_sync_delete_to_drive', '1' );
		if ( '1' === (string) $sync_delete ) {
			$token = ANTILMM_OAuth::get_valid_access_token( $user_id );
			if ( ! is_wp_error( $token ) && ! empty( $token ) ) {
				wp_remote_request(
					'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $drive_file_id ),
					array(
						'method'  => 'DELETE',
						'timeout' => 15,
						'headers' => array(
							'Authorization' => 'Bearer ' . $token,
						),
					)
				);
			}
		}
	}

	/**
	 * Enqueue Google GSI client & uploader interceptor scripts and styles using wp_enqueue_*.
	 *
	 * @param string $hook Optional admin page hook.
	 */
	public function enqueue_scripts( $hook = '' ) {
		// Only load uploader assets when user can upload files (admin or logged-in frontend uploader).
		if ( ! is_user_logged_in() || ! current_user_can( 'upload_files' ) ) {
			return;
		}

		$client_id = trim( (string) ANTILMM_OAuth::get_setting( 'google_client_id', '' ) );
		if ( empty( $client_id ) ) {
			return;
		}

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

		wp_enqueue_style(
			'antilmm-uploader-style',
			ANTILMM_PLUGIN_URL . 'assets/css/antilmm-uploader.css',
			array(),
			ANTILMM_VERSION
		);

		wp_enqueue_script(
			'antilmm-uploader-script',
			ANTILMM_PLUGIN_URL . 'assets/js/antilmm-uploader.js',
			array(),
			ANTILMM_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);

		$current_user_id = (int) get_current_user_id();
		$is_admin_user   = current_user_can( 'manage_options' );
		$existing_token  = '';
		if ( $current_user_id ) {
			$token_val = ANTILMM_OAuth::get_valid_access_token( $current_user_id );
			if ( ! is_wp_error( $token_val ) && ! empty( $token_val ) ) {
				$existing_token = $token_val;
			}
		}

		wp_localize_script(
			'antilmm-uploader-script',
			'antilmmUploaderData',
			array(
				'ajax_url'       => admin_url( 'admin-ajax.php' ),
				'nonce'          => wp_create_nonce( 'antilmm_nonce' ),
				'client_id'      => $client_id,
				'user_id'        => $current_user_id,
				'is_admin'       => $is_admin_user,
				'existing_token' => $existing_token,
				'plugin_name'    => 'Antil Media Manager',
			)
		);
	}
}
