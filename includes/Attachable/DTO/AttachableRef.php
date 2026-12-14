<?php
/**
 * Immutable reference to an attachable parent entity (e.g., WP comment/review).
 *
 * @package Snapsay\Attachable\DTO
 */

declare(strict_types=1);

namespace Snapsay\Attachable\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AttachableRef {

	/**
	 * Constructor.
	 *
	 * @param string $type           Attachable type ('comment').
	 * @param int    $id             Attachable ID (e.g., comment_ID).
	 * @param string $context_type   Parent context type ('post').
	 * @param int    $context_id     Parent context ID (e.g., post/product ID).
	 * @param int    $author_user_id Author WP user ID or 0 for guest.
	 */
	public function __construct(
		public readonly string $type,
		public readonly int $id,
		public readonly string $context_type,
		public readonly int $context_id,
		public readonly int $author_user_id
	) {}
}
