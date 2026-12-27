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

		$has_mime     = isset( $data['mime_type'] ) ? 1 : 0;
		$has_size     = isset( $data['size_bytes'] ) ? 1 : 0;
		$has_width    = isset( $data['width'] ) ? 1 : 0;
		$has_height   = isset( $data['height'] ) ? 1 : 0;
		$has_duration = isset( $data['duration_ms'] ) ? 1 : 0;
		$has_driver   = isset( $data['storage_driver'] ) ? 1 : 0;
		$has_zone     = isset( $data['storage_zone'] ) ? 1 : 0;
		$has_key      = isset( $data['storage_key'] ) ? 1 : 0;
		$has_error    = isset( $data['last_error'] ) ? 1 : 0;
		$has_meta     = ( is_string( $meta ) ) ? 1 : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i
				(media_id, variant, processor, status, mime_type, size_bytes, width, height, duration_ms, storage_driver, storage_zone, storage_key, attempts, last_error, meta, created_at, updated_at)
				VALUES (
					%d,
					%s,
					%s,
					%s,
					CASE WHEN %d = 1 THEN %s ELSE NULL END,
					CASE WHEN %d = 1 THEN %d ELSE NULL END,
					CASE WHEN %d = 1 THEN %d ELSE NULL END,
					CASE WHEN %d = 1 THEN %d ELSE NULL END,
					CASE WHEN %d = 1 THEN %d ELSE NULL END,
					CASE WHEN %d = 1 THEN %s ELSE NULL END,
					CASE WHEN %d = 1 THEN %s ELSE NULL END,
					CASE WHEN %d = 1 THEN %s ELSE NULL END,
					%d,
					CASE WHEN %d = 1 THEN %s ELSE NULL END,
					CASE WHEN %d = 1 THEN %s ELSE NULL END,
					%s,
					%s
				)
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
					updated_at = VALUES(updated_at)',
				$table,
				$media_id,
				$variant,
				(string) ( $data['processor'] ?? 'image' ),
				(string) ( $data['status'] ?? 'pending' ),
				$has_mime,
				$has_mime ? (string) $data['mime_type'] : '',
				$has_size,
				$has_size ? (int) $data['size_bytes'] : 0,
				$has_width,
				$has_width ? (int) $data['width'] : 0,
				$has_height,
				$has_height ? (int) $data['height'] : 0,
				$has_duration,
				$has_duration ? (int) $data['duration_ms'] : 0,
				$has_driver,
				$has_driver ? (string) $data['storage_driver'] : '',
				$has_zone,
				$has_zone ? (string) $data['storage_zone'] : '',
				$has_key,
				$has_key ? (string) $data['storage_key'] : '',
				(int) ( $data['attempts'] ?? 0 ),
				$has_error,
				$has_error ? (string) $data['last_error'] : '',
				$has_meta,
				$has_meta ? (string) $meta : '',
				$now,
				$now
			)
		);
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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE media_id IN ({$placeholders}) ORDER BY id ASC", $table, ...$clean_ids ), ARRAY_A );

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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE media_id = %d AND variant = %s LIMIT 1', $table, $media_id, $variant ), ARRAY_A );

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
