<?php
/**
 * Unit tests for ActionSchedulerQueue and WpCronQueue payload wrapping and init guard.
 *
 * @package Snapsay\Tests\Unit\Queue
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Queue;

use Brain\Monkey\Functions;
use Snapsay\Queue\ActionSchedulerQueue;
use Snapsay\Queue\WpCronQueue;
use Snapsay\Tests\TestCase;

final class ActionSchedulerQueueTest extends TestCase {

	public function test_both_drivers_wrap_args_as_single_payload_array(): void {
		$payload = array(
			'media_id' => 42,
			'target'   => 'public',
		);

		Functions\when( 'did_action' )->justReturn( 1 );
		Functions\expect( 'as_has_scheduled_action' )
			->once()
			->with( 'snapsay_job_move_zone', array( $payload ), 'snapsay' )
			->andReturn( false );
		Functions\expect( 'as_enqueue_async_action' )
			->once()
			->with( 'snapsay_job_move_zone', array( $payload ), 'snapsay' )
			->andReturn( 1 );
		Functions\when( 'as_schedule_single_action' )->justReturn( 1 );
		Functions\when( 'as_next_scheduled_action' )->justReturn( false );

		$cron  = new WpCronQueue();
		$queue = new ActionSchedulerQueue( $cron );
		$queue->enqueue( 'snapsay_job_move_zone', $payload );

		// Verify WpCronQueue uses the exact same wrapped payload shape.
		Functions\expect( 'wp_next_scheduled' )
			->once()
			->with( 'snapsay_job_move_zone', array( $payload ) )
			->andReturn( false );
		Functions\expect( 'wp_schedule_single_event' )
			->once()
			->with( \Mockery::type( 'int' ), 'snapsay_job_move_zone', array( $payload ) )
			->andReturn( true );

		$cron->enqueue( 'snapsay_job_move_zone', $payload );
		$this->assertTrue( true );
	}

	public function test_action_scheduler_falls_back_to_wp_cron_before_init(): void {
		$payload = array( 'media_id' => 99 );

		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\expect( 'as_enqueue_async_action' )->never();
		Functions\expect( 'as_schedule_single_action' )->never();
		Functions\when( 'as_next_scheduled_action' )->justReturn( false );

		Functions\expect( 'wp_next_scheduled' )
			->once()
			->with( 'snapsay_job_purge_media', array( $payload ) )
			->andReturn( false );
		Functions\expect( 'wp_schedule_single_event' )
			->once()
			->with( \Mockery::type( 'int' ), 'snapsay_job_purge_media', array( $payload ) )
			->andReturn( true );

		$queue = new ActionSchedulerQueue( new WpCronQueue() );
		$queue->enqueue( 'snapsay_job_purge_media', $payload );
		$this->assertTrue( true );
	}
}
