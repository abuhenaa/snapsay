<?php
/**
 * Service provider for background job queue.
 *
 * @package Snapsay\Queue
 */

declare(strict_types=1);

namespace Snapsay\Queue;

use Snapsay\Contracts\JobQueueInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class QueueServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( WpCronQueue::class, static fn(): WpCronQueue => new WpCronQueue() );
		$container->singleton(
			ActionSchedulerQueue::class,
			static fn( Container $c ): ActionSchedulerQueue => new ActionSchedulerQueue( $c->get( WpCronQueue::class ) )
		);
		$container->bind( JobQueueInterface::class, ActionSchedulerQueue::class );
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		add_action(
			Hooks::PLUGIN_DEACTIVATE,
			static function () use ( $container ): void {
				/** @var JobQueueInterface $queue */
				$queue = $container->get( JobQueueInterface::class );
				$queue->clear_group( 'snapsay' );
			}
		);
	}
}
