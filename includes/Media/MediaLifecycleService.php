<?php
/**
 * Derives desired storage zones from attachable visibility and keeps files, variants, and purges in sync.
 *
 * Visible = attachable visible AND media not hidden. Everything else lives in the Private zone.
 *
 * @package Snapsay\Media
 */

declare(strict_types=1);

namespace Snapsay\Media;

use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Contracts\MediaLifecycleServiceInterface;
use Snapsay\Core\Hooks;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Queue\Jobs\MoveMediaZoneJob;
use Snapsay\Queue\Jobs\PurgeMediaJob;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaLifecycleService implements MediaLifecycleServiceInterface {

	/**
	 * Constructor.
	 *
	 * @param MediaRepository      $media       Media repository.
	 * @param VariantRepository    $variants    Variant repository.
	 * @param StorageRegistry      $storage     Storage registry.
	 * @param StorageKeyFactory    $keys        Storage key factory.
	 * @param AttachableRegistry   $attachables Attachable registry.
	 * @param JobQueueInterface    $queue       Background queue.
	 * @param EventLoggerInterface $events      Audit logger.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants,
		private readonly StorageRegistry $storage,
		private readonly StorageKeyFactory $keys,
		private readonly AttachableRegistry $attachables,
		private readonly JobQueueInterface $queue,
		private readonly EventLoggerInterface $events
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function desired_zone( MediaView $media ): Zone {
		if ( 'attached' !== $media->status || $media->is_hidden ) {
			return Zone::Private;
		}

		$attachable = $this->attachables->find( $media->attachable_type );
		if ( null === $attachable ) {
			return Zone::Private;
		}

		return $attachable->is_visible( $media->attachable_id ) ? Zone::Public : Zone::Private;
	}

	/**
	 * {@inheritdoc}
	 */
	public function attachable_changed( string $type, int $id ): void {
		foreach ( $this->media->find_for_attachable( $type, $id ) as $item ) {
			$this->dispatch( $item );
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function context_changed( string $context_type, int $context_id ): void {
		foreach ( $this->media->find_attached_for_context( $context_type, $context_id ) as $item ) {
			$this->dispatch( $item );
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function attachable_deleted( string $type, int $id ): void {
		foreach ( $this->media->find_for_attachable( $type, $id ) as $item ) {
			$this->media->set_status( $item->id, 'purging' );
			$this->queue->enqueue( PurgeMediaJob::HOOK, array( 'media_id' => $item->id ) );
		}
	}

	/**
	 * Move media (and its variants) so every physical file sits in the zone derived from live DB state.
	 *
	 * Idempotent and safe to run repeatedly or out of order: it never trusts a stale (from, to) hint.
	 *
	 * @param int $media_id Media primary key ID.
	 * @return bool True when anything was moved.
	 */
	public function reconcile_media( int $media_id ): bool {
		$media = $this->media->find_by_id( $media_id );
		if ( null === $media || 'purging' === $media->status ) {
			return false;
		}

		$desired        = $this->desired_zone( $media );
		$original_moved = false;
		$moved          = false;
		$driver         = $this->storage->get( $media->storage_driver );

		if ( $media->storage_zone !== $desired ) {
			$driver->move_zone( $media->storage_key, $media->storage_zone, $desired );
			$this->media->set_zone( $media->id, $desired );
			$original_moved = true;
			$moved          = true;
		}

		$grouped = $this->variants->find_for_media_ids( array( $media->id ) );
		foreach ( $grouped[ $media->id ] ?? array() as $row ) {
			$key  = isset( $row['storage_key'] ) && is_string( $row['storage_key'] ) ? $row['storage_key'] : '';
			$from = isset( $row['storage_zone'] ) && is_string( $row['storage_zone'] ) ? Zone::tryFrom( $row['storage_zone'] ) : null;
			if ( '' === $key || null === $from || $from === $desired ) {
				continue;
			}

			$variant_driver_id = isset( $row['storage_driver'] ) && is_string( $row['storage_driver'] ) && '' !== $row['storage_driver'] ? $row['storage_driver'] : $media->storage_driver;
			$this->storage->get( $variant_driver_id )->move_zone( $key, $from, $desired );
			$this->variants->set_zone( $media->id, (string) $row['variant'], $desired );
			$moved = true;
		}

		if ( $original_moved ) {
			$fresh = $this->media->find_by_id( $media->id ) ?? $media;
			$this->events->log(
				'media',
				$media->id,
				'zone_moved',
				'system',
				0,
				array(
					'from' => $media->storage_zone->value,
					'to'   => $desired->value,
				)
			);
			do_action( Hooks::MEDIA_ZONE_MOVED, $fresh, $media->storage_zone, $desired );
			do_action( Hooks::MEDIA_VISIBILITY_CHANGED, $fresh, Zone::Public === $desired );
		}

		return $moved;
	}

	/**
	 * Delete all physical objects (both zones), variant rows, and the media row.
	 *
	 * @param int $media_id Media primary key ID.
	 * @return void
	 */
	public function purge_media( int $media_id ): void {
		$media = $this->media->find_by_id( $media_id );
		if ( null === $media ) {
			return;
		}

		if ( 'purging' !== $media->status ) {
			$this->media->set_status( $media->id, 'purging' );
		}

		$driver = $this->storage->get( $media->storage_driver );
		$prefix = $this->keys->prefix_from_key( $media->storage_key );
		$driver->delete_prefix( $prefix, Zone::Private );
		$driver->delete_prefix( $prefix, Zone::Public );

		$this->variants->delete_for_media( $media->id );
		$this->media->delete( $media->id );

		$this->events->log( 'media', $media->id, 'purged', 'system', 0, array( 'uuid' => $media->uuid ) );
		do_action( Hooks::MEDIA_PURGED, $media->uuid, $media->attachable_type, $media->attachable_id );
	}

	/**
	 * Reconcile now when the driver is local (fast rename), otherwise defer to the queue.
	 *
	 * @param MediaView $item Media item.
	 * @return void
	 */
	private function dispatch( MediaView $item ): void {
		if ( $this->desired_zone( $item ) === $item->storage_zone ) {
			return;
		}

		if ( 'local' === $item->storage_driver ) {
			try {
				$this->reconcile_media( $item->id );
				return;
			} catch ( \Throwable $e ) {
				unset( $e ); // Fall through to the queued retry below.
			}
		}

		$this->queue->enqueue( MoveMediaZoneJob::HOOK, array( 'media_id' => $item->id ) );
	}
}
