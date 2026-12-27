<?php
/**
 * Contract for media ledger repository (snapsay_media).
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Media\DTO\ClaimItem;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface MediaRepositoryInterface {

	/**
	 * Insert a new staged media row and return its hydrated MediaView.
	 *
	 * @param array<string, mixed> $data Column values.
	 * @return MediaView
	 */
	public function create( array $data ): MediaView;

	/**
	 * Find a media item by primary key ID.
	 *
	 * @param int $id Primary key ID.
	 * @return MediaView|null
	 */
	public function find_by_id( int $id ): ?MediaView;

	/**
	 * Find a media item by public UUID v4.
	 *
	 * @param string $uuid Public UUID.
	 * @return MediaView|null
	 */
	public function find_by_uuid( string $uuid ): ?MediaView;

	/**
	 * Batch-fetch attached media for multiple attachable IDs (prevents N+1 queries).
	 *
	 * @param string          $type Attachable type (e.g., 'comment').
	 * @param array<int, int> $ids  Attachable IDs.
	 * @return array<int, array<int, MediaView>> Map of attachable_id => MediaView[].
	 */
	public function find_for_attachables( string $type, array $ids ): array;

	/**
	 * Fetch attached, non-hidden media for a context (e.g., WooCommerce product gallery).
	 *
	 * @param string      $context_type Context type ('post').
	 * @param int         $context_id   Context ID.
	 * @param string|null $kind         Optional kind filter.
	 * @param int         $page         1-based page number.
	 * @param int         $per_page     Items per page (max 100).
	 * @param bool        $public_only  When true, restrict to storage_zone = 'public' (excludes unapproved/pending media).
	 * @return array<int, MediaView>
	 */
	public function find_for_context( string $context_type, int $context_id, ?string $kind = null, int $page = 1, int $per_page = 25, bool $public_only = true ): array;

	/**
	 * Atomically claim staged media items into an attachable using CAS conditions.
	 *
	 * @param array<int, ClaimItem> $items Items to claim.
	 * @param AttachableRef         $ref   Target attachable reference.
	 * @param OwnerIdentity         $owner Claiming owner identity.
	 * @return int Number of rows claimed.
	 */
	public function claim( array $items, AttachableRef $ref, OwnerIdentity $owner ): int;

	/**
	 * Update actual storage_zone on a media row.
	 *
	 * @param int  $media_id Primary key ID.
	 * @param Zone $zone     New actual zone.
	 * @return void
	 */
	public function set_zone( int $media_id, Zone $zone ): void;

	/**
	 * Set or clear the per-item moderation hide flag (D20).
	 *
	 * @param int         $media_id Primary key ID.
	 * @param bool        $hidden   Whether hidden.
	 * @param string|null $reason   Optional moderation reason slug.
	 * @return void
	 */
	public function set_hidden( int $media_id, bool $hidden, ?string $reason ): void;

	/**
	 * Transition a media item's status (e.g., to 'purging').
	 *
	 * @param int    $media_id Primary key ID.
	 * @param string $status   Target status.
	 * @return void
	 */
	public function set_status( int $media_id, string $status ): void;

	/**
	 * Hard-delete a media row (called by PurgeMediaJob after physical objects are removed).
	 *
	 * @param int $media_id Primary key ID.
	 * @return void
	 */
	public function delete( int $media_id ): void;

	/**
	 * Find expired staged media rows ready for orphan cleanup.
	 *
	 * @param int $limit Batch size limit.
	 * @return array<int, MediaView>
	 */
	public function find_expired_staged( int $limit = 50 ): array;
}
