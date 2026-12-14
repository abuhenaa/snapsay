<?php
/**
 * Atomic InnoDB transaction manager with nested SAVEPOINT support and PostCommitQueue.
 *
 * @package Snapsay\Database
 */

declare(strict_types=1);

namespace Snapsay\Database;

use Snapsay\Contracts\TransactionManagerInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TransactionManager implements TransactionManagerInterface {

	/**
	 * Current transaction nesting depth.
	 *
	 * @var int
	 */
	private int $depth = 0;

	/**
	 * Active post-commit queue for the outermost transaction.
	 *
	 * @var PostCommitQueue|null
	 */
	private ?PostCommitQueue $queue = null;

	/**
	 * {@inheritdoc}
	 *
	 * @throws \RuntimeException When START TRANSACTION or COMMIT fails.
	 * @throws \Throwable        Re-throws any exception after rolling back.
	 */
	public function run( callable $callback ): mixed {
		global $wpdb;

		$is_outermost = ( 0 === $this->depth );

		if ( $is_outermost ) {
			$this->queue = new PostCommitQueue();
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$started = $wpdb->query( 'START TRANSACTION' );
			if ( false === $started ) {
				$this->queue = null;
				throw new \RuntimeException( 'Snapsay: Failed to start database transaction.' );
			}
		} else {
			$savepoint = 'snapsay_sp_' . $this->depth;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "SAVEPOINT {$savepoint}" );
		}

		++$this->depth;

		try {
			$active_queue = $this->queue ?? new PostCommitQueue();
			$result       = $callback( $active_queue );

			--$this->depth;

			if ( $is_outermost ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$committed = $wpdb->query( 'COMMIT' );
				if ( false === $committed ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
					$wpdb->query( 'ROLLBACK' );
					$active_queue->clear();
					$this->queue = null;
					throw new \RuntimeException( 'Snapsay: Database transaction commit failed.' );
				}

				$this->queue = null;
				$active_queue->flush();
			} else {
				$savepoint = 'snapsay_sp_' . $this->depth;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "RELEASE SAVEPOINT {$savepoint}" );
			}

			return $result;
		} catch ( \Throwable $e ) {
			--$this->depth;

			if ( $is_outermost ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$wpdb->query( 'ROLLBACK' );
				if ( null !== $this->queue ) {
					$this->queue->clear();
					$this->queue = null;
				}
			} else {
				$savepoint = 'snapsay_sp_' . $this->depth;
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "ROLLBACK TO SAVEPOINT {$savepoint}" );
			}

			throw $e;
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function in_transaction(): bool {
		return $this->depth > 0;
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws \LogicException When called outside an active transaction.
	 */
	public function post_commit(): PostCommitQueue {
		if ( null === $this->queue ) {
			throw new \LogicException( 'PostCommitQueue is only available inside TransactionManager::run().' );
		}

		return $this->queue;
	}
}
