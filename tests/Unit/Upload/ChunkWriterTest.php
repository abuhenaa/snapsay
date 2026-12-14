<?php
/**
 * Unit tests for flock-locked ChunkWriter (offset check, SHA-256, stale sweep).
 *
 * @package Snapsay\Tests\Unit\Upload
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Upload;

use Brain\Monkey\Functions;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Upload\ChunkWriter;
use Snapsay\Tests\TestCase;

final class ChunkWriterTest extends TestCase {

	private string $temp_root;

	protected function setUp(): void {
		parent::setUp();
		$this->temp_root = sys_get_temp_dir() . '/snapsay_chunks_' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->temp_root, 0777, true );

		$root = $this->temp_root;
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $root,
				'baseurl' => 'https://example.com/wp-content/uploads',
			)
		);
		Functions\when( 'get_option' )->justReturn( 'abcdef012345' );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( string $d ): bool => is_dir( $d ) || mkdir( $d, 0777, true ) );
		Functions\when( 'wp_delete_file' )->alias(
			static function ( string $f ): void {
				if ( is_file( $f ) ) {
					unlink( $f );
				}
			}
		);
	}

	protected function tearDown(): void {
		$this->remove_dir_recursive( $this->temp_root );
		parent::tearDown();
	}

	public function test_multi_chunk_append_offset_mismatch_and_checksum(): void {
		$writer = new ChunkWriter( new PrivateZoneGuard() );
		$key    = $writer->temp_key_for( 'a1b2c3d4-5e6f-4789-9abc-def012345678' );

		$size1 = $writer->append( $key, 0, 'HELLO', hash( 'sha256', 'HELLO' ) );
		$this->assertSame( 5, $size1 );

		// Wrong offset returns 409 with expected_offset=5.
		try {
			$writer->append( $key, 0, 'DUP' );
			$this->fail( 'Expected offset mismatch exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_offset_mismatch', $e->error_code );
			$this->assertSame( 409, $e->http_status );
			$this->assertSame( 5, $e->error_data['expected_offset'] );
		}

		// Bad SHA-256 rejected with 422 without advancing file size.
		try {
			$writer->append( $key, 5, 'WORLD', str_repeat( '0', 64 ) );
			$this->fail( 'Expected checksum mismatch exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_chunk_checksum_mismatch', $e->error_code );
			$this->assertSame( 422, $e->http_status );
		}

		$size2 = $writer->append( $key, 5, 'WORLD', hash( 'sha256', 'WORLD' ) );
		$this->assertSame( 10, $size2 );
		$this->assertSame( 'HELLOWORLD', file_get_contents( $writer->resolve_path( $key ) ) );
	}

	public function test_sweep_stale_parts_deletes_only_old_files(): void {
		$writer = new ChunkWriter( new PrivateZoneGuard() );
		$old    = $writer->temp_key_for( '11111111-1111-4111-8111-111111111111' );
		$fresh  = $writer->temp_key_for( '22222222-2222-4222-8222-222222222222' );

		$writer->append( $old, 0, 'old-data' );
		$writer->append( $fresh, 0, 'fresh-data' );

		$old_path   = $writer->resolve_path( $old );
		$fresh_path = $writer->resolve_path( $fresh );
		touch( $old_path, time() - 90000 );

		$deleted = $writer->sweep_stale_parts( 86400 );
		$this->assertSame( 1, $deleted );
		$this->assertFileDoesNotExist( $old_path );
		$this->assertFileExists( $fresh_path );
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
