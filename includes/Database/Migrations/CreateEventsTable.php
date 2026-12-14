<?php
/**
 * Migration: Create {prefix}snapsay_events table (schema v1.0.0).
 *
 * @package Snapsay\Database\Migrations
 */

declare(strict_types=1);

namespace Snapsay\Database\Migrations;

use Snapsay\Contracts\MigrationInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CreateEventsTable implements MigrationInterface {

	/**
	 * {@inheritdoc}
	 */
	public function up(): void {
		global $wpdb;

		$table           = $wpdb->prefix . 'snapsay_events';
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entity_type varchar(32) NOT NULL,
			entity_id bigint(20) unsigned NOT NULL,
			event_type varchar(48) NOT NULL,
			actor_type varchar(16) NOT NULL,
			actor_id bigint(20) unsigned NOT NULL DEFAULT 0,
			context longtext DEFAULT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY entity (entity_type, entity_id, created_at),
			KEY event_created (event_type, created_at),
			KEY actor (actor_type, actor_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql );
	}
}
