<?php
/**
 * Base upload policy derived from Snapsay plugin settings.
 *
 * @package Snapsay\Policy\Providers
 */

declare(strict_types=1);

namespace Snapsay\Policy\Providers;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Policy\DTO\MediaLimits;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SettingsPolicy implements UploadPolicyProviderInterface {

	/**
	 * Constructor.
	 *
	 * @param SettingsServiceInterface $settings Settings service.
	 */
	public function __construct(
		private readonly SettingsServiceInterface $settings
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'settings';
	}

	/**
	 * {@inheritdoc}
	 */
	public function priority(): int {
		return 10;
	}

	/**
	 * {@inheritdoc}
	 */
	public function evaluate( UploadContext $ctx ): PolicyDecision {
		$all = $this->settings->all();

		$image_enabled = (bool) ( $all['enable_images'] ?? true );
		$audio_upload  = (bool) ( $all['enable_audio_upload'] ?? true );
		$audio_record  = (bool) ( $all['enable_audio_record'] ?? true );
		$audio_enabled = $audio_upload || $audio_record;
		$video_upload  = (bool) ( $all['enable_video_upload'] ?? true );
		$video_record  = (bool) ( $all['enable_video_record'] ?? true );
		$video_enabled = $video_upload || $video_record;

		if ( ! $image_enabled && ! $audio_enabled && ! $video_enabled ) {
			return PolicyDecision::deny(
				'snapsay_uploads_disabled',
				__( 'Multimedia attachments are currently disabled.', 'snapsay' )
			);
		}

		$max_images     = max( 1, (int) ( $all['max_images_per_comment'] ?? 5 ) );
		$max_recordings = max( 1, (int) ( $all['max_recordings_per_comment'] ?? 1 ) );
		$max_total      = ( $image_enabled ? $max_images : 0 ) + ( ( $audio_enabled || $video_enabled ) ? $max_recordings : 0 );

		$limits = new MediaLimits(
			max_total_items: max( 1, $max_total ),
			max_recordings_per_comment: $max_recordings,
			image_enabled: $image_enabled,
			max_images: $max_images,
			max_image_bytes: max( 1024, (int) ( $all['max_image_bytes'] ?? 10485760 ) ),
			audio_enabled: $audio_enabled,
			allow_audio_upload: $audio_upload,
			allow_audio_record: $audio_record,
			max_audio_bytes: max( 1024, (int) ( $all['max_audio_bytes'] ?? 26214400 ) ),
			max_audio_duration_ms: max( 1000, (int) ( $all['max_audio_duration_ms'] ?? 180000 ) ),
			video_enabled: $video_enabled,
			allow_video_upload: $video_upload,
			allow_video_record: $video_record,
			max_video_bytes: max( 1024, (int) ( $all['max_video_bytes'] ?? 104857600 ) ),
			max_video_duration_ms: max( 1000, (int) ( $all['max_video_duration_ms'] ?? 60000 ) )
		);

		$force_moderation = ( 'video' === $ctx->kind && (bool) ( $all['moderate_video_comments'] ?? false ) )
			|| ( 'audio' === $ctx->kind && (bool) ( $all['moderate_audio_comments'] ?? false ) );

		return PolicyDecision::allow( $limits, $force_moderation );
	}
}
