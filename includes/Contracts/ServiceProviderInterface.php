<?php
/**
 * Contract for Snapsay service providers.
 *
 * @package Snapsay\Contracts
 */

declare(strict_types=1);

namespace Snapsay\Contracts;

use Snapsay\Core\Container;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface ServiceProviderInterface {

	/**
	 * Register container bindings only (zero WordPress hooks).
	 *
	 * @param Container $container DI container.
	 * @return void
	 */
	public function register( Container $container ): void;

	/**
	 * Boot hooks, registrations, and integrations.
	 *
	 * @param Container $container DI container.
	 * @return void
	 */
	public function boot( Container $container ): void;
}
