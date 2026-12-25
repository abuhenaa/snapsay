<?php
/**
 * Immutable result of a bulk moderation batch (max 50 items).
 *
 * @package Snapsay\Moderation\DTO
 */

declare(strict_types=1);

namespace Snapsay\Moderation\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class BulkModerationResult {

	/**
	 * Constructor.
	 *
	 * @param array<int, string>         $succeeded UUIDs processed successfully.
	 * @param array<string, string>      $failed    Map of UUID => error message for items that failed.
	 */
	public function __construct(
		public readonly array $succeeded,
		public readonly array $failed
	) {}
}
