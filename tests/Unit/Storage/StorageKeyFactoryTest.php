<?php
/**
 * Unit tests for StorageKeyFactory path-traversal prevention.
 *
 * @package Snapsay\Tests\Unit\Storage
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Storage;

use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Storage\StorageKeyFactory;
use Snapsay\Tests\TestCase;

final class StorageKeyFactoryTest extends TestCase {

	public function test_generates_and_parses_canonical_key(): void {
		$factory = new StorageKeyFactory();
		$uuid    = 'c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab';

		$key = $factory->make( $uuid, 'original', 'jpg', '2026-12-14 10:00:00' );

		$this->assertSame( '2026/12/c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab/original.jpg', $key );
		$this->assertSame( '2026/12/c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab/', $factory->prefix_from_key( $key ) );
	}

	/**
	 * @dataProvider invalidKeyProvider
	 */
	public function test_rejects_malformed_or_traversal_keys( string $bad_key ): void {
		$factory = new StorageKeyFactory();

		$this->expectException( DomainValidationException::class );
		$factory->assert_valid_key( $bad_key );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function invalidKeyProvider(): array {
		return array(
			'dot_dot_traversal' => array( '2026/12/../../wp-config.php' ),
			'leading_slash'     => array( '/2026/12/c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab/original.jpg' ),
			'spaces_in_name'    => array( '2026/12/c4f1d2e3-7b8a-4e2f-9a1b-1234567890ab/my photo.jpg' ),
			'empty'             => array( '' ),
		);
	}
}
