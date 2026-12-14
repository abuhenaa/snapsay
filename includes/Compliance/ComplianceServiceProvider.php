<?php
/**
 * Service provider for Capabilities and Compliance.
 *
 * @package Snapsay\Compliance
 */

declare(strict_types=1);

namespace Snapsay\Compliance;

use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\ServiceProvider;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class ComplianceServiceProvider extends ServiceProvider {

	/**
	 * {@inheritdoc}
	 */
	public function register( Container $container ): void {
		$container->singleton( CapabilityManager::class, static fn(): CapabilityManager => new CapabilityManager() );
	}

	/**
	 * {@inheritdoc}
	 */
	public function boot( Container $container ): void {
		add_action(
			Hooks::PLUGIN_ACTIVATE,
			static function () use ( $container ): void {
				/** @var CapabilityManager $caps */
				$caps = $container->get( CapabilityManager::class );
				$caps->grant_defaults();
			}
		);
	}
}
