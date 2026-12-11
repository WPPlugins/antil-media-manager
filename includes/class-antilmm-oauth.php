<?php
/**
 * Antil Media Manager — Google OAuth 2.0 & Token Manager
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ANTILMM_OAuth {

	/** @var ANTILMM_OAuth|null */
	private static $instance = null;

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_ajax_antilmm_save_gdrive_token', array( $this, 'ajax_save_gdrive_token' ) );
		add_action( 'wp_ajax_antilmm_exchange_gdrive_code', array( $this, 'ajax_exchange_gdrive_code' ) );
		add_action( 'wp_ajax_antilmm_disconnect_gdrive', array( $this, 'ajax_disconnect_gdrive' ) );
	}

	/**
	 * Get plugin setting.
	 *
	 * @param string $key     Setting key without prefix.
	 * @param mixed  $default Default value.
	 * @return mixed
	 */
	public static function get_setting( $key, $default = '' ) {
		return get_option( 'antilmm_' . $key, $default );
	}

	/**
	 * Update plugin setting.
	 *
	 * @param string $key   Setting key without prefix.
	 * @param mixed  $value Value to store.
	 */
	public static function update_setting( $key, $value ) {
		update_option( 'antilmm_' . $key, $value );
	}

	/**
	 * Delete plugin setting.
	 *
	 * @param string $key Setting key without prefix.
	 */
	public static function delete_setting( $key ) {
		delete_option( 'antilmm_' . $key );
	}

	/**
	 * Check whether Google Drive is connected for a user.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_connected( $user_id = 0 ) {
		$token = self::get_valid_access_token( $user_id );
		return ( ! is_wp_error( $token ) && ! empty( $token ) );
	}

	/**
	 * Get a valid Google Drive access token for a user or global admin.
	 * Automatically attempts background refresh using refresh_token if expired.
	 *
	 * @param int  $user_id       User ID.
	 * @param bool $force_refresh Whether to force refresh.
	 * @return string|WP_Error
	 */
	public static function get_valid_access_token( $user_id = 0, $force_refresh = false ) {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		$access_token  = '';
		$refresh_token = '';
		$token_updated = 0;

		if ( $user_id ) {
			$access_token  = (string) get_user_meta( $user_id, '_antilmm_google_access_token', true );
			$refresh_token = (string) get_user_meta( $user_id, '_antilmm_google_refresh_token', true );
			$token_updated = (int) get_user_meta( $user_id, '_antilmm_google_token_updated', true );
		}

		// Global admin token is only used for Administrators (manage_options) and WP-CLI / background cron.
		$is_cli_or_cron = ( defined( 'WP_CLI' ) && WP_CLI ) || ( defined( 'DOING_CRON' ) && DOING_CRON );
		$is_admin       = $is_cli_or_cron || ( $user_id && user_can( $user_id, 'manage_options' ) ) || ( ! $user_id && current_user_can( 'manage_options' ) );
		if ( $is_admin && empty( $access_token ) && empty( $refresh_token ) ) {
			$access_token  = (string) self::get_setting( 'google_admin_access_token', '' );
			$refresh_token = (string) self::get_setting( 'google_admin_refresh_token', '' );
			$token_updated = (int) self::get_setting( 'google_admin_token_updated', 0 );
		}

		if ( ! $force_refresh && ! empty( $access_token ) && ( time() - $token_updated ) < 3300 ) {
			return $access_token;
		}

		// Try automatic refresh token exchange if available.
		if ( ! empty( $refresh_token ) ) {
			$client_id     = self::get_setting( 'google_client_id', '' );
			$client_secret = self::get_setting( 'google_client_secret', '' );

			if ( ! empty( $client_id ) && ! empty( $client_secret ) ) {
				$response = wp_remote_post(
					'https://oauth2.googleapis.com/token',
					array(
						'timeout' => 20,
						'body'    => array(
							'client_id'     => $client_id,
							'client_secret' => $client_secret,
							'refresh_token' => $refresh_token,
							'grant_type'    => 'refresh_token',
						),
					)
				);

				if ( ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) ) {
					$body = json_decode( wp_remote_retrieve_body( $response ), true );
					if ( ! empty( $body['access_token'] ) ) {
						$new_token = sanitize_text_field( $body['access_token'] );
						self::save_user_token( $user_id, $new_token, $refresh_token );
						return $new_token;
					}
				}
			}
		}

		if ( ! $force_refresh && ! empty( $access_token ) && ( time() - $token_updated ) < 3600 ) {
			return $access_token;
		}

		return new WP_Error( 'no_token', __( 'Google Drive access token is expired or not available. Please re-authenticate Google Drive.', 'antil-media-manager' ) );
	}

	/**
	 * Get Google Account Profile & Storage Quota.
	 *
	 * @param int  $user_id User ID.
	 * @param bool $fresh   Bypass transient cache.
	 * @return array|false
	 */
	public static function get_google_account_info( $user_id = 0, $fresh = false ) {
		if ( ! $user_id ) {
			$user_id = get_current_user_id();
		}

		$cache_key = 'antilmm_google_account_info_' . absint( $user_id );
		if ( ! $fresh ) {
			$cached = get_transient( $cache_key );
			if ( false !== $cached && is_array( $cached ) ) {
				return $cached;
			}
		}

		$token = self::get_valid_access_token( $user_id );
		if ( is_wp_error( $token ) || empty( $token ) ) {
			return false;
		}

		$res = wp_remote_get(
			'https://www.googleapis.com/drive/v3/about?fields=user,storageQuota',
			array(
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
				'timeout' => 15,
			)
		);

		if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
			return false;
		}

		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( empty( $data['user'] ) ) {
			return false;
		}

		$info = array(
			'name'        => sanitize_text_field( isset( $data['user']['displayName'] ) ? $data['user']['displayName'] : '' ),
			'email'       => sanitize_email( isset( $data['user']['emailAddress'] ) ? $data['user']['emailAddress'] : '' ),
			'quota_limit' => isset( $data['storageQuota']['limit'] ) ? (float) $data['storageQuota']['limit'] : 0,
			'quota_usage' => isset( $data['storageQuota']['usage'] ) ? (float) $data['storageQuota']['usage'] : 0,
			'quota_drive' => isset( $data['storageQuota']['usageInDrive'] ) ? (float) $data['storageQuota']['usageInDrive'] : 0,
			'quota_trash' => isset( $data['storageQuota']['usageInDriveTrash'] ) ? (float) $data['storageQuota']['usageInDriveTrash'] : 0,
		);

		set_transient( $cache_key, $info, 10 * MINUTE_IN_SECONDS );
		return $info;
	}

	/**
	 * Save access token for user (and admin if applicable).
	 *
	 * @param int    $user_id       User ID.
	 * @param string $token         Access token.
	 * @param string $refresh_token Optional refresh token.
	 */
	public static function save_user_token( $user_id, $token, $refresh_token = '' ) {
		$now = time();
		if ( $user_id ) {
			update_user_meta( $user_id, '_antilmm_google_access_token', $token );
			update_user_meta( $user_id, '_antilmm_google_token_updated', $now );
			if ( ! empty( $refresh_token ) ) {
				update_user_meta( $user_id, '_antilmm_google_refresh_token', $refresh_token );
			}
			delete_transient( 'antilmm_google_account_info_' . absint( $user_id ) );
		}
		if ( current_user_can( 'manage_options' ) || ( $user_id && user_can( $user_id, 'manage_options' ) ) ) {
			self::update_setting( 'google_admin_access_token', $token );
			self::update_setting( 'google_admin_token_updated', $now );
			if ( ! empty( $refresh_token ) ) {
				self::update_setting( 'google_admin_refresh_token', $refresh_token );
			}
			delete_transient( 'antilmm_google_account_info_0' );
		}
	}

	/**
	 * Clear stored access token on auth failure or disconnect.
	 *
	 * @param int  $user_id       User ID.
	 * @param bool $clear_refresh Whether to delete refresh token too.
	 */
	public static function clear_user_token( $user_id, $clear_refresh = false ) {
		if ( $user_id ) {
			delete_user_meta( $user_id, '_antilmm_google_access_token' );
			delete_user_meta( $user_id, '_antilmm_google_token_updated' );
			if ( $clear_refresh ) {
				delete_user_meta( $user_id, '_antilmm_google_refresh_token' );
			}
			delete_transient( 'antilmm_google_account_info_' . absint( $user_id ) );
		}
		if ( current_user_can( 'manage_options' ) ) {
			self::delete_setting( 'google_admin_access_token' );
			self::delete_setting( 'google_admin_token_updated' );
			if ( $clear_refresh ) {
				self::delete_setting( 'google_admin_refresh_token' );
			}
			delete_transient( 'antilmm_google_account_info_0' );
		}
	}

	/**
	 * AJAX: Exchange Authorization Code for permanent Refresh Token & Access Token.
	 */
	public function ajax_exchange_gdrive_code() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized user.', 'antil-media-manager' ) ) );
		}

		$code = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
		if ( empty( $code ) ) {
			wp_send_json_error( array( 'message' => __( 'Empty auth code.', 'antil-media-manager' ) ) );
		}

		$client_id     = self::get_setting( 'google_client_id', '' );
		$client_secret = self::get_setting( 'google_client_secret', '' );

		if ( empty( $client_id ) || empty( $client_secret ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing Client ID or Secret.', 'antil-media-manager' ) ) );
		}

		$response = wp_remote_post(
			'https://oauth2.googleapis.com/token',
			array(
				'timeout' => 20,
				'body'    => array(
					'code'          => $code,
					'client_id'     => $client_id,
					'client_secret' => $client_secret,
					'redirect_uri'  => 'postmessage',
					'grant_type'    => 'authorization_code',
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			$msg = is_wp_error( $response ) ? $response->get_error_message() : wp_remote_retrieve_body( $response );
			wp_send_json_error( array( 'message' => 'Token exchange failed: ' . sanitize_text_field( $msg ) ) );
		}

		$data          = json_decode( wp_remote_retrieve_body( $response ), true );
		$access_token  = ! empty( $data['access_token'] ) ? sanitize_text_field( $data['access_token'] ) : '';
		$refresh_token = ! empty( $data['refresh_token'] ) ? sanitize_text_field( $data['refresh_token'] ) : '';

		if ( empty( $access_token ) ) {
			wp_send_json_error( array( 'message' => __( 'No access token received from Google.', 'antil-media-manager' ) ) );
		}

		$user_id        = get_current_user_id();
		$previous_acc   = self::get_google_account_info( $user_id, true );
		$previous_email = ! empty( $previous_acc['email'] ) ? strtolower( trim( $previous_acc['email'] ) ) : '';

		self::save_user_token( $user_id, $access_token, $refresh_token );

		// If email has changed, auto-reset Folder ID to empty so uploads do not fail in old folder.
		$new_acc   = self::get_google_account_info( $user_id, true );
		$new_email = ! empty( $new_acc['email'] ) ? strtolower( trim( $new_acc['email'] ) ) : '';
		if ( ! empty( $previous_email ) && ! empty( $new_email ) && $previous_email !== $new_email ) {
			self::update_setting( 'google_drive_folder_id', '' );
		}

		wp_send_json_success(
			array(
				'message'     => __( 'Google Drive connected with permanent offline refresh token!', 'antil-media-manager' ),
				'connected'   => true,
				'has_refresh' => ! empty( $refresh_token ),
			)
		);
	}

	/**
	 * AJAX: Save Google Drive Access Token from popup authorization for logged-in users with upload capability.
	 */
	public function ajax_save_gdrive_token() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! is_user_logged_in() || ! current_user_can( 'upload_files' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'antil-media-manager' ) ) );
		}

		$token = isset( $_POST['access_token'] ) ? sanitize_text_field( wp_unslash( $_POST['access_token'] ) ) : '';
		if ( empty( $token ) ) {
			wp_send_json_error( array( 'message' => __( 'Empty access token.', 'antil-media-manager' ) ) );
		}

		$user_id        = get_current_user_id();
		$previous_acc   = self::get_google_account_info( $user_id, true );
		$previous_email = ! empty( $previous_acc['email'] ) ? strtolower( trim( $previous_acc['email'] ) ) : '';

		self::save_user_token( $user_id, $token );

		if ( current_user_can( 'manage_options' ) ) {
			$new_acc   = self::get_google_account_info( $user_id, true );
			$new_email = ! empty( $new_acc['email'] ) ? strtolower( trim( $new_acc['email'] ) ) : '';
			if ( ! empty( $previous_email ) && ! empty( $new_email ) && $previous_email !== $new_email ) {
				self::update_setting( 'google_drive_folder_id', '' );
			}
		}

		wp_send_json_success(
			array(
				'message'   => __( 'Google Drive connected successfully!', 'antil-media-manager' ),
				'connected' => true,
				'user_id'   => $user_id,
			)
		);
	}

	/**
	 * AJAX: Disconnect Google Drive.
	 */
	public function ajax_disconnect_gdrive() {
		check_ajax_referer( 'antilmm_nonce', 'security' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized user.', 'antil-media-manager' ) ) );
		}

		$user_id = get_current_user_id();
		self::clear_user_token( $user_id, true );
		self::update_setting( 'google_drive_folder_id', '' );

		wp_send_json_success( array( 'message' => __( 'Google Drive disconnected.', 'antil-media-manager' ) ) );
	}
}
