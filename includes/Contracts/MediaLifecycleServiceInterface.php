<?php
/**
 * Contract for media visibility, storage-zone and purge lifecycle.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Media\DTO\MediaView;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface MediaLifecycleServiceInterface {

	/**
	 * Recompute desired zones for all media of an attachable (call after its status changed).
	 *
	 * @param string $type Attachable type.
	 * @param int    $id   Attachable ID.
	 * @return void
	 */
	public function attachable_changed( string $type, int $id ): void;

	/**
	 * Recompute desired zones for all media in a context (e.g., parent post trashed or republished).
	 *
	 * @param string $context_type Context type.
	 * @param int    $context_id   Context ID.
	 * @return void
	 */
	public function context_changed( string $context_type, int $context_id ): void;

	/**
	 * Mark all media of a deleted attachable as purging and schedule physical purge.
	 *
	 * @param string $type Attachable type.
	 * @param int    $id   Attachable ID.
	 * @return void
	 */
	public function attachable_deleted( string $type, int $id ): void;

	/**
	 * Zone this media item should live in right now.
	 *
	 * @param MediaView $media Media item.
	 * @return Zone
	 */
	public function desired_zone( MediaView $media ): Zone;
}
