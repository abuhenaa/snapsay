<?php
/**
 * Holds deferred side-effects (hooks, cache clears, queue enqueues) until outermost COMMIT.
 *
 * @package Snapsay\Database
 */

declare(strict_types=1);

namespace Snapsay\Database;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class PostCommitQueue {

	/**
	 * Queued callbacks in FIFO order.
	 *
	 * @var array<int, callable>
	 */
	private array $callbacks = array();

	/**
	 * Defer a side-effect callback until outermost COMMIT succeeds.
	 *
	 * @param callable $callback Side-effect callback.
	 * @return void
	 */
	public function defer( callable $callback ): void {
		$this->callbacks[] = $callback;
	}

	/**
	 * Execute all queued callbacks in FIFO order and clear the queue.
	 *
	 * @return void
	 */
	public function flush(): void {
		$pending         = $this->callbacks;
		$this->callbacks = array();

		foreach ( $pending as $callback ) {
			$callback();
		}
	}

	/**
	 * Discard all queued callbacks (called on ROLLBACK).
	 *
	 * @return void
	 */
	public function clear(): void {
		$this->callbacks = array();
	}

	/**
	 * Number of queued callbacks.
	 *
	 * @return int
	 */
	public function count(): int {
		return count( $this->callbacks );
	}
}
