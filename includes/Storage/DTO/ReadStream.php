<?php
/**
 * Read stream wrapper returned by StorageDriverInterface::read_stream().
 *
 * @package Snapsay\Storage\DTO
 */

declare(strict_types=1);

namespace Snapsay\Storage\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ReadStream {

	/**
	 * Open readable PHP stream resource.
	 *
	 * @var resource
	 */
	public readonly mixed $resource;

	/**
	 * Constructor.
	 *
	 * @param resource $resource    Open readable stream resource.
	 * @param int      $total_bytes Full object size in bytes.
	 * @param int      $length      Bytes to stream for this request/range.
	 */
	public function __construct(
		mixed $resource,
		public readonly int $total_bytes,
		public readonly int $length
	) {
		if ( ! is_resource( $resource ) ) {
			throw new \InvalidArgumentException( 'ReadStream requires a valid PHP resource.' );
		}
		$this->resource = $resource;
	}
}
