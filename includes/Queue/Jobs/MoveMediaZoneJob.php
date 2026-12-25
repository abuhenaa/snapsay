<?php
/**
 * Async job moving media between zones; always recomputes the desired zone from live DB state.
 *
 * @package Snapsay\Queue\Jobs
 */

declare(strict_types=1);

namespace Snapsay\Queue\Jobs;

use Snapsay\Media\MediaLifecycleService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MoveMediaZoneJob {

	public const HOOK = 'snapsay_job_move_zone';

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
			$this->lifecycle->reconcile_media( $media_id );
		}
	}
}
