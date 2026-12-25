<?php
/**
 * Contract for entities that media can be attached to (comments in Free; forum posts, lessons, etc. in addons).
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Attachable\DTO\AttachableRef;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface AttachableInterface {

	/**
	 * Attachable type slug (e.g., 'comment').
	 *
	 * @return string
	 */
	public function type(): string;

	/**
	 * Resolve an attachable into a reference, or null when it does not exist.
	 *
	 * @param int $attachable_id Attachable ID.
	 * @return AttachableRef|null
	 */
	public function resolve( int $attachable_id ): ?AttachableRef;

	/**
	 * Whether the attachable is publicly visible (e.g., comment approved AND parent post viewable).
	 *
	 * @param int $attachable_id Attachable ID.
	 * @return bool
	 */
	public function is_visible( int $attachable_id ): bool;

	/**
	 * Whether the given user (or current commenter) may view the attachable even when not public.
	 *
	 * @param int $attachable_id Attachable ID.
	 * @param int $user_id       WP user ID (0 for guests).
	 * @return bool
	 */
	public function user_can_view( int $attachable_id, int $user_id ): bool;

	/**
	 * Whether the given user may moderate the attachable.
	 *
	 * @param int $attachable_id Attachable ID.
	 * @param int $user_id       WP user ID.
	 * @return bool
	 */
	public function user_can_manage( int $attachable_id, int $user_id ): bool;
}
