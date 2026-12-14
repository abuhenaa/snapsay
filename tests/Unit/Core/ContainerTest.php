<?php
/**
 * Unit tests for Snapsay DI Container.
 *
 * @package Snapsay\Tests\Unit\Core
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Core;

use Snapsay\Core\Container;
use Snapsay\Core\Exceptions\ServiceNotFoundException;
use Snapsay\Tests\TestCase;

final class ContainerTest extends TestCase {

	public function test_singleton_and_factory_bindings(): void {
		$container = new Container();
		$container->singleton( 'shared', static fn(): \stdClass => new \stdClass() );
		$container->factory( 'transient', static fn(): \stdClass => new \stdClass() );

		$this->assertSame( $container->get( 'shared' ), $container->get( 'shared' ) );
		$this->assertNotSame( $container->get( 'transient' ), $container->get( 'transient' ) );
	}

	public function test_alias_binding_resolves_concrete(): void {
		$container = new Container();
		$container->singleton( 'concrete', static fn(): \stdClass => (object) array( 'ok' => true ) );
		$container->bind( 'iface', 'concrete' );

		$this->assertSame( $container->get( 'concrete' ), $container->get( 'iface' ) );
	}

	public function test_missing_service_throws_psr11_not_found(): void {
		$container = new Container();

		$this->expectException( ServiceNotFoundException::class );
		$container->get( 'nonexistent' );
	}

	public function test_circular_dependency_throws_runtime_exception(): void {
		$container = new Container();
		$container->singleton( 'a', static fn( Container $c ): mixed => $c->get( 'b' ) );
		$container->singleton( 'b', static fn( Container $c ): mixed => $c->get( 'a' ) );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'Circular dependency' );
		$container->get( 'a' );
	}
}
