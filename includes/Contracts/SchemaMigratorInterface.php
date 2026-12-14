<?php
/**
 * Contract for per-schema versioned database migrator.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface SchemaMigratorInterface {

	/**
	 * Register a schema and its ordered migration classes.
	 *
	 * @param string                          $schema_id      Unique schema slug (e.g., 'core').
	 * @param string                          $target_version SemVer target schema version.
	 * @param array<int, class-string<MigrationInterface>> $migrations Ordered migration FQCNs.
	 * @return void
	 */
	public function register_schema( string $schema_id, string $target_version, array $migrations ): void;

	/**
	 * Run all registered schemas that need migration.
	 *
	 * @return void
	 */
	public function run_all(): void;

	/**
	 * Run a single schema migration under a MySQL advisory lock.
	 *
	 * @param string $schema_id Schema slug.
	 * @return void
	 */
	public function run_schema( string $schema_id ): void;

	/**
	 * Check whether one or any registered schema needs migration.
	 *
	 * @param string|null $schema_id Optional schema slug.
	 * @return bool
	 */
	public function needs_migration( ?string $schema_id = null ): bool;

	/**
	 * Return the installed version string for a schema.
	 *
	 * @param string $schema_id Schema slug.
	 * @return string
	 */
	public function get_installed_version( string $schema_id = 'core' ): string;
}
