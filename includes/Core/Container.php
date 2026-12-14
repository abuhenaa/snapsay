<?php
/**
 * Minimal PSR-11 Dependency Injection container with circular dependency detection.
 *
 * @package Snapsay\Core
 */

declare(strict_types=1);

namespace Snapsay\Core;

use Psr\Container\ContainerInterface;
use Snapsay\Core\Exceptions\ServiceNotFoundException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Container implements ContainerInterface {

	/**
	 * Registered bindings.
	 *
	 * @var array<string, array{factory?: callable, shared?: bool, alias?: string}>
	 */
	private array $bindings = array();

	/**
	 * Cached singleton instances.
	 *
	 * @var array<string, mixed>
	 */
	private array $instances = array();

	/**
	 * Active resolution stack for circular dependency detection.
	 *
	 * @var array<string, bool>
	 */
	private array $resolving = array();

	/**
	 * Register a shared singleton binding.
	 *
	 * @param string   $key     Service identifier.
	 * @param callable $factory Factory accepting Container.
	 * @return void
	 */
	public function singleton( string $key, callable $factory ): void {
		$this->bindings[ $key ] = array(
			'factory' => $factory,
			'shared'  => true,
		);
		unset( $this->instances[ $key ] );
	}

	/**
	 * Register a transient (non-shared) factory binding.
	 *
	 * @param string   $key     Service identifier.
	 * @param callable $factory Factory accepting Container.
	 * @return void
	 */
	public function factory( string $key, callable $factory ): void {
		$this->bindings[ $key ] = array(
			'factory' => $factory,
			'shared'  => false,
		);
		unset( $this->instances[ $key ] );
	}

	/**
	 * Alias an interface key to a concrete binding key.
	 *
	 * @param string $abstract_id Interface or abstract identifier.
	 * @param string $concrete_id Concrete service identifier.
	 * @return void
	 */
	public function bind( string $abstract_id, string $concrete_id ): void {
		$this->bindings[ $abstract_id ] = array( 'alias' => $concrete_id );
	}

	/**
	 * Register a pre-built instance directly.
	 *
	 * @param string $key      Service identifier.
	 * @param object $instance Instance to store.
	 * @return void
	 */
	public function instance( string $key, object $instance ): void {
		$this->instances[ $key ] = $instance;
	}

	/**
	 * Resolve a service from the container.
	 *
	 * @param string $id Service identifier.
	 * @return mixed
	 *
	 * @throws ServiceNotFoundException When service is not bound.
	 * @throws \RuntimeException        When a circular dependency is detected.
	 */
	public function get( string $id ): mixed {
		if ( isset( $this->bindings[ $id ]['alias'] ) ) {
			return $this->get( $this->bindings[ $id ]['alias'] );
		}

		if ( array_key_exists( $id, $this->instances ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->bindings[ $id ]['factory'] ) ) {
			throw new ServiceNotFoundException( esc_html( $id ) );
		}

		if ( isset( $this->resolving[ $id ] ) ) {
			$chain = implode( ' -> ', array_keys( $this->resolving ) ) . ' -> ' . $id;
			throw new \RuntimeException( sprintf( 'Circular dependency detected: %s', esc_html( $chain ) ) );
		}

		$this->resolving[ $id ] = true;

		try {
			$binding  = $this->bindings[ $id ];
			$factory  = $binding['factory'];
			$instance = $factory( $this );
		} finally {
			unset( $this->resolving[ $id ] );
		}

		if ( ! empty( $binding['shared'] ) ) {
			$this->instances[ $id ] = $instance;
		}

		return $instance;
	}

	/**
	 * Check whether a service is registered.
	 *
	 * @param string $id Service identifier.
	 * @return bool
	 */
	public function has( string $id ): bool {
		return isset( $this->bindings[ $id ] ) || array_key_exists( $id, $this->instances );
	}

	/**
	 * Clear cached singleton instances (useful in tests).
	 *
	 * @return void
	 */
	public function reset(): void {
		$this->instances = array();
	}
}
