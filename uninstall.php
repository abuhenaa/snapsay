<?php
/**
 * Uninstall routine for Snapsay.
 *
 * Preserves all user data by default. Deletes database tables, options,
 * and local media directories only when the administrator explicitly opted
 * into "Delete all data on uninstall".
 *
 * @package Snapsay
 */

declare(strict_types=1);

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$snapsay_settings = get_option( 'snapsay_settings', array() );

if ( ! is_array( $snapsay_settings ) || empty( $snapsay_settings['delete_data_on_uninstall'] ) ) {
	return;
}

// Full data cleanup (tables, options, capabilities, local media zones) is implemented in Milestone 5.
delete_option( 'snapsay_settings' );
