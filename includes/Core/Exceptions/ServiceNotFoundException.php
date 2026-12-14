<?php
/**
 * PSR-11 missing service binding exception.
 *
 * @package Snapsay\Core\Exceptions
 */

declare(strict_types=1);

namespace Snapsay\Core\Exceptions;

use Psr\Container\NotFoundExceptionInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ServiceNotFoundException extends \Exception implements NotFoundExceptionInterface {

	/**
	 * Constructor.
	 *
	 * @param string $service_id Missing service identifier.
	 */
	public function __construct( string $service_id ) {
		parent::__construct( sprintf( 'Service "%s" is not registered in the Snapsay container.', $service_id ) );
	}
}
