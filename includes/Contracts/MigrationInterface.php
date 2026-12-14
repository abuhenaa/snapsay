<?php
/**
 * Contract for database migration classes.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface MigrationInterface {

	/**
	 * Apply the schema migration via dbDelta().
	 *
	 * @return void
	 */
	public function up(): void;
}
