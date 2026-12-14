<?php
/**
 * Unit tests for LocalStorageDriver zone isolation, idempotency, and ByteRange streaming.
 *
 * @package Snapsay\Tests\Unit\Storage
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Storage;

use Brain\Monkey\Functions;
use Snapsay\Storage\DTO\ByteRange;
use Snapsay\Storage\Local\LocalStorageDriver;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Storage\Zone;
use Snapsay\Tests\TestCase;

final class LocalStorageDriverTest extends TestCase {

	private string $temp_root;

	protected function setUp(): void {
		parent::setUp();
		$this->temp_root = sys_get_temp_dir() . '/snapsay_test_' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_root, 0777, true );

		$root = $this->temp_root;
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $root,
				'baseurl' => 'https://example.com/wp-content/uploads',
			)
		);
		Functions\when( 'get_option' )->justReturn( 'abcdef012345' );
		Functions\when( 'wp_mkdir_p' )->alias(
			static function ( string $dir ): bool {
				return is_dir( $dir ) || mkdir( $dir, 0777, true );
			}
		);
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $file ): void {
				if ( file_exists( $file ) ) {
					unlink( $file );
				}
			}
		);
	}

	protected function tearDown(): void {
		$this->remove_dir_recursive( $this->temp_root );
		parent::tearDown();
	}

	public function test_put_move_range_stream_and_delete_prefix_are_idempotent(): void {
		$factory = new StorageKeyFactory();
		$driver  = new LocalStorageDriver( new PrivateZoneGuard(), $factory );
		$key     = $factory->make( 'c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab', 'original', 'jpg', '2026-12-14 00:00:00' );

		$src = $this->temp_root . '/upload.tmp';
		file_put_contents( $src, '0123456789ABCDEFGHIJ' );

		$stored = $driver->put_file( $key, Zone::Private, $src, 'image/jpeg' );
		$this->assertSame( 20, $stored->size_bytes );
		$this->assertFileExists( $src, 'put_file() must not delete caller source file.' );
		$this->assertTrue( $driver->exists( $key, Zone::Private ) );
		$this->assertFalse( $driver->exists( $key, Zone::Public ) );

		// Range stream reads exact inclusive slice [4..9] = '456789'.
		$stream = $driver->read_stream( $key, Zone::Private, new ByteRange( 4, 9 ) );
		$slice  = fread( $stream->resource, $stream->length );
		fclose( $stream->resource );
		$this->assertSame( '456789', $slice );
		$this->assertSame( 20, $stream->total_bytes );

		// Promote Private -> Public, then repeat (idempotent no-op).
		$driver->move_zone( $key, Zone::Private, Zone::Public );
		$driver->move_zone( $key, Zone::Private, Zone::Public );
		$this->assertFalse( $driver->exists( $key, Zone::Private ) );
		$this->assertTrue( $driver->exists( $key, Zone::Public ) );

		// Prefix delete cleans the UUID directory cleanly.
		$driver->delete_prefix( $factory->prefix_from_key( $key ), Zone::Public );
		$this->assertFalse( $driver->exists( $key, Zone::Public ) );
	}

	public function test_windows_mixed_case_drive_path_is_accepted(): void {
		if ( '\\' !== DIRECTORY_SEPARATOR ) {
			$this->markTestSkipped( 'Windows drive-case normalization test only applies on Windows.' );
		}

		// Flip the drive-letter case compared to realpath().
		$flipped_root = ctype_upper( $this->temp_root[0] )
			? strtolower( $this->temp_root[0] ) . substr( $this->temp_root, 1 )
			: strtoupper( $this->temp_root[0] ) . substr( $this->temp_root, 1 );

		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $flipped_root,
				'baseurl' => 'https://example.com/wp-content/uploads',
			)
		);

		$factory = new StorageKeyFactory();
		$driver  = new LocalStorageDriver( new PrivateZoneGuard(), $factory );
		$key     = $factory->make( 'd4f1d2e3-7b8a-4e2f-9a1b-1234567890ab', 'original', 'jpg', '2026-12-14 00:00:00' );

		$src = $this->temp_root . '/win-case.tmp';
		file_put_contents( $src, 'hello-windows' );

		$stored = $driver->put_file( $key, Zone::Private, $src, 'image/jpeg' );
		$this->assertSame( 13, $stored->size_bytes );
		$this->assertTrue( $driver->exists( $key, Zone::Private ) );
		$this->assertFileExists( $src );
	}

	private function remove_dir_recursive( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) ?: array() as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) ) {
				$this->remove_dir_recursive( $path );
			} else {
				unlink( $path );
			}
		}
		rmdir( $dir );
	}
}
