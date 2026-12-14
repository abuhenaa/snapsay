<?php
/**
 * Upload session repository backed by {prefix}snapsay_upload_sessions.
 *
 * @package Snapsay\Upload
 */

declare(strict_types=1);

namespace Snapsay\Upload;

use Snapsay\Media\DTO\OwnerIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UploadSessionRepository {

	/**
	 * Return full prefixed table name.
	 *
	 * @return string
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'snapsay_upload_sessions';
	}

	/**
	 * Insert a new upload session row.
	 *
	 * @param array<string, mixed> $data Session attributes.
	 * @return array<string, mixed> Inserted row including 'id'.
	 *
	 * @throws \RuntimeException When DB insert fails.
	 */
	public function create( array $data ): array {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		$row = array(
			'uuid'               => (string) ( $data['uuid'] ?? wp_generate_uuid4() ),
			'token_hash'         => (string) $data['token_hash'],
			'strategy'           => (string) ( $data['strategy'] ?? 'chunked' ),
			'storage_driver'     => (string) $data['storage_driver'],
			'temp_key'           => (string) $data['temp_key'],
			'external_upload_id' => isset( $data['external_upload_id'] ) ? (string) $data['external_upload_id'] : null,
			'owner_user_id'      => (int) ( $data['owner_user_id'] ?? 0 ),
			'owner_guest_hash'   => isset( $data['owner_guest_hash'] ) ? (string) $data['owner_guest_hash'] : null,
			'ip_hash'            => (string) $data['ip_hash'],
			'context_type'       => (string) $data['context_type'],
			'context_id'         => (int) $data['context_id'],
			'kind'               => (string) $data['kind'],
			'source'             => (string) $data['source'],
			'declared_mime'      => (string) $data['declared_mime'],
			'declared_size'      => (int) $data['declared_size'],
			'received_bytes'     => 0,
			'chunk_size'         => (int) $data['chunk_size'],
			'status'             => 'open',
			'media_id'           => null,
			'reject_code'        => null,
			'meta'               => isset( $data['meta'] ) && is_array( $data['meta'] ) ? wp_json_encode( $data['meta'] ) : null,
			'expires_at'         => (string) $data['expires_at'],
			'created_at'         => $now,
			'updated_at'         => $now,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert( $this->table(), $row );
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Snapsay: Failed to create upload session: ' . esc_html( (string) $wpdb->last_error ) );
		}

		$row['id'] = (int) $wpdb->insert_id;

		return $row;
	}

	/**
	 * Find session by public UUID.
	 *
	 * @param string $uuid Session UUID.
	 * @return array<string, mixed>|null
	 */
	public function find_by_uuid( string $uuid ): ?array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * Advance received_bytes and extend sliding expiry on chunk write.
	 *
	 * @param int    $session_id     Session primary key ID.
	 * @param int    $received_bytes New total received bytes.
	 * @param string $expires_at     Updated UTC expiry datetime.
	 * @return void
	 */
	public function update_progress( int $session_id, int $received_bytes, string $expires_at ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'received_bytes' => $received_bytes,
				'expires_at'     => $expires_at,
				'updated_at'     => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $session_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Atomically lock an open session for completion (CAS: open -> completing).
	 *
	 * @param int $session_id Session primary key ID.
	 * @return bool True if lock acquired.
	 */
	public function acquire_completion_lock( int $session_id ): bool {
		global $wpdb;

		$table = $this->table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$affected = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				"UPDATE {$table}
				SET status = 'completing', updated_at = %s
				WHERE id = %d
					AND status = 'open'
					AND received_bytes = declared_size
					AND expires_at > %s",
				$now,
				$session_id,
				$now
			)
		);

		return is_int( $affected ) && 1 === $affected;
	}

	/**
	 * Mark session completed and link staged media_id.
	 *
	 * @param int $session_id Session ID.
	 * @param int $media_id   Staged media ID.
	 * @return void
	 */
	public function mark_completed( int $session_id, int $media_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'status'     => 'completed',
				'media_id'   => $media_id,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $session_id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Mark session rejected or aborted.
	 *
	 * @param int         $session_id  Session ID.
	 * @param string      $status      'rejected' | 'aborted' | 'expired'.
	 * @param string|null $reject_code Optional rejection code.
	 * @return void
	 */
	public function mark_terminal( int $session_id, string $status, ?string $reject_code = null ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'status'      => $status,
				'reject_code' => $reject_code,
				'updated_at'  => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $session_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Count sessions and sum declared bytes created by an IP hash since a UTC timestamp.
	 *
	 * Uses KEY ip_created (ip_hash, created_at).
	 *
	 * @param string $ip_hash   Salted IP HMAC hash.
	 * @param string $since_utc UTC datetime string ('Y-m-d H:i:s').
	 * @return array{count: int, bytes: int}
	 */
	public function ip_usage_since( string $ip_hash, string $since_utc ): array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS cnt, COALESCE(SUM(declared_size), 0) AS total_bytes FROM {$table} WHERE ip_hash = %s AND created_at >= %s", $ip_hash, $since_utc ), ARRAY_A );

		if ( ! is_array( $row ) ) {
			return array(
				'count' => 0,
				'bytes' => 0,
			);
		}

		return array(
			'count' => (int) ( $row['cnt'] ?? 0 ),
			'bytes' => (int) ( $row['total_bytes'] ?? 0 ),
		);
	}

	/**
	 * Count currently open or completing unexpired sessions for an owner.
	 *
	 * @param OwnerIdentity $owner Owner identity.
	 * @return int
	 */
	public function count_open_for_owner( OwnerIdentity $owner ): int {
		global $wpdb;

		$table = $this->table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		if ( $owner->user_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE owner_user_id = %d AND status IN ('open', 'completing') AND expires_at > %s", $owner->user_id, $now ) );
			return (int) $count;
		}

		if ( null === $owner->guest_hash || '' === $owner->guest_hash ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE owner_user_id = 0 AND owner_guest_hash = %s AND status IN ('open', 'completing') AND expires_at > %s", $owner->guest_hash, $now ) );

		return (int) $count;
	}

	/**
	 * Find expired open sessions or stuck completing sessions (> $stuck_minutes old).
	 *
	 * @param int $limit         Batch limit.
	 * @param int $stuck_minutes Minutes before a 'completing' lock is considered stuck.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_expired_or_stuck( int $limit = 50, int $stuck_minutes = 10 ): array {
		global $wpdb;

		$table        = $this->table();
		$now          = gmdate( 'Y-m-d H:i:s' );
		$stuck_cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, $stuck_minutes ) * MINUTE_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE (status = 'open' AND expires_at <= %s) OR (status = 'completing' AND updated_at <= %s) ORDER BY expires_at ASC LIMIT %d", $now, $stuck_cutoff, max( 1, $limit ) ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Prune terminal upload sessions older than the retention window in days.
	 *
	 * @param int $retention_days Retention window in days (default 7).
	 * @return int Number of deleted rows.
	 */
	public function prune_terminal_older_than( int $retention_days = 7 ): int {
		global $wpdb;

		$table  = $this->table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( max( 1, $retention_days ) * DAY_IN_SECONDS ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE status IN ('completed', 'aborted', 'rejected', 'expired') AND updated_at < %s", $cutoff ) );

		return is_int( $deleted ) ? $deleted : 0;
	}
}
