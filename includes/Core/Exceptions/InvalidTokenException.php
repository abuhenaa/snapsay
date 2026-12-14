<?php
/**
 * Expired, tampered, or mismatched token exception (HTTP 401/403).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class InvalidTokenException extends DomainValidationException {

	/**
	 * Constructor.
	 *
	 * @param string $error_code  Stable error code.
	 * @param string $message     Human-readable message.
	 * @param int    $http_status HTTP status code (401 or 403).
	 */
	public function __construct( string $error_code = 'snapsay_invalid_token', string $message = 'Invalid or expired token.', int $http_status = 403 ) {
		parent::__construct( $error_code, $message, $http_status );
	}
}
