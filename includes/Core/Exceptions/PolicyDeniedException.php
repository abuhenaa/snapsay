<?php
/**
 * Upload policy or capability denial exception (HTTP 403).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PolicyDeniedException extends DomainValidationException {

	/**
	 * Constructor.
	 *
	 * @param string               $error_code Stable error code.
	 * @param string               $message    Human-readable message.
	 * @param array<string, mixed> $error_data Extra payload fields.
	 */
	public function __construct( string $error_code, string $message, array $error_data = array() ) {
		parent::__construct( $error_code, $message, 403, $error_data );
	}
}
