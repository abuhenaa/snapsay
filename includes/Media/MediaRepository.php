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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d LIMIT 1', $table, $id ), ARRAY_A );

		return is_array( $row ) ? MediaView::from_row( $row ) : null;
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_by_uuid( string $uuid ): ?MediaView {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE uuid = %s LIMIT 1', $table, $uuid ), ARRAY_A );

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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE attachable_type = %s AND attachable_id IN ({$placeholders}) AND status = 'attached' ORDER BY sort_order ASC, id ASC", $table, $type, ...$clean_ids ), ARRAY_A );

		$grouped = array();
		foreach ( $clean_ids as $id ) {
			$grouped[ $id ] = array();
		}

		if ( is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				$media                              = MediaView::from_row( $row );
				$grouped[ $media->attachable_id ][] = $media;
			}
		}

		return $grouped;
	}

	/**
	 * {@inheritdoc}
	 */
	public function find_for_context( string $context_type, int $context_id, ?string $kind = null, int $page = 1, int $per_page = 25, bool $public_only = true ): array {
		global $wpdb;

		$table       = $this->table();
		$per_page    = max( 1, min( 100, $per_page ) );
		$offset      = ( max( 1, $page ) - 1 ) * $per_page;
		$kind_filter = ( null !== $kind && '' !== $kind ) ? $kind : '';
		$zone_filter = $public_only ? 'public' : '';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i
				WHERE context_type = %s
					AND context_id = %d
					AND status = 'attached'
					AND is_hidden = 0
					AND (%s = '' OR storage_zone = %s)
					AND (%s = '' OR kind = %s)
				ORDER BY created_at DESC
				LIMIT %d OFFSET %d",
				$table,
				$context_type,
				$context_id,
				$zone_filter,
				$zone_filter,
				$kind_filter,
				$kind_filter,
				$per_page,
				$offset
			),
			ARRAY_A
		);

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
			$has_alt  = null !== $item->alt_text ? 1 : 0;
			$alt_text = $has_alt ? (string) $item->alt_text : '';

			if ( $owner->user_id > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$affected = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						SET status = 'attached',
							attachable_type = %s,
							attachable_id = %d,
							sort_order = %d,
							alt_text = CASE WHEN %d = 1 THEN %s ELSE alt_text END,
							attached_at = %s,
							expires_at = NULL,
							updated_at = %s
						WHERE id = %d
							AND status = 'staged'
							AND expires_at > %s
							AND context_type = %s
							AND context_id = %d
							AND owner_user_id = %d",
						$table,
						$ref->type,
						$ref->id,
						$item->sort_order,
						$has_alt,
						$alt_text,
						$now,
						$now,
						$item->media_id,
						$now,
						$ref->context_type,
						$ref->context_id,
						$owner->user_id
					)
				);
			} else {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$affected = $wpdb->query(
					$wpdb->prepare(
						"UPDATE %i
						SET status = 'attached',
							attachable_type = %s,
							attachable_id = %d,
							sort_order = %d,
							alt_text = CASE WHEN %d = 1 THEN %s ELSE alt_text END,
							attached_at = %s,
							expires_at = NULL,
							updated_at = %s
						WHERE id = %d
							AND status = 'staged'
							AND expires_at > %s
							AND context_type = %s
							AND context_id = %d
							AND owner_user_id = 0
							AND owner_guest_hash = %s",
						$table,
						$ref->type,
						$ref->id,
						$item->sort_order,
						$has_alt,
						$alt_text,
						$now,
						$now,
						$item->media_id,
						$now,
						$ref->context_type,
						$ref->context_id,
						(string) $owner->guest_hash
					)
				);
			}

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

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'staged' AND expires_at IS NOT NULL AND expires_at <= %s ORDER BY expires_at ASC LIMIT %d", $table, $now, max( 1, $limit ) ), ARRAY_A );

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
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE owner_user_id = %d AND status = 'staged' AND (expires_at IS NULL OR expires_at > %s)", $table, $owner->user_id, $now ) );
		}

		if ( null === $owner->guest_hash || '' === $owner->guest_hash ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE owner_user_id = 0 AND owner_guest_hash = %s AND status = 'staged' AND (expires_at IS NULL OR expires_at > %s)", $table, $owner->guest_hash, $now ) );
	}

	/**
	 * Fetch all attached media for one attachable (any visibility), ordered for display.
	 *
	 * @param string $type Attachable type.
	 * @param int    $id   Attachable ID.
	 * @return array<int, MediaView>
	 */
	public function find_for_attachable( string $type, int $id ): array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE attachable_type = %s AND attachable_id = %d AND status = 'attached' ORDER BY sort_order ASC, id ASC", $table, $type, $id ), ARRAY_A );

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Fetch all attached media for a context (e.g., every review photo on one product).
	 *
	 * @param string $context_type Context type.
	 * @param int    $context_id   Context ID.
	 * @return array<int, MediaView>
	 */
	public function find_attached_for_context( string $context_type, int $context_id ): array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE context_type = %s AND context_id = %d AND status = 'attached' ORDER BY id ASC", $table, $context_type, $context_id ), ARRAY_A );

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Cursor-paginate attached media by primary key (used by ZoneReconcileJob).
	 *
	 * @param int $after_id Last processed media ID.
	 * @param int $limit    Batch size.
	 * @return array<int, MediaView>
	 */
	public function find_attached_page( int $after_id, int $limit ): array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE status = 'attached' AND id > %d ORDER BY id ASC LIMIT %d", $table, $after_id, max( 1, $limit ) ), ARRAY_A );

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Fetch media rows in a given status (e.g., 'purging' rows awaiting retry).
	 *
	 * @param string $status Media status.
	 * @param int    $limit  Batch size.
	 * @return array<int, MediaView>
	 */
	public function find_by_status( string $status, int $limit ): array {
		global $wpdb;

		$table = $this->table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE status = %s ORDER BY id ASC LIMIT %d', $table, $status, max( 1, $limit ) ), ARRAY_A );

		return $this->hydrate_rows( $rows );
	}

	/**
	 * Convert raw rows into MediaView DTOs.
	 *
	 * @param mixed $rows Result of $wpdb->get_results( ..., ARRAY_A ).
	 * @return array<int, MediaView>
	 */
	private function hydrate_rows( mixed $rows ): array {
		if ( ! is_array( $rows ) ) {
			return array();
		}

		return array_map( static fn( array $r ): MediaView => MediaView::from_row( $r ), $rows );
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
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(size_bytes), 0) FROM %i WHERE storage_driver = %s AND status IN ('staged', 'attached')", $table, $driver ) );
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

	/**
	 * Paginated Moderation Inbox query supporting status, kind, visibility, context_id, search, and ordering.
	 *
	 * @param array<string, mixed> $filters Query filter parameters.
	 * @return array{items: array<int, MediaView>, total: int}
	 */
	public function search_admin( array $filters = array() ): array {
		global $wpdb;

		$table    = $this->table();
		$page     = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$per_page = max( 1, min( 100, (int) ( $filters['per_page'] ?? 25 ) ) );
		$offset   = ( $page - 1 ) * $per_page;

		$raw_status = (string) ( $filters['status'] ?? 'attached' );
		$status     = in_array( $raw_status, array( 'attached', 'staged', 'purging' ), true ) ? $raw_status : '';

		$raw_kind = (string) ( $filters['kind'] ?? 'all' );
		$kind     = in_array( $raw_kind, array( 'image', 'audio', 'video' ), true ) ? $raw_kind : '';

		$visibility = (string) ( $filters['visibility'] ?? 'all' );
		$is_hidden  = match ( $visibility ) {
			'hidden'  => 1,
			'visible' => 0,
			default   => -1,
		};

		$context_id = isset( $filters['context_id'] ) ? max( 0, (int) $filters['context_id'] ) : 0;

		$attachable_status = (string) ( $filters['attachable_status'] ?? 'all' );
		$has_comment_join  = in_array( $attachable_status, array( 'hold', 'approve', 'spam', 'trash' ), true );
		$wp_status         = match ( $attachable_status ) {
			'hold'    => '0',
			'approve' => '1',
			default   => $attachable_status,
		};

		$search = trim( (string) ( $filters['search'] ?? '' ) );
		$like   = '' !== $search ? '%' . $wpdb->esc_like( $search ) . '%' : '';

		$orderby  = 'size_bytes' === (string) ( $filters['orderby'] ?? 'created_at' ) ? 'size_bytes' : 'created_at';
		$order    = 'asc' === strtolower( (string) ( $filters['order'] ?? 'desc' ) ) ? 'asc' : 'desc';
		$sort_key = "{$orderby}_{$order}";

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $has_comment_join ) {
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i m
					INNER JOIN %i c ON m.attachable_type = 'comment' AND m.attachable_id = c.comment_ID
					WHERE (%s = '' OR m.status = %s)
						AND (%s = '' OR m.kind = %s)
						AND (%d = -1 OR m.is_hidden = %d)
						AND (%d = 0 OR m.context_id = %d)
						AND c.comment_approved = %s
						AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)",
					$table,
					$wpdb->comments,
					$status,
					$status,
					$kind,
					$kind,
					$is_hidden,
					$is_hidden,
					$context_id,
					$context_id,
					$wp_status,
					$like,
					$like,
					$like
				)
			);

			$rows = match ( $sort_key ) {
				'size_bytes_asc'  => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						INNER JOIN %i c ON m.attachable_type = 'comment' AND m.attachable_id = c.comment_ID
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND c.comment_approved = %s
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.size_bytes ASC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$wpdb->comments,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$wp_status,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
				'size_bytes_desc' => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						INNER JOIN %i c ON m.attachable_type = 'comment' AND m.attachable_id = c.comment_ID
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND c.comment_approved = %s
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.size_bytes DESC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$wpdb->comments,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$wp_status,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
				'created_at_asc'  => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						INNER JOIN %i c ON m.attachable_type = 'comment' AND m.attachable_id = c.comment_ID
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND c.comment_approved = %s
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.created_at ASC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$wpdb->comments,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$wp_status,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
				default           => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						INNER JOIN %i c ON m.attachable_type = 'comment' AND m.attachable_id = c.comment_ID
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND c.comment_approved = %s
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.created_at DESC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$wpdb->comments,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$wp_status,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
			};
		} else {
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i m
					WHERE (%s = '' OR m.status = %s)
						AND (%s = '' OR m.kind = %s)
						AND (%d = -1 OR m.is_hidden = %d)
						AND (%d = 0 OR m.context_id = %d)
						AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)",
					$table,
					$status,
					$status,
					$kind,
					$kind,
					$is_hidden,
					$is_hidden,
					$context_id,
					$context_id,
					$like,
					$like,
					$like
				)
			);

			$rows = match ( $sort_key ) {
				'size_bytes_asc'  => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.size_bytes ASC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
				'size_bytes_desc' => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.size_bytes DESC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
				'created_at_asc'  => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.created_at ASC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
				default           => $wpdb->get_results(
					$wpdb->prepare(
						"SELECT m.* FROM %i m
						WHERE (%s = '' OR m.status = %s)
							AND (%s = '' OR m.kind = %s)
							AND (%d = -1 OR m.is_hidden = %d)
							AND (%d = 0 OR m.context_id = %d)
							AND (%s = '' OR m.uuid LIKE %s OR m.alt_text LIKE %s)
						ORDER BY m.created_at DESC, m.id DESC LIMIT %d OFFSET %d",
						$table,
						$status,
						$status,
						$kind,
						$kind,
						$is_hidden,
						$is_hidden,
						$context_id,
						$context_id,
						$like,
						$like,
						$like,
						$per_page,
						$offset
					),
					ARRAY_A
				),
			};
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'items' => $this->hydrate_rows( $rows ),
			'total' => $total,
		);
	}

	/**
	 * Aggregate dashboard metrics for Moderation Inbox top strip and Abilities API.
	 *
	 * @return array{total: int, attached: int, staged: int, hidden: int, pending_review: int, images: int, audio: int, video: int, storage_bytes: int}
	 */
	public function stats(): array {
		global $wpdb;

		$table = $this->table();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					COUNT(*) AS total,
					SUM(CASE WHEN status = 'attached' THEN 1 ELSE 0 END) AS attached,
					SUM(CASE WHEN status = 'staged' THEN 1 ELSE 0 END) AS staged,
					SUM(CASE WHEN is_hidden = 1 AND status = 'attached' THEN 1 ELSE 0 END) AS hidden_count,
					SUM(CASE WHEN kind = 'image' AND status = 'attached' THEN 1 ELSE 0 END) AS images,
					SUM(CASE WHEN kind = 'audio' AND status = 'attached' THEN 1 ELSE 0 END) AS audio,
					SUM(CASE WHEN kind = 'video' AND status = 'attached' THEN 1 ELSE 0 END) AS video,
					COALESCE(SUM(CASE WHEN status IN ('staged', 'attached') THEN size_bytes ELSE 0 END), 0) AS storage_bytes
				FROM %i",
				$table
			),
			ARRAY_A
		);

		$pending = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i m
				INNER JOIN %i c ON m.attachable_type = 'comment' AND m.attachable_id = c.comment_ID
				WHERE m.status = 'attached' AND c.comment_approved = '0'",
				$table,
				$wpdb->comments
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! is_array( $row ) ) {
			$row = array();
		}

		return array(
			'total'          => (int) ( $row['total'] ?? 0 ),
			'attached'       => (int) ( $row['attached'] ?? 0 ),
			'staged'         => (int) ( $row['staged'] ?? 0 ),
			'hidden'         => (int) ( $row['hidden_count'] ?? 0 ),
			'pending_review' => $pending,
			'images'         => (int) ( $row['images'] ?? 0 ),
			'audio'          => (int) ( $row['audio'] ?? 0 ),
			'video'          => (int) ( $row['video'] ?? 0 ),
			'storage_bytes'  => (int) ( $row['storage_bytes'] ?? 0 ),
		);
	}

	/**
	 * Paginated media owned by a registered WP user (used by GDPR exporter/eraser).
	 *
	 * @param int  $user_id         WP user ID.
	 * @param int  $page            1-based page number.
	 * @param int  $per_page        Batch size.
	 * @param bool $exclude_purging Exclude rows already queued/in-flight for purge (prevents eraser loops).
	 * @return array<int, MediaView>
	 */
	public function find_for_owner_user( int $user_id, int $page = 1, int $per_page = 50, bool $exclude_purging = false ): array {
		global $wpdb;

		if ( $user_id <= 0 ) {
			return array();
		}

		$table  = $this->table();
		$limit  = max( 1, min( 100, $per_page ) );
		$offset = ( max( 1, $page ) - 1 ) * $limit;

		if ( $exclude_purging ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE owner_user_id = %d AND status <> 'purging' ORDER BY id ASC LIMIT %d OFFSET %d", $table, $user_id, $limit, $offset ), ARRAY_A );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE owner_user_id = %d ORDER BY id ASC LIMIT %d OFFSET %d', $table, $user_id, $limit, $offset ), ARRAY_A );
		}

		return $this->hydrate_rows( $rows );
	}
}
