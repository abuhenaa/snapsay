<?php
/**
 * Free image thumbnail variant processor generating thumb_sm (320px) and thumb_md (800px).
 *
 * @package Snapsay\Processing
 */

declare(strict_types=1);

namespace Snapsay\Processing;

use Snapsay\Contracts\MediaProcessorInterface;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Processing\DTO\ProcessingContext;
use Snapsay\Processing\DTO\VariantResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ImageVariantProcessor implements MediaProcessorInterface {

	/**
	 * Variant max edge lengths in pixels.
	 *
	 * @var array<string, int>
	 */
	private const VARIANT_SIZES = array(
		'thumb_sm' => 320,
		'thumb_md' => 800,
	);

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'image';
	}

	/**
	 * {@inheritdoc}
	 */
	public function variants_for( MediaView $media ): array {
		if ( 'image' !== $media->kind ) {
			return array();
		}

		return array_keys( self::VARIANT_SIZES );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_async(): bool {
		return true;
	}

	/**
	 * {@inheritdoc}
	 */
	public function process( MediaView $media, string $variant, ProcessingContext $ctx ): VariantResult {
		$max_edge = self::VARIANT_SIZES[ $variant ] ?? null;
		if ( null === $max_edge ) {
			return new VariantResult( status: 'failed', last_error: 'Unknown image variant requested.' );
		}

		$token    = bin2hex( random_bytes( 6 ) );
		$src_tmp  = rtrim( $ctx->temp_dir, '/\\' ) . '/snapsay_var_src_' . $token . '.' . $media->file_ext;
		$out_ext  = 'image/png' === $media->mime_type ? 'png' : ( 'image/webp' === $media->mime_type && $this->supports_webp() ? 'webp' : 'jpg' );
		$out_mime = match ( $out_ext ) {
			'png'  => 'image/png',
			'webp' => 'image/webp',
			default => 'image/jpeg',
		};
		$out_tmp = rtrim( $ctx->temp_dir, '/\\' ) . '/snapsay_var_out_' . $token . '.' . $out_ext;

		try {
			$this->copy_stream_to_file( $media, $ctx, $src_tmp );

			$dims = $this->resize_image( $src_tmp, $out_tmp, $media->mime_type, $out_mime, $max_edge );
			$size = filesize( $out_tmp );
			if ( false === $size || $size <= 0 ) {
				return new VariantResult( status: 'failed', last_error: 'Generated thumbnail output is empty.' );
			}

			$variant_key = $ctx->key_factory->prefix_from_key( $media->storage_key ) . strtolower( $variant ) . '.' . $out_ext;
			$ctx->key_factory->assert_valid_key( $variant_key );
			$ctx->storage->put_file( $variant_key, $media->storage_zone, $out_tmp, $out_mime );

			return new VariantResult(
				status: 'ready',
				mime_type: $out_mime,
				size_bytes: $size,
				width: $dims['width'],
				height: $dims['height'],
				storage_driver: $media->storage_driver,
				storage_zone: $media->storage_zone->value,
				storage_key: $variant_key
			);
		} catch ( \Throwable $e ) {
			return new VariantResult(
				status: 'failed',
				last_error: substr( $e->getMessage(), 0, 250 )
			);
		} finally {
			if ( is_file( $src_tmp ) ) {
				wp_delete_file( $src_tmp );
			}
			if ( is_file( $out_tmp ) ) {
				wp_delete_file( $out_tmp );
			}
		}
	}

	/**
	 * Copy the media object stream to a local scratch file.
	 *
	 * @param MediaView         $media    Media item.
	 * @param ProcessingContext $ctx      Processing context.
	 * @param string            $dst_path Destination temp file path.
	 * @return void
	 *
	 * @throws \RuntimeException On stream copy failure.
	 */
	private function copy_stream_to_file( MediaView $media, ProcessingContext $ctx, string $dst_path ): void {
		$stream = $ctx->storage->read_stream( $media->storage_key, $media->storage_zone );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$out = @fopen( $dst_path, 'wb' );
		if ( false === $out ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream->resource );
			throw new \RuntimeException( 'Failed to create scratch file for variant generation.' );
		}

		try {
			stream_copy_to_stream( $stream->resource, $out );
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $stream->resource );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $out );
		}
	}

	/**
	 * Resize image to fit within $max_edge preserving aspect ratio (never upscaling).
	 *
	 * @param string $src_path Source local file.
	 * @param string $out_path Output local file.
	 * @param string $src_mime Source MIME type.
	 * @param string $out_mime Target MIME type.
	 * @param int    $max_edge Maximum edge length in pixels.
	 * @return array{width: int, height: int}
	 *
	 * @throws \RuntimeException When neither Imagick nor GD is available or decode fails.
	 */
	private function resize_image(
		string $src_path,
		string $out_path,
		string $src_mime,
		string $out_mime,
		int $max_edge
	): array {
		if ( extension_loaded( 'imagick' ) && class_exists( '\Imagick' ) ) {
			$im = new \Imagick( $src_path . ( 'image/gif' === $src_mime ? '[0]' : '' ) );
			$w  = $im->getImageWidth();
			$h  = $im->getImageHeight();
			if ( $w > $max_edge || $h > $max_edge ) {
				$im->thumbnailImage( $max_edge, $max_edge, true );
			}
			$im->stripImage();
			if ( 'image/jpeg' === $out_mime ) {
				$im->setImageFormat( 'jpeg' );
				$im->setImageCompressionQuality( 82 );
			} elseif ( 'image/webp' === $out_mime ) {
				$im->setImageFormat( 'webp' );
				$im->setImageCompressionQuality( 82 );
			} else {
				$im->setImageFormat( 'png' );
			}
			$im->writeImage( $out_path );
			$final_w = $im->getImageWidth();
			$final_h = $im->getImageHeight();
			$im->clear();

			return array(
				'width'  => $final_w,
				'height' => $final_h,
			);
		}

		if ( ! extension_loaded( 'gd' ) ) {
			throw new \RuntimeException( 'No image processor (Imagick or GD) available.' );
		}

		$src = match ( $src_mime ) {
			'image/jpeg' => @imagecreatefromjpeg( $src_path ),
			'image/png'  => @imagecreatefrompng( $src_path ),
			'image/webp' => function_exists( 'imagecreatefromwebp' ) ? @imagecreatefromwebp( $src_path ) : false,
			'image/gif'  => @imagecreatefromgif( $src_path ),
			default      => false,
		};

		if ( false === $src ) {
			throw new \RuntimeException( 'Failed to decode image for thumbnail generation.' );
		}

		$width    = imagesx( $src );
		$height   = imagesy( $src );
		$target_w = $width;
		$target_h = $height;

		if ( $width > $max_edge || $height > $max_edge ) {
			$ratio    = min( $max_edge / max( 1, $width ), $max_edge / max( 1, $height ) );
			$target_w = max( 1, (int) round( $width * $ratio ) );
			$target_h = max( 1, (int) round( $height * $ratio ) );
		}

		$dst = imagecreatetruecolor( $target_w, $target_h );
		if ( false === $dst ) {
			imagedestroy( $src );
			throw new \RuntimeException( 'Failed to allocate thumbnail canvas.' );
		}

		if ( in_array( $out_mime, array( 'image/png', 'image/webp' ), true ) ) {
			imagealphablending( $dst, false );
			imagesavealpha( $dst, true );
			$transparent = imagecolorallocatealpha( $dst, 0, 0, 0, 127 );
			if ( false !== $transparent ) {
				imagefilledrectangle( $dst, 0, 0, $target_w, $target_h, $transparent );
			}
		}

		imagecopyresampled( $dst, $src, 0, 0, 0, 0, $target_w, $target_h, $width, $height );
		imagedestroy( $src );

		if ( 'image/png' === $out_mime ) {
			$saved = imagepng( $dst, $out_path, 6 );
		} elseif ( 'image/webp' === $out_mime && function_exists( 'imagewebp' ) ) {
			$saved = imagewebp( $dst, $out_path, 82 );
		} else {
			$saved = imagejpeg( $dst, $out_path, 82 );
		}
		imagedestroy( $dst );

		if ( ! $saved ) {
			throw new \RuntimeException( 'Failed to write thumbnail output file.' );
		}

		return array(
			'width'  => $target_w,
			'height' => $target_h,
		);
	}

	/**
	 * Check whether active image engine can write WebP files.
	 *
	 * @return bool
	 */
	private function supports_webp(): bool {
		if ( extension_loaded( 'imagick' ) && class_exists( '\Imagick' ) ) {
			return true;
		}

		return extension_loaded( 'gd' ) && function_exists( 'imagewebp' );
	}
}
