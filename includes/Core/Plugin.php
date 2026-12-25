<?php
/**
 * Snapsay Plugin Kernel: 2-phase ServiceProvider bootstrap + per-schema Migrator.
 *
 * @package Snapsay\Core
 */

declare(strict_types=1);

namespace Snapsay\Core;

use Snapsay\Admin\AdminServiceProvider;
use Snapsay\Api\ApiServiceProvider;
use Snapsay\Attachable\AttachableServiceProvider;
use Snapsay\Audit\AuditServiceProvider;
use Snapsay\Cli\CliServiceProvider;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Compliance\ComplianceServiceProvider;
use Snapsay\Contracts\MediaRepositoryInterface;
use Snapsay\Contracts\SchemaMigratorInterface;
use Snapsay\Contracts\ServiceProviderInterface;
use Snapsay\Database\DatabaseServiceProvider;
use Snapsay\Delivery\DeliveryServiceProvider;
use Snapsay\Frontend\FrontendServiceProvider;
use Snapsay\Inspection\InspectionServiceProvider;
use Snapsay\Media\MediaRepository;
use Snapsay\Media\VariantRepository;
use Snapsay\Policy\PolicyServiceProvider;
use Snapsay\Processing\ProcessingServiceProvider;
use Snapsay\Queue\QueueServiceProvider;
use Snapsay\Scheduler\SchedulerServiceProvider;
use Snapsay\Settings\SettingsServiceProvider;
use Snapsay\Storage\StorageServiceProvider;
use Snapsay\Upload\UploadServiceProvider;
use Snapsay\Upload\UploadSessionRepository;
use Snapsay\WooCommerce\WooServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * DI container.
	 *
	 * @var Container
	 */
	private Container $container;

	/**
	 * Whether the plugin kernel has booted.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Private constructor.
	 */
	private function __construct() {
		$this->container = new Container();
	}

	/**
	 * Return the singleton Plugin instance.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Reset singleton instance (isolated test runs only).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$instance = null;
	}

	/**
	 * Access the DI container.
	 *
	 * @return Container
	 */
	public function container(): Container {
		return $this->container;
	}

	/**
	 * Return whether the kernel has booted.
	 *
	 * @return bool
	 */
	public function is_booted(): bool {
		return $this->booted;
	}

	/**
	 * Boot the plugin kernel (2-phase register -> boot -> migrations).
	 *
	 * @return void
	 */
	public function run(): void {
		if ( $this->booted ) {
			return;
		}

		$this->register_core_repositories();

		/** @var array<int, mixed> $provider_classes */
		$provider_classes = apply_filters( Hooks::SERVICE_PROVIDERS, $this->default_providers() );

		$providers = array();
		foreach ( $provider_classes as $provider_class ) {
			if ( ! is_string( $provider_class ) || ! class_exists( $provider_class ) ) {
				continue;
			}
			$provider = new $provider_class();
			if ( $provider instanceof ServiceProviderInterface ) {
				$providers[] = $provider;
			}
		}

		// Phase 1: pure bindings (zero WP hooks).
		foreach ( $providers as $provider ) {
			$provider->register( $this->container );
		}

		// Phase 2: hooks & registry population.
		foreach ( $providers as $provider ) {
			$provider->boot( $this->container );
		}

		// Phase 3: per-schema migrations after all providers & addons have booted.
		if ( $this->container->has( SchemaMigratorInterface::class ) ) {
			/** @var SchemaMigratorInterface $migrator */
			$migrator = $this->container->get( SchemaMigratorInterface::class );
			do_action( Hooks::REGISTER_MIGRATIONS, $migrator );
			$migrator->run_all();
		}

		$this->booted = true;
	}

	/**
	 * Activation hook handler.
	 *
	 * @param bool $network_wide Whether activated network-wide on Multisite.
	 * @return void
	 */
	public static function activate( bool $network_wide = false ): void {
		$plugin = self::instance();
		$plugin->run();

		if ( $network_wide && function_exists( 'is_multisite' ) && is_multisite() ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				try {
					self::provision_current_site( $plugin->container() );
				} finally {
					restore_current_blog();
				}
			}
		}

		do_action( Hooks::PLUGIN_ACTIVATE, $network_wide );
	}

	/**
	 * Run migrations and grant default capabilities for the currently active site.
	 *
	 * @param Container $container Plugin container.
	 * @return void
	 */
	private static function provision_current_site( Container $container ): void {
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
	}

	/**
	 * Deactivation hook handler.
	 *
	 * @param bool $network_wide Whether deactivated network-wide on Multisite.
	 * @return void
	 */
	public static function deactivate( bool $network_wide = false ): void {
		do_action( Hooks::PLUGIN_DEACTIVATE, $network_wide );
	}

	/**
	 * Register core repositories and shared utilities.
	 *
	 * @return void
	 */
	private function register_core_repositories(): void {
		$this->container->singleton( MediaRepository::class, static fn(): MediaRepository => new MediaRepository() );
		$this->container->bind( MediaRepositoryInterface::class, MediaRepository::class );
		$this->container->singleton( VariantRepository::class, static fn(): VariantRepository => new VariantRepository() );
		$this->container->singleton( UploadSessionRepository::class, static fn(): UploadSessionRepository => new UploadSessionRepository() );
	}

	/**
	 * Return ordered core ServiceProvider FQCNs.
	 *
	 * @return array<int, class-string<ServiceProviderInterface>>
	 */
	private function default_providers(): array {
		return array(
			DatabaseServiceProvider::class,
			SettingsServiceProvider::class,
			AuditServiceProvider::class,
			ComplianceServiceProvider::class,
			StorageServiceProvider::class,
			InspectionServiceProvider::class,
			QueueServiceProvider::class,
			PolicyServiceProvider::class,
			ProcessingServiceProvider::class,
			DeliveryServiceProvider::class,
			UploadServiceProvider::class,
			AttachableServiceProvider::class,
			FrontendServiceProvider::class,
			SchedulerServiceProvider::class,
			AdminServiceProvider::class,
			ApiServiceProvider::class,
			WooServiceProvider::class,
			CliServiceProvider::class,
		);
	}
}
