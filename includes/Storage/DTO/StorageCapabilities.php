<?php
/**
 * Immutable capabilities value object for storage drivers.
 *
 * @package Snapsay\Storage\DTO
 */

declare(strict_types=1);

namespace Snapsay\Storage\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StorageCapabilities {

	/**
	 * Constructor.
	 *
	 * @param bool $zones             Supports Private/Public zones.
	 * @param bool $signed_urls       Supports driver-native signed URLs.
	 * @param bool $presigned_uploads Supports direct-to-cloud multipart uploads.
	 * @param bool $server_side_move  Supports server-side move_zone().
	 */
	public function __construct(
		public readonly bool $zones = true,
		public readonly bool $signed_urls = false,
		public readonly bool $presigned_uploads = false,
		public readonly bool $server_side_move = true
	) {}
}
