<?php
/**
 * Service provider for Admin UI, ModerationService, SiteHealthChecks, and WP Abilities API.
 *
 * @package Snapsay\Admin
 */

declare(strict_types=1);

namespace Snapsay\Admin;

use Snapsay\Abilities\AbilitiesRegistrar;
use Snapsay\Admin\Menu\AdminMenu;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\ModerationServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Container;
use Snapsay\Core\ServiceProvider;
use Snapsay\Health\SiteHealthChecks;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Moderation\ModerationService;
use Snapsay\Rendering\CommentMediaPrimer;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageRegistry;
use Snapsay\Upload\UploadService;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class AdminServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton(
			ModerationService::class,
			static fn( Container $c ): ModerationService => new ModerationService(
				$c->get( MediaRepository::class ),
				$c->get( MediaLifecycleService::class ),
				$c->get( TransactionManagerInterface::class ),
				$c->get( EventLoggerInterface::class )
			)
		);
		$container->bind( ModerationServiceInterface::class, ModerationService::class );

		$container->singleton(
			SiteHealthChecks::class,
			static fn( Container $c ): SiteHealthChecks => new SiteHealthChecks(
				$c->get( PrivateZoneGuard::class ),
				$c->get( UploadService::class )
			)
		);

		$container->singleton( AdminMenu::class, static fn(): AdminMenu => new AdminMenu() );

		$container->singleton(
			AdminAssets::class,
			static fn( Container $c ): AdminAssets => new AdminAssets(
				$c->get( AdminMenu::class ),
				$c->get( StorageRegistry::class )
			)
		);

		$container->singleton(
			CommentsMediaColumn::class,
			static fn( Container $c ): CommentsMediaColumn => new CommentsMediaColumn(
				$c->get( CommentMediaPrimer::class )
			)
		);

		$container->singleton(
			AbilitiesRegistrar::class,
			static fn( Container $c ): AbilitiesRegistrar => new AbilitiesRegistrar(
				$c->get( MediaRepository::class ),
				$c->get( ModerationServiceInterface::class ),
				$c->get( CapabilityManager::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		$container->get( SiteHealthChecks::class )->register();
		$container->get( AbilitiesRegistrar::class )->register();

		if ( is_admin() ) {
			$container->get( AdminMenu::class )->register();
			$container->get( AdminAssets::class )->register();
			$container->get( CommentsMediaColumn::class )->register();
		}
	}
}
