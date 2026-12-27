<?php
/**
 * Unit tests for TransactionManager and PostCommitQueue atomicity.
 *
 * @package Snapsay\Tests\Unit\Database
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Database;

use Snapsay\Database\PostCommitQueue;
use Snapsay\Database\TransactionManager;
use Snapsay\Tests\TestCase;

final class TransactionManagerTest extends TestCase {

	/**
	 * Captured SQL statements executed against mock $wpdb.
	 *
	 * @var array<int, string>
	 */
	private array $queries = array();

	protected function setUp(): void {
		parent::setUp();
		$this->queries = array();

		$queries          = &$this->queries;
		$GLOBALS['wpdb']  = new class( $queries ) {
			/** @var array<int, string> */
			private array $log;

			/** @param array<int, string> $log */
			public function __construct( array &$log ) {
				$this->log = &$log;
			}

			public function prepare( string $query, mixed ...$args ): string {
				foreach ( $args as $arg ) {
					$query = preg_replace( '/%i/', '`' . (string) $arg . '`', $query, 1 ) ?? $query;
				}
				return $query;
			}

			public function query( string $sql ): int {
				$this->log[] = $sql;
				return 1;
			}
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_post_commit_queue_flushes_strictly_after_commit(): void {
		$tm     = new TransactionManager();
		$events = array();

		$result = $tm->run(
			function ( PostCommitQueue $queue ) use ( &$events ): string {
				$events[] = 'inside_tx';
				$queue->defer(
					function () use ( &$events ): void {
						$events[] = 'post_commit_hook';
					}
				);
				return 'ok';
			}
		);

		$this->assertSame( 'ok', $result );
		$this->assertSame( array( 'START TRANSACTION', 'COMMIT' ), $this->queries );
		$this->assertSame( array( 'inside_tx', 'post_commit_hook' ), $events );
		$this->assertFalse( $tm->in_transaction() );
	}

	public function test_rollback_discards_post_commit_queue(): void {
		$tm     = new TransactionManager();
		$called = false;

		try {
			$tm->run(
				function ( PostCommitQueue $queue ) use ( &$called ): void {
					$queue->defer(
						function () use ( &$called ): void {
							$called = true;
						}
					);
					throw new \RuntimeException( 'boom' );
				}
			);
			$this->fail( 'Expected exception was not thrown.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}

		$this->assertFalse( $called );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $this->queries );
		$this->assertFalse( $tm->in_transaction() );
	}

	public function test_nested_transaction_uses_savepoints(): void {
		$tm = new TransactionManager();

		$tm->run(
			function () use ( $tm ): void {
				$tm->run(
					static function (): void {}
				);
			}
		);

		$this->assertSame(
			array(
				'START TRANSACTION',
				'SAVEPOINT `snapsay_sp_1`',
				'RELEASE SAVEPOINT `snapsay_sp_1`',
				'COMMIT',
			),
			$this->queries
		);
	}
}
