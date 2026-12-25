<?php
/**
 * Service provider registering WP-CLI commands (boots only under WP_CLI).
 *
 * @package Snapsay\Cli
 */

declare(strict_types=1);

namespace Snapsay\Cli;

use Snapsay\Api\AdminToolsController;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;
use Snapsay\Health\SiteHealthChecks;
use Snapsay\Media\MediaRepository;
use Snapsay\Scheduler\OrphanSweepJob;
use Snapsay\Scheduler\ZoneReconcileJob;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CliServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton(
			SnapsayCommand::class,
			static fn( Container $c ): SnapsayCommand => new SnapsayCommand(
				$c->get( MediaRepository::class ),
				$c->get( SiteHealthChecks::class ),
				$c->get( OrphanSweepJob::class ),
				$c->get( ZoneReconcileJob::class ),
				$c->get( AdminToolsController::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( '\WP_CLI' ) ) {
			return;
		}

		\WP_CLI::add_command( 'snapsay', $container->get( SnapsayCommand::class ) );
	}
}
