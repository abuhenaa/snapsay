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
}
