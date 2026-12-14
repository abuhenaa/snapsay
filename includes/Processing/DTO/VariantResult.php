<?php
/**
 * Immutable result returned by MediaProcessorInterface::process().
 *
 * @package Snapsay\Processing\DTO
 */

declare(strict_types=1);

namespace Snapsay\Processing\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VariantResult {

	/**
	 * Constructor.
	 *
	 * @param string               $status         'ready' | 'failed'.
	 * @param string|null          $mime_type      Variant MIME type.
	 * @param int|null             $size_bytes     Variant size in bytes.
	 * @param int|null             $width          Variant pixel width.
	 * @param int|null             $height         Variant pixel height.
	 * @param int|null             $duration_ms    Variant duration in ms.
	 * @param string|null          $storage_driver Driver ID (null for data-only variants).
	 * @param string|null          $storage_zone   Zone value (null for data-only variants).
	 * @param string|null          $storage_key    Relative storage key (null for data-only variants).
	 * @param string|null          $last_error     Error message when status='failed'.
	 * @param array<string, mixed> $meta           Optional structured JSON metadata.
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?string $mime_type = null,
		public readonly ?int $size_bytes = null,
		public readonly ?int $width = null,
		public readonly ?int $height = null,
		public readonly ?int $duration_ms = null,
		public readonly ?string $storage_driver = null,
		public readonly ?string $storage_zone = null,
		public readonly ?string $storage_key = null,
		public readonly ?string $last_error = null,
		public readonly array $meta = array()
	) {}
}
