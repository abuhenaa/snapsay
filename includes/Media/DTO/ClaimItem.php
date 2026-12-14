<?php
/**
 * Immutable claim item DTO for atomic staged-to-attached transitions.
 *
 * @package Snapsay\Media\DTO
 */

declare(strict_types=1);

namespace Snapsay\Media\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ClaimItem {

	/**
	 * Constructor.
	 *
	 * @param int         $media_id   Media primary key ID.
	 * @param int         $sort_order Display order index.
	 * @param string|null $alt_text   Optional sanitized alt text override.
	 */
	public function __construct(
		public readonly int $media_id,
		public readonly int $sort_order,
		public readonly ?string $alt_text = null
	) {}
}
