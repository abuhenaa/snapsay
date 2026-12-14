<?php
/**
 * Service provider registering Snapsay REST API v1 controllers.
 *
 * @package Snapsay\Api
 */

declare(strict_types=1);

namespace Snapsay\Api;

use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;
use Snapsay\Delivery\RangeStreamer;
use Snapsay\Delivery\SignedUrlService;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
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
