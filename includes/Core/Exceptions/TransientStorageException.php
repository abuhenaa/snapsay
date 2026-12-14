<?php
/**
 * Retryable storage failure exception (re-queued by Action Scheduler).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TransientStorageException extends StorageException {}
