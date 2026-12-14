<?php
/**
 * Central URL resolver for all media items and variants (Public direct, Pro signed, or Private REST stream).
 *
 * @package Snapsay\Delivery
 */

declare(strict_types=1);

namespace Snapsay\Delivery;

use Snapsay\Contracts\SignedUrlStorageInterface;
use Snapsay\Core\Hooks;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UrlResolver {

	/**
	 * Constructor.
	 *
	 * @param StorageRegistry  $storage     Storage driver registry.
	 * @param SignedUrlService $signed_urls Private stream URL signer.
	 */
	public function __construct(
		private readonly StorageRegistry $storage,
		private readonly SignedUrlService $signed_urls
	) {}

	/**
	 * Resolve a delivery URL for a media item or one of its variants.
	 *
	 * @param MediaView                 $media         Media item.
	 * @param string|null               $variant       Variant key (null or 'original' for original file).
	 * @param array<string, mixed>|null $variant_row   Optional variant row from VariantRepository.
	 * @param bool                      $for_moderator Whether URL is generated for a moderator view.
	 * @return string
	 */
	public function resolve(
		MediaView $media,
		?string $variant = null,
		?array $variant_row = null,
		bool $for_moderator = false
	): string {
		$variant_key = ( null === $variant || '' === $variant ) ? 'original' : $variant;
		$driver_id   = ( null !== $variant_row && isset( $variant_row['storage_driver'] ) && is_string( $variant_row['storage_driver'] ) && '' !== $variant_row['storage_driver'] )
			? $variant_row['storage_driver']
			: $media->storage_driver;

		$zone_raw = ( null !== $variant_row && isset( $variant_row['storage_zone'] ) && is_string( $variant_row['storage_zone'] ) && '' !== $variant_row['storage_zone'] )
			? $variant_row['storage_zone']
			: $media->storage_zone->value;

		$zone = Zone::tryFrom( $zone_raw ) ?? $media->storage_zone;

		$key = ( null !== $variant_row && isset( $variant_row['storage_key'] ) && is_string( $variant_row['storage_key'] ) && '' !== $variant_row['storage_key'] )
			? $variant_row['storage_key']
			: $media->storage_key;

		$driver = $this->storage->get( $driver_id );
		$url    = null;

		if ( Zone::Public === $zone ) {
			$url = $driver->public_url( $key );
		}

		if ( null === $url && $driver instanceof SignedUrlStorageInterface && $driver->capabilities()->signed_urls ) {
			$url = $driver->signed_url( $key, $zone, SignedUrlService::DEFAULT_TTL );
		}

		if ( null === $url ) {
			$url = $this->signed_urls->sign_stream_url(
				$media,
				$variant_key,
				$for_moderator ? 'mod' : null
			);
		}

		$filtered = apply_filters( Hooks::MEDIA_URL, $url, $media, 'original' === $variant_key ? null : $variant_key );

		return is_string( $filtered ) && '' !== $filtered ? $filtered : $url;
	}
}
