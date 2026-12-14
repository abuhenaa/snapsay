<?php
/**
 * Contract for plugin settings management.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface SettingsServiceInterface {

	/**
	 * Return all merged settings (defaults + stored values).
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array;

	/**
	 * Retrieve a single setting by dot-path or top-level key.
	 *
	 * @param string $key     Setting key.
	 * @param mixed  $default Fallback value.
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ): mixed;

	/**
	 * Validate, sanitize, and persist a partial settings update.
	 *
	 * @param array<string, mixed> $values Key/value pairs to update.
	 * @return array<string, mixed> Updated settings array.
	 */
	public function update( array $values ): array;
}
