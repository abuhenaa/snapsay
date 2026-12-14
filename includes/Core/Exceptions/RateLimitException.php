<?php
/**
 * Rate limit exceeded exception (HTTP 429).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RateLimitException extends DomainValidationException {

	/**
	 * Seconds until caller may retry.
	 *
	 * @var int
	 */
	public readonly int $retry_after;

	/**
	 * Constructor.
	 *
	 * @param int    $retry_after Seconds until retry.
	 * @param string $message     Human-readable message.
	 */
	public function __construct( int $retry_after, string $message = 'Upload rate limit exceeded. Please try again later.' ) {
		$this->retry_after = max( 1, $retry_after );
		parent::__construct(
			'snapsay_rate_limited',
			$message,
			429,
			array( 'retry_after' => $this->retry_after )
		);
	}
}
