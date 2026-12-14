<?php
/**
 * Unit tests for Snapsay Plugin kernel lifecycle.
 *
 * @package Snapsay\Tests\Unit\Core
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Core;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Snapsay\Core\Container;
use Snapsay\Core\Hooks;
use Snapsay\Core\Plugin;
use Snapsay\Core\ServiceProvider;
use Snapsay\Tests\TestCase;

final class PluginTest extends TestCase {

	protected function tearDown(): void {
		Plugin::reset();
		parent::tearDown();
	}

	public function test_singleton_boots_idempotently_with_empty_providers(): void {
		Filters\expectApplied( Hooks::SERVICE_PROVIDERS )->once()->andReturn( array() );

		$plugin = Plugin::instance();

		$this->assertFalse( $plugin->is_booted() );
		$plugin->run();
		$this->assertTrue( $plugin->is_booted() );

		// Second call is a no-op.
		$plugin->run();
		$this->assertSame( $plugin, Plugin::instance() );
	}

	public function test_activate_boots_providers_before_firing_activate_hook(): void {
		$provider = new class() extends ServiceProvider {
			public static bool $booted = false;

			public function register( Container $container ): void {}

			public function boot( Container $container ): void {
				self::$booted = true;
				add_action( Hooks::PLUGIN_ACTIVATE, static function (): void {} );
			}
		};

		Filters\expectApplied( Hooks::SERVICE_PROVIDERS )->once()->andReturn( array( get_class( $provider ) ) );
		Functions\when( 'is_multisite' )->justReturn( false );
		Actions\expectAdded( Hooks::PLUGIN_ACTIVATE )->once();
		Actions\expectDone( Hooks::PLUGIN_ACTIVATE )->once()->with( false );
		Actions\expectDone( Hooks::PLUGIN_DEACTIVATE )->once()->with( false );

		Plugin::activate( false );
		Plugin::deactivate( false );

		$this->assertTrue( $provider::$booted );
		$this->assertTrue( Plugin::instance()->is_booted() );
	}
}
