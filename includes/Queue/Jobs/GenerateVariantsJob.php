<?php
/**
 * Async background job generating registered media variants (e.g., thumb_sm, thumb_md).
 *
 * @package Snapsay\Queue\Jobs
 */

declare(strict_types=1);

namespace Snapsay\Queue\Jobs;

use Snapsay\Core\Hooks;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Processing\DTO\ProcessingContext;
use Snapsay\Processing\ProcessorRegistry;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class GenerateVariantsJob {

	public const HOOK = 'snapsay_job_generate_variants';

	/**
	 * Constructor.
	 *
	 * @param MediaRepository   $media      Media repository.
	 * @param VariantRepository $variants   Variant repository.
	 * @param ProcessorRegistry $processors Processor registry.
	 * @param StorageRegistry   $storage    Storage registry.
	 * @param StorageKeyFactory $keys       Storage key factory.
	 * @param PrivateZoneGuard  $guard      Temp directory resolver.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants,
		private readonly ProcessorRegistry $processors,
		private readonly StorageRegistry $storage,
		private readonly StorageKeyFactory $keys,
		private readonly PrivateZoneGuard $guard
	) {}

	/**
	 * Execute variant generation for a single media item.
	 *
	 * Re-checks media status before & after processing so concurrent purges (E2) are safe.
	 *
	 * @param array<string, mixed> $payload Job payload containing 'media_id'.
	 * @return void
	 */
	public function handle( array $payload ): void {
		$media_id = isset( $payload['media_id'] ) ? (int) $payload['media_id'] : 0;
		if ( $media_id <= 0 ) {
			return;
		}

		$media = $this->media->find_by_id( $media_id );
		if ( null === $media || 'purging' === $media->status ) {
			return;
		}

		$matching = $this->processors->processors_for( $media );
		if ( array() === $matching ) {
			$this->media->set_variants_state( $media->id, 'ready' );
			return;
		}

		$driver = $this->storage->get( $media->storage_driver );
		$ctx    = new ProcessingContext( $driver, $this->keys, $this->guard->ensure_temp_dir() );

		$total   = 0;
		$ready   = 0;
		$pending = 0;
		$failed  = 0;

		foreach ( $matching as $processor ) {
			foreach ( $processor->variants_for( $media ) as $variant ) {
				++$total;

				// Reload media to detect mid-flight purge or zone change (E2).
				$fresh = $this->media->find_by_id( $media_id );
				if ( null === $fresh || 'purging' === $fresh->status ) {
					return;
				}

				$result = $processor->process( $fresh, $variant, $ctx );

				// Re-check before persisting variant row in case purge happened while resizing.
				$after = $this->media->find_by_id( $media_id );
				if ( null === $after || 'purging' === $after->status ) {
					if ( null !== $result->storage_key && null !== $result->storage_zone ) {
						$zone = \Snapsay\Storage\Zone::tryFrom( $result->storage_zone );
						if ( null !== $zone ) {
							$driver->delete( $result->storage_key, $zone );
						}
					}
					return;
				}

				$final_zone = $result->storage_zone;
				if (
					'ready' === $result->status
					&& null !== $result->storage_key
					&& null !== $final_zone
					&& $final_zone !== $after->storage_zone->value
				) {
					$from_zone = \Snapsay\Storage\Zone::tryFrom( $final_zone );
					if ( null !== $from_zone ) {
						$driver->move_zone( $result->storage_key, $from_zone, $after->storage_zone );
						$final_zone = $after->storage_zone->value;
					}
				}

				$existing = $this->variants->find_one( $media_id, $variant );
				$attempts = ( is_array( $existing ) ? (int) ( $existing['attempts'] ?? 0 ) : 0 ) + 1;

				$this->variants->upsert(
					$media_id,
					$variant,
					array(
						'processor'      => $processor->id(),
						'status'         => $result->status,
						'mime_type'      => $result->mime_type,
						'size_bytes'     => $result->size_bytes,
						'width'          => $result->width,
						'height'         => $result->height,
						'duration_ms'    => $result->duration_ms,
						'storage_driver' => $result->storage_driver,
						'storage_zone'   => $final_zone,
						'storage_key'    => $result->storage_key,
						'attempts'       => $attempts,
						'last_error'     => $result->last_error,
						'meta'           => array() !== $result->meta ? $result->meta : null,
					)
				);

				if ( 'ready' === $result->status ) {
					++$ready;
					do_action( Hooks::VARIANT_READY, $after, $variant );
				} elseif ( in_array( $result->status, array( 'pending', 'queued', 'processing' ), true ) ) {
					++$pending;
				} else {
					++$failed;
					do_action( Hooks::VARIANT_FAILED, $after, $variant, (string) ( $result->last_error ?? '' ) );
				}
			}
		}

		$state = 'ready';
		if ( $pending > 0 ) {
			$state = 'pending';
		} elseif ( $failed > 0 && $ready > 0 ) {
			$state = 'partial';
		} elseif ( $failed > 0 ) {
			$state = 'failed';
		}

		$this->media->set_variants_state( $media_id, $state );
	}
}
