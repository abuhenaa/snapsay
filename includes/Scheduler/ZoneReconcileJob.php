<?php
/**
 * Hourly job healing zone drift and retrying stuck purges (cursor-paginated, bounded per run).
 *
 * @package Snapsay\Scheduler
 */

declare(strict_types=1);

namespace Snapsay\Scheduler;

use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ZoneReconcileJob {

	public const HOOK          = 'snapsay_cron_zone_reconcile';
	public const CURSOR_OPTION = 'snapsay_reconcile_cursor';

	/**
	 * Constructor.
	 *
	 * @param MediaRepository       $media     Media repository.
	 * @param MediaLifecycleService $lifecycle Lifecycle service.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly MediaLifecycleService $lifecycle
	) {}

	/**
	 * Run one bounded batch.
	 *
	 * @param int $batch_limit Max rows per category.
	 * @return array{purged: int, checked: int, moved: int}
	 */
	public function run( int $batch_limit = 100 ): array {
		$purged = 0;
		foreach ( $this->media->find_by_status( 'purging', $batch_limit ) as $item ) {
			try {
				$this->lifecycle->purge_media( $item->id );
				++$purged;
			} catch ( \Throwable $e ) {
				unset( $e ); // Leave row in 'purging'; the next run retries.
			}
		}

		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$page   = $this->media->find_attached_page( $cursor, $batch_limit );
		$moved  = 0;

		foreach ( $page as $item ) {
			try {
				if ( $this->lifecycle->reconcile_media( $item->id ) ) {
					++$moved;
				}
			} catch ( \Throwable $e ) {
				unset( $e ); // Storage hiccup; retried next cycle.
			}
		}

		$last = array() === $page ? 0 : $page[ count( $page ) - 1 ]->id;
		update_option( self::CURSOR_OPTION, $last, false );

		return array(
			'purged'  => $purged,
			'checked' => count( $page ),
			'moved'   => $moved,
		);
	}
}
