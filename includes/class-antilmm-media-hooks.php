<?php
/**
 * Antil Media Manager — Universal WordPress Core, Media Library & SEO Integration Hooks
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ANTILMM_Media_Hooks {

	/** @var ANTILMM_Media_Hooks|null */
	private static $instance = null;

	/** @var bool Guard against recursion when healing metadata */
	private $healing_meta = false;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_filter( 'wp_get_attachment_url', array( $this, 'filter_attachment_url' ), 10, 2 );
		add_filter( 'wp_get_attachment_metadata', array( $this, 'filter_attachment_metadata' ), 10, 2 );
		add_filter( 'image_downsize', array( $this, 'filter_image_downsize' ), 10, 3 );
		add_filter( 'wp_get_attachment_image_src', array( $this, 'filter_attachment_image_src' ), 10, 4 );
		add_filter( 'wp_prepare_attachment_for_js', array( $this, 'filter_attachment_for_js' ), 10, 3 );
		add_filter( 'attachment_url_to_postid', array( $this, 'filter_attachment_url_to_postid' ), 10, 2 );
		add_filter( 'get_attached_file', array( $this, 'filter_get_attached_file' ), 10, 2 );
		add_action( 'wp_head', array( $this, 'maybe_output_fallback_opengraph' ), 5 );
	}

	/**
	 * Get Drive File ID for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function get_drive_file_id( $attachment_id ) {
		if ( empty( $attachment_id ) ) {
			return '';
		}
		$fid = get_post_meta( $attachment_id, '_antilmm_drive_file_id', true );
		return (string) $fid;
	}

	/**
	 * Get Drive User ID for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return int
	 */
	public static function get_drive_user_id( $attachment_id ) {
		$uid = get_post_meta( $attachment_id, '_antilmm_drive_user_id', true );
		return $uid ? absint( $uid ) : 1;
	}

	/**
	 * Get clean filename with extension for an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return string
	 */
	public static function get_attachment_filename( $attachment_id ) {
		$attached = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$mime     = get_post_mime_type( $attachment_id );
		$is_image = wp_attachment_is_image( $attachment_id ) || ( 0 === strpos( (string) $mime, 'image/' ) );

		if ( $is_image ) {
			$custom_ext = trim( (string) get_option( 'antilmm_custom_image_ext', 'webp' ), '. ' );
			$ext        = ! empty( $custom_ext ) ? sanitize_key( $custom_ext ) : 'webp';

			$post = get_post( $attachment_id );
			$slug = ( $post && ! empty( $post->post_name ) ) ? $post->post_name : '';
			if ( empty( $slug ) && ! empty( $attached ) ) {
				$slug = pathinfo( wp_basename( $attached ), PATHINFO_FILENAME );
			}
			if ( empty( $slug ) ) {
				$slug = 'media-' . $attachment_id;
			}
			$slug = preg_replace( '/\.[a-zA-Z0-9]+$/', '', $slug );

			return sanitize_file_name( $slug . '.' . $ext );
		}

		if ( ! empty( $attached ) ) {
			$base = wp_basename( $attached );
			if ( ! empty( $base ) && false !== strpos( $base, '.' ) ) {
				return $base;
			}
		}

		$ext  = isset( ANTILMM_Proxy::MIME_EXT_MAP[ $mime ] ) ? ANTILMM_Proxy::MIME_EXT_MAP[ $mime ] : 'bin';
		$post = get_post( $attachment_id );
		$slug = ( $post && ! empty( $post->post_name ) ) ? $post->post_name : 'media-' . $attachment_id;

		return sanitize_file_name( $slug . '.' . $ext );
	}

	/**
	 * Filter wp_get_attachment_url to return SEO-friendly proxy URL.
	 *
	 * @param string $url     Original attachment URL.
	 * @param int    $post_id Attachment ID.
	 * @return string
	 */
	public function filter_attachment_url( $url, $post_id ) {
		$drive_file_id = self::get_drive_file_id( $post_id );
		if ( ! empty( $drive_file_id ) ) {
			$user_id  = self::get_drive_user_id( $post_id );
			$filename = self::get_attachment_filename( $post_id );
			return ANTILMM_Proxy::get_proxied_url( $user_id, $drive_file_id, 0, $filename );
		}
		return $url;
	}

	/**
	 * Auto-heal missing or incomplete _wp_attachment_metadata on-the-fly for offloaded attachments.
	 *
	 * @param array|false $data          Attachment metadata.
	 * @param int         $attachment_id Attachment ID.
	 * @return array|false
	 */
	public function filter_attachment_metadata( $data, $attachment_id ) {
		if ( $this->healing_meta ) {
			return $data;
		}

		$drive_file_id = self::get_drive_file_id( $attachment_id );
		if ( empty( $drive_file_id ) ) {
			return $data;
		}

		$is_image = wp_attachment_is_image( $attachment_id );

		if ( is_array( $data ) && ! empty( $data['filesize'] ) ) {
			if ( ! $is_image || ( ! empty( $data['width'] ) && ! empty( $data['height'] ) && ! empty( $data['sizes'] ) ) ) {
				return $data;
			}
		}

		$this->healing_meta = true;
		$healed             = self::build_or_repair_attachment_metadata( $attachment_id, is_array( $data ) ? $data : array() );
		if ( ! empty( $healed ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_metadata', $healed );
			$data = $healed;
		}
		$this->healing_meta = false;

		return $data;
	}

	/**
	 * Build or repair _wp_attachment_metadata for an offloaded attachment.
	 *
	 * @param int   $attachment_id Attachment ID.
	 * @param array $existing      Existing metadata array.
	 * @return array
	 */
	public static function build_or_repair_attachment_metadata( $attachment_id, $existing = array() ) {
		$drive_file_id = self::get_drive_file_id( $attachment_id );
		if ( empty( $drive_file_id ) ) {
			return $existing;
		}

		$user_id      = self::get_drive_user_id( $attachment_id );
		$attached_rel = get_post_meta( $attachment_id, '_wp_attached_file', true );
		$filename     = self::get_attachment_filename( $attachment_id );
		$mime         = get_post_mime_type( $attachment_id );
		$cached       = ANTILMM_Proxy::find_cached_file( $user_id, $drive_file_id );

		$meta = is_array( $existing ) ? $existing : array();

		if ( empty( $meta['file'] ) ) {
			$meta['file'] = ! empty( $attached_rel ) ? $attached_rel : gmdate( 'Y/m/' ) . $filename;
		}

		if ( empty( $meta['filesize'] ) ) {
			$saved_size = (int) get_post_meta( $attachment_id, '_antilmm_filesize', true );
			if ( $saved_size > 0 ) {
				$meta['filesize'] = $saved_size;
			} elseif ( $cached && file_exists( $cached['path'] ) ) {
				$meta['filesize'] = (int) filesize( $cached['path'] );
			}
		}

		if ( wp_attachment_is_image( $attachment_id ) || ( ! empty( $mime ) && 0 === strpos( $mime, 'image/' ) ) ) {
			if ( empty( $meta['width'] ) || empty( $meta['height'] ) ) {
				if ( $cached && file_exists( $cached['path'] ) && 'image/svg+xml' !== $mime ) {
					$dims = function_exists( 'wp_getimagesize' ) ? wp_getimagesize( $cached['path'] ) : getimagesize( $cached['path'] );
					if ( is_array( $dims ) && ! empty( $dims[0] ) && ! empty( $dims[1] ) ) {
						$meta['width']  = (int) $dims[0];
						$meta['height'] = (int) $dims[1];
					}
				}
			}

			if ( empty( $meta['width'] ) ) {
				$meta['width'] = 1200;
			}
			if ( empty( $meta['height'] ) ) {
				$meta['height'] = 675;
			}

			$meta['sizes'] = ANTILMM_Uploader::build_virtual_image_sizes(
				(int) $meta['width'],
				(int) $meta['height'],
				$filename,
				$mime ? $mime : 'image/webp'
			);

			if ( empty( $meta['image_meta'] ) ) {
				$meta['image_meta'] = array(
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

		return $meta;
	}

	/**
	 * Filter image_downsize for image attachments.
	 *
	 * @param array|false  $downsize      Existing downsize.
	 * @param int          $attachment_id Attachment ID.
	 * @param string|array $size          Requested size.
	 * @return array|false
	 */
	public function filter_image_downsize( $downsize, $attachment_id, $size ) {
		$drive_file_id = self::get_drive_file_id( $attachment_id );
		if ( empty( $drive_file_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return $downsize;
		}

		$user_id   = self::get_drive_user_id( $attachment_id );
		$filename  = self::get_attachment_filename( $attachment_id );
		$proxy_url = ANTILMM_Proxy::get_proxied_url( $user_id, $drive_file_id, 0, $filename );

		$meta   = wp_get_attachment_metadata( $attachment_id );
		$orig_w = ! empty( $meta['width'] ) ? (int) $meta['width'] : 1200;
		$orig_h = ! empty( $meta['height'] ) ? (int) $meta['height'] : 675;

		$w               = $orig_w;
		$h               = $orig_h;
		$is_intermediate = false;

		if ( is_array( $size ) && count( $size ) >= 2 ) {
			list( $w, $h )   = wp_constrain_dimensions( $orig_w, $orig_h, (int) $size[0], (int) $size[1] );
			$is_intermediate = ( $w !== $orig_w || $h !== $orig_h );
		} elseif ( is_string( $size ) && 'full' !== $size ) {
			if ( ! empty( $meta['sizes'][ $size ]['width'] ) && ! empty( $meta['sizes'][ $size ]['height'] ) ) {
				$w               = (int) $meta['sizes'][ $size ]['width'];
				$h               = (int) $meta['sizes'][ $size ]['height'];
				$is_intermediate = true;
			} elseif ( 'thumbnail' === $size ) {
				$w               = min( $orig_w, 150 );
				$h               = min( $orig_h, 150 );
				$is_intermediate = true;
			} elseif ( 'medium' === $size ) {
				list( $w, $h )   = wp_constrain_dimensions( $orig_w, $orig_h, 300, 300 );
				$is_intermediate = true;
			}
		}

		return array( $proxy_url, (int) $w, (int) $h, $is_intermediate );
	}

	/**
	 * Filter wp_get_attachment_image_src for image attachments.
	 *
	 * @param array|false  $image         Image array.
	 * @param int          $attachment_id Attachment ID.
	 * @param string|array $size          Size.
	 * @param bool         $icon          Whether icon requested.
	 * @return array|false
	 */
	public function filter_attachment_image_src( $image, $attachment_id, $size, $icon ) {
		$drive_file_id = self::get_drive_file_id( $attachment_id );
		if ( empty( $drive_file_id ) || ! wp_attachment_is_image( $attachment_id ) ) {
			return $image;
		}

		$user_id   = self::get_drive_user_id( $attachment_id );
		$filename  = self::get_attachment_filename( $attachment_id );
		$proxy_url = ANTILMM_Proxy::get_proxied_url( $user_id, $drive_file_id, 0, $filename );

		$meta   = wp_get_attachment_metadata( $attachment_id );
		$orig_w = ! empty( $meta['width'] ) ? (int) $meta['width'] : 1200;
		$orig_h = ! empty( $meta['height'] ) ? (int) $meta['height'] : 675;

		$w               = ( is_array( $image ) && ! empty( $image[1] ) ) ? (int) $image[1] : $orig_w;
		$h               = ( is_array( $image ) && ! empty( $image[2] ) ) ? (int) $image[2] : $orig_h;
		$is_intermediate = ( is_array( $image ) && isset( $image[3] ) ) ? (bool) $image[3] : false;

		return array( $proxy_url, $w, $h, $is_intermediate );
	}

	/**
	 * Filter wp_prepare_attachment_for_js for WordPress Media Modal & Grid View.
	 *
	 * @param array   $response   Prepared JS response.
	 * @param WP_Post $attachment Attachment post object.
	 * @param array   $meta       Attachment metadata.
	 * @return array
	 */
	public function filter_attachment_for_js( $response, $attachment, $meta ) {
		$drive_file_id = self::get_drive_file_id( $attachment->ID );
		if ( empty( $drive_file_id ) ) {
			return $response;
		}

		$user_id   = self::get_drive_user_id( $attachment->ID );
		$filename  = self::get_attachment_filename( $attachment->ID );
		$proxy_url = ANTILMM_Proxy::get_proxied_url( $user_id, $drive_file_id, 0, $filename );

		$response['url']      = $proxy_url;
		$response['filename'] = $filename;

		if ( ! is_array( $meta ) || empty( $meta['filesize'] ) ) {
			$meta = wp_get_attachment_metadata( $attachment->ID );
		}

		$bytes = ! empty( $meta['filesize'] ) ? (int) $meta['filesize'] : 0;
		if ( ! $bytes ) {
			$cached = ANTILMM_Proxy::find_cached_file( $user_id, $drive_file_id );
			if ( $cached && file_exists( $cached['path'] ) ) {
				$bytes = (int) filesize( $cached['path'] );
			}
		}
		if ( $bytes > 0 ) {
			$response['filesizeInBytes']       = $bytes;
			$response['filesizeHumanReadable'] = size_format( $bytes );
		}

		if ( isset( $response['type'] ) && 'image' === $response['type'] ) {
			$w = ! empty( $meta['width'] ) ? (int) $meta['width'] : 1200;
			$h = ! empty( $meta['height'] ) ? (int) $meta['height'] : 675;

			$response['width']  = $w;
			$response['height'] = $h;

			if ( ! isset( $response['sizes'] ) || ! is_array( $response['sizes'] ) ) {
				$response['sizes'] = array();
			}

			$orientation = ( $w >= $h ) ? 'landscape' : 'portrait';
			$full_data   = array(
				'url'         => $proxy_url,
				'width'       => $w,
				'height'      => $h,
				'orientation' => $orientation,
			);

			list( $lg_w, $lg_h ) = wp_constrain_dimensions( $w, $h, 1024, 1024 );
			list( $md_w, $md_h ) = wp_constrain_dimensions( $w, $h, 300, 300 );
			$th_w                = min( $w, 150 );
			$th_h                = min( $h, 150 );

			$response['sizes']['full']      = $full_data;
			$response['sizes']['large']     = array(
				'url'         => $proxy_url,
				'width'       => (int) $lg_w,
				'height'      => (int) $lg_h,
				'orientation' => $orientation,
			);
			$response['sizes']['medium']    = array(
				'url'         => $proxy_url,
				'width'       => (int) $md_w,
				'height'      => (int) $md_h,
				'orientation' => $orientation,
			);
			$response['sizes']['thumbnail'] = array(
				'url'         => $proxy_url,
				'width'       => (int) $th_w,
				'height'      => (int) $th_h,
				'orientation' => 'landscape',
			);
		}

		return $response;
	}

	/**
	 * Resolve /antilmm-media/{uid}/{file_id}... URLs back to their WordPress Attachment ID.
	 *
	 * @param int    $post_id Resolved post ID.
	 * @param string $url     Attachment URL.
	 * @return int
	 */
	public function filter_attachment_url_to_postid( $post_id, $url ) {
		if ( ! empty( $post_id ) || empty( $url ) || ! is_string( $url ) ) {
			return $post_id;
		}

		if ( preg_match( '#/antilmm-media/\d+/([a-zA-Z0-9_-]+)#i', $url, $matches ) ) {
			$drive_file_id = sanitize_text_field( $matches[1] );
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$found_id = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_antilmm_drive_file_id' AND meta_value = %s ORDER BY post_id DESC LIMIT 1",
					$drive_file_id
				)
			);
			if ( $found_id > 0 ) {
				return $found_id;
			}
		}

		return $post_id;
	}

	/**
	 * Filter get_attached_file so internal WordPress tools can read cached binary file when original local file was deleted.
	 *
	 * @param string $file          Local file path.
	 * @param int    $attachment_id Attachment ID.
	 * @return string
	 */
	public function filter_get_attached_file( $file, $attachment_id ) {
		if ( ! empty( $file ) && file_exists( $file ) ) {
			return $file;
		}

		if ( doing_action( 'delete_attachment' ) || doing_action( 'wp_delete_file' ) ) {
			return $file;
		}

		$drive_file_id = self::get_drive_file_id( $attachment_id );
		if ( ! empty( $drive_file_id ) ) {
			$user_id = self::get_drive_user_id( $attachment_id );
			$cached  = ANTILMM_Proxy::find_cached_file( $user_id, $drive_file_id );
			if ( $cached && file_exists( $cached['path'] ) ) {
				return $cached['path'];
			}
		}

		return $file;
	}

	/**
	 * Output fallback OpenGraph & Twitter Card image tags on singular posts when no SEO plugin is active.
	 */
	public function maybe_output_fallback_opengraph() {
		if ( ! is_singular() ) {
			return;
		}

		if ( defined( 'RANK_MATH_VERSION' ) || defined( 'WPSEO_VERSION' ) || defined( 'AIOSEO_VERSION' ) || defined( 'SEOPRESS_VERSION' ) ) {
			return;
		}

		$enable_fallback = get_option( 'antilmm_fallback_opengraph', '1' );
		if ( '1' !== (string) $enable_fallback ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id || ! has_post_thumbnail( $post_id ) ) {
			return;
		}

		$thumb_id = get_post_thumbnail_id( $post_id );
		$img_src  = wp_get_attachment_image_src( $thumb_id, 'full' );
		if ( ! is_array( $img_src ) || empty( $img_src[0] ) ) {
			return;
		}

		$url    = $img_src[0];
		$width  = ! empty( $img_src[1] ) ? (int) $img_src[1] : 1200;
		$height = ! empty( $img_src[2] ) ? (int) $img_src[2] : 675;
		$mime   = get_post_mime_type( $thumb_id );
		if ( empty( $mime ) ) {
			$mime = 'image/webp';
		}
		$alt = get_post_meta( $thumb_id, '_wp_attachment_image_alt', true );
		if ( empty( $alt ) ) {
			$alt = get_the_title( $post_id );
		}

		echo '<meta property="og:image" content="' . esc_url( $url ) . '" />' . "\n";
		echo '<meta property="og:image:secure_url" content="' . esc_url( $url ) . '" />' . "\n";
		echo '<meta property="og:image:width" content="' . esc_attr( $width ) . '" />' . "\n";
		echo '<meta property="og:image:height" content="' . esc_attr( $height ) . '" />' . "\n";
		echo '<meta property="og:image:alt" content="' . esc_attr( $alt ) . '" />' . "\n";
		echo '<meta property="og:image:type" content="' . esc_attr( $mime ) . '" />' . "\n";
		echo '<meta name="twitter:image" content="' . esc_url( $url ) . '" />' . "\n";
	}
}
