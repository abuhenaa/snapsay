<?php
/**
 * Missing media or upload session exception (HTTP 404).
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MediaNotFoundException extends DomainValidationException {

	/**
	 * Constructor.
	 *
	 * @param string $message Human-readable message.
	 */
	public function __construct( string $message = 'Media item not found.' ) {
		parent::__construct( 'snapsay_not_found', $message, 404 );
	}
}
