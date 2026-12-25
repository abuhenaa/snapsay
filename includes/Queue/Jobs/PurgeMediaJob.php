<?php
/**
 * Async job permanently deleting a purging media item (files in both zones, variants, DB row).
 *
 * @package Snapsay\Queue\Jobs
 */

declare(strict_types=1);

namespace Snapsay\Queue\Jobs;

use Snapsay\Media\MediaLifecycleService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PurgeMediaJob {

	public const HOOK = 'snapsay_job_purge_media';

	/**
	 * Constructor.
	 *
	 * @param MediaLifecycleService $lifecycle Lifecycle service.
	 */
	public function __construct(
		private readonly MediaLifecycleService $lifecycle
	) {}

	/**
	 * Run the job.
	 *
	 * @param array<string, mixed> $payload Job payload with 'media_id'.
	 * @return void
	 */
	public function handle( array $payload ): void {
		$media_id = isset( $payload['media_id'] ) ? (int) $payload['media_id'] : 0;
		if ( $media_id > 0 ) {
			$this->lifecycle->purge_media( $media_id );
		}
	}
}
