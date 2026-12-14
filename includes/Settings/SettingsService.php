<?php
/**
 * Settings persistence service backed by wp_options (autoloaded option).
 *
 * @package Snapsay\Settings
 */

declare(strict_types=1);

namespace Snapsay\Settings;

use Snapsay\Contracts\SettingsServiceInterface;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class SettingsService implements SettingsServiceInterface {

	public const OPTION_NAME = 'snapsay_settings';

	/**
	 * In-request memoized settings cache.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * Constructor.
	 *
	 * @param SettingsRegistry $registry Settings schema registry.
	 */
	public function __construct(
		private readonly SettingsRegistry $registry
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function all(): array {
		if ( null !== $this->cache ) {
			return $this->cache;
		}

		$stored = get_option( self::OPTION_NAME, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$this->cache = array_merge( $this->registry->defaults(), $stored );

		return $this->cache;
	}

	/**
	 * {@inheritdoc}
	 */
	public function get( string $key, mixed $default = null ): mixed {
		$all = $this->all();

		return array_key_exists( $key, $all ) ? $all[ $key ] : $default;
	}

	/**
	 * {@inheritdoc}
	 */
	public function update( array $values ): array {
		$sanitized = $this->registry->sanitize( $values );
		$merged    = array_merge( $this->all(), $sanitized );

		update_option( self::OPTION_NAME, $merged, true );
		$this->cache = $merged;

		return $merged;
	}
}
