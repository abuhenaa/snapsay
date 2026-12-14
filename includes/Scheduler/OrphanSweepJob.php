<?php
/**
 * Hourly scheduled orphan sweep job (expired/stuck sessions, expired staged media, stale .part files).
 *
 * @package Snapsay\Scheduler
 */

declare(strict_types=1);

namespace Snapsay\Scheduler;

use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\PresignedUploadStorageInterface;
use Snapsay\Core\Hooks;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Storage\DTO\MultipartUpload;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Storage\Zone;
use Snapsay\Upload\ChunkWriter;
use Snapsay\Upload\UploadSessionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class OrphanSweepJob {

	public const HOOK = 'snapsay_cron_orphan_sweep';

	/**
	 * Constructor.
	 *
	 * @param UploadSessionRepository $sessions Upload sessions repository.
	 * @param MediaRepository         $media    Media repository.
	 * @param VariantRepository       $variants Variant repository.
	 * @param StorageRegistry         $storage  Storage registry.
	 * @param StorageKeyFactory       $keys     Storage key factory.
	 * @param ChunkWriter             $chunks   Chunk writer.
	 * @param EventLoggerInterface    $events   Audit event logger.
	 */
	public function __construct(
		private readonly UploadSessionRepository $sessions,
		private readonly MediaRepository $media,
		private readonly VariantRepository $variants,
		private readonly StorageRegistry $storage,
		private readonly StorageKeyFactory $keys,
		private readonly ChunkWriter $chunks,
		private readonly EventLoggerInterface $events
	) {}

	/**
	 * Execute one bounded sweep batch.
	 *
	 * @param int $batch_limit Max rows per category per run.
	 * @return array{expired_sessions: int, purged_media: int, stale_parts: int}
	 */
	public function run( int $batch_limit = 50 ): array {
		$expired_sessions = $this->sweep_sessions( $batch_limit );
		$purged_media     = $this->sweep_staged_media( $batch_limit );
		$stale_parts      = $this->chunks->sweep_stale_parts( DAY_IN_SECONDS );

		return array(
			'expired_sessions' => $expired_sessions,
			'purged_media'     => $purged_media,
			'stale_parts'      => $stale_parts,
		);
	}

	/**
	 * Expire timed-out open sessions and stuck completing locks (> 10m).
	 *
	 * @param int $limit Batch size.
	 * @return int
	 */
	private function sweep_sessions( int $limit ): int {
		$rows  = $this->sessions->find_expired_or_stuck( $limit, 10 );
		$count = 0;

		foreach ( $rows as $row ) {
			$session_id = (int) $row['id'];
			$this->sessions->mark_terminal( $session_id, 'expired', null );

			if ( 'presigned' === (string) $row['strategy'] ) {
				try {
					$driver = $this->storage->get( (string) $row['storage_driver'] );
					if ( $driver instanceof PresignedUploadStorageInterface && ! empty( $row['external_upload_id'] ) ) {
						$driver->abort_multipart(
							new MultipartUpload(
								(string) $row['temp_key'],
								(string) $row['external_upload_id'],
								(int) $row['chunk_size']
							)
						);
					}
				} catch ( \Throwable $e ) {
					// Best-effort abort for expired cloud sessions.
					unset( $e );
				}
			} else {
				$this->chunks->delete( (string) $row['temp_key'] );
			}

			++$count;
		}

		return $count;
	}

	/**
	 * Purge expired unclaimed staged media rows and their physical files.
	 *
	 * @param int $limit Batch size.
	 * @return int
	 */
	private function sweep_staged_media( int $limit ): int {
		$items = $this->media->find_expired_staged( $limit );
		$count = 0;

		foreach ( $items as $item ) {
			$this->media->set_status( $item->id, 'purging' );

			try {
				$driver = $this->storage->get( $item->storage_driver );
				$prefix = $this->keys->prefix_from_key( $item->storage_key );
				$driver->delete_prefix( $prefix, Zone::Private );
				$driver->delete_prefix( $prefix, Zone::Public );
			} catch ( \Throwable ) {
				// Leave row in 'purging' for retry if storage is transiently unreachable.
				continue;
			}

			$this->variants->delete_for_media( $item->id );
			$this->media->delete( $item->id );

			$this->events->log(
				'media',
				$item->id,
				'purged',
				'cron',
				0,
				array(
					'uuid'   => $item->uuid,
					'reason' => 'staged_expired',
				)
			);

			do_action( Hooks::MEDIA_PURGED, $item->uuid, $item->attachable_type, $item->attachable_id );
			++$count;
		}

		return $count;
	}
}
