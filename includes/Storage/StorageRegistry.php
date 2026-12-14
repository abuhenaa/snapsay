<?php
/**
 * Registry of storage drivers (Local in Free; R2/S3/Bunny/Spaces/GCS in Pro).
 *
 * @package Snapsay\Storage
 */

declare(strict_types=1);

namespace Snapsay\Storage;

use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\StorageDriverInterface;
use Snapsay\Core\Exceptions\StorageException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StorageRegistry {

	/**
	 * Registered drivers keyed by driver ID.
	 *
	 * @var array<string, StorageDriverInterface>
	 */
	private array $drivers = array();

	/**
	 * Constructor.
	 *
	 * @param SettingsServiceInterface $settings Settings service.
	 */
	public function __construct(
		private readonly SettingsServiceInterface $settings
	) {}

	/**
	 * Register a storage driver.
	 *
	 * @param StorageDriverInterface $driver Driver instance.
	 * @return void
	 */
	public function register( StorageDriverInterface $driver ): void {
		$this->drivers[ $driver->id() ] = $driver;
	}

	/**
	 * Retrieve a storage driver by ID.
	 *
	 * @param string $id Driver ID.
	 * @return StorageDriverInterface
	 *
	 * @throws StorageException When driver is not registered.
	 */
	public function get( string $id ): StorageDriverInterface {
		if ( ! isset( $this->drivers[ $id ] ) ) {
			throw new StorageException( sprintf( 'Storage driver "%s" is not registered.', esc_html( $id ) ) );
		}

		return $this->drivers[ $id ];
	}

	/**
	 * Return the active storage driver configured in settings (falling back to 'local').
	 *
	 * @return StorageDriverInterface
	 *
	 * @throws StorageException When no driver is available.
	 */
	public function active(): StorageDriverInterface {
		$configured = (string) $this->settings->get( 'storage_driver', 'local' );
		if ( isset( $this->drivers[ $configured ] ) ) {
			return $this->drivers[ $configured ];
		}

		return $this->get( 'local' );
	}

	/**
	 * Return all registered drivers.
	 *
	 * @return array<string, StorageDriverInterface>
	 */
	public function all(): array {
		return $this->drivers;
	}
}
