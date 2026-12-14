<?php
/**
 * Context passed to MediaProcessorInterface::process().
 *
 * @package Snapsay\Processing\DTO
 */

declare(strict_types=1);

namespace Snapsay\Processing\DTO;

use Snapsay\Contracts\StorageDriverInterface;
use Snapsay\Storage\StorageKeyFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ProcessingContext {

	/**
	 * Constructor.
	 *
	 * @param StorageDriverInterface $storage     Storage driver holding the source media.
	 * @param StorageKeyFactory      $key_factory Canonical storage key factory.
	 * @param string                 $temp_dir    Writable temporary directory for scratch files.
	 */
	public function __construct(
		public readonly StorageDriverInterface $storage,
		public readonly StorageKeyFactory $key_factory,
		public readonly string $temp_dir
	) {}
}
