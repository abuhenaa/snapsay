<?php
/**
 * Service provider registering all Snapsay REST API v1 controllers.
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Audit\EventRepository;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\ModerationServiceInterface;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;
use Snapsay\Delivery\RangeStreamer;
use Snapsay\Delivery\SignedUrlService;
use Snapsay\Delivery\UrlResolver;
use Snapsay\Health\SiteHealthChecks;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Rendering\MediaRenderer;
use Snapsay\Scheduler\OrphanSweepJob;
use Snapsay\Scheduler\ZoneReconcileJob;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Upload\GuestIdentity;
use Snapsay\Upload\UploadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ApiServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton(
			ComposerConfigController::class,
			static fn( Container $c ): ComposerConfigController => new ComposerConfigController(
				$c->get( UploadService::class ),
				$c->get( GuestIdentity::class ),
				$c->get( SettingsServiceInterface::class )
			)
		);

		$container->singleton(
			UploadSessionController::class,
			static fn( Container $c ): UploadSessionController => new UploadSessionController(
				$c->get( UploadService::class ),
				$c->get( GuestIdentity::class ),
				$c->get( SettingsServiceInterface::class )
			)
		);

		$container->singleton(
			StagedMediaController::class,
			static fn( Container $c ): StagedMediaController => new StagedMediaController(
				$c->get( UploadService::class ),
				$c->get( GuestIdentity::class )
			)
		);

		$container->singleton(
			MediaStreamController::class,
			static fn( Container $c ): MediaStreamController => new MediaStreamController(
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class ),
				$c->get( StorageRegistry::class ),
				$c->get( SignedUrlService::class ),
				$c->get( RangeStreamer::class ),
				$c->get( CapabilityManager::class )
			)
		);

		$container->singleton(
			AttachableMediaController::class,
			static fn( Container $c ): AttachableMediaController => new AttachableMediaController(
				$c->get( AttachableRegistry::class ),
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class ),
				$c->get( MediaRenderer::class )
			)
		);

		$container->singleton(
			AdminMediaController::class,
			static fn( Container $c ): AdminMediaController => new AdminMediaController(
				$c->get( MediaRepository::class ),
				$c->get( VariantRepository::class ),
				$c->get( EventRepository::class ),
				$c->get( ModerationServiceInterface::class ),
				$c->get( MediaLifecycleService::class ),
				$c->get( UrlResolver::class ),
				$c->get( CapabilityManager::class )
			)
		);

		$container->singleton(
			AdminStatsController::class,
			static fn( Container $c ): AdminStatsController => new AdminStatsController(
				$c->get( MediaRepository::class ),
				$c->get( CapabilityManager::class )
			)
		);

		$container->singleton(
			AdminSettingsController::class,
			static fn( Container $c ): AdminSettingsController => new AdminSettingsController(
				$c->get( SettingsServiceInterface::class ),
				$c->get( EventLoggerInterface::class )
			)
		);

		$container->singleton(
			AdminHealthController::class,
			static fn( Container $c ): AdminHealthController => new AdminHealthController(
				$c->get( SiteHealthChecks::class )
			)
		);

		$container->singleton(
			AdminToolsController::class,
			static fn( Container $c ): AdminToolsController => new AdminToolsController(
				$c->get( OrphanSweepJob::class ),
				$c->get( ZoneReconcileJob::class ),
				$c->get( MediaRepository::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		add_action(
			'rest_api_init',
			static function () use ( $container ): void {
				$controllers = array(
					ComposerConfigController::class,
					UploadSessionController::class,
					StagedMediaController::class,
					MediaStreamController::class,
					AttachableMediaController::class,
					AdminMediaController::class,
					AdminStatsController::class,
					AdminSettingsController::class,
					AdminHealthController::class,
					AdminToolsController::class,
				);

				foreach ( $controllers as $class ) {
					/** @var BaseController $controller */
					$controller = $container->get( $class );
					$controller->register_routes();
				}

				do_action( Hooks::REST_API_INIT, BaseController::REST_NAMESPACE );
			}
		);
	}
}
