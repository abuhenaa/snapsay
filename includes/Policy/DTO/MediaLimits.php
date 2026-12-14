<?php
/**
 * Immutable effective upload limits merged across policy providers.
 *
 * @package Snapsay\Policy\DTO
 */

declare(strict_types=1);

namespace Snapsay\Policy\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MediaLimits {

	/**
	 * Constructor.
	 *
	 * @param int  $max_total_items            Max total media items per comment.
	 * @param int  $max_recordings_per_comment Max audio+video recordings per comment.
	 * @param bool $image_enabled              Whether images are allowed.
	 * @param int  $max_images                 Max images per comment.
	 * @param int  $max_image_bytes            Max bytes per image.
	 * @param bool $audio_enabled              Whether audio is allowed.
	 * @param bool $allow_audio_upload         Whether audio file upload is allowed.
	 * @param bool $allow_audio_record         Whether live audio recording is allowed.
	 * @param int  $max_audio_bytes            Max bytes per audio file.
	 * @param int  $max_audio_duration_ms      Max audio duration in ms.
	 * @param bool $video_enabled              Whether video is allowed.
	 * @param bool $allow_video_upload         Whether video file upload is allowed.
	 * @param bool $allow_video_record         Whether live video recording is allowed.
	 * @param int  $max_video_bytes            Max bytes per video file.
	 * @param int  $max_video_duration_ms      Max video duration in ms.
	 */
	public function __construct(
		public readonly int $max_total_items = 6,
		public readonly int $max_recordings_per_comment = 1,
		public readonly bool $image_enabled = true,
		public readonly int $max_images = 5,
		public readonly int $max_image_bytes = 10485760,
		public readonly bool $audio_enabled = true,
		public readonly bool $allow_audio_upload = true,
		public readonly bool $allow_audio_record = true,
		public readonly int $max_audio_bytes = 26214400,
		public readonly int $max_audio_duration_ms = 180000,
		public readonly bool $video_enabled = true,
		public readonly bool $allow_video_upload = true,
		public readonly bool $allow_video_record = true,
		public readonly int $max_video_bytes = 104857600,
		public readonly int $max_video_duration_ms = 60000
	) {}

	/**
	 * Merge two MediaLimits instances by taking the most restrictive value per field (min / AND).
	 *
	 * @param self $other Other policy limits.
	 * @return self
	 */
	public function merge_min( self $other ): self {
		$audio_upload = $this->allow_audio_upload && $other->allow_audio_upload;
		$audio_record = $this->allow_audio_record && $other->allow_audio_record;
		$video_upload = $this->allow_video_upload && $other->allow_video_upload;
		$video_record = $this->allow_video_record && $other->allow_video_record;

		return new self(
			max_total_items: min( $this->max_total_items, $other->max_total_items ),
			max_recordings_per_comment: min( $this->max_recordings_per_comment, $other->max_recordings_per_comment ),
			image_enabled: $this->image_enabled && $other->image_enabled,
			max_images: min( $this->max_images, $other->max_images ),
			max_image_bytes: min( $this->max_image_bytes, $other->max_image_bytes ),
			audio_enabled: $this->audio_enabled && $other->audio_enabled && ( $audio_upload || $audio_record ),
			allow_audio_upload: $audio_upload,
			allow_audio_record: $audio_record,
			max_audio_bytes: min( $this->max_audio_bytes, $other->max_audio_bytes ),
			max_audio_duration_ms: min( $this->max_audio_duration_ms, $other->max_audio_duration_ms ),
			video_enabled: $this->video_enabled && $other->video_enabled && ( $video_upload || $video_record ),
			allow_video_upload: $video_upload,
			allow_video_record: $video_record,
			max_video_bytes: min( $this->max_video_bytes, $other->max_video_bytes ),
			max_video_duration_ms: min( $this->max_video_duration_ms, $other->max_video_duration_ms )
		);
	}

	/**
	 * Check whether a media kind (and optional source) is permitted.
	 *
	 * @param string      $kind   'image' | 'audio' | 'video'.
	 * @param string|null $source Optional 'upload' | 'recording'.
	 * @return bool
	 */
	public function is_kind_enabled( string $kind, ?string $source = null ): bool {
		if ( 'image' === $kind ) {
			return $this->image_enabled && $this->max_images > 0 && ( null === $source || 'upload' === $source );
		}

		if ( 'audio' === $kind ) {
			if ( ! $this->audio_enabled || $this->max_recordings_per_comment <= 0 ) {
				return false;
			}
			if ( 'upload' === $source ) {
				return $this->allow_audio_upload;
			}
			if ( 'recording' === $source ) {
				return $this->allow_audio_record;
			}
			return $this->allow_audio_upload || $this->allow_audio_record;
		}

		if ( 'video' === $kind ) {
			if ( ! $this->video_enabled || $this->max_recordings_per_comment <= 0 ) {
				return false;
			}
			if ( 'upload' === $source ) {
				return $this->allow_video_upload;
			}
			if ( 'recording' === $source ) {
				return $this->allow_video_record;
			}
			return $this->allow_video_upload || $this->allow_video_record;
		}

		return false;
	}

	/**
	 * Return maximum allowed file size in bytes for a kind.
	 *
	 * @param string $kind 'image' | 'audio' | 'video'.
	 * @return int
	 */
	public function max_bytes_for( string $kind ): int {
		return match ( $kind ) {
			'image' => $this->max_image_bytes,
			'audio' => $this->max_audio_bytes,
			'video' => $this->max_video_bytes,
			default => 0,
		};
	}

	/**
	 * Return maximum allowed duration in milliseconds for a kind (null for images).
	 *
	 * @param string $kind 'image' | 'audio' | 'video'.
	 * @return int|null
	 */
	public function max_duration_for( string $kind ): ?int {
		return match ( $kind ) {
			'audio' => $this->max_audio_duration_ms,
			'video' => $this->max_video_duration_ms,
			default => null,
		};
	}
}
