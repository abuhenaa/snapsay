<?php
/**
 * Service provider for Capabilities, GDPR Privacy Exporter/Eraser, and Multisite site deletion cleanup.
 *
 * @package Snapsay\Compliance
 */

declare(strict_types=1);

namespace Snapsay\Compliance;

use Snapsay\Attachable\AttachableRegistry;
use Snapsay\Audit\EventRepository;
use Snapsay\Contracts\SchemaMigratorInterface;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;
use Snapsay\Media\MediaLifecycleService;
use Snapsay\Media\MediaRepository;
use Snapsay\Storage\Local\PrivateZoneGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ComplianceServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( CapabilityManager::class, static fn(): CapabilityManager => new CapabilityManager() );

		$container->singleton(
			PrivacyExporter::class,
			static fn( Container $c ): PrivacyExporter => new PrivacyExporter(
				$c->get( MediaRepository::class ),
				$c->get( AttachableRegistry::class )
			)
		);

		$container->singleton(
			PrivacyEraser::class,
			static fn( Container $c ): PrivacyEraser => new PrivacyEraser(
				$c->get( MediaRepository::class ),
				$c->get( MediaLifecycleService::class ),
				$c->get( EventRepository::class ),
				$c->get( AttachableRegistry::class )
			)
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		add_action(
			Hooks::PLUGIN_ACTIVATE,
			static function () use ( $container ): void {
				/** @var CapabilityManager $caps */
				$caps = $container->get( CapabilityManager::class );
				$caps->grant_defaults();
			}
		);

		add_action(
			'wp_initialize_site',
			static function ( mixed $new_site ) use ( $container ): void {
				self::on_initialize_site( $new_site, $container );
			},
			20,
			1
		);

		add_action(
			'wp_uninitialize_site',
			static function ( mixed $old_site ): void {
				self::on_uninitialize_site( $old_site );
			},
			10,
			1
		);

		$container->get( PrivacyExporter::class )->register();
		$container->get( PrivacyEraser::class )->register();
	}

	/**
	 * Provision Snapsay tables and default capabilities when a new Multisite subsite is created.
	 *
	 * @param mixed     $new_site  WP_Site instance.
	 * @param Container $container Plugin DI container.
	 * @return void
	 */
	public static function on_initialize_site( mixed $new_site, Container $container ): void {
		if ( ! $new_site instanceof \WP_Site || ! defined( 'SNAPSAY_BASENAME' ) ) {
			return;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) && defined( 'ABSPATH' ) && is_file( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) || ! is_plugin_active_for_network( SNAPSAY_BASENAME ) ) {
			return;
		}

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
	}

	/**
	 * Drop Snapsay tables and remove local Snapsay upload directories when a Multisite subsite is deleted.
	 *
	 * @param mixed $old_site WP_Site instance.
	 * @return void
	 */
	public static function on_uninitialize_site( mixed $old_site ): void {
		if ( ! $old_site instanceof \WP_Site ) {
			return;
		}

		switch_to_blog( (int) $old_site->blog_id );
		try {
			global $wpdb;

			$suffix = get_option( PrivateZoneGuard::SUFFIX_OPTION, '' );
			$tables = array(
				$wpdb->prefix . 'snapsay_media_variants',
				$wpdb->prefix . 'snapsay_media',
				$wpdb->prefix . 'snapsay_upload_sessions',
				$wpdb->prefix . 'snapsay_events',
			);
			foreach ( $tables as $table ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			}

			$uploads = wp_upload_dir();
			$basedir = rtrim( (string) $uploads['basedir'], '/\\' );
			if ( '' !== $basedir ) {
				self::remove_directory( $basedir . '/snapsay' );
				if ( is_string( $suffix ) && 1 === preg_match( '/^[a-f0-9]{12}$/', $suffix ) ) {
					self::remove_directory( $basedir . '/snapsay-private-' . $suffix );
				}
			}
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Recursively remove a Snapsay-owned local directory.
	 *
	 * @param string $dir Absolute directory path.
	 * @return void
	 */
	private static function remove_directory( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$entries = scandir( $dir );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $dir . DIRECTORY_SEPARATOR . $entry;
				if ( is_dir( $path ) ) {
					self::remove_directory( $path );
				} elseif ( is_file( $path ) ) {
					wp_delete_file( $path );
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $dir );
	}
}
