<?php
/**
 * Unsupported optional driver/interface capability exception (HTTP 501).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class UnsupportedCapabilityException extends DomainValidationException {

	/**
	 * Constructor.
	 *
	 * @param string $message Human-readable message.
	 */
	public function __construct( string $message = 'Capability is not supported by the active driver.' ) {
		parent::__construct( 'snapsay_unsupported_capability', $message, 501 );
	}
}
