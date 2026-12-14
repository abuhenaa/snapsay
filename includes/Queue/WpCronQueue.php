<?php
/**
 * WP-Cron fallback job queue implementation.
 *
 * @package Snapsay\Queue
 */

declare(strict_types=1);

namespace Snapsay\Queue;

use Snapsay\Contracts\JobQueueInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WpCronQueue implements JobQueueInterface {

	/**
	 * {@inheritdoc}
	 */
	public function enqueue( string $hook, array $args = array(), int $delay_seconds = 0, string $group = 'snapsay' ): void {
		if ( $this->is_pending( $hook, $args, $group ) ) {
			return;
		}

		wp_schedule_single_event( time() + max( 0, $delay_seconds ), $hook, array( $args ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_pending( string $hook, array $args = array(), string $group = 'snapsay' ): bool {
		return false !== wp_next_scheduled( $hook, array( $args ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function clear_group( string $group = 'snapsay' ): void {
		$hooks = array(
			'snapsay_job_move_zone',
			'snapsay_job_generate_variants',
			'snapsay_job_purge_media',
			'snapsay_cron_orphan_sweep',
			'snapsay_cron_zone_reconcile',
			'snapsay_cron_session_prune',
			'snapsay_cron_event_prune',
		);

		foreach ( $hooks as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
}
