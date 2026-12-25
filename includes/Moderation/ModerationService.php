<?php
/**
 * Atomic single & bulk media moderation service (hide, unhide, purge) with post-commit zone moves & audit trail.
 *
 * @package Snapsay\Moderation
 */

declare(strict_types=1);

namespace Snapsay\Moderation;

use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\ModerationServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Exceptions\MediaNotFoundException;
use Snapsay\Core\Hooks;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Moderation\DTO\BulkModerationResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ModerationService implements ModerationServiceInterface {

	public const MAX_BULK_ITEMS = 50;

	/**
	 * Constructor.
	 *
	 * @param MediaRepository             $media     Media repository.
	 * @param MediaLifecycleService       $lifecycle Lifecycle service.
	 * @param TransactionManagerInterface $tx        Transaction manager.
	 * @param EventLoggerInterface        $events    Audit logger.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly MediaLifecycleService $lifecycle,
		private readonly TransactionManagerInterface $tx,
		private readonly EventLoggerInterface $events
	) {}

	/**
	 * {@inheritdoc}
	 *
	 * @throws MediaNotFoundException When UUID does not exist.
	 */
	public function hide( string $uuid, string $reason, int $actor_id, string $actor_type = 'moderator' ): MediaView {
		$item = $this->media->find_by_uuid( $uuid );
		if ( null === $item || 'purging' === $item->status ) {
			throw new MediaNotFoundException( esc_html__( 'Media item not found.', 'snapsay' ) );
		}

		$clean_reason = sanitize_key( $reason );
		if ( '' === $clean_reason ) {
			$clean_reason = 'moderator';
		}

		/** @var MediaView $updated */
		$updated = $this->tx->run(
			function () use ( $item, $clean_reason, $actor_id, $actor_type ): MediaView {
				$this->media->set_hidden( $item->id, true, $clean_reason );
				$this->events->log(
					'media',
					$item->id,
					'hidden',
					$actor_type,
					$actor_id,
					array( 'reason' => $clean_reason )
				);

				$fresh = $this->media->find_by_id( $item->id ) ?? $item;

				$this->tx->post_commit()->defer(
					function () use ( $fresh, $clean_reason, $actor_id ): void {
						$this->lifecycle->reconcile_media( $fresh->id );
						do_action( Hooks::MEDIA_HIDDEN, $fresh, $clean_reason, $actor_id );
					}
				);

				return $fresh;
			}
		);

		return $this->media->find_by_id( $updated->id ) ?? $updated;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws MediaNotFoundException When UUID does not exist.
	 */
	public function unhide( string $uuid, int $actor_id, string $actor_type = 'moderator' ): MediaView {
		$item = $this->media->find_by_uuid( $uuid );
		if ( null === $item || 'purging' === $item->status ) {
			throw new MediaNotFoundException( esc_html__( 'Media item not found.', 'snapsay' ) );
		}

		/** @var MediaView $updated */
		$updated = $this->tx->run(
			function () use ( $item, $actor_id, $actor_type ): MediaView {
				$this->media->set_hidden( $item->id, false, null );
				$this->events->log( 'media', $item->id, 'unhidden', $actor_type, $actor_id );

				$fresh = $this->media->find_by_id( $item->id ) ?? $item;

				$this->tx->post_commit()->defer(
					function () use ( $fresh, $actor_id ): void {
						$this->lifecycle->reconcile_media( $fresh->id );
						do_action( Hooks::MEDIA_UNHIDDEN, $fresh, $actor_id );
					}
				);

				return $fresh;
			}
		);

		return $this->media->find_by_id( $updated->id ) ?? $updated;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws MediaNotFoundException When UUID does not exist.
	 */
	public function purge( string $uuid, int $actor_id, string $actor_type = 'moderator' ): void {
		$item = $this->media->find_by_uuid( $uuid );
		if ( null === $item ) {
			throw new MediaNotFoundException( esc_html__( 'Media item not found.', 'snapsay' ) );
		}

		$this->tx->run(
			function () use ( $item, $actor_id, $actor_type ): void {
				$this->media->set_status( $item->id, 'purging' );
				$this->events->log(
					'media',
					$item->id,
					'purge_requested',
					$actor_type,
					$actor_id,
					array( 'uuid' => $item->uuid )
				);

				$this->tx->post_commit()->defer(
					function () use ( $item ): void {
						$this->lifecycle->purge_media( $item->id );
					}
				);
			}
		);
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws DomainValidationException On invalid action or > 50 UUIDs.
	 */
	public function bulk_action( array $uuids, string $action, ?string $reason, int $actor_id ): BulkModerationResult {
		if ( ! in_array( $action, array( 'hide', 'unhide', 'purge' ), true ) ) {
			throw new DomainValidationException( 'snapsay_invalid_bulk_action', esc_html__( 'Invalid bulk moderation action.', 'snapsay' ), 400 );
		}

		$clean = array_values( array_unique( array_filter( array_map( 'strval', $uuids ), static fn( string $u ): bool => '' !== trim( $u ) ) ) );
		if ( array() === $clean || count( $clean ) > self::MAX_BULK_ITEMS ) {
			throw new DomainValidationException(
				'snapsay_invalid_bulk_batch',
				esc_html__( 'Bulk action accepts between 1 and 50 media UUIDs.', 'snapsay' ),
				422,
				array( 'max_items' => absint( self::MAX_BULK_ITEMS ) )
			);
		}

		$succeeded = array();
		$failed    = array();

		foreach ( $clean as $uuid ) {
			try {
				if ( 'hide' === $action ) {
					$this->hide( $uuid, $reason ?? 'moderator', $actor_id );
				} elseif ( 'unhide' === $action ) {
					$this->unhide( $uuid, $actor_id );
				} else {
					$this->purge( $uuid, $actor_id );
				}
				$succeeded[] = $uuid;
			} catch ( \Throwable $e ) {
				$failed[ $uuid ] = $e->getMessage();
			}
		}

		return new BulkModerationResult( $succeeded, $failed );
	}
}
