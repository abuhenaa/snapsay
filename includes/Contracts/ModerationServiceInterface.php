<?php
/**
 * Contract for single and bulk media moderation actions (D20 per-item hide/unhide + permanent purge).
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Media\DTO\MediaView;
use Snapsay\Moderation\DTO\BulkModerationResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ModerationServiceInterface {

	/**
	 * Hide a single media item (D20) and demote it to the Private zone.
	 *
	 * @param string $uuid       Public media UUID.
	 * @param string $reason     Moderation reason slug (e.g., 'moderator', 'ai_nsfw').
	 * @param int    $actor_id   Acting WP user ID or 0.
	 * @param string $actor_type Actor type ('moderator' | 'addon' | 'system').
	 * @return MediaView
	 */
	public function hide( string $uuid, string $reason, int $actor_id, string $actor_type = 'moderator' ): MediaView;

	/**
	 * Unhide a single media item and promote to Public if its attachable is visible.
	 *
	 * @param string $uuid       Public media UUID.
	 * @param int    $actor_id   Acting WP user ID or 0.
	 * @param string $actor_type Actor type ('moderator' | 'addon' | 'system').
	 * @return MediaView
	 */
	public function unhide( string $uuid, int $actor_id, string $actor_type = 'moderator' ): MediaView;

	/**
	 * Permanently purge a single media item (objects in both zones, variants, DB row).
	 *
	 * @param string $uuid       Public media UUID.
	 * @param int    $actor_id   Acting WP user ID or 0.
	 * @param string $actor_type Actor type ('moderator' | 'addon' | 'system').
	 * @return void
	 */
	public function purge( string $uuid, int $actor_id, string $actor_type = 'moderator' ): void;

	/**
	 * Execute a bulk hide/unhide/purge batch (max 50 UUIDs per request).
	 *
	 * @param array<int, string> $uuids    Media UUIDs.
	 * @param string             $action   'hide' | 'unhide' | 'purge'.
	 * @param string|null        $reason   Optional hide reason slug.
	 * @param int                $actor_id Acting WP user ID.
	 * @return BulkModerationResult
	 */
	public function bulk_action( array $uuids, string $action, ?string $reason, int $actor_id ): BulkModerationResult;
}
