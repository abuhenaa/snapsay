<?php
/**
 * Immutable media item DTO returned by MediaRepository and passed through public hooks.
 *
 * @package Snapsay\Media\DTO
 */

declare(strict_types=1);

namespace Snapsay\Media\DTO;

use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MediaView {

	/**
	 * Constructor.
	 *
	 * @param int                  $id                Primary key ID.
	 * @param string               $uuid              Public UUID v4.
	 * @param int|null             $upload_session_id Originating upload session ID.
	 * @param string               $attachable_type   Attachable type or ''.
	 * @param int                  $attachable_id     Attachable ID or 0.
	 * @param string               $context_type      Context type ('post').
	 * @param int                  $context_id        Context ID.
	 * @param int                  $owner_user_id     Owner WP user ID or 0.
	 * @param string|null          $owner_guest_hash  Owner guest HMAC hash.
	 * @param string               $kind              'image' | 'audio' | 'video'.
	 * @param string               $source            'upload' | 'recording'.
	 * @param string               $mime_type         Server-detected MIME type.
	 * @param string               $file_ext          Canonical file extension.
	 * @param int                  $size_bytes        File size in bytes.
	 * @param int|null             $duration_ms       Duration in milliseconds (audio/video).
	 * @param int|null             $width             Pixel width.
	 * @param int|null             $height            Pixel height.
	 * @param string|null          $alt_text          Sanitized alt text.
	 * @param string               $checksum_sha256   File SHA-256 hex digest.
	 * @param string               $storage_driver    Storage driver ID.
	 * @param Zone                 $storage_zone      Actual storage zone.
	 * @param string               $storage_key       Relative storage key.
	 * @param string               $status            'staged' | 'attached' | 'purging'.
	 * @param bool                 $is_hidden         Per-item moderation hide flag (D20).
	 * @param string|null          $hidden_reason     Moderation reason slug.
	 * @param string               $variants_state    'pending' | 'ready' | 'partial' | 'failed'.
	 * @param int                  $sort_order        Display order.
	 * @param array<string, mixed> $meta              Decoded JSON metadata.
	 * @param string|null          $expires_at        UTC expiry datetime (staged only).
	 * @param string|null          $attached_at       UTC attached datetime.
	 * @param string               $created_at        UTC created datetime.
	 * @param string               $updated_at        UTC updated datetime.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $uuid,
		public readonly ?int $upload_session_id,
		public readonly string $attachable_type,
		public readonly int $attachable_id,
		public readonly string $context_type,
		public readonly int $context_id,
		public readonly int $owner_user_id,
		public readonly ?string $owner_guest_hash,
		public readonly string $kind,
		public readonly string $source,
		public readonly string $mime_type,
		public readonly string $file_ext,
		public readonly int $size_bytes,
		public readonly ?int $duration_ms,
		public readonly ?int $width,
		public readonly ?int $height,
		public readonly ?string $alt_text,
		public readonly string $checksum_sha256,
		public readonly string $storage_driver,
		public readonly Zone $storage_zone,
		public readonly string $storage_key,
		public readonly string $status,
		public readonly bool $is_hidden,
		public readonly ?string $hidden_reason,
		public readonly string $variants_state,
		public readonly int $sort_order,
		public readonly array $meta,
		public readonly ?string $expires_at,
		public readonly ?string $attached_at,
		public readonly string $created_at,
		public readonly string $updated_at
	) {}

	/**
	 * Hydrate from a raw database associative row.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$decoded_meta = array();
		if ( isset( $row['meta'] ) && is_string( $row['meta'] ) && '' !== $row['meta'] ) {
			$json = json_decode( $row['meta'], true );
			if ( is_array( $json ) ) {
				$decoded_meta = $json;
			}
		}

		return new self(
			id: (int) $row['id'],
			uuid: (string) $row['uuid'],
			upload_session_id: isset( $row['upload_session_id'] ) ? (int) $row['upload_session_id'] : null,
			attachable_type: (string) ( $row['attachable_type'] ?? '' ),
			attachable_id: (int) ( $row['attachable_id'] ?? 0 ),
			context_type: (string) $row['context_type'],
			context_id: (int) $row['context_id'],
			owner_user_id: (int) ( $row['owner_user_id'] ?? 0 ),
			owner_guest_hash: isset( $row['owner_guest_hash'] ) ? (string) $row['owner_guest_hash'] : null,
			kind: (string) $row['kind'],
			source: (string) $row['source'],
			mime_type: (string) $row['mime_type'],
			file_ext: (string) $row['file_ext'],
			size_bytes: (int) $row['size_bytes'],
			duration_ms: isset( $row['duration_ms'] ) ? (int) $row['duration_ms'] : null,
			width: isset( $row['width'] ) ? (int) $row['width'] : null,
			height: isset( $row['height'] ) ? (int) $row['height'] : null,
			alt_text: isset( $row['alt_text'] ) ? (string) $row['alt_text'] : null,
			checksum_sha256: (string) $row['checksum_sha256'],
			storage_driver: (string) $row['storage_driver'],
			storage_zone: Zone::from( (string) $row['storage_zone'] ),
			storage_key: (string) $row['storage_key'],
			status: (string) $row['status'],
			is_hidden: (bool) (int) ( $row['is_hidden'] ?? 0 ),
			hidden_reason: isset( $row['hidden_reason'] ) ? (string) $row['hidden_reason'] : null,
			variants_state: (string) ( $row['variants_state'] ?? 'pending' ),
			sort_order: (int) ( $row['sort_order'] ?? 0 ),
			meta: $decoded_meta,
			expires_at: isset( $row['expires_at'] ) ? (string) $row['expires_at'] : null,
			attached_at: isset( $row['attached_at'] ) ? (string) $row['attached_at'] : null,
			created_at: (string) $row['created_at'],
			updated_at: (string) $row['updated_at']
		);
	}
}
