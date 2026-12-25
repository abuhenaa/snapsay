<?php
/**
 * Service provider for frontend composer shell injection and lazy asset loading.
 *
 * @package Snapsay\Frontend
 */

declare(strict_types=1);

namespace Snapsay\Frontend;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FrontendServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton(
			ComposerConfigService::class,
			static fn( Container $c ): ComposerConfigService => new ComposerConfigService( $c->get( SettingsServiceInterface::class ) )
		);

		$container->singleton(
			ComposerAssets::class,
			static fn( Container $c ): ComposerAssets => new ComposerAssets( $c->get( ComposerConfigService::class ) )
		);

		$container->singleton(
			FormFieldInjector::class,
			static fn( Container $c ): FormFieldInjector => new FormFieldInjector(
				$c->get( ComposerConfigService::class ),
				$c->get( ComposerAssets::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		$container->get( ComposerAssets::class )->register();
		$container->get( FormFieldInjector::class )->register();
	}
}
