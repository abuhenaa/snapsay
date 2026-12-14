<?php
/**
 * Storage infrastructure failure exception (separate root from \RuntimeException).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class StorageException extends \Exception {}
