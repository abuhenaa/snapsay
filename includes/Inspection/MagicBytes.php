<?php
/**
 * Binary magic-byte header inspector (never trusts client MIME or filename).
 *
 * @package Snapsay\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Inspection;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MagicBytes {

	/**
	 * Detect container/image family from the first 32 bytes of a local file.
	 *
	 * Returns a canonical MIME hint or null if unrecognized / forbidden (e.g., SVG/PHP/HTML/ZIP).
	 *
	 * @param string $file_path Absolute local path.
	 * @return string|null
	 */
	public function detect( string $file_path ): ?string {
		if ( ! is_file( $file_path ) || ! is_readable( $file_path ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $file_path, 'rb' );
		if ( false === $fp ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
		$head = fread( $fp, 32 );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fp );

		if ( ! is_string( $head ) || strlen( $head ) < 4 ) {
			return null;
		}

		// JPEG: FF D8 FF.
		if ( str_starts_with( $head, "\xFF\xD8\xFF" ) ) {
			return 'image/jpeg';
		}

		// PNG: 89 50 4E 47 0D 0A 1A 0A.
		if ( str_starts_with( $head, "\x89PNG\r\n\x1A\n" ) ) {
			return 'image/png';
		}

		// GIF: GIF87a or GIF89a.
		if ( str_starts_with( $head, 'GIF87a' ) || str_starts_with( $head, 'GIF89a' ) ) {
			return 'image/gif';
		}

		// RIFF containers: WebP or WAV.
		if ( strlen( $head ) >= 12 && str_starts_with( $head, 'RIFF' ) ) {
			$sub = substr( $head, 8, 4 );
			if ( 'WEBP' === $sub ) {
				return 'image/webp';
			}
			if ( 'WAVE' === $sub ) {
				return 'audio/wav';
			}
		}

		// EBML (WebM / Matroska): 1A 45 DF A3.
		if ( str_starts_with( $head, "\x1A\x45\xDF\xA3" ) ) {
			return 'video/webm';
		}

		// Ogg: OggS.
		if ( str_starts_with( $head, 'OggS' ) ) {
			return 'audio/ogg';
		}

		// ISO BMFF (MP4 / M4A / QuickTime MOV): bytes 4..7 == 'ftyp'.
		if ( strlen( $head ) >= 12 && 'ftyp' === substr( $head, 4, 4 ) ) {
			$brand = substr( $head, 8, 4 );
			if ( 'qt  ' === $brand ) {
				return 'video/quicktime';
			}
			if ( in_array( $brand, array( 'M4A ', 'M4B ', 'F4A ' ), true ) ) {
				return 'audio/mp4';
			}
			return 'video/mp4';
		}

		// MP3: ID3 tag or MPEG Layer III frame sync (FF FB / FF F3 / FF F2).
		if ( str_starts_with( $head, 'ID3' ) || str_starts_with( $head, "\xFF\xFB" ) || str_starts_with( $head, "\xFF\xF3" ) || str_starts_with( $head, "\xFF\xF2" ) ) {
			return 'audio/mpeg';
		}

		return null;
	}
}
