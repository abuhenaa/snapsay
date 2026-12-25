<?php
/**
 * Registry of attachable types (comment in Free; addons register their own).
 *
 * @package Snapsay\Attachable
 */

declare(strict_types=1);

namespace Snapsay\Attachable;

use Snapsay\Contracts\AttachableInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AttachableRegistry {

	/**
	 * Registered attachables keyed by type.
	 *
	 * @var array<string, AttachableInterface>
	 */
	private array $attachables = array();

	/**
	 * Register an attachable implementation.
	 *
	 * @param AttachableInterface $attachable Attachable instance.
	 * @return void
	 */
	public function register( AttachableInterface $attachable ): void {
		$this->attachables[ $attachable->type() ] = $attachable;
	}

	/**
	 * Find an attachable by type.
	 *
	 * @param string $type Attachable type.
	 * @return AttachableInterface|null
	 */
	public function find( string $type ): ?AttachableInterface {
		return $this->attachables[ $type ] ?? null;
	}

	/**
	 * Return all registered attachables.
	 *
	 * @return array<string, AttachableInterface>
	 */
	public function all(): array {
		return $this->attachables;
	}
}
