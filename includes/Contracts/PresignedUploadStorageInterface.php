<?php
/**
 * Optional narrow storage interface for Pro direct-to-cloud multipart presigned uploads.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Storage\DTO\MultipartUpload;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface PresignedUploadStorageInterface {

	/**
	 * Initiate a multipart upload in remote cloud storage.
	 *
	 * @param string $temp_key Temporary remote object key.
	 * @param string $mime     Declared MIME type.
	 * @return MultipartUpload
	 */
	public function begin_multipart( string $temp_key, string $mime ): MultipartUpload;

	/**
	 * Sign a single multipart upload part URL.
	 *
	 * @param MultipartUpload $upload      Active multipart upload metadata.
	 * @param int             $part_number 1-based part number.
	 * @param int             $ttl_seconds Signature TTL in seconds.
	 * @return string Presigned PUT URL.
	 */
	public function sign_part( MultipartUpload $upload, int $part_number, int $ttl_seconds ): string;

	/**
	 * Finalize a remote multipart upload.
	 *
	 * @param MultipartUpload                                       $upload Active multipart upload metadata.
	 * @param array<int, array{part_number: int, etag: string}>     $parts  Completed part descriptors.
	 * @return void
	 */
	public function complete_multipart( MultipartUpload $upload, array $parts ): void;

	/**
	 * Abort an open remote multipart upload.
	 *
	 * @param MultipartUpload $upload Active multipart upload metadata.
	 * @return void
	 */
	public function abort_multipart( MultipartUpload $upload ): void;

	/**
	 * Download a completed remote temp object to a local temp file for server-side inspection.
	 *
	 * @param string $temp_key Temporary remote object key.
	 * @return string Absolute local temp file path.
	 */
	public function download_to_temp( string $temp_key ): string;
}
