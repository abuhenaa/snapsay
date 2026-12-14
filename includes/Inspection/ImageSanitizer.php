<?php
/**
 * Mandatory image anti-bomb validator and re-encoder (strips EXIF/GPS and polyglots).
 *
 * @package Snapsay\Inspection
 */

declare(strict_types=1);

namespace Snapsay\Inspection;

use Snapsay\Core\Exceptions\DomainValidationException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ImageSanitizer {

	public const MAX_PIXELS     = 25000000; // 25 megapixels anti-bomb ceiling.
	public const MAX_DIMENSION  = 8000;
	public const MAX_EDGE       = 2048;
	public const MAX_GIF_FRAMES = 150;

	/**
	 * Validate dimensions (before pixel allocation) and re-encode image into a clean temp file.
	 *
	 * @param string $source_path Absolute path to uploaded temp image.
	 * @param string $mime        Detected image MIME type.
	 * @return array{path: string, width: int, height: int, size_bytes: int}
	 *
	 * @throws DomainValidationException On pixel-bomb, invalid image, or missing Imagick/GD.
	 */
	public function sanitize( string $source_path, string $mime ): array {
		$info = @getimagesize( $source_path );
		if ( false === $info || empty( $info[0] ) || empty( $info[1] ) ) {
			throw new DomainValidationException( 'snapsay_invalid_image', 'Uploaded file is not a valid image.', 422 );
		}

		$width  = (int) $info[0];
		$height = (int) $info[1];

		if ( $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION || ( $width * $height ) > self::MAX_PIXELS ) {
			throw new DomainValidationException(
				'snapsay_image_dimensions_exceeded',
				'Image dimensions exceed the maximum allowed resolution.',
				422,
				array(
					'max_dimension' => absint( self::MAX_DIMENSION ),
					'max_pixels'    => absint( self::MAX_PIXELS ),
				)
			);
		}

		if ( 'image/gif' === $mime ) {
			$this->assert_gif_frame_limit( $source_path );
		}

		if ( extension_loaded( 'imagick' ) && class_exists( '\Imagick' ) ) {
			return $this->reencode_imagick( $source_path, $mime );
		}

		if ( extension_loaded( 'gd' ) ) {
			return $this->reencode_gd( $source_path, $mime, $width, $height );
		}

		// Fail-closed security: never store raw unsanitized images when no image library exists.
		throw new DomainValidationException(
			'snapsay_image_processor_unavailable',
			'Server image processor (Imagick or GD) is unavailable.',
			503
		);
	}

	/**
	 * Re-encode via Imagick (strips EXIF/GPS/XMP/ICC, auto-orients, clamps max edge).
	 *
	 * @param string $source_path Source temp path.
	 * @param string $mime        Image MIME.
	 * @return array{path: string, width: int, height: int, size_bytes: int}
	 *
	 * @throws DomainValidationException On decode/encode failure.
	 */
	private function reencode_imagick( string $source_path, string $mime ): array {
		$out_path = $source_path . '.clean';

		try {
			$im = new \Imagick( $source_path );

			if ( 'image/gif' === $mime && $im->getNumberImages() > self::MAX_GIF_FRAMES ) {
				$im->clear();
				throw new DomainValidationException( 'snapsay_gif_too_many_frames', 'Animated GIF exceeds maximum frame limit.', 422 );
			}

			if ( 'image/gif' !== $mime ) {
				$im->autoOrient();
				$w = $im->getImageWidth();
				$h = $im->getImageHeight();
				if ( $w > self::MAX_EDGE || $h > self::MAX_EDGE ) {
					$im->thumbnailImage( self::MAX_EDGE, self::MAX_EDGE, true );
				}
			}

			$im->stripImage();
			if ( 'image/jpeg' === $mime ) {
				$im->setImageCompressionQuality( 85 );
			}

			$im->writeImages( $out_path, 'image/gif' === $mime );
			$final_w = $im->getImageWidth();
			$final_h = $im->getImageHeight();
			$im->clear();
		} catch ( DomainValidationException $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			if ( file_exists( $out_path ) ) {
				wp_delete_file( $out_path );
			}
			throw new DomainValidationException( 'snapsay_invalid_image', 'Failed to decode or sanitize image.', 422 );
		}

		$size = filesize( $out_path );
		if ( false === $size || $size <= 0 ) {
			throw new DomainValidationException( 'snapsay_invalid_image', 'Sanitized image output is empty.', 422 );
		}

		return array(
			'path'       => $out_path,
			'width'      => $final_w,
			'height'     => $final_h,
			'size_bytes' => $size,
		);
	}

	/**
	 * Re-encode via GD (destroys all EXIF/GPS/polyglots by redrawing pixel buffer).
	 *
	 * @param string $source_path Source temp path.
	 * @param string $mime        Image MIME.
	 * @param int    $width       Source width.
	 * @param int    $height      Source height.
	 * @return array{path: string, width: int, height: int, size_bytes: int}
	 *
	 * @throws DomainValidationException On decode/encode failure.
	 */
	private function reencode_gd( string $source_path, string $mime, int $width, int $height ): array {
		$src = match ( $mime ) {
			'image/jpeg' => @imagecreatefromjpeg( $source_path ),
			'image/png'  => @imagecreatefrompng( $source_path ),
			'image/webp' => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $source_path ) : false,
			'image/gif'  => @imagecreatefromgif( $source_path ),
			default      => false,
		};

		if ( false === $src ) {
			throw new DomainValidationException( 'snapsay_invalid_image', 'Failed to decode uploaded image.', 422 );
		}

		if ( 'image/jpeg' === $mime && function_exists( 'exif_read_data' ) ) {
			$exif = @exif_read_data( $source_path );
			if ( is_array( $exif ) && isset( $exif['Orientation'] ) ) {
				$angle = match ( (int) $exif['Orientation'] ) {
					3       => 180,
					6       => -90,
					8       => 90,
					default => 0,
				};
				if ( 0 !== $angle ) {
					$rotated = imagerotate( $src, $angle, 0 );
					if ( false !== $rotated ) {
						imagedestroy( $src );
						$src    = $rotated;
						$width  = imagesx( $src );
						$height = imagesy( $src );
					}
				}
			}
		}

		$target_w = max( 1, $width );
		$target_h = max( 1, $height );
		if ( $target_w > self::MAX_EDGE || $target_h > self::MAX_EDGE ) {
			$ratio    = min( self::MAX_EDGE / $target_w, self::MAX_EDGE / $target_h );
			$target_w = max( 1, (int) round( $target_w * $ratio ) );
			$target_h = max( 1, (int) round( $target_h * $ratio ) );
		}

		$dst = imagecreatetruecolor( $target_w, $target_h );
		if ( false === $dst ) {
			imagedestroy( $src );
			throw new DomainValidationException( 'snapsay_invalid_image', 'Failed to allocate sanitized image canvas.', 422 );
		}

		if ( in_array( $mime, array( 'image/png', 'image/webp', 'image/gif' ), true ) ) {
			imagealphablending( $dst, false );
			imagesavealpha( $dst, true );
			$transparent = imagecolorallocatealpha( $dst, 0, 0, 0, 127 );
			if ( false !== $transparent ) {
				imagefilledrectangle( $dst, 0, 0, $target_w, $target_h, $transparent );
			}
		}

		imagecopyresampled( $dst, $src, 0, 0, 0, 0, $target_w, $target_h, $width, $height );
		imagedestroy( $src );

		$out_path = $source_path . '.clean';
		if ( 'image/jpeg' === $mime ) {
			$saved = imagejpeg( $dst, $out_path, 85 );
		} elseif ( 'image/png' === $mime ) {
			$saved = imagepng( $dst, $out_path, 6 );
		} elseif ( 'image/webp' === $mime && function_exists( 'imagewebp' ) ) {
			$saved = imagewebp( $dst, $out_path, 85 );
		} elseif ( 'image/gif' === $mime ) {
			$saved = imagegif( $dst, $out_path );
		} else {
			$saved = false;
		}
		imagedestroy( $dst );

		if ( ! $saved || ! is_file( $out_path ) ) {
			throw new DomainValidationException( 'snapsay_invalid_image', 'Failed to write sanitized image.', 422 );
		}

		$size = filesize( $out_path );
		if ( false === $size || $size <= 0 ) {
			throw new DomainValidationException( 'snapsay_invalid_image', 'Sanitized image output is empty.', 422 );
		}

		return array(
			'path'       => $out_path,
			'width'      => $target_w,
			'height'     => $target_h,
			'size_bytes' => $size,
		);
	}

	/**
	 * Count GIF Graphic Control Extension markers in raw bytes before decoding into RAM.
	 *
	 * @param string $source_path Source temp path.
	 * @return void
	 *
	 * @throws DomainValidationException When frame count exceeds MAX_GIF_FRAMES or file is unreadable.
	 */
	private function assert_gif_frame_limit( string $source_path ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $source_path, 'rb' );
		if ( false === $fp ) {
			throw new DomainValidationException( 'snapsay_invalid_image', 'Failed to read GIF image.', 422 );
		}

		$frames = 0;
		$carry  = '';

		try {
			while ( ! feof( $fp ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
				$chunk = fread( $fp, 16384 );
				if ( false === $chunk || '' === $chunk ) {
					break;
				}

				$buffer  = $carry . $chunk;
				$frames += substr_count( $buffer, "\x00\x21\xF9\x04" );
				if ( $frames > self::MAX_GIF_FRAMES ) {
					throw new DomainValidationException( 'snapsay_gif_too_many_frames', 'Animated GIF exceeds maximum frame limit.', 422 );
				}

				$carry = strlen( $buffer ) >= 3 ? substr( $buffer, -3 ) : $buffer;
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
		}
	}
}
