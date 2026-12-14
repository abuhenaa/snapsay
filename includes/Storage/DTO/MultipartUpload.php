<?php
/**
 * Multipart upload session DTO for optional PresignedUploadStorageInterface (Pro direct-to-cloud).
 *
 * @package Snapsay\Storage\DTO
 */

declare(strict_types=1);

namespace Snapsay\Storage\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MultipartUpload {

	/**
	 * Constructor.
	 *
	 * @param string $temp_key           Temporary object key in remote bucket.
	 * @param string $external_upload_id Cloud provider multipart UploadId.
	 * @param int    $part_size          Recommended part size in bytes (e.g., 5 MB).
	 */
	public function __construct(
		public readonly string $temp_key,
		public readonly string $external_upload_id,
		public readonly int $part_size = 5242880
	) {}
}
