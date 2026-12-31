<?php
/**
 * Uninstall routine for Snapsay.
 *
 * Preserves all user data by default. Deletes database tables, options, comment meta,
 * custom capabilities, and local Snapsay media directories ONLY when the administrator
 * explicitly enabled "Delete all data on uninstall".
 *
 * @package Snapsay
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Recursively delete a Snapsay-owned uploads subdirectory.
 *
 * @param string $dir Absolute directory path.
 * @return void
 */
function snapsay_uninstall_remove_dir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$entries = scandir( $dir );
	if ( is_array( $entries ) ) {
		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $entry;
			if ( is_dir( $path ) ) {
				snapsay_uninstall_remove_dir( $path );
			} elseif ( is_file( $path ) ) {
				wp_delete_file( $path );
			}
		}
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	@rmdir( $dir );
}

/**
 * Clean up all Snapsay data for the currently active site when opted in.
 *
 * @return void
 */
function snapsay_uninstall_current_site(): void {
	global $wpdb;

	$settings = get_option( 'snapsay_settings', array() );
	if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
		return;
	}

	$suffix = get_option( 'snapsay_private_dir_suffix', '' );

	// Drop all 4 Snapsay tables.
	$tables = array(
		$wpdb->prefix . 'snapsay_media_variants',
		$wpdb->prefix . 'snapsay_media',
		$wpdb->prefix . 'snapsay_upload_sessions',
		$wpdb->prefix . 'snapsay_events',
	);
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
	}

	// Remove denormalized comment meta and invalidate caches.
	delete_metadata( 'comment', 0, '_snapsay_media_kinds', '', true );

	// Delete options (including Migrator's per-schema version options so reinstall recreates tables).
	delete_option( 'snapsay_settings' );
	delete_option( 'snapsay_db_version_core' );
	delete_option( 'snapsay_private_dir_suffix' );
	delete_option( 'snapsay_reconcile_cursor' );

	// Clean up any addon schema version options (e.g. snapsay_db_version_*).
	$version_like = $wpdb->esc_like( 'snapsay_db_version_' ) . '%';
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	$version_options = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
			$version_like
		)
	);
	if ( is_array( $version_options ) ) {
		foreach ( $version_options as $option_name ) {
			if ( is_string( $option_name ) && '' !== $option_name ) {
				delete_option( $option_name );
			}
		}
	}

	// Revoke custom capabilities from all roles.
	$wp_roles = wp_roles();
	foreach ( array_keys( $wp_roles->roles ) as $role_name ) {
		$role = get_role( $role_name );
		if ( null !== $role ) {
			$role->remove_cap( 'snapsay_manage' );
			$role->remove_cap( 'snapsay_moderate' );
		}
	}

	// Remove Snapsay local public & private media directories only.
	$uploads = wp_upload_dir();
	$basedir = rtrim( (string) $uploads['basedir'], '/\\' );
	if ( '' !== $basedir ) {
		snapsay_uninstall_remove_dir( $basedir . '/snapsay' );
		if ( is_string( $suffix ) && 1 === preg_match( '/^[a-f0-9]{12}$/', $suffix ) ) {
			snapsay_uninstall_remove_dir( $basedir . '/snapsay-private-' . $suffix );
		}
	}
}

if ( is_multisite() ) {
	$snapsay_site_ids = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $snapsay_site_ids as $snapsay_site_id ) {
		switch_to_blog( (int) $snapsay_site_id );
		try {
			snapsay_uninstall_current_site();
		} finally {
			restore_current_blog();
		}
	}
} else {
	snapsay_uninstall_current_site();
}
