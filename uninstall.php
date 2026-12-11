<?php
/**
 * Antil Media Manager Uninstall Handler
 *
 * Fired when the plugin is uninstalled via WordPress Admin.
 * Cleans up options, transient data, user meta, and cached proxy files.
 * Media files stored in Google Drive and attachment records remain preserved and safe.
 *
 * @package Antil_Media_Manager
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Helper to recursively remove a directory and its contents using WP_Filesystem.
 *
 * @param string $dir Path to directory.
 * @return bool
 */
function antilmm_uninstall_delete_directory_recursive( $dir ) {
	global $wp_filesystem;
	if ( empty( $wp_filesystem ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		WP_Filesystem();
	}

	if ( $wp_filesystem && $wp_filesystem->is_dir( $dir ) ) {
		return $wp_filesystem->delete( $dir, true );
	}

	return false;
}

/**
 * Perform complete cleanup for a single site/blog.
 */
function antilmm_uninstall_site_cleanup() {
	global $wpdb;

	// 1. Delete plugin options.
	$options_to_delete = array(
		'antilmm_google_client_id',
		'antilmm_google_client_secret',
		'antilmm_google_drive_folder_id',
		'antilmm_google_admin_access_token',
		'antilmm_google_admin_refresh_token',
		'antilmm_google_admin_token_updated',
		'antilmm_sync_delete_to_drive',
		'antilmm_fallback_opengraph',
		'antilmm_custom_image_ext',
		'antilmm_initial_hosting_storage',
	);

	foreach ( $options_to_delete as $option_name ) {
		delete_option( $option_name );
	}

	// Clean any wildcard options starting with antilmm_.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
			$wpdb->esc_like( 'antilmm_' ) . '%'
		)
	);

	// 2. Delete user meta keys used for Google OAuth tokens across all users.
	$usermeta_keys = array(
		'_antilmm_google_access_token',
		'_antilmm_google_refresh_token',
		'_antilmm_google_token_updated',
	);

	foreach ( $usermeta_keys as $meta_key ) {
		delete_metadata( 'user', 0, $meta_key, '', true );
	}

	// 3. Drop custom database table if it exists.
	$custom_table = $wpdb->prefix . 'antilmm_media_files';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $custom_table ) );

	// 4. Delete transients associated with antilmm_.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_antilmm_' ) . '%',
			$wpdb->esc_like( '_transient_timeout_antilmm_' ) . '%'
		)
	);

	// 5. Clean up local proxy cache directory in uploads.
	$upload_dir = wp_upload_dir();
	if ( ! empty( $upload_dir['basedir'] ) ) {
		$cache_dir = trailingslashit( $upload_dir['basedir'] ) . 'antil-media-manager';
		if ( is_dir( $cache_dir ) ) {
			antilmm_uninstall_delete_directory_recursive( $cache_dir );
		}
	}
}

// Multisite network uninstall handling.
if ( is_multisite() ) {
	$antilmm_sites = get_sites( array( 'fields' => 'ids' ) );
	if ( ! empty( $antilmm_sites ) ) {
		foreach ( $antilmm_sites as $antilmm_blog_id ) {
			switch_to_blog( $antilmm_blog_id );
			antilmm_uninstall_site_cleanup();
			restore_current_blog();
		}
	}
} else {
	antilmm_uninstall_site_cleanup();
}

flush_rewrite_rules();
