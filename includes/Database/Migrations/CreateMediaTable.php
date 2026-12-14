<?php
/**
 * Migration: Create {prefix}snapsay_media table (schema v1.0.0).
 *
 * @package Snapsay\Database\Migrations
 */

declare(strict_types=1);

namespace Snapsay\Database\Migrations;

use Snapsay\Contracts\MigrationInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CreateMediaTable implements MigrationInterface {

	/**
	 * {@inheritdoc}
	 */
	public function up(): void {
		global $wpdb;

		$table           = $wpdb->prefix . 'snapsay_media';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			uuid char(36) NOT NULL,
			upload_session_id bigint(20) unsigned DEFAULT NULL,
			attachable_type varchar(32) NOT NULL DEFAULT '',
			attachable_id bigint(20) unsigned NOT NULL DEFAULT 0,
			context_type varchar(32) NOT NULL,
			context_id bigint(20) unsigned NOT NULL,
			owner_user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			owner_guest_hash char(64) DEFAULT NULL,
			kind varchar(16) NOT NULL,
			source varchar(16) NOT NULL,
			mime_type varchar(100) NOT NULL,
			file_ext varchar(10) NOT NULL,
			size_bytes bigint(20) unsigned NOT NULL,
			duration_ms int(10) unsigned DEFAULT NULL,
			width int(10) unsigned DEFAULT NULL,
			height int(10) unsigned DEFAULT NULL,
			alt_text varchar(500) DEFAULT NULL,
			checksum_sha256 char(64) NOT NULL,
			storage_driver varchar(32) NOT NULL,
			storage_zone varchar(16) NOT NULL,
			storage_key varchar(255) NOT NULL,
			status varchar(20) NOT NULL,
			is_hidden tinyint(1) unsigned NOT NULL DEFAULT 0,
			hidden_reason varchar(64) DEFAULT NULL,
			variants_state varchar(16) NOT NULL DEFAULT 'pending',
			sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
			meta longtext DEFAULT NULL,
			expires_at datetime DEFAULT NULL,
			attached_at datetime DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY uuid (uuid),
			KEY attachable (attachable_type, attachable_id, sort_order),
			KEY status_expires (status, expires_at),
			KEY context (context_type, context_id, status),
			KEY moderation (status, is_hidden, kind, created_at),
			KEY driver_zone (storage_driver, storage_zone, status),
			KEY owner_user (owner_user_id, created_at),
			KEY owner_guest (owner_guest_hash),
			KEY session (upload_session_id),
			KEY checksum (checksum_sha256)
		) {$charset_collate};";

		dbDelta( $sql );
	}
}
