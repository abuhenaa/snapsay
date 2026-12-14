<?php
/**
 * Migration: Create {prefix}snapsay_media_variants table (schema v1.0.0).
 *
 * @package Snapsay\Database\Migrations
 */

declare(strict_types=1);

namespace Snapsay\Database\Migrations;

use Snapsay\Contracts\MigrationInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CreateMediaVariantsTable implements MigrationInterface {

	/**
	 * {@inheritdoc}
	 */
	public function up(): void {
		global $wpdb;

		$table           = $wpdb->prefix . 'snapsay_media_variants';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			media_id bigint(20) unsigned NOT NULL,
			variant varchar(32) NOT NULL,
			processor varchar(32) NOT NULL,
			status varchar(16) NOT NULL,
			mime_type varchar(100) DEFAULT NULL,
			size_bytes bigint(20) unsigned DEFAULT NULL,
			width int(10) unsigned DEFAULT NULL,
			height int(10) unsigned DEFAULT NULL,
			duration_ms int(10) unsigned DEFAULT NULL,
			storage_driver varchar(32) DEFAULT NULL,
			storage_zone varchar(16) DEFAULT NULL,
			storage_key varchar(255) DEFAULT NULL,
			attempts smallint(5) unsigned NOT NULL DEFAULT 0,
			last_error varchar(255) DEFAULT NULL,
			meta longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY media_variant (media_id, variant),
			KEY status (status, updated_at)
		) {$charset_collate};";

		dbDelta( $sql );
	}
}
