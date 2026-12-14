<?php
/**
 * Service provider for Storage registry and LocalStorageDriver.
 *
 * @package Snapsay\Storage
 */

declare(strict_types=1);

namespace Snapsay\Storage;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;
use Snapsay\Storage\Local\LocalStorageDriver;
use Snapsay\Storage\Local\PrivateZoneGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StorageServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( StorageKeyFactory::class, static fn(): StorageKeyFactory => new StorageKeyFactory() );
		$container->singleton( PrivateZoneGuard::class, static fn(): PrivateZoneGuard => new PrivateZoneGuard() );
		$container->singleton(
			LocalStorageDriver::class,
			static fn( Container $c ): LocalStorageDriver => new LocalStorageDriver(
				$c->get( PrivateZoneGuard::class ),
				$c->get( StorageKeyFactory::class )
			)
		);
		$container->singleton(
			StorageRegistry::class,
			static fn( Container $c ): StorageRegistry => new StorageRegistry(
				$c->get( SettingsServiceInterface::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		/** @var StorageRegistry $registry */
		$registry = $container->get( StorageRegistry::class );
		/** @var LocalStorageDriver $local */
		$local = $container->get( LocalStorageDriver::class );

		$registry->register( $local );

		do_action( Hooks::REGISTER_STORAGE_DRIVERS, $registry );
	}
}
