<?php
/**
 * Action Scheduler job queue implementation (D19) with graceful WP-Cron fallback.
 *
 * @package Snapsay\Queue
 */

declare(strict_types=1);

namespace Snapsay\Queue;

use Snapsay\Contracts\JobQueueInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ActionSchedulerQueue implements JobQueueInterface {

	/**
	 * Constructor.
	 *
	 * @param WpCronQueue $fallback WP-Cron fallback when Action Scheduler is unavailable.
	 */
	public function __construct(
		private readonly WpCronQueue $fallback
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function enqueue( string $hook, array $args = array(), int $delay_seconds = 0, string $group = 'snapsay' ): void {
		if ( ! $this->is_available() ) {
			$this->fallback->enqueue( $hook, $args, $delay_seconds, $group );
			return;
		}

		if ( $this->is_pending( $hook, $args, $group ) ) {
			return;
		}

		$wrapped_args = array( $args );

		if ( $delay_seconds <= 0 && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( $hook, $wrapped_args, $group );
			return;
		}

		if ( function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action( time() + max( 0, $delay_seconds ), $hook, $wrapped_args, $group );
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function is_pending( string $hook, array $args = array(), string $group = 'snapsay' ): bool {
		if ( ! $this->is_available() ) {
			return $this->fallback->is_pending( $hook, $args, $group );
		}

		$wrapped_args = array( $args );

		return function_exists( 'as_has_scheduled_action' )
			? as_has_scheduled_action( $hook, $wrapped_args, $group )
			: ( function_exists( 'as_next_scheduled_action' ) && false !== as_next_scheduled_action( $hook, $wrapped_args, $group ) );
	}

	/**
	 * {@inheritdoc}
	 */
	public function clear_group( string $group = 'snapsay' ): void {
		if ( did_action( 'init' ) > 0 && function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), $group );
		}
		$this->fallback->clear_group( $group );
	}

	/**
	 * Check whether Action Scheduler helper functions are loaded and initialized.
	 *
	 * @return bool
	 */
	private function is_available(): bool {
		return did_action( 'init' ) > 0
			&& function_exists( 'as_schedule_single_action' )
			&& function_exists( 'as_next_scheduled_action' );
	}
}
