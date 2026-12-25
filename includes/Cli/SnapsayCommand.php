<?php
/**
 * WP-CLI commands for Snapsay ops: wp snapsay status | sweep | reconcile | rebuild-meta.
 *
 * @package Snapsay\Cli
 */

declare(strict_types=1);

namespace Snapsay\Cli;

use Snapsay\Api\AdminToolsController;
use Snapsay\Health\SiteHealthChecks;
use Snapsay\Media\MediaRepository;
use Snapsay\Scheduler\OrphanSweepJob;
use Snapsay\Scheduler\ZoneReconcileJob;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SnapsayCommand {

	/**
	 * Constructor.
	 *
	 * @param MediaRepository      $media  Media repository.
	 * @param SiteHealthChecks     $health Health checks.
	 * @param OrphanSweepJob       $sweep  Orphan sweep job.
	 * @param ZoneReconcileJob     $zones  Zone reconcile job.
	 * @param AdminToolsController $tools  Maintenance tools helper.
	 */
	public function __construct(
		private readonly MediaRepository $media,
		private readonly SiteHealthChecks $health,
		private readonly OrphanSweepJob $sweep,
		private readonly ZoneReconcileJob $zones,
		private readonly AdminToolsController $tools
	) {}

	/**
	 * Show Snapsay media counts, storage usage, and health check statuses.
	 *
	 * ## EXAMPLES
	 *     wp snapsay status
	 *
	 * @return void
	 */
	public function status(): void {
		$stats = $this->media->stats();
		\WP_CLI::log(
			sprintf(
				'Snapsay Media: total=%d attached=%d staged=%d hidden=%d pending=%d bytes=%d',
				$stats['total'],
				$stats['attached'],
				$stats['staged'],
				$stats['hidden'],
				$stats['pending_review'],
				$stats['storage_bytes']
			)
		);

		foreach ( $this->health->run_all() as $check ) {
			\WP_CLI::log( sprintf( '[%s] %s: %s', strtoupper( $check['status'] ), $check['label'], $check['description'] ) );
		}
	}

	/**
	 * Sweep expired upload sessions, expired staged media, and stale .part files.
	 *
	 * ## EXAMPLES
	 *     wp snapsay sweep
	 *
	 * @return void
	 */
	public function sweep(): void {
		$res = $this->sweep->run();
		\WP_CLI::success(
			sprintf(
				'Swept %d expired sessions, %d staged media items, and %d stale .part files.',
				$res['expired_sessions'],
				$res['purged_media'],
				$res['stale_parts']
			)
		);
	}

	/**
	 * Reconcile storage zone drift and retry stuck purges.
	 *
	 * ## EXAMPLES
	 *     wp snapsay reconcile
	 *
	 * @return void
	 */
	public function reconcile(): void {
		$res = $this->zones->run();
		\WP_CLI::success(
			sprintf(
				'Reconciled %d media items (%d moved, %d purged).',
				$res['checked'],
				$res['moved'],
				$res['purged']
			)
		);
	}

	/**
	 * Rebuild _snapsay_media_kinds comment meta bitmask index.
	 *
	 * ## EXAMPLES
	 *     wp snapsay rebuild-meta
	 *
	 * @subcommand rebuild-meta
	 * @return void
	 */
	public function rebuild_meta(): void {
		$count = $this->tools->rebuild_comment_meta_index();
		\WP_CLI::success( sprintf( 'Rebuilt media kinds meta for %d comments.', $count ) );
	}
}
