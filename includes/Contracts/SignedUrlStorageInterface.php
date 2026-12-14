<?php
/**
 * Optional ISP interface for storage drivers that natively sign temporary download URLs.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface SignedUrlStorageInterface {

	/**
	 * Generate a temporary signed URL directly from the storage backend.
	 *
	 * @param string $key         Relative storage key.
	 * @param Zone   $zone        Storage zone.
	 * @param int    $ttl_seconds Expiry TTL in seconds.
	 * @return string
	 */
	public function signed_url( string $key, Zone $zone, int $ttl_seconds ): string;
}
