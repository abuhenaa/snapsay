<?php
/**
 * Safe storage key generator and strict path-traversal validator.
 *
 * @package Snapsay\Storage
 */

declare(strict_types=1);

namespace Snapsay\Storage;

use Snapsay\Core\Exceptions\DomainValidationException;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class StorageKeyFactory {

	private const KEY_PATTERN    = '/^[0-9]{4}\/[0-9]{2}\/[a-f0-9-]{36}\/[a-z0-9_]+\.[a-z0-9]{2,6}$/';
	private const PREFIX_PATTERN = '/^[0-9]{4}\/[0-9]{2}\/[a-f0-9-]{36}\/$/';

	/**
	 * Build a canonical relative storage key: {yyyy}/{mm}/{uuid}/{name}.{ext}.
	 *
	 * @param string      $uuid     Public UUID v4.
	 * @param string      $name     'original' or variant key (e.g., 'thumb_sm').
	 * @param string      $ext      Canonical lowercase file extension.
	 * @param string|null $utc_date Optional UTC datetime ('Y-m-d H:i:s'); defaults to now.
	 * @return string
	 */
	public function make( string $uuid, string $name, string $ext, ?string $utc_date = null ): string {
		$ts  = null !== $utc_date ? strtotime( $utc_date . ' UTC' ) : time();
		$ts  = false !== $ts ? $ts : time();
		$key = sprintf(
			'%s/%s/%s/%s.%s',
			gmdate( 'Y', $ts ),
			gmdate( 'm', $ts ),
			strtolower( $uuid ),
			strtolower( $name ),
			strtolower( ltrim( $ext, '.' ) )
		);

		$this->assert_valid_key( $key );

		return $key;
	}

	/**
	 * Extract the UUID directory prefix '{yyyy}/{mm}/{uuid}/' from a valid key.
	 *
	 * @param string $key Valid storage key.
	 * @return string
	 */
	public function prefix_from_key( string $key ): string {
		$this->assert_valid_key( $key );

		$pos = strrpos( $key, '/' );
		return false !== $pos ? substr( $key, 0, $pos + 1 ) : $key;
	}

	/**
	 * Assert a relative storage key matches the strict allowlist pattern (blocks traversal).
	 *
	 * @param string $key Candidate relative storage key.
	 * @return void
	 *
	 * @throws DomainValidationException When key is malformed or contains traversal.
	 */
	public function assert_valid_key( string $key ): void {
		if ( str_contains( $key, '..' ) || 1 !== preg_match( self::KEY_PATTERN, $key ) ) {
			throw new DomainValidationException( 'snapsay_invalid_storage_key', 'Invalid storage key format.', 400 );
		}
	}

	/**
	 * Assert a key prefix matches '{yyyy}/{mm}/{uuid}/'.
	 *
	 * @param string $prefix Candidate prefix.
	 * @return void
	 *
	 * @throws DomainValidationException When prefix is malformed.
	 */
	public function assert_valid_prefix( string $prefix ): void {
		if ( str_contains( $prefix, '..' ) || 1 !== preg_match( self::PREFIX_PATTERN, $prefix ) ) {
			throw new DomainValidationException( 'snapsay_invalid_storage_prefix', 'Invalid storage prefix format.', 400 );
		}
	}
}
