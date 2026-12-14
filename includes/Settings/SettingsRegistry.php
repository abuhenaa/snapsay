<?php
/**
 * Default settings schema and sanitization registry.
 *
 * @package Snapsay\Settings
 */

declare(strict_types=1);

namespace Snapsay\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SettingsRegistry {

	/**
	 * Return default Free v1.0 settings (aligned with D3, D11, D13, D15).
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		return array(
			'enabled_post_types'         => array( 'post', 'page', 'product' ),
			'allow_media_only_comments'  => true,
			'consent_text'               => '',
			'storage_driver'             => 'local',
			'allow_guests'               => false,
			'woo_verified_owners_only'   => false,
			'moderate_video_comments'    => false,
			'moderate_audio_comments'    => false,
			'enable_images'              => true,
			'enable_audio_upload'        => true,
			'enable_audio_record'        => true,
			'enable_video_upload'        => true,
			'enable_video_record'        => true,
			'max_images_per_comment'     => 5,
			'max_recordings_per_comment' => 1,
			'max_image_bytes'            => 10485760,
			'max_audio_bytes'            => 26214400,
			'max_video_bytes'            => 104857600,
			'max_audio_duration_ms'      => 180000,
			'max_video_duration_ms'      => 60000,
			'staged_ttl_seconds'         => 7200,
			'event_retention_days'       => 180,
			'max_local_storage_mb'       => 0,
			'delete_data_on_uninstall'   => false,
		);
	}

	/**
	 * Sanitize a partial settings array against the known schema.
	 *
	 * @param array<string, mixed> $input Raw settings input.
	 * @return array<string, mixed> Sanitized values for recognized keys only.
	 */
	public function sanitize( array $input ): array {
		$defaults  = $this->defaults();
		$sanitized = array();

		foreach ( $input as $key => $value ) {
			if ( ! array_key_exists( $key, $defaults ) ) {
				continue;
			}

			$default = $defaults[ $key ];

			if ( is_bool( $default ) ) {
				$sanitized[ $key ] = (bool) $value;
			} elseif ( is_int( $default ) ) {
				$sanitized[ $key ] = max( 0, (int) $value );
			} elseif ( is_array( $default ) ) {
				$items             = is_array( $value ) ? $value : array();
				$sanitized[ $key ] = array_values( array_unique( array_filter( array_map( 'sanitize_key', $items ) ) ) );
			} else {
				$sanitized[ $key ] = sanitize_text_field( (string) $value );
			}
		}

		if ( isset( $sanitized['max_images_per_comment'] ) ) {
			$sanitized['max_images_per_comment'] = max( 1, min( 20, (int) $sanitized['max_images_per_comment'] ) );
		}
		if ( isset( $sanitized['max_recordings_per_comment'] ) ) {
			$sanitized['max_recordings_per_comment'] = max( 1, min( 5, (int) $sanitized['max_recordings_per_comment'] ) );
		}
		if ( isset( $sanitized['staged_ttl_seconds'] ) ) {
			$sanitized['staged_ttl_seconds'] = max( 300, min( 86400, (int) $sanitized['staged_ttl_seconds'] ) );
		}
		if ( isset( $sanitized['event_retention_days'] ) ) {
			$sanitized['event_retention_days'] = max( 7, min( 3650, (int) $sanitized['event_retention_days'] ) );
		}

		return $sanitized;
	}
}
