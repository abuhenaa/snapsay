<?php
/**
 * Service provider for Database kernel (TransactionManager, Migrator, core migrations).
 *
 * @package Snapsay\Database
 */

declare(strict_types=1);

namespace Snapsay\Database;

use Snapsay\Compliance\CapabilityManager;
use Snapsay\Contracts\SchemaMigratorInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;
use Snapsay\Database\Migrations\CreateEventsTable;
use Snapsay\Database\Migrations\CreateMediaTable;
use Snapsay\Database\Migrations\CreateMediaVariantsTable;
use Snapsay\Database\Migrations\CreateUploadSessionsTable;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class DatabaseServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( TransactionManager::class, static fn(): TransactionManager => new TransactionManager() );
		$container->bind( TransactionManagerInterface::class, TransactionManager::class );

		$container->singleton( Migrator::class, static fn(): Migrator => new Migrator() );
		$container->bind( SchemaMigratorInterface::class, Migrator::class );
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		add_action(
			Hooks::REGISTER_MIGRATIONS,
			static function ( SchemaMigratorInterface $migrator ): void {
				$migrator->register_schema(
					Migrator::CORE_SCHEMA_ID,
					Migrator::CORE_VERSION,
					array(
						CreateMediaTable::class,
						CreateMediaVariantsTable::class,
						CreateUploadSessionsTable::class,
						CreateEventsTable::class,
					)
				);
			},
			5
		);

		add_action(
			'wp_initialize_site',
			static function ( \WP_Site $new_site ) use ( $container ): void {
				switch_to_blog( (int) $new_site->blog_id );
				try {
					if ( $container->has( SchemaMigratorInterface::class ) ) {
						/** @var SchemaMigratorInterface $migrator */
						$migrator = $container->get( SchemaMigratorInterface::class );
						$migrator->run_all();
					}

					if ( $container->has( CapabilityManager::class ) ) {
						/** @var CapabilityManager $caps */
						$caps = $container->get( CapabilityManager::class );
						$caps->grant_defaults();
					}
				} finally {
					restore_current_blog();
				}
			},
			20
		);
	}
}
