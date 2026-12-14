<?php
/**
 * Media repository backed by {prefix}snapsay_media.
 *
 * @package Snapsay\Media
 */

declare(strict_types=1);

namespace Snapsay\Media;

use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Contracts\MediaRepositoryInterface;
use Snapsay\Media\DTO\ClaimItem;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaRepository implements MediaRepositoryInterface {

	/**
	 * Return full prefixed table name.
	 *
	 * @return string
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'snapsay_media';
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws \RuntimeException When DB insert fails.
	 */
	public function create( array $data ): MediaView {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );

		$row = array(
			'uuid'              => (string) ( $data['uuid'] ?? wp_generate_uuid4() ),
			'upload_session_id' => isset( $data['upload_session_id'] ) ? (int) $data['upload_session_id'] : null,
			'attachable_type'   => (string) ( $data['attachable_type'] ?? '' ),
			'attachable_id'     => (int) ( $data['attachable_id'] ?? 0 ),
			'context_type'      => (string) $data['context_type'],
			'context_id'        => (int) $data['context_id'],
			'owner_user_id'     => (int) ( $data['owner_user_id'] ?? 0 ),
			'owner_guest_hash'  => isset( $data['owner_guest_hash'] ) ? (string) $data['owner_guest_hash'] : null,
			'kind'              => (string) $data['kind'],
			'source'            => (string) $data['source'],
			'mime_type'         => (string) $data['mime_type'],
			'file_ext'          => (string) $data['file_ext'],
			'size_bytes'        => (int) $data['size_bytes'],
			'duration_ms'       => isset( $data['duration_ms'] ) ? (int) $data['duration_ms'] : null,
			'width'             => isset( $data['width'] ) ? (int) $data['width'] : null,
			'height'            => isset( $data['height'] ) ? (int) $data['height'] : null,
			'alt_text'          => isset( $data['alt_text'] ) ? (string) $data['alt_text'] : null,
			'checksum_sha256'   => (string) $data['checksum_sha256'],
			'storage_driver'    => (string) $data['storage_driver'],
			'storage_zone'      => $data['storage_zone'] instanceof Zone ? $data['storage_zone']->value : (string) $data['storage_zone'],
			'storage_key'       => (string) $data['storage_key'],
			'status'            => (string) ( $data['status'] ?? 'staged' ),
			'is_hidden'         => ! empty( $data['is_hidden'] ) ? 1 : 0,
			'hidden_reason'     => isset( $data['hidden_reason'] ) ? (string) $data['hidden_reason'] : null,
			'variants_state'    => (string) ( $data['variants_state'] ?? 'pending' ),
			'sort_order'        => (int) ( $data['sort_order'] ?? 0 ),
			'meta'              => isset( $data['meta'] ) && is_array( $data['meta'] ) ? wp_json_encode( $data['meta'] ) : null,
			'expires_at'        => isset( $data['expires_at'] ) ? (string) $data['expires_at'] : null,
			'attached_at'       => isset( $data['attached_at'] ) ? (string) $data['attached_at'] : null,
			'created_at'        => $now,
			'updated_at'        => $now,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$inserted = $wpdb->insert( $this->table(), $row );
		if ( false === $inserted ) {
			throw new \RuntimeException( 'Snapsay: Failed to insert media record: ' . esc_html( (string) $wpdb->last_error ) );
		}

		$row['id'] = (int) $wpdb->insert_id;

		return MediaView::from_row( $row );
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_by_id( int $id ): ?MediaView {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id ), ARRAY_A );

		return is_array( $row ) ? MediaView::from_row( $row ) : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_by_uuid( string $uuid ): ?MediaView {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE uuid = %s LIMIT 1", $uuid ), ARRAY_A );

		return is_array( $row ) ? MediaView::from_row( $row ) : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_for_attachables( string $type, array $ids ): array {
		global $wpdb;

		$clean_ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static fn( int $v ): bool => $v > 0 ) ) );
		if ( array() === $clean_ids ) {
			return array();
		}

		$table        = $this->table();
		$placeholders = implode( ',', array_fill( 0, count( $clean_ids ), '%d' ) );
		$params       = array_merge( array( $type ), $clean_ids );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE attachable_type = %s AND attachable_id IN ({$placeholders}) AND status = 'attached' ORDER BY sort_order ASC, id ASC", ...$params ), ARRAY_A );

		$grouped = array();
		foreach ( $clean_ids as $id ) {
			$grouped[ $id ] = array();
		}

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$media                                 = MediaView::from_row( $row );
				$grouped[ $media->attachable_id ][] = $media;
			}
		}

		return $grouped;
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_for_context( string $context_type, int $context_id, ?string $kind = null, int $page = 1, int $per_page = 25 ): array {
		global $wpdb;

		$table    = $this->table();
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;

		if ( null !== $kind && '' !== $kind ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE context_type = %s AND context_id = %d AND status = 'attached' AND is_hidden = 0 AND kind = %s ORDER BY created_at DESC LIMIT %d OFFSET %d", $context_type, $context_id, $kind, $per_page, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE context_type = %s AND context_id = %d AND status = 'attached' AND is_hidden = 0 ORDER BY created_at DESC LIMIT %d OFFSET %d", $context_type, $context_id, $per_page, $offset ), ARRAY_A );
		}

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( static fn( array $r ): MediaView => MediaView::from_row( $r ), $rows );
	}

	/**
	 * {@inheritdoc}
	 */
	public function claim( array $items, AttachableRef $ref, OwnerIdentity $owner ): int {
		global $wpdb;

		if ( 0 === $owner->user_id && ( null === $owner->guest_hash || '' === $owner->guest_hash ) ) {
			return 0;
		}

		$table   = $this->table();
		$now     = gmdate( 'Y-m-d H:i:s' );
		$claimed = 0;

		foreach ( $items as $item ) {
			$set_parts = array(
				"status = 'attached'",
				'attachable_type = %s',
				'attachable_id = %d',
				'sort_order = %d',
			);
			$params    = array(
				$ref->type,
				$ref->id,
				$item->sort_order,
			);

			if ( null !== $item->alt_text ) {
				$set_parts[] = 'alt_text = %s';
				$params[]    = $item->alt_text;
			}

			$set_parts[] = 'attached_at = %s';
			$set_parts[] = 'expires_at = NULL';
			$set_parts[] = 'updated_at = %s';
			$params[]    = $now;
			$params[]    = $now;

			$where_parts = array(
				'id = %d',
				"status = 'staged'",
				'expires_at > %s',
				'context_type = %s',
				'context_id = %d',
			);
			$params[]    = $item->media_id;
			$params[]    = $now;
			$params[]    = $ref->context_type;
			$params[]    = $ref->context_id;

			if ( $owner->user_id > 0 ) {
				$where_parts[] = 'owner_user_id = %d';
				$params[]      = $owner->user_id;
			} else {
				$where_parts[] = 'owner_user_id = 0';
				$where_parts[] = 'owner_guest_hash = %s';
				$params[]      = (string) $owner->guest_hash;
			}

			$set_sql   = implode( ', ', $set_parts );
			$where_sql = implode( ' AND ', $where_parts );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$affected = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET {$set_sql} WHERE {$where_sql}", ...$params ) );

			if ( is_int( $affected ) && $affected > 0 ) {
				$claimed += $affected;
			}
		}

		return $claimed;
	}

	/**
	 * {@inheritdoc}
	 */
	public function set_zone( int $media_id, Zone $zone ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'storage_zone' => $zone->value,
				'updated_at'   => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $media_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function set_hidden( int $media_id, bool $hidden, ?string $reason ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'is_hidden'     => $hidden ? 1 : 0,
				'hidden_reason' => $hidden ? $reason : null,
				'updated_at'    => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $media_id ),
			array( '%d', '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function set_status( int $media_id, string $status ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'status'     => $status,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $media_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( int $media_id ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $this->table(), array( 'id' => $media_id ), array( '%d' ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_expired_staged( int $limit = 50 ): array {
		global $wpdb;

		$table = $this->table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE status = 'staged' AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY expires_at ASC LIMIT %d", $now, max( 1, $limit ) ), ARRAY_A );

		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( static fn( array $r ): MediaView => MediaView::from_row( $r ), $rows );
	}

	/**
	 * Count currently staged (unclaimed, unexpired) media rows for an owner.
	 *
	 * @param OwnerIdentity $owner Owner identity.
	 * @return int
	 */
	public function count_staged_for_owner( OwnerIdentity $owner ): int {
		global $wpdb;

		$table = $this->table();
		$now   = gmdate( 'Y-m-d H:i:s' );

		if ( $owner->user_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE owner_user_id = %d AND status = 'staged' AND (expires_at IS NULL OR expires_at > %s)", $owner->user_id, $now ) );
		}

		if ( null === $owner->guest_hash || '' === $owner->guest_hash ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE owner_user_id = 0 AND owner_guest_hash = %s AND status = 'staged' AND (expires_at IS NULL OR expires_at > %s)", $owner->guest_hash, $now ) );
	}

	/**
	 * Sum total stored bytes for active media on a given storage driver.
	 *
	 * @param string $driver Storage driver ID (e.g., 'local').
	 * @return int
	 */
	public function total_storage_bytes( string $driver ): int {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(size_bytes), 0) FROM {$table} WHERE storage_driver = %s AND status IN ('staged', 'attached')", $driver ) );
	}

	/**
	 * Update alt_text on a media item.
	 *
	 * @param int    $media_id Media primary key ID.
	 * @param string $alt_text Sanitized alt text (max 500 chars).
	 * @return void
	 */
	public function update_alt_text( int $media_id, string $alt_text ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'alt_text'   => $alt_text,
				'updated_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $media_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Update variants_state column ('pending' | 'ready' | 'partial' | 'failed').
	 *
	 * @param int    $media_id Media primary key ID.
	 * @param string $state    New variants state.
	 * @return void
	 */
	public function set_variants_state( int $media_id, string $state ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			$this->table(),
			array(
				'variants_state' => $state,
				'updated_at'     => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $media_id ),
			array( '%s', '%s' ),
			array( '%d' )
		);
	}
}
