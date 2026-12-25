<?php
/**
 * Append-only audit event repository backed by {prefix}snapsay_events.
 *
 * @package Snapsay\Audit
 */

declare(strict_types=1);

namespace Snapsay\Audit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EventRepository {

	/**
	 * Return full prefixed table name.
	 *
	 * @return string
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'snapsay_events';
	}

	/**
	 * Insert an immutable audit event row.
	 *
	 * @param string               $entity_type Entity type.
	 * @param int                  $entity_id   Entity ID.
	 * @param string               $event_type  Event type slug.
	 * @param string               $actor_type  Actor type.
	 * @param int                  $actor_id    WP user ID or 0.
	 * @param array<string, mixed> $context     Structured context JSON.
	 * @return int Inserted row ID.
	 */
	public function insert(
		string $entity_type,
		int $entity_id,
		string $event_type,
		string $actor_type,
		int $actor_id,
		array $context = array()
	): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$wpdb->insert(
			$this->table(),
			array(
				'entity_type' => $entity_type,
				'entity_id'   => $entity_id,
				'event_type'  => $event_type,
				'actor_type'  => $actor_type,
				'actor_id'    => $actor_id,
				'context'     => array() !== $context ? wp_json_encode( $context ) : null,
				'created_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( '%s', '%d', '%s', '%s', '%d', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Prune audit events older than the given retention window in days.
	 *
	 * @param int $retention_days Retention window in days.
	 * @return int Number of deleted rows.
	 */
	public function prune_older_than( int $retention_days ): int {
		global $wpdb;

		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, $retention_days ) * DAY_IN_SECONDS ) );
		$table  = $this->table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) );

		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Fetch recent audit events for a specific entity (e.g., Moderation Detail Drawer).
	 *
	 * @param string $entity_type Entity type ('media' | 'upload_session' | 'settings').
	 * @param int    $entity_id   Entity primary key ID.
	 * @param int    $limit       Max rows to return.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_for_entity( string $entity_type, int $entity_id, int $limit = 20 ): array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE entity_type = %s AND entity_id = %d ORDER BY created_at DESC, id DESC LIMIT %d", $entity_type, $entity_id, max( 1, min( 100, $limit ) ) ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Anonymize audit rows authored by a user (GDPR Eraser).
	 *
	 * @param int $user_id WordPress user ID.
	 * @return int Affected rows.
	 */
	public function anonymize_actor( int $user_id ): int {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return 0;
		}

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET actor_id = 0, context = NULL WHERE actor_type = 'user' AND actor_id = %d", $user_id ) );

		return is_int( $updated ) ? $updated : 0;
	}

	/**
	 * Anonymize media audit rows for specific media IDs (GDPR Eraser for guest & user media).
	 *
	 * @param array<int, int> $media_ids Media primary key IDs.
	 * @return int Affected rows.
	 */
	public function anonymize_for_media_ids( array $media_ids ): int {
		global $wpdb;

		$clean = array_values( array_unique( array_filter( array_map( 'intval', $media_ids ), static fn( int $v ): bool => $v > 0 ) ) );
		if ( array() === $clean ) {
			return 0;
		}

		$table        = $this->table();
		$placeholders = implode( ',', array_fill( 0, count( $clean ), '%d' ) );
		$sql          = "UPDATE {$table} SET actor_id = 0, context = NULL WHERE entity_type = 'media' AND entity_id IN ({$placeholders})";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared
		$updated = $wpdb->query( $wpdb->prepare( $sql, ...$clean ) );

		return is_int( $updated ) ? $updated : 0;
	}
}
