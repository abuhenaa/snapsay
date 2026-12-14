<?php
/**
 * 5-gate untrusted upload security pipeline: size, magic bytes + finfo, image re-encode / media probe, checksum.
 *
 * @package Snapsay\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Inspection;

use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Inspection\DTO\InspectionResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class FileInspector {

	private const DURATION_GRACE_MS = 2000;

	/**
	 * Constructor.
	 *
	 * @param MimeAllowlist  $allowlist       Master MIME allowlist.
	 * @param MagicBytes     $magic_bytes     Binary magic-byte detector.
	 * @param ImageSanitizer $image_sanitizer Image re-encoder.
	 * @param MediaProbe     $media_probe     Audio/video getID3 probe.
	 */
	public function __construct(
		private readonly MimeAllowlist $allowlist,
		private readonly MagicBytes $magic_bytes,
		private readonly ImageSanitizer $image_sanitizer,
		private readonly MediaProbe $media_probe
	) {}

	/**
	 * Inspect and sanitize a completed temp upload file.
	 *
	 * @param string   $file_path       Absolute local temp file path.
	 * @param string   $expected_kind   'image' | 'audio' | 'video'.
	 * @param int      $max_bytes       Maximum allowed file size in bytes.
	 * @param int|null $max_duration_ms Maximum allowed duration in ms (audio/video).
	 * @return InspectionResult
	 *
	 * @throws DomainValidationException On any security or limit violation.
	 */
	public function inspect(
		string $file_path,
		string $expected_kind,
		int $max_bytes,
		?int $max_duration_ms = null
	): InspectionResult {
		if ( ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			throw new DomainValidationException( 'snapsay_missing_file', 'Uploaded file could not be read.', 422 );
		}

		$raw_size = filesize( $file_path );
		if ( false === $raw_size || $raw_size <= 0 ) {
			throw new DomainValidationException( 'snapsay_empty_file', 'Uploaded file is empty.', 422 );
		}

		if ( $raw_size > $max_bytes ) {
			throw new DomainValidationException(
				'snapsay_file_too_large',
				'Uploaded file exceeds the maximum allowed size.',
				422,
				array( 'max_bytes' => absint( $max_bytes ) )
			);
		}

		// Gate 2: Magic bytes + finfo verification.
		$magic_mime = $this->magic_bytes->detect( $file_path );
		if ( null === $magic_mime ) {
			throw new DomainValidationException( 'snapsay_unsupported_mime', 'File format is not supported or failed signature validation.', 422 );
		}

		$finfo_mime = $this->detect_finfo_mime( $file_path );
		if ( 'image' === $expected_kind ) {
			$finfo_matches = null === $finfo_mime
				|| $finfo_mime === $magic_mime
				|| ( 'image/webp' === $magic_mime && in_array( $finfo_mime, array( 'application/octet-stream', 'image/x-webp' ), true ) );

			if ( ! $finfo_matches ) {
				throw new DomainValidationException( 'snapsay_mime_mismatch', 'File signature does not match detected MIME type.', 422 );
			}

			if ( ! $this->allowlist->is_allowed( 'image', $magic_mime ) ) {
				throw new DomainValidationException( 'snapsay_unsupported_mime', 'Image type is not allowed.', 422 );
			}

			// Gate 3: Anti-bomb check + mandatory re-encode (destroys EXIF/GPS & polyglots).
			$sanitized = $this->image_sanitizer->sanitize( $file_path, $magic_mime );

			try {
				$ext = $this->allowlist->extension_for( $magic_mime );
				if ( null === $ext ) {
					throw new DomainValidationException( 'snapsay_unsupported_mime', 'Unsupported image extension.', 422 );
				}

				$checksum = hash_file( 'sha256', $sanitized['path'] );
				if ( false === $checksum ) {
					throw new DomainValidationException( 'snapsay_checksum_failed', 'Failed to hash sanitized image.', 500 );
				}

				return new InspectionResult(
					path: $sanitized['path'],
					kind: 'image',
					mime_type: $magic_mime,
					file_ext: $ext,
					size_bytes: $sanitized['size_bytes'],
					checksum_sha256: $checksum,
					width: $sanitized['width'],
					height: $sanitized['height'],
					duration_ms: null
				);
			} catch ( \Throwable $e ) {
				if ( is_file( $sanitized['path'] ) ) {
					wp_delete_file( $sanitized['path'] );
				}
				throw $e;
			}
		}

		if ( ! in_array( $expected_kind, array( 'audio', 'video' ), true ) ) {
			throw new DomainValidationException( 'snapsay_invalid_kind', 'Invalid media kind.', 400 );
		}

		// Gate 4: Stream probe via WP Core getID3.
		$probed = $this->media_probe->probe( $file_path, $expected_kind, $magic_mime );
		if ( ! $this->allowlist->is_allowed( $expected_kind, $probed['mime'] ) ) {
			throw new DomainValidationException( 'snapsay_unsupported_mime', 'Media type is not allowed.', 422 );
		}

		if ( null !== $max_duration_ms && null !== $probed['duration_ms'] && $probed['duration_ms'] > ( $max_duration_ms + self::DURATION_GRACE_MS ) ) {
			throw new DomainValidationException(
				'snapsay_duration_exceeded',
				'Media duration exceeds the maximum allowed length.',
				422,
				array( 'max_duration_ms' => absint( $max_duration_ms ) )
			);
		}

		$ext = $this->allowlist->extension_for( $probed['mime'] );
		if ( null === $ext ) {
			throw new DomainValidationException( 'snapsay_unsupported_mime', 'Unsupported media extension.', 422 );
		}

		$checksum = hash_file( 'sha256', $file_path );
		if ( false === $checksum ) {
			throw new DomainValidationException( 'snapsay_checksum_failed', 'Failed to hash uploaded media.', 500 );
		}

		return new InspectionResult(
			path: $file_path,
			kind: $expected_kind,
			mime_type: $probed['mime'],
			file_ext: $ext,
			size_bytes: $raw_size,
			checksum_sha256: $checksum,
			width: $probed['width'],
			height: $probed['height'],
			duration_ms: $probed['duration_ms']
		);
	}

	/**
	 * Detect MIME type using PHP fileinfo when available.
	 *
	 * @param string $file_path Absolute local path.
	 * @return string|null
	 */
	private function detect_finfo_mime( string $file_path ): ?string {
		if ( ! class_exists( '\finfo' ) ) {
			return null;
		}

		$finfo = new \finfo( FILEINFO_MIME_TYPE );
		$mime  = $finfo->file( $file_path );

		return is_string( $mime ) && '' !== $mime ? strtolower( $mime ) : null;
	}
}
