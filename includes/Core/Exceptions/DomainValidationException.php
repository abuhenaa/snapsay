<?php
/**
 * Domain/client validation exception (maps to HTTP 400/422).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DomainValidationException extends \RuntimeException {

	/**
	 * Machine-readable error code (snapsay_*).
	 *
	 * @var string
	 */
	public readonly string $error_code;

	/**
	 * HTTP status code.
	 *
	 * @var int
	 */
	public readonly int $http_status;

	/**
	 * Additional structured error data.
	 *
	 * @var array<string, mixed>
	 */
	public readonly array $error_data;

	/**
	 * Constructor.
	 *
	 * @param string               $error_code  Stable error code.
	 * @param string               $message     Human-readable message.
	 * @param int                  $http_status HTTP status code (default 422).
	 * @param array<string, mixed> $error_data  Extra payload fields.
	 */
	public function __construct(
		string $error_code,
		string $message,
		int $http_status = 422,
		array $error_data = array()
	) {
		parent::__construct( $message );
		$this->error_code  = $error_code;
		$this->http_status = $http_status;
		$this->error_data  = $error_data;
	}
}
