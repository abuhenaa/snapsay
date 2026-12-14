<?php
/**
 * Abstract base ServiceProvider.
 *
 * @package Snapsay\Core
 */

declare(strict_types=1);

namespace Snapsay\Core;

use Snapsay\Contracts\ServiceProviderInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class ServiceProvider implements ServiceProviderInterface {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {}
}
