<?php
/**
 * Local filesystem storage driver with two-zone isolation and path-traversal guards.
 *
 * @package Snapsay\Storage\Local
 */

declare(strict_types=1);

namespace Snapsay\Storage\Local;

use Snapsay\Contracts\StorageDriverInterface;
use Snapsay\Core\Exceptions\StorageException;
use Snapsay\Storage\DTO\ByteRange;
use Snapsay\Storage\DTO\ReadStream;
use Snapsay\Storage\DTO\StorageCapabilities;
use Snapsay\Storage\DTO\StoredObject;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LocalStorageDriver implements StorageDriverInterface {

	private const MIN_FREE_DISK_BYTES = 209715200; // 200 MB safety headroom.

	/**
	 * Constructor.
	 *
	 * @param PrivateZoneGuard  $guard       Local zone directory guard.
	 * @param StorageKeyFactory $key_factory Key validator.
	 */
	public function __construct(
		private readonly PrivateZoneGuard $guard,
		private readonly StorageKeyFactory $key_factory
	) {}

	/**
	 * {@inheritdoc}
	 */
	public function id(): string {
		return 'local';
	}

	/**
	 * {@inheritdoc}
	 */
	public function capabilities(): StorageCapabilities {
		return new StorageCapabilities(
			zones: true,
			signed_urls: false,
			presigned_uploads: false,
			server_side_move: true
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function put_file( string $key, Zone $zone, string $local_path, string $mime ): StoredObject {
		$this->key_factory->assert_valid_key( $key );

		if ( ! is_file( $local_path ) || ! is_readable( $local_path ) ) {
			throw new StorageException( 'Source file does not exist or is unreadable.' );
		}

		$size = filesize( $local_path );
		if ( false === $size ) {
			throw new StorageException( 'Could not determine source file size.' );
		}

		$zone_root = $this->guard->ensure_zone_hardened( $zone );
		$this->assert_disk_headroom( $zone_root, $size );

		$target_path = $this->resolve_safe_path( $zone_root, $key );
		$target_dir  = dirname( $target_path );
		if ( ! is_dir( $target_dir ) && ! wp_mkdir_p( $target_dir ) ) {
			throw new StorageException( 'Failed to create storage directory.' );
		}

		$this->write_silence_index( $target_dir );

		$tmp_target = $target_path . '.tmp.' . bin2hex( random_bytes( 4 ) );
		if ( ! @copy( $local_path, $tmp_target ) ) {
			throw new StorageException( 'Failed to copy file into local storage.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $tmp_target, $target_path ) ) {
			if ( is_file( $tmp_target ) ) {
				wp_delete_file( $tmp_target );
			}
			throw new StorageException( 'Failed to finalize file in local storage.' );
		}

		return new StoredObject(
			driver: $this->id(),
			zone: $zone,
			key: $key,
			size_bytes: $size
		);
	}

	/**
	 * {@inheritdoc}
	 */
	public function move_zone( string $key, Zone $from, Zone $to ): void {
		$this->key_factory->assert_valid_key( $key );

		if ( $from === $to ) {
			return;
		}

		$from_root = $this->guard->zone_dir( $from );
		$to_root   = $this->guard->ensure_zone_hardened( $to );

		$src = $this->resolve_safe_path( $from_root, $key );
		$dst = $this->resolve_safe_path( $to_root, $key );

		// Idempotent: if already in destination and missing from source, treat as success.
		if ( ! is_file( $src ) ) {
			if ( is_file( $dst ) ) {
				return;
			}
			throw new StorageException(
				sprintf(
					'Cannot move missing object "%s" from %s to %s.',
					esc_html( $key ),
					esc_html( $from->value ),
					esc_html( $to->value )
				)
			);
		}

		$dst_dir = dirname( $dst );
		if ( ! is_dir( $dst_dir ) && ! wp_mkdir_p( $dst_dir ) ) {
			throw new StorageException( 'Failed to create destination zone directory.' );
		}

		$this->write_silence_index( $dst_dir );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		if ( ! @rename( $src, $dst ) ) {
			if ( ! @copy( $src, $dst ) ) {
				throw new StorageException( 'Failed to copy object across local zones.' );
			}
			wp_delete_file( $src );
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete( string $key, Zone $zone ): void {
		$this->key_factory->assert_valid_key( $key );

		$zone_root = $this->guard->zone_dir( $zone );
		$path      = $this->resolve_safe_path( $zone_root, $key );

		if ( is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * {@inheritdoc}
	 */
	public function delete_prefix( string $prefix, Zone $zone ): void {
		$this->key_factory->assert_valid_prefix( $prefix );

		$zone_root  = $this->guard->zone_dir( $zone );
		$target_dir = $this->resolve_safe_path( $zone_root, rtrim( $prefix, '/' ) );

		if ( ! is_dir( $target_dir ) ) {
			return;
		}

		$entries = scandir( $target_dir );
		if ( is_array( $entries ) ) {
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$file = $target_dir . DIRECTORY_SEPARATOR . $entry;
				if ( is_file( $file ) ) {
					wp_delete_file( $file );
				}
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
		@rmdir( $target_dir );
	}

	/**
	 * {@inheritdoc}
	 */
	public function exists( string $key, Zone $zone ): bool {
		$this->key_factory->assert_valid_key( $key );

		$zone_root = $this->guard->zone_dir( $zone );
		$path      = $this->resolve_safe_path( $zone_root, $key );

		return is_file( $path );
	}

	/**
	 * {@inheritdoc}
	 */
	public function public_url( string $key ): ?string {
		$this->key_factory->assert_valid_key( $key );

		return $this->guard->public_base_url() . '/' . ltrim( $key, '/' );
	}

	/**
	 * {@inheritdoc}
	 */
	public function read_stream( string $key, Zone $zone, ?ByteRange $range = null ): ReadStream {
		$this->key_factory->assert_valid_key( $key );

		$zone_root = $this->guard->zone_dir( $zone );
		$path      = $this->resolve_safe_path( $zone_root, $key );

		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			throw new StorageException( 'Requested media file is missing or unreadable.' );
		}

		$total_bytes = filesize( $path );
		if ( false === $total_bytes ) {
			throw new StorageException( 'Failed to stat media file.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		$fp = @fopen( $path, 'rb' );
		if ( false === $fp ) {
			throw new StorageException( 'Failed to open media file for reading.' );
		}

		$length = $total_bytes;
		if ( null !== $range ) {
			if ( $range->start >= $total_bytes || $range->end >= $total_bytes ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				fclose( $fp );
				throw new StorageException( 'Requested byte range is out of bounds.' );
			}
			fseek( $fp, $range->start );
			$length = $range->length();
		}

		return new ReadStream( $fp, $total_bytes, $length );
	}

	/**
	 * Resolve a relative key inside $zone_root and assert it cannot escape the root.
	 *
	 * @param string $zone_root Zone root directory.
	 * @param string $relative  Validated relative key or prefix.
	 * @return string
	 *
	 * @throws StorageException On detected path escape.
	 */
	private function resolve_safe_path( string $zone_root, string $relative ): string {
		$normalized_root = rtrim( str_replace( '\\', '/', $zone_root ), '/' );
		$candidate       = $normalized_root . '/' . ltrim( str_replace( '\\', '/', $relative ), '/' );
		$is_windows      = '\\' === DIRECTORY_SEPARATOR;

		$cmp_root      = $is_windows ? strtolower( $normalized_root . '/' ) : $normalized_root . '/';
		$cmp_candidate = $is_windows ? strtolower( $candidate ) : $candidate;

		if ( str_contains( $candidate, '..' ) || ! str_starts_with( $cmp_candidate, $cmp_root ) ) {
			throw new StorageException( 'Storage path escaped zone boundary.' );
		}

		$real_root = realpath( $zone_root );
		$real_file = realpath( $candidate );
		if ( false !== $real_root && false !== $real_file ) {
			$norm_real_root = rtrim( str_replace( '\\', '/', $real_root ), '/' ) . '/';
			$norm_real_file = str_replace( '\\', '/', $real_file );
			if ( $is_windows ) {
				$norm_real_root = strtolower( $norm_real_root );
				$norm_real_file = strtolower( $norm_real_file );
			}
			if ( ! str_starts_with( $norm_real_file, $norm_real_root ) ) {
				throw new StorageException( 'Resolved storage path escaped zone root.' );
			}
		}

		return $candidate;
	}

	/**
	 * Verify sufficient free disk space remains before writing.
	 *
	 * @param string $dir         Target directory.
	 * @param int    $write_bytes Bytes about to be written.
	 * @return void
	 *
	 * @throws StorageException When free disk would drop below safety headroom.
	 */
	private function assert_disk_headroom( string $dir, int $write_bytes ): void {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return;
		}

		$free = @disk_free_space( $dir );
		if ( false === $free ) {
			return;
		}

		if ( ( $free - $write_bytes ) < self::MIN_FREE_DISK_BYTES ) {
			throw new StorageException( 'Server disk space is too low to accept uploads.' );
		}
	}

	/**
	 * Drop an index.php silence file inside a newly created directory.
	 *
	 * @param string $dir Directory path.
	 * @return void
	 */
	private function write_silence_index( string $dir ): void {
		$index = $dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}
}
