<?php
/**
 * Base TestCase using Brain Monkey for isolated WordPress unit tests.
 *
 * @package Snapsay\Tests
 */

declare(strict_types=1);

namespace Snapsay\Tests;

use Brain\Monkey;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;

abstract class TestCase extends PHPUnitTestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\stubEscapeFunctions();
		Monkey\Functions\stubTranslationFunctions();
		Monkey\Functions\when( 'absint' )->alias( static fn( mixed $val ): int => abs( (int) $val ) );
		Monkey\Functions\when( 'wp_parse_url' )->alias( static fn( string $url, int $component = -1 ): mixed => parse_url( $url, $component ) );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}
}
