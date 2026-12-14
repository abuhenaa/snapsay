<?php
/**
 * Contract for background job queue (Action Scheduler with WP-Cron fallback).
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface JobQueueInterface {

	/**
	 * Enqueue an async or delayed job (idempotent by hook + args).
	 *
	 * @param string               $hook          Action hook name.
	 * @param array<string, mixed> $args          Job arguments.
	 * @param int                  $delay_seconds Delay before running (0 = async/now).
	 * @param string               $group         Queue group name.
	 * @return void
	 */
	public function enqueue( string $hook, array $args = array(), int $delay_seconds = 0, string $group = 'snapsay' ): void;

	/**
	 * Check whether an identical job is already pending.
	 *
	 * @param string               $hook  Action hook name.
	 * @param array<string, mixed> $args  Job arguments.
	 * @param string               $group Queue group name.
	 * @return bool
	 */
	public function is_pending( string $hook, array $args = array(), string $group = 'snapsay' ): bool;

	/**
	 * Clear all pending scheduled jobs for a group (used on deactivation).
	 *
	 * @param string $group Queue group name.
	 * @return void
	 */
	public function clear_group( string $group = 'snapsay' ): void;
}
