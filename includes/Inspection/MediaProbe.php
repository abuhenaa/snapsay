<?php
/**
 * Audio/video stream probe powered by WordPress Core's bundled getID3 (Guideline 13).
 *
 * @package Snapsay\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Inspection;

use Snapsay\Core\Exceptions\DomainValidationException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaProbe {

	/**
	 * Probe an audio or video file for real streams, canonical MIME, duration, and dimensions.
	 *
	 * @param string $file_path     Absolute local file path.
	 * @param string $expected_kind 'audio' | 'video'.
	 * @param string $magic_mime    MIME hint from MagicBytes.
	 * @return array{mime: string, duration_ms: int|null, width: int|null, height: int|null}
	 *
	 * @throws DomainValidationException When streams are missing, corrupt, or smuggled.
	 */
	public function probe( string $file_path, string $expected_kind, string $magic_mime ): array {
		if ( ! class_exists( '\getID3' ) ) {
			$core_getid3 = ABSPATH . WPINC . '/ID3/getid3.php';
			if ( file_exists( $core_getid3 ) ) {
				require_once $core_getid3;
			}
		}

		if ( ! class_exists( '\getID3' ) ) {
			throw new DomainValidationException( 'snapsay_media_probe_unavailable', 'WordPress media inspector (getID3) is unavailable.', 503 );
		}

		$getid3   = new \getID3();
		$analysis = $getid3->analyze( $file_path );

		if ( ! empty( $analysis['error'] ) ) {
			throw new DomainValidationException( 'snapsay_invalid_media', 'Uploaded media file is corrupt or unreadable.', 422 );
		}

		$has_audio = ! empty( $analysis['audio'] ) && is_array( $analysis['audio'] );
		$has_video = ! empty( $analysis['video'] ) && is_array( $analysis['video'] ) && ! empty( $analysis['video']['resolution_x'] );

		if ( 'audio' === $expected_kind ) {
			if ( $has_video ) {
				throw new DomainValidationException( 'snapsay_video_in_audio', 'Video files cannot be uploaded as audio.', 422 );
			}
			if ( ! $has_audio ) {
				throw new DomainValidationException( 'snapsay_invalid_media', 'Audio file does not contain a valid audio stream.', 422 );
			}
		}

		if ( 'video' === $expected_kind && ! $has_video ) {
			throw new DomainValidationException( 'snapsay_invalid_media', 'Video file does not contain a valid video stream.', 422 );
		}

		// Disambiguate container MIME (e.g., WebM/MP4 audio-only vs video).
		$canonical_mime = $this->canonicalize_mime( $expected_kind, $magic_mime );

		$duration_ms = isset( $analysis['playtime_seconds'] ) && is_numeric( $analysis['playtime_seconds'] )
			? (int) round( (float) $analysis['playtime_seconds'] * 1000 )
			: null;

		$width  = $has_video && isset( $analysis['video']['resolution_x'] ) ? (int) $analysis['video']['resolution_x'] : null;
		$height = $has_video && isset( $analysis['video']['resolution_y'] ) ? (int) $analysis['video']['resolution_y'] : null;

		return array(
			'mime'        => $canonical_mime,
			'duration_ms' => $duration_ms,
			'width'       => $width,
			'height'      => $height,
		);
	}

	/**
	 * Map container magic-byte MIME to canonical audio/video MIME for the verified kind.
	 *
	 * @param string $kind       Verified kind ('audio' | 'video').
	 * @param string $magic_mime Raw magic-byte MIME.
	 * @return string
	 */
	private function canonicalize_mime( string $kind, string $magic_mime ): string {
		if ( 'audio' === $kind ) {
			return match ( $magic_mime ) {
				'video/webm', 'audio/webm' => 'audio/webm',
				'video/mp4', 'audio/mp4'   => 'audio/mp4',
				default                    => $magic_mime,
			};
		}

		return match ( $magic_mime ) {
			'audio/mp4', 'video/mp4' => 'video/mp4',
			default                  => $magic_mime,
		};
	}
}
