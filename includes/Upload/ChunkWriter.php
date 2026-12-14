<?php
/**
 * Exclusive-locked resumable chunk file writer inside the hardened private tmp/ directory.
 *
 * @package Snapsay\Upload
 */

declare(strict_types=1);

namespace Snapsay\Upload;

use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Exceptions\StorageException;
use Snapsay\Storage\Local\PrivateZoneGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ChunkWriter {

	private const TEMP_KEY_PATTERN = '/^tmp\/[a-f0-9-]{36}\.part$/';

	/**
	 * Constructor.
	 *
	 * @param PrivateZoneGuard $guard Private zone directory resolver.
	 */
	public function __construct(
		private readonly PrivateZoneGuard $guard
	) {}

	/**
	 * Build a canonical relative temp_key for a session UUID.
	 *
	 * @param string $session_uuid Session UUID v4.
	 * @return string
	 */
	public function temp_key_for( string $session_uuid ): string {
		$key = 'tmp/' . strtolower( $session_uuid ) . '.part';
		$this->assert_valid_temp_key( $key );

		return $key;
	}

	/**
	 * Resolve a validated temp_key to an absolute path inside the hardened private tmp/ folder.
	 *
	 * @param string $temp_key Relative key ('tmp/{uuid}.part').
	 * @return string
	 */
	public function resolve_path( string $temp_key ): string {
		$this->assert_valid_temp_key( $temp_key );

		$tmp_dir = $this->guard->ensure_temp_dir();
		return $tmp_dir . '/' . basename( $temp_key );
	}

	/**
	 * Append a binary chunk atomically under an exclusive flock() lock.
	 *
	 * Verifies file size === $expected_offset and optional SHA-256 checksum before writing.
	 *
	 * @param string      $temp_key        Relative temp key.
	 * @param int         $expected_offset Expected current byte offset.
	 * @param string      $data            Raw binary chunk bytes.
	 * @param string|null $expected_sha256 Optional lowercase/uppercase hex SHA-256 of $data.
	 * @return int New total file size in bytes.
	 *
	 * @throws DomainValidationException On offset mismatch (409) or checksum mismatch (422).
	 * @throws StorageException          On filesystem I/O failure (502).
	 */
	public function append(
		string $temp_key,
		int $expected_offset,
		string $data,
		?string $expected_sha256 = null
	): int {
		$len = strlen( $data );
		if ( $len <= 0 ) {
			throw new DomainValidationException( 'snapsay_empty_chunk', esc_html__( 'Chunk payload cannot be empty.', 'snapsay' ), 400 );
		}

		if ( null !== $expected_sha256 && '' !== $expected_sha256 ) {
			$actual = hash( 'sha256', $data );
			if ( ! hash_equals( strtolower( trim( $expected_sha256 ) ), $actual ) ) {
				throw new DomainValidationException( 'snapsay_chunk_checksum_mismatch', esc_html__( 'Chunk checksum verification failed.', 'snapsay' ), 422 );
			}
		}

		$path = $this->resolve_path( $temp_key );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $path, 'c+b' );
		if ( false === $fp ) {
			throw new StorageException( 'Failed to open temporary chunk file for writing.' );
		}

		try {
			if ( ! flock( $fp, LOCK_EX ) ) {
				throw new StorageException( 'Failed to lock temporary chunk file.' );
			}

			$stat = fstat( $fp );
			if ( false === $stat ) {
				throw new StorageException( 'Failed to inspect temporary chunk file size.' );
			}

			$current_size = (int) $stat['size'];
			if ( $current_size !== $expected_offset ) {
				throw new DomainValidationException(
					'snapsay_offset_mismatch',
					esc_html__( 'Upload offset does not match server progress.', 'snapsay' ),
					409,
					array( 'expected_offset' => absint( $current_size ) )
				);
			}

			if ( 0 !== fseek( $fp, $current_size ) ) {
				throw new StorageException( 'Failed to seek temporary chunk file.' );
			}

			$written = 0;
			while ( $written < $len ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				$bytes = fwrite( $fp, substr( $data, $written ) );
				if ( false === $bytes || 0 === $bytes ) {
					throw new StorageException( 'Failed to write chunk bytes to temporary file.' );
				}
				$written += $bytes;
			}

			fflush( $fp );

			return $current_size + $written;
		} finally {
			flock( $fp, LOCK_UN );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			fclose( $fp );
		}
	}

	/**
	 * Delete a temporary .part file if present.
	 *
	 * @param string $temp_key Relative temp key.
	 * @return void
	 */
	public function delete( string $temp_key ): void {
		if ( 1 !== preg_match( self::TEMP_KEY_PATTERN, $temp_key ) ) {
			return;
		}

		$path = $this->guard->zone_dir( \Snapsay\Storage\Zone::Private ) . '/' . $temp_key;
		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Delete stale .part files older than $max_age_seconds from private tmp/.
	 *
	 * @param int $max_age_seconds Maximum file age in seconds (default 24h).
	 * @return int Number of deleted stale files.
	 */
	public function sweep_stale_parts( int $max_age_seconds = 86400 ): int {
		$tmp_dir = $this->guard->zone_dir( \Snapsay\Storage\Zone::Private ) . '/tmp';
		if ( ! is_dir( $tmp_dir ) ) {
			return 0;
		}

		$cutoff  = time() - max( 60, $max_age_seconds );
		$deleted = 0;
		$entries = scandir( $tmp_dir );
		if ( ! is_array( $entries ) ) {
			return 0;
		}

		foreach ( $entries as $entry ) {
			if ( ! str_ends_with( $entry, '.part' ) ) {
				continue;
			}

			$full_path = $tmp_dir . '/' . $entry;
			if ( ! is_file( $full_path ) ) {
				continue;
			}

			$mtime = @filemtime( $full_path );
			if ( false !== $mtime && $mtime < $cutoff ) {
				wp_delete_file( $full_path );
				++$deleted;
			}
		}

		return $deleted;
	}

	/**
	 * Assert temp_key matches strict tmp/{uuid}.part format.
	 *
	 * @param string $temp_key Candidate key.
	 * @return void
	 *
	 * @throws DomainValidationException On malformed key.
	 */
	private function assert_valid_temp_key( string $temp_key ): void {
		if ( str_contains( $temp_key, '..' ) || 1 !== preg_match( self::TEMP_KEY_PATTERN, $temp_key ) ) {
			throw new DomainValidationException( 'snapsay_invalid_temp_key', 'Invalid upload temporary file key.', 400 );
		}
	}
}
