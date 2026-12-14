<?php
/**
 * Per-schema versioned database migrator with blog-prefix-isolated MySQL GET_LOCK.
 *
 * @package Snapsay\Database
 */

declare(strict_types=1);

namespace Snapsay\Database;

use Snapsay\Contracts\MigrationInterface;
use Snapsay\Contracts\SchemaMigratorInterface;
use Snapsay\Core\Exceptions\MigrationException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Migrator implements SchemaMigratorInterface {

	public const CORE_SCHEMA_ID = 'core';
	public const CORE_VERSION   = '1.0.0';

	private const OPTION_PREFIX = 'snapsay_db_version_';

	/**
	 * Registered schemas keyed by sanitized schema_id.
	 *
	 * @var array<string, array{version: string, migrations: array<int, class-string<MigrationInterface>>}>
	 */
	private array $schemas = array();

	/**
	 * {@inheritdoc}
	 *
	 * @throws \InvalidArgumentException When schema ID is empty.
	 */
	public function register_schema( string $schema_id, string $target_version, array $migrations ): void {
		$key = sanitize_key( $schema_id );
		if ( '' === $key ) {
			throw new \InvalidArgumentException( 'Schema ID cannot be empty.' );
		}

		$this->schemas[ $key ] = array(
			'version'    => $target_version,
			'migrations' => array_values( $migrations ),
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function run_all(): void {
		foreach ( array_keys( $this->schemas ) as $schema_id ) {
			if ( $this->needs_migration( $schema_id ) ) {
				$this->run_schema( $schema_id );
			}
		}
	}

	/**
	 * {@inheritdoc}
	 *
	 * @throws MigrationException When a migration records a SQL error.
	 */
	public function run_schema( string $schema_id ): void {
		$key = sanitize_key( $schema_id );
		if ( ! isset( $this->schemas[ $key ] ) ) {
			return;
		}

		$target_version = $this->schemas[ $key ]['version'];
		if ( ! $this->needs_migration( $key ) ) {
			return;
		}

		global $wpdb;

		$lock_name = $this->build_lock_name( (string) $wpdb->prefix, $key );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$acquired = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 10 ) );

		if ( 1 !== $acquired ) {
			return;
		}

		try {
			$option_name = self::OPTION_PREFIX . $key;
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( $option_name, 'options' );
			}

			if ( version_compare( $this->get_installed_version( $key ), $target_version, '>=' ) ) {
				return;
			}

			if ( ! function_exists( 'dbDelta' ) && file_exists( ABSPATH . 'wp-admin/includes/upgrade.php' ) ) {
				require_once ABSPATH . 'wp-admin/includes/upgrade.php';
			}

			foreach ( $this->schemas[ $key ]['migrations'] as $migration_class ) {
				if ( ! class_exists( $migration_class ) ) {
					continue;
				}

				$migration = new $migration_class();

				$wpdb->last_error = '';
				$migration->up();

				// Re-read from $GLOBALS so static analysis accounts for mutation inside $migration->up().
				$last_error = isset( $GLOBALS['wpdb']->last_error ) ? (string) $GLOBALS['wpdb']->last_error : '';
				if ( '' !== $last_error ) {
					throw new MigrationException(
						sprintf(
							'Snapsay migration failed for schema "%s" (%s): %s',
							esc_html( $key ),
							esc_html( $migration_class ),
							esc_html( $last_error )
						)
					);
				}
			}

			update_option( $option_name, $target_version, true );
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function needs_migration( ?string $schema_id = null ): bool {
		if ( null !== $schema_id ) {
			$key = sanitize_key( $schema_id );
			if ( ! isset( $this->schemas[ $key ] ) ) {
				return false;
			}

			return version_compare(
				$this->get_installed_version( $key ),
				$this->schemas[ $key ]['version'],
				'<'
			);
		}

		foreach ( array_keys( $this->schemas ) as $id ) {
			if ( $this->needs_migration( $id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get_installed_version( string $schema_id = self::CORE_SCHEMA_ID ): string {
		$key = sanitize_key( $schema_id );
		return (string) get_option( self::OPTION_PREFIX . $key, '0.0.0' );
	}

	/**
	 * Build a blog-prefix-isolated MySQL advisory lock name (max 64 chars).
	 *
	 * @param string $table_prefix WordPress table prefix for current blog.
	 * @param string $schema_id    Schema slug.
	 * @return string
	 */
	public function build_lock_name( string $table_prefix, string $schema_id ): string {
		return 'snapsay_mig_' . md5( $table_prefix . ':' . $schema_id );
	}
}
