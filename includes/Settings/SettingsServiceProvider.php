<?php
/**
 * Service provider for Settings.
 *
 * @package Snapsay\Settings
 */

declare(strict_types=1);

namespace Snapsay\Settings;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class SettingsServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( SettingsRegistry::class, static fn(): SettingsRegistry => new SettingsRegistry() );
		$container->singleton(
			SettingsService::class,
			static fn( Container $c ): SettingsService => new SettingsService( $c->get( SettingsRegistry::class ) )
		);
		$container->bind( SettingsServiceInterface::class, SettingsService::class );
	}
}
