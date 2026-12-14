<?php
/**
 * Service provider wiring background job handlers and recurring cleanup schedules.
 *
 * @package Snapsay\Scheduler
 */

declare(strict_types=1);

namespace Snapsay\Scheduler;

use Snapsay\Audit\EventRepository;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Processing\ProcessorRegistry;
use Snapsay\Queue\Jobs\GenerateVariantsJob;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Upload\ChunkWriter;
use Snapsay\Upload\UploadSessionRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SchedulerServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton(
			GenerateVariantsJob::class,
			static fn( Container $c ): GenerateVariantsJob => new GenerateVariantsJob(
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class ),
				$c->get( ProcessorRegistry::class ),
				$c->get( StorageRegistry::class ),
				$c->get( StorageKeyFactory::class ),
				$c->get( PrivateZoneGuard::class )
			)
		);

		$container->singleton(
			OrphanSweepJob::class,
			static fn( Container $c ): OrphanSweepJob => new OrphanSweepJob(
				$c->get( UploadSessionRepository::class ),
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class ),
				$c->get( StorageRegistry::class ),
				$c->get( StorageKeyFactory::class ),
				$c->get( ChunkWriter::class ),
				$c->get( EventLoggerInterface::class )
			)
		);

		$container->singleton(
			SessionPruningJob::class,
			static fn( Container $c ): SessionPruningJob => new SessionPruningJob( $c->get( UploadSessionRepository::class ) )
		);

		$container->singleton(
			EventPruningJob::class,
			static fn( Container $c ): EventPruningJob => new EventPruningJob(
				$c->get( EventRepository::class ),
				$c->get( SettingsServiceInterface::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		add_action(
			GenerateVariantsJob::HOOK,
			static function ( mixed $payload ) use ( $container ): void {
				if ( ! is_array( $payload ) ) {
					return;
				}
				/** @var GenerateVariantsJob $job */
				$job = $container->get( GenerateVariantsJob::class );
				$job->handle( $payload );
			}
		);

		add_action(
			OrphanSweepJob::HOOK,
			static function () use ( $container ): void {
				/** @var OrphanSweepJob $job */
				$job = $container->get( OrphanSweepJob::class );
				$job->run();
			}
		);

		add_action(
			SessionPruningJob::HOOK,
			static function () use ( $container ): void {
				/** @var SessionPruningJob $job */
				$job = $container->get( SessionPruningJob::class );
				$job->run();
			}
		);

		add_action(
			EventPruningJob::HOOK,
			static function () use ( $container ): void {
				/** @var EventPruningJob $job */
				$job = $container->get( EventPruningJob::class );
				$job->run();
			}
		);

		// Register recurring maintenance jobs after init (Action Scheduler requirement).
		add_action(
			'init',
			function (): void {
				$this->ensure_recurring( OrphanSweepJob::HOOK, HOUR_IN_SECONDS, 'hourly' );
				$this->ensure_recurring( SessionPruningJob::HOOK, DAY_IN_SECONDS, 'daily' );
				$this->ensure_recurring( EventPruningJob::HOOK, DAY_IN_SECONDS, 'daily' );
			},
			20
		);
	}

	/**
	 * Ensure a recurring maintenance hook is scheduled via Action Scheduler or WP-Cron fallback.
	 *
	 * @param string $hook          Action hook name.
	 * @param int    $interval      Interval in seconds (Action Scheduler).
	 * @param string $cron_schedule WP-Cron recurrence name ('hourly', 'daily').
	 * @return void
	 */
	private function ensure_recurring( string $hook, int $interval, string $cron_schedule ): void {
		if ( function_exists( 'as_has_scheduled_action' ) && function_exists( 'as_schedule_recurring_action' ) ) {
			if ( ! as_has_scheduled_action( $hook, array(), 'snapsay' ) ) {
				as_schedule_recurring_action( time() + $interval, $interval, $hook, array(), 'snapsay' );
			}
			return;
		}

		if ( false === wp_next_scheduled( $hook ) ) {
			wp_schedule_event( time() + $interval, $cron_schedule, $hook );
		}
	}
}
