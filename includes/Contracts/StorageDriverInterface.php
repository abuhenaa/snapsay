<?php
/**
 * Core storage driver contract (Local in Free; R2/S3/Bunny/Spaces/GCS in Pro).
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Core\Exceptions\StorageException;
use Snapsay\Storage\DTO\ByteRange;
use Snapsay\Storage\DTO\ReadStream;
use Snapsay\Storage\DTO\StorageCapabilities;
use Snapsay\Storage\DTO\StoredObject;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface StorageDriverInterface {

	/**
	 * Unique storage driver identifier (e.g., 'local', 'r2', 's3').
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Return immutable driver capability flags.
	 *
	 * @return StorageCapabilities
	 */
	public function capabilities(): StorageCapabilities;

	/**
	 * Store a local file at the specified relative key and zone.
	 *
	 * @param string $key        Relative storage key.
	 * @param Zone   $zone       Target storage zone.
	 * @param string $local_path Absolute path to source temp file.
	 * @param string $mime       Server-detected MIME type.
	 * @return StoredObject
	 *
	 * @throws StorageException On I/O or remote error.
	 */
	public function put_file( string $key, Zone $zone, string $local_path, string $mime ): StoredObject;

	/**
	 * Move an object between zones (idempotent: no-op if already in $to).
	 *
	 * @param string $key  Relative storage key.
	 * @param Zone   $from Source zone.
	 * @param Zone   $to   Destination zone.
	 * @return void
	 *
	 * @throws StorageException On I/O or remote error.
	 */
	public function move_zone( string $key, Zone $from, Zone $to ): void;

	/**
	 * Delete an object from a zone (idempotent: missing file is success).
	 *
	 * @param string $key  Relative storage key.
	 * @param Zone   $zone Storage zone.
	 * @return void
	 *
	 * @throws StorageException On I/O or remote error.
	 */
	public function delete( string $key, Zone $zone ): void;

	/**
	 * Delete all objects under a key prefix (e.g., '{yyyy}/{mm}/{uuid}/') in a zone.
	 *
	 * @param string $prefix Relative key prefix ending with '/'.
	 * @param Zone   $zone   Storage zone.
	 * @return void
	 *
	 * @throws StorageException On I/O or remote error.
	 */
	public function delete_prefix( string $prefix, Zone $zone ): void;

	/**
	 * Check whether an object exists in the given zone.
	 *
	 * @param string $key  Relative storage key.
	 * @param Zone   $zone Storage zone.
	 * @return bool
	 */
	public function exists( string $key, Zone $zone ): bool;

	/**
	 * Return the public CDN/HTTP URL for a Public-zone object, or null if unsupported.
	 *
	 * @param string $key Relative storage key.
	 * @return string|null
	 */
	public function public_url( string $key ): ?string;

	/**
	 * Open a readable stream for an object, optionally positioned at a ByteRange.
	 *
	 * @param string         $key   Relative storage key.
	 * @param Zone           $zone  Storage zone.
	 * @param ByteRange|null $range Optional byte range.
	 * @return ReadStream
	 *
	 * @throws StorageException When file is missing or unreadable.
	 */
	public function read_stream( string $key, Zone $zone, ?ByteRange $range = null ): ReadStream;
}
