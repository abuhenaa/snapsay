<?php
/**
 * Migration: Create {prefix}snapsay_upload_sessions table (schema v1.0.0).
 *
 * @package Snapsay\Database\Migrations
 */

declare(strict_types=1);

namespace Snapsay\Database\Migrations;

use Snapsay\Contracts\MigrationInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CreateUploadSessionsTable implements MigrationInterface {

	/**
	 * {@inheritdoc}
	 */
	public function up(): void {
		global $wpdb;

		$table           = $wpdb->prefix . 'snapsay_upload_sessions';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			uuid char(36) NOT NULL,
			token_hash char(64) NOT NULL,
			strategy varchar(16) NOT NULL,
			storage_driver varchar(32) NOT NULL,
			temp_key varchar(255) NOT NULL,
			external_upload_id varchar(191) DEFAULT NULL,
			owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			owner_guest_hash char(64) DEFAULT NULL,
			ip_hash char(64) NOT NULL,
			context_type varchar(32) NOT NULL,
			context_id bigint(20) unsigned NOT NULL,
			kind varchar(16) NOT NULL,
			source varchar(16) NOT NULL,
			declared_mime varchar(100) NOT NULL,
			declared_size bigint(20) unsigned NOT NULL,
			received_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			chunk_size int(10) unsigned NOT NULL,
			status varchar(16) NOT NULL,
			media_id bigint(20) unsigned DEFAULT NULL,
			reject_code varchar(64) DEFAULT NULL,
			meta longtext DEFAULT NULL,
			expires_at datetime NOT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			UNIQUE KEY token_hash (token_hash),
			KEY status_expires (status, expires_at),
			KEY owner_user (owner_user_id, created_at),
			KEY owner_guest (owner_guest_hash, created_at),
			KEY ip_created (ip_hash, created_at)
		) {$charset_collate};";

		dbDelta( $sql );
	}
}
