<?php
/**
 * Unit tests for SiteHealthChecks (active Private Zone loopback probe + cleanup).
 *
 * @package Snapsay\Tests\Unit\Health
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Health;

use Brain\Monkey\Functions;
use Snapsay\Health\SiteHealthChecks;
use Snapsay\Storage\Local\PrivateZoneGuard;
use Snapsay\Upload\UploadService;
use Snapsay\Tests\TestCase;

final class SiteHealthChecksTest extends TestCase {

	private string $temp_root;

	protected function setUp(): void {
		parent::setUp();
		$this->temp_root = sys_get_temp_dir() . '/snapsay_health_' . bin2hex( random_bytes( 6 ) );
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
		Functions\when( 'is_wp_error' )->alias( static fn( mixed $v ): bool => $v instanceof \WP_Error );
	}

	protected function tearDown(): void {
		$private_dir = $this->temp_root . '/snapsay-private-abcdef012345';
		if ( is_dir( $private_dir ) ) {
			$entries = scandir( $private_dir ) ?: array();
			foreach ( $entries as $entry ) {
				if ( '.' === $entry || '..' === $entry ) {
					continue;
				}
				$path = $private_dir . '/' . $entry;
				if ( is_file( $path ) ) {
					unlink( $path );
				}
			}
			rmdir( $private_dir );
		}
		if ( is_dir( $this->temp_root ) ) {
			rmdir( $this->temp_root );
		}
		parent::tearDown();
	}

	public function test_private_zone_probe_flags_critical_on_http_200_and_cleans_up_probe_file(): void {
		Functions\when( 'wp_remote_get' )->justReturn( array( 'response' => array( 'code' => 200 ) ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 200 );

		$uploads = $this->createMock( UploadService::class );
		$checks  = new SiteHealthChecks( new PrivateZoneGuard(), $uploads );

		$result = $checks->check_private_zone();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'location ^~ /wp-content/uploads/snapsay-private-abcdef012345/', $result['remediation'] );

		// Probe file must be cleaned up immediately.
		$probes = glob( $this->temp_root . '/snapsay-private-abcdef012345/probe-*.txt' ) ?: array();
		$this->assertSame( array(), $probes );
	}

	public function test_private_zone_probe_passes_on_http_403(): void {
		Functions\when( 'wp_remote_get' )->justReturn( array( 'response' => array( 'code' => 403 ) ) );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( 403 );

		$uploads = $this->createMock( UploadService::class );
		$checks  = new SiteHealthChecks( new PrivateZoneGuard(), $uploads );

		$result = $checks->check_private_zone();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( '', $result['remediation'] );
	}
}
