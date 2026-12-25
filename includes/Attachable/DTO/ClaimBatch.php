<?php
/**
 * Validated set of staged media ready to be claimed by an attachable.
 *
 * @package Snapsay\Attachable\DTO
 */

declare(strict_types=1);

namespace Snapsay\Attachable\DTO;

use Snapsay\Media\DTO\ClaimItem;
use Snapsay\Media\DTO\OwnerIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ClaimBatch {

	/**
	 * Constructor.
	 *
	 * @param array<int, ClaimItem> $items            Items to claim.
	 * @param OwnerIdentity         $owner            Verified owner.
	 * @param string                $context_type     Context type.
	 * @param int                   $context_id       Context ID.
	 * @param bool                  $force_moderation Whether the attachable must be held for moderation.
	 */
	public function __construct(
		public readonly array $items,
		public readonly OwnerIdentity $owner,
		public readonly string $context_type,
		public readonly int $context_id,
		public readonly bool $force_moderation
	) {}
}
