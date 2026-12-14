<?php
/**
 * Contract for atomic InnoDB transaction manager with post-commit side-effect queue.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Database\PostCommitQueue;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface TransactionManagerInterface {

	/**
	 * Execute a callback inside an atomic InnoDB transaction (SAVEPOINT when nested).
	 *
	 * @param callable(PostCommitQueue): mixed $callback Transactional work.
	 * @return mixed
	 */
	public function run( callable $callback ): mixed;

	/**
	 * Check whether a transaction is currently active.
	 *
	 * @return bool
	 */
	public function in_transaction(): bool;

	/**
	 * Access the active post-commit queue (throws if called outside a transaction).
	 *
	 * @return PostCommitQueue
	 */
	public function post_commit(): PostCommitQueue;
}
