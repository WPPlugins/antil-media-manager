<?php
/**
 * Antil Media Manager — Universal Cloud Media Proxy & Byte-Range Streamer
 *
 * Supports:
 * - /antilmm-media/{user_id}/{file_id}/{seo-filename.ext}
 * - /antilmm-media/{user_id}/{file_id}/
 * - Images, Video (HTTP 206 Range Streaming), Audio (HTTP 206), Documents, Spreadsheets, Archives
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ANTILMM_Proxy {

	/** @var ANTILMM_Proxy|null */
	private static $instance = null;

	/** @var string Cache directory inside wp_upload_dir()['basedir'] matching plugin slug */
	const CACHE_DIR = 'antil-media-manager';

	/** @var array Comprehensive MIME to file extension mapping for all WP Media Library types */
	const MIME_EXT_MAP = array(
		// Images.
		'image/jpeg'       => 'jpg',
		'image/png'        => 'png',
		'image/webp'       => 'webp',
		'image/gif'        => 'gif',
		'image/svg+xml'    => 'svg',
		'image/avif'       => 'avif',
		'image/bmp'        => 'bmp',
		'image/x-icon'     => 'ico',
		// Video.
		'video/mp4'        => 'mp4',
		'video/webm'       => 'webm',
		'video/ogg'        => 'ogv',
		'video/quicktime'  => 'mov',
		'video/x-matroska' => 'mkv',
		'video/x-msvideo'  => 'avi',
		'video/x-m4v'      => 'm4v',
		// Audio.
		'audio/mpeg'       => 'mp3',
		'audio/mp3'        => 'mp3',
		'audio/wav'        => 'wav',
		'audio/x-wav'      => 'wav',
		'audio/ogg'        => 'ogg',
		'audio/mp4'        => 'm4a',
		'audio/x-m4a'      => 'm4a',
		'audio/flac'       => 'flac',
		'audio/aac'        => 'aac',
		// Documents.
		'application/pdf'                                                           => 'pdf',
		'application/msword'                                                        => 'doc',
		'application/vnd.openxmlformats-officedocument.wordprocessingml.document'   => 'docx',
		'application/vnd.ms-powerpoint'                                             => 'ppt',
		'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
		'application/vnd.oasis.opendocument.text'                                   => 'odt',
		'application/rtf'                                                           => 'rtf',
		'text/plain'                                                                => 'txt',
		// Spreadsheets.
		'application/vnd.ms-excel'                                                  => 'xls',
		'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'         => 'xlsx',
		'text/csv'                                                                  => 'csv',
		'application/vnd.oasis.opendocument.spreadsheet'                            => 'ods',
		// Archives.
		'application/zip'              => 'zip',
		'application/x-rar-compressed' => 'rar',
		'application/vnd.rar'          => 'rar',
		'application/x-7z-compressed'  => '7z',
		'application/x-tar'            => 'tar',
		'application/gzip'             => 'gz',
		// Fallback binary.
		'application/octet-stream'     => 'bin',
	);

	/**
	 * Allowed MIME types.
	 *
	 * @return array
	 */
	public static function get_allowed_mimes() {
		return array_keys( self::MIME_EXT_MAP );
	}

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_rewrite_rules' ), 1 );
		add_action( 'generate_rewrite_rules', array( $this, 'register_rewrite_rules' ), 1 );
		add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
		add_action( 'parse_request', array( $this, 'handle_proxy_request' ), 0 );
		add_action( 'template_redirect', array( $this, 'handle_proxy_request' ), 0 );
		if ( did_action( 'init' ) ) {
			$this->register_rewrite_rules();
		}
	}

	/**
	 * Register rewrite rules for /antilmm-media/ with optional filename.
	 */
	public function register_rewrite_rules() {
		add_rewrite_rule(
			'^antilmm-media/([0-9]+)/([a-zA-Z0-9_-]+)(?:/([^/]+))?/?$',
			'index.php?antilmm_drive_user_id=$matches[1]&antilmm_drive_file_id=$matches[2]&antilmm_drive_filename=$matches[3]',
			'top'
		);
	}

	/**
	 * Register custom query vars.
	 *
	 * @param array $vars Existing query vars.
	 * @return array
	 */
	public function register_query_vars( $vars ) {
		$vars[] = 'antilmm_drive_user_id';
		$vars[] = 'antilmm_drive_file_id';
		$vars[] = 'antilmm_drive_filename';
		return $vars;
	}

	/**
	 * Handle incoming proxy requests.
	 */
	public function handle_proxy_request() {
		$user_id  = get_query_var( 'antilmm_drive_user_id' );
		$file_id  = get_query_var( 'antilmm_drive_file_id' );
		$filename = get_query_var( 'antilmm_drive_filename' );

		if ( ( empty( $user_id ) || empty( $file_id ) ) && isset( $_SERVER['REQUEST_URI'] ) ) {
			$request_uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
			$req_path    = trim( (string) wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );
			$home_path   = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
			if ( ! empty( $home_path ) && 0 === strpos( $req_path, $home_path . '/' ) ) {
				$req_path = substr( $req_path, strlen( $home_path ) + 1 );
			}
			if ( preg_match( '#^antilmm-media/(\d+)/([a-zA-Z0-9_-]+)(?:/([^/]+))?#i', $req_path, $matches ) ) {
				$user_id  = absint( $matches[1] );
				$file_id  = sanitize_text_field( $matches[2] );
				$filename = isset( $matches[3] ) ? sanitize_file_name( rawurldecode( $matches[3] ) ) : '';
			}
		}

		if ( empty( $user_id ) || empty( $file_id ) ) {
			return;
		}

		$user_id = absint( $user_id );
		$file_id = sanitize_text_field( $file_id );

		if ( ! preg_match( '/^[a-zA-Z0-9_-]{10,}$/', $file_id ) ) {
			status_header( 400 );
			header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
			header( 'Pragma: no-cache' );
			header( 'Expires: 0' );
			echo esc_html__( 'Invalid file ID.', 'antil-media-manager' );
			exit;
		}

		if ( $this->serve_from_cache( $user_id, $file_id, $filename ) ) {
			exit;
		}

		$this->fetch_and_serve( $user_id, $file_id, $filename );
		exit;
	}

	/**
	 * Write file contents safely via WP_Filesystem inside uploads directory.
	 *
	 * @param string $path    Destination file path inside uploads.
	 * @param string $content Binary or text content.
	 * @return bool
	 */
	public static function write_cache_file( $path, $content ) {
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( $wp_filesystem ) {
			return (bool) $wp_filesystem->put_contents( $path, $content, FS_CHMOD_FILE );
		}
		return false;
	}

	/**
	 * Get local cache directory inside wp_upload_dir()['basedir'].
	 *
	 * @return string|false
	 */
	public static function get_cache_dir() {
		$upload_dir = wp_upload_dir();
		if ( ! empty( $upload_dir['error'] ) || empty( $upload_dir['basedir'] ) ) {
			return false;
		}

		$cache_path = trailingslashit( $upload_dir['basedir'] ) . self::CACHE_DIR;

		if ( ! file_exists( $cache_path ) ) {
			wp_mkdir_p( $cache_path );
			$htaccess = $cache_path . '/.htaccess';
			if ( ! file_exists( $htaccess ) ) {
				self::write_cache_file( $htaccess, "Options -Indexes\n<FilesMatch \".*\">\n    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n    <IfModule !mod_authz_core.c>\n        Order allow,deny\n        Deny from all\n    </IfModule>\n</FilesMatch>\n" );
			}
			$index_file = $cache_path . '/index.php';
			if ( ! file_exists( $index_file ) ) {
				self::write_cache_file( $index_file, "<?php\n// Silence is golden.\n" );
			}
		}

		return $cache_path;
	}

	/**
	 * Get deterministic cache hash.
	 *
	 * @param int    $user_id User ID.
	 * @param string $file_id Drive File ID.
	 * @return string
	 */
	public static function get_cache_hash( $user_id, $file_id ) {
		return hash( 'sha256', absint( $user_id ) . ':' . $file_id );
	}

	/**
	 * Locate existing cached file on disk for a given user_id and file_id.
	 *
	 * @param int    $user_id User ID.
	 * @param string $file_id Drive File ID.
	 * @return array|false
	 */
	public static function find_cached_file( $user_id, $file_id ) {
		$cache_dir = self::get_cache_dir();
		if ( ! $cache_dir ) {
			return false;
		}

		$hash = self::get_cache_hash( $user_id, $file_id );

		foreach ( self::MIME_EXT_MAP as $mime => $ext ) {
			$cached_file = $cache_dir . '/' . $hash . '.' . $ext;
			if ( file_exists( $cached_file ) && filesize( $cached_file ) > 0 ) {
				return array(
					'path' => $cached_file,
					'mime' => $mime,
					'ext'  => $ext,
				);
			}
		}

		return false;
	}

	/**
	 * Serve file from local SSD cache with HTTP 206 Byte-Range support.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $file_id  Drive File ID.
	 * @param string $filename Optional filename.
	 * @return bool
	 */
	private function serve_from_cache( $user_id, $file_id, $filename = '' ) {
		$found = self::find_cached_file( $user_id, $file_id );
		if ( ! $found ) {
			return false;
		}

		$this->stream_file_response( $found['path'], $found['mime'], 'HIT', $filename );
		return true;
	}

	/**
	 * Send file response with complete HTTP 206 Byte-Range streaming and caching headers.
	 *
	 * @param string $file_path    Local cache file path.
	 * @param string $mime         MIME type.
	 * @param string $cache_status Cache status label.
	 * @param string $filename     Output filename.
	 */
	private function stream_file_response( $file_path, $mime, $cache_status = 'HIT', $filename = '' ) {
		if ( ! file_exists( $file_path ) ) {
			return;
		}

		$file_size = (int) filesize( $file_path );
		$out_name  = ! empty( $filename ) ? sanitize_file_name( wp_basename( $filename ) ) : wp_basename( $file_path );
		$is_active = $this->is_active_media_mime( $mime );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		$start  = 0;
		$end    = $file_size - 1;
		$length = $file_size;

		if ( isset( $_SERVER['HTTP_RANGE'] ) ) {
			$range_header = sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) );
			if ( preg_match( '/bytes=(\d*)-(\d*)/i', $range_header, $matches ) ) {
				if ( '' !== $matches[1] ) {
					$start = (int) $matches[1];
				}
				if ( '' !== $matches[2] ) {
					$end = (int) $matches[2];
				}

				if ( $start > $end || $start >= $file_size || $end >= $file_size ) {
					status_header( 416 );
					header( 'Content-Range: bytes */' . $file_size );
					exit;
				}

				$length = $end - $start + 1;
				status_header( 206 );
				header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $file_size );
			} else {
				status_header( 200 );
			}
		} else {
			status_header( 200 );
		}

		header( 'Content-Type: ' . ( $is_active ? 'application/octet-stream' : $mime ) );
		header( 'Content-Length: ' . $length );
		header( 'Accept-Ranges: bytes' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: public, max-age=31536000, stale-while-revalidate=86400' );
		header( 'X-AntilMM-Cache: ' . $cache_status );
		if ( $is_active ) {
			header( "Content-Security-Policy: default-src 'none'; sandbox;" );
			header( 'Content-Disposition: attachment; filename="' . $out_name . '"' );
		} else {
			header( 'Content-Disposition: inline; filename="' . $out_name . '"' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Required for HTTP 206 chunked byte-range media streaming.
		$fp = fopen( $file_path, 'rb' );
		if ( ! $fp ) {
			exit;
		}

		if ( $start > 0 ) {
			fseek( $fp, $start );
		}

		$chunk_size = 1024 * 64;
		$bytes_sent = 0;
		while ( ! feof( $fp ) && ( $bytes_sent < $length ) && ( 0 === connection_status() ) ) {
			$read_size = min( $chunk_size, $length - $bytes_sent );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Chunked byte stream reading.
			$buffer = fread( $fp, $read_size );
			if ( false === $buffer ) {
				break;
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary media stream data cannot be HTML-escaped.
			echo $buffer;
			flush();
			$bytes_sent += strlen( $buffer );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream resource cleanup.
		fclose( $fp );
		exit;
	}

	/**
	 * Fetch from Google Drive API and cache + serve.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $file_id  Drive File ID.
	 * @param string $filename Optional filename.
	 */
	private function fetch_and_serve( $user_id, $file_id, $filename = '' ) {
		$access_token = ANTILMM_OAuth::get_valid_access_token( $user_id );

		if ( is_wp_error( $access_token ) || empty( $access_token ) ) {
			$this->fallback_direct_serve( $user_id, $file_id, $filename );
			return;
		}

		$api_url  = 'https://www.googleapis.com/drive/v3/files/' . rawurlencode( $file_id ) . '?alt=media';
		$response = wp_remote_get(
			$api_url,
			array(
				'timeout'    => 30,
				'headers'    => array( 'Authorization' => 'Bearer ' . $access_token ),
				'stream'     => false,
				'decompress' => false,
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			$this->fallback_direct_serve( $user_id, $file_id, $filename );
			return;
		}

		$content_type = wp_remote_retrieve_header( $response, 'content-type' );
		$body         = wp_remote_retrieve_body( $response );

		if ( empty( $body ) ) {
			$this->fallback_direct_serve( $user_id, $file_id, $filename );
			return;
		}

		$clean_mime = $this->detect_mime_type( $content_type, $body, $filename );

		if ( false !== strpos( $clean_mime, 'text/html' ) || '<!DOCTYPE html>' === substr( ltrim( $body ), 0, 15 ) ) {
			$this->fallback_direct_serve( $user_id, $file_id, $filename );
			return;
		}

		$cache_dir = self::get_cache_dir();
		if ( $cache_dir ) {
			$hash        = self::get_cache_hash( $user_id, $file_id );
			$ext         = isset( self::MIME_EXT_MAP[ $clean_mime ] ) ? self::MIME_EXT_MAP[ $clean_mime ] : 'jpg';
			$cached_path = $cache_dir . '/' . $hash . '.' . $ext;
			self::write_cache_file( $cached_path, $body );
			if ( file_exists( $cached_path ) ) {
				$this->stream_file_response( $cached_path, $clean_mime, 'MISS', $filename );
			}
		}

		$is_active = $this->is_active_media_mime( $clean_mime, $body );
		$out_name  = ! empty( $filename ) ? sanitize_file_name( wp_basename( $filename ) ) : 'media';

		status_header( 200 );
		header( 'Content-Type: ' . ( $is_active ? 'application/octet-stream' : $clean_mime ) );
		header( 'Accept-Ranges: bytes' );
		header( 'Access-Control-Allow-Origin: *' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $body ) );
		header( 'Cache-Control: public, max-age=31536000, stale-while-revalidate=86400' );
		header( 'X-AntilMM-Cache: MISS' );
		if ( $is_active ) {
			header( "Content-Security-Policy: default-src 'none'; sandbox;" );
			header( 'Content-Disposition: attachment; filename="' . $out_name . '"' );
		} else {
			header( 'Content-Disposition: inline; filename="' . $out_name . '"' );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary media stream; active formats (SVG/HTML/XML) are forced as attachment with nosniff and sandbox CSP.
		echo $body;
		exit;
	}

	/**
	 * Fallback to direct Google stream/download if API token is missing or expired.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $file_id  Drive File ID.
	 * @param string $filename Optional filename.
	 */
	private function fallback_direct_serve( $user_id, $file_id, $filename = '' ) {
		$fb_url = 'https://drive.google.com/uc?export=download&id=' . rawurlencode( $file_id );

		$fb_res = wp_remote_get(
			$fb_url,
			array(
				'timeout'     => 25,
				'sslverify'   => true,
				'decompress'  => false,
				'redirection' => 5,
			)
		);

		if ( ! is_wp_error( $fb_res ) && 200 === wp_remote_retrieve_response_code( $fb_res ) ) {
			$body = wp_remote_retrieve_body( $fb_res );
			if ( ! empty( $body ) && strlen( $body ) > 100 ) {
				$c_type     = wp_remote_retrieve_header( $fb_res, 'content-type' );
				$clean_mime = $this->detect_mime_type( $c_type, $body, $filename );

				if ( false === strpos( $clean_mime, 'text/html' ) && '<!DOCTYPE html>' !== substr( ltrim( $body ), 0, 15 ) ) {
					$cache_dir = self::get_cache_dir();
					if ( $cache_dir ) {
						$hash        = self::get_cache_hash( $user_id, $file_id );
						$ext         = isset( self::MIME_EXT_MAP[ $clean_mime ] ) ? self::MIME_EXT_MAP[ $clean_mime ] : 'jpg';
						$cached_path = $cache_dir . '/' . $hash . '.' . $ext;
						self::write_cache_file( $cached_path, $body );
						if ( file_exists( $cached_path ) ) {
							$this->stream_file_response( $cached_path, $clean_mime, 'FALLBACK-HIT', $filename );
						}
					}

					$is_active = $this->is_active_media_mime( $clean_mime, $body );
					$out_name  = ! empty( $filename ) ? sanitize_file_name( wp_basename( $filename ) ) : 'media';

					status_header( 200 );
					header( 'Content-Type: ' . ( $is_active ? 'application/octet-stream' : $clean_mime ) );
					header( 'Accept-Ranges: bytes' );
					header( 'Access-Control-Allow-Origin: *' );
					header( 'X-Content-Type-Options: nosniff' );
					header( 'Content-Length: ' . strlen( $body ) );
					header( 'Cache-Control: public, max-age=604800, stale-while-revalidate=86400' );
					header( 'X-AntilMM-Cache: FALLBACK-HIT' );
					if ( $is_active ) {
						header( "Content-Security-Policy: default-src 'none'; sandbox;" );
						header( 'Content-Disposition: attachment; filename="' . $out_name . '"' );
					} else {
						header( 'Content-Disposition: inline; filename="' . $out_name . '"' );
					}
					// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary media stream; active formats (SVG/HTML/XML) are forced as attachment with nosniff and sandbox CSP.
					echo $body;
					exit;
				}
			}
		}

		status_header( 404 );
		header( 'Cache-Control: no-cache, no-store, must-revalidate, max-age=0' );
		header( 'Pragma: no-cache' );
		header( 'Expires: 0' );
		echo esc_html__( 'File not found.', 'antil-media-manager' );
		exit;
	}

	/**
	 * Check whether a MIME type or payload represents an active/scriptable format (e.g. SVG, HTML, XML, JS).
	 *
	 * @param string $mime MIME type.
	 * @param string $body Optional response payload sample.
	 * @return bool
	 */
	private function is_active_media_mime( $mime, $body = '' ) {
		$mime_lower   = strtolower( trim( (string) $mime ) );
		$active_mimes = array(
			'image/svg+xml',
			'text/html',
			'application/xhtml+xml',
			'text/xml',
			'application/xml',
			'text/javascript',
			'application/javascript',
			'application/x-javascript',
		);

		if ( in_array( $mime_lower, $active_mimes, true ) || false !== strpos( $mime_lower, 'svg' ) ) {
			return true;
		}

		if ( '' !== $body ) {
			$head = strtolower( ltrim( substr( $body, 0, 256 ) ) );
			if ( false !== strpos( $head, '<svg' ) || false !== strpos( $head, '<!doctype html' ) || false !== strpos( $head, '<html' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Detect accurate MIME type from headers, magic bytes, or filename extension.
	 *
	 * @param string $content_type_header HTTP Content-Type header.
	 * @param string $body                Binary payload.
	 * @param string $filename            Optional filename.
	 * @return string
	 */
	private function detect_mime_type( $content_type_header, $body, $filename = '' ) {
		$clean_mime = '';
		if ( ! empty( $content_type_header ) ) {
			$parts      = explode( ';', $content_type_header );
			$clean_mime = trim( strtolower( $parts[0] ) );
		}

		if ( '%PDF' === substr( $body, 0, 4 ) ) {
			return 'application/pdf';
		}
		if ( 'RIFF' === substr( $body, 0, 4 ) && 'WEBP' === substr( $body, 8, 4 ) ) {
			return 'image/webp';
		}
		if ( "\x89PNG\r\n\x1a\n" === substr( $body, 0, 8 ) ) {
			return 'image/png';
		}
		if ( "\xff\xd8\xff" === substr( $body, 0, 3 ) ) {
			return 'image/jpeg';
		}
		if ( 'GIF8' === substr( $body, 0, 4 ) ) {
			return 'image/gif';
		}

		if ( ( empty( $clean_mime ) || 'application/octet-stream' === $clean_mime || 'binary/octet-stream' === $clean_mime ) && ! empty( $filename ) ) {
			$check = wp_check_filetype( $filename );
			if ( ! empty( $check['type'] ) ) {
				$clean_mime = $check['type'];
			}
		}

		if ( empty( $clean_mime ) || ! isset( self::MIME_EXT_MAP[ $clean_mime ] ) ) {
			$clean_mime = 'image/jpeg';
		}

		return $clean_mime;
	}

	/**
	 * Generate the proxied URL for a given user, file_id, and optional filename.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $file_id  Drive File ID.
	 * @param int    $version  Optional cache-busting version.
	 * @param string $filename Optional SEO filename.
	 * @return string
	 */
	public static function get_proxied_url( $user_id, $file_id, $version = 0, $filename = '' ) {
		$base_path = '/antilmm-media/' . absint( $user_id ) . '/' . rawurlencode( $file_id );
		if ( ! empty( $filename ) ) {
			$clean_name = sanitize_file_name( wp_basename( $filename ) );
			if ( ! empty( $clean_name ) ) {
				$url = home_url( $base_path . '/' . rawurlencode( $clean_name ) );
			} else {
				$url = home_url( $base_path . '/' );
			}
		} else {
			$url = home_url( $base_path . '/' );
		}

		if ( ! empty( $version ) ) {
			$url = add_query_arg( 'v', absint( $version ), $url );
		}
		return $url;
	}

	/**
	 * Helper wrapper matching migrator argument order.
	 *
	 * @param string $file_id   Drive File ID.
	 * @param string $file_name Filename.
	 * @param int    $user_id   User ID.
	 * @return string
	 */
	public static function build_proxy_url( $file_id, $file_name, $user_id ) {
		return self::get_proxied_url( $user_id, $file_id, 0, $file_name );
	}

	/**
	 * Invalidate (delete) local cache for a user & file_id.
	 *
	 * @param int    $user_id User ID.
	 * @param string $file_id Drive File ID.
	 */
	public static function invalidate_cache( $user_id, $file_id ) {
		$cache_dir = self::get_cache_dir();
		if ( ! $cache_dir || ! file_exists( $cache_dir ) ) {
			return;
		}

		$hash = self::get_cache_hash( $user_id, $file_id );

		foreach ( self::MIME_EXT_MAP as $mime => $ext ) {
			$file = $cache_dir . '/' . $hash . '.' . $ext;
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}
}
