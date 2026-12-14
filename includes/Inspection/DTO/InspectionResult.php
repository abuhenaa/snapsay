<?php
/**
 * Immutable result DTO produced by FileInspector after all 5 security gates pass.
 *
 * @package Snapsay\Inspection\DTO
 */

declare(strict_types=1);

namespace Snapsay\Inspection\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class InspectionResult {

	/**
	 * Constructor.
	 *
	 * @param string   $path            Sanitized local file path ready for storage.
	 * @param string   $kind            'image' | 'audio' | 'video'.
	 * @param string   $mime_type       Server-verified canonical MIME type.
	 * @param string   $file_ext        Canonical file extension.
	 * @param int      $size_bytes      Final byte length.
	 * @param string   $checksum_sha256 SHA-256 hex digest of final file.
	 * @param int|null $width           Pixel width.
	 * @param int|null $height          Pixel height.
	 * @param int|null $duration_ms     Duration in milliseconds.
	 */
	public function __construct(
		public readonly string $path,
		public readonly string $kind,
		public readonly string $mime_type,
		public readonly string $file_ext,
		public readonly int $size_bytes,
		public readonly string $checksum_sha256,
		public readonly ?int $width = null,
		public readonly ?int $height = null,
		public readonly ?int $duration_ms = null
	) {}
}
