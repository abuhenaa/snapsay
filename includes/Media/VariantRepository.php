<?php
/**
 * Variant repository backed by {prefix}snapsay_media_variants.
 *
 * @package Snapsay\Media
 */

declare(strict_types=1);

namespace Snapsay\Media;

use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VariantRepository {

	/**
	 * Return full prefixed table name.
	 *
	 * @return string
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'snapsay_media_variants';
	}

	/**
	 * Upsert a media variant row (unique on media_id + variant).
	 *
	 * @param int                  $media_id Media primary key ID.
	 * @param string               $variant  Variant key (e.g., 'thumb_sm', 'waveform').
	 * @param array<string, mixed> $data     Column values.
	 * @return void
	 */
	public function upsert( int $media_id, string $variant, array $data ): void {
		global $wpdb;

		$table = $this->table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$meta  = isset( $data['meta'] ) && is_array( $data['meta'] ) ? wp_json_encode( $data['meta'] ) : null;

		$fields = array(
			array( '%d', $media_id ),
			array( '%s', $variant ),
			array( '%s', (string) ( $data['processor'] ?? 'image' ) ),
			array( '%s', (string) ( $data['status'] ?? 'pending' ) ),
			array( '%s', isset( $data['mime_type'] ) ? (string) $data['mime_type'] : null ),
			array( '%d', isset( $data['size_bytes'] ) ? (int) $data['size_bytes'] : null ),
			array( '%d', isset( $data['width'] ) ? (int) $data['width'] : null ),
			array( '%d', isset( $data['height'] ) ? (int) $data['height'] : null ),
			array( '%d', isset( $data['duration_ms'] ) ? (int) $data['duration_ms'] : null ),
			array( '%s', isset( $data['storage_driver'] ) ? (string) $data['storage_driver'] : null ),
			array( '%s', isset( $data['storage_zone'] ) ? (string) $data['storage_zone'] : null ),
			array( '%s', isset( $data['storage_key'] ) ? (string) $data['storage_key'] : null ),
			array( '%d', (int) ( $data['attempts'] ?? 0 ) ),
			array( '%s', isset( $data['last_error'] ) ? (string) $data['last_error'] : null ),
			array( '%s', false !== $meta ? $meta : null ),
			array( '%s', $now ),
			array( '%s', $now ),
		);

		$placeholders = array();
		$params       = array();

		foreach ( $fields as $field ) {
			if ( null === $field[1] ) {
				$placeholders[] = 'NULL';
			} else {
				$placeholders[] = $field[0];
				$params[]       = $field[1];
			}
		}

		$values_sql = implode( ', ', $placeholders );
		$sql        = "INSERT INTO {$table}
				(media_id, variant, processor, status, mime_type, size_bytes, width, height, duration_ms, storage_driver, storage_zone, storage_key, attempts, last_error, meta, created_at, updated_at)
				VALUES ({$values_sql})
				ON DUPLICATE KEY UPDATE
					status = VALUES(status),
					mime_type = VALUES(mime_type),
					size_bytes = VALUES(size_bytes),
					width = VALUES(width),
					height = VALUES(height),
					duration_ms = VALUES(duration_ms),
					storage_driver = VALUES(storage_driver),
					storage_zone = VALUES(storage_zone),
					storage_key = VALUES(storage_key),
					attempts = VALUES(attempts),
					last_error = VALUES(last_error),
					meta = VALUES(meta),
					updated_at = VALUES(updated_at)";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$wpdb->query( $wpdb->prepare( $sql, ...$params ) );
	}

	/**
	 * Batch-fetch variants for multiple media IDs.
	 *
	 * @param array<int, int> $media_ids Media IDs.
	 * @return array<int, array<int, array<string, mixed>>> Map of media_id => raw variant rows.
	 */
	public function find_for_media_ids( array $media_ids ): array {
		global $wpdb;

		$clean_ids = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ), static fn( int $v ): bool => $v > 0 ) ) );
		if ( array() === $clean_ids ) {
			return array();
		}

		$table        = $this->table();
		$placeholders = implode( ',', array_fill( 0, count( $clean_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE media_id IN ({$placeholders}) ORDER BY id ASC", ...$clean_ids ), ARRAY_A );

		$grouped = array();
		foreach ( $clean_ids as $id ) {
			$grouped[ $id ] = array();
		}

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$grouped[ (int) $row['media_id'] ][] = $row;
			}
		}

		return $grouped;
	}

	/**
	 * Fetch a single variant row for a media item.
	 *
	 * @param int    $media_id Media primary key ID.
	 * @param string $variant  Variant key (e.g., 'thumb_sm').
	 * @return array<string, mixed>|null
	 */
	public function find_one( int $media_id, string $variant ): ?array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE media_id = %d AND variant = %s LIMIT 1", $media_id, $variant ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Record the actual storage zone of a physical variant file after a zone move.
	 *
	 * @param int    $media_id Media primary key ID.
	 * @param string $variant  Variant key.
	 * @param Zone   $zone     New actual zone.
	 * @return void
	 */
	public function set_zone( int $media_id, string $variant, Zone $zone ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'storage_zone' => $zone->value,
				'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'media_id' => $media_id,
				'variant'  => $variant,
			),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);
	}

	/**
	 * Delete all variants for a media item.
	 *
	 * @param int $media_id Media primary key ID.
	 * @return void
	 */
	public function delete_for_media( int $media_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $this->table(), array( 'media_id' => $media_id ), array( '%d' ) );
	}
}
