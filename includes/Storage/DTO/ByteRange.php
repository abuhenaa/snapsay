<?php
/**
 * Byte range value object for HTTP 206 Partial Content streaming.
 *
 * @package Snapsay\Storage\DTO
 */

declare(strict_types=1);

namespace Snapsay\Storage\DTO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ByteRange {

	/**
	 * Constructor.
	 *
	 * @param int $start Inclusive start byte offset.
	 * @param int $end   Inclusive end byte offset.
	 */
	public function __construct(
		public readonly int $start,
		public readonly int $end
	) {
		if ( $start < 0 || $end < $start ) {
			throw new \InvalidArgumentException( 'Invalid byte range.' );
		}
	}

	/**
	 * Total bytes in this inclusive range.
	 *
	 * @return int
	 */
	public function length(): int {
		return ( $this->end - $this->start ) + 1;
	}
}
