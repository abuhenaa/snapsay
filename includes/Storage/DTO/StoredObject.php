<?php
/**
 * Result DTO returned when a file is stored by a StorageDriverInterface.
 *
 * @package Snapsay\Storage\DTO
 */

declare(strict_types=1);

namespace Snapsay\Storage\DTO;

use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StoredObject {

	/**
	 * Constructor.
	 *
	 * @param string $driver     Storage driver ID.
	 * @param Zone   $zone       Actual storage zone.
	 * @param string $key        Relative storage key.
	 * @param int    $size_bytes Stored byte length.
	 */
	public function __construct(
		public readonly string $driver,
		public readonly Zone $zone,
		public readonly string $key,
		public readonly int $size_bytes
	) {}
}
