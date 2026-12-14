<?php
/**
 * PHPStan bootstrap defining plugin constants for static analysis.
 *
 * @package Snapsay\Tests
 */

declare(strict_types=1);

if ( ! defined( 'WPINC' ) ) {
	define( 'WPINC', 'wp-includes' );
}
if ( ! defined( 'SNAPSAY_VERSION' ) ) {
	define( 'SNAPSAY_VERSION', '1.0.0' );
}
if ( ! defined( 'SNAPSAY_FILE' ) ) {
	define( 'SNAPSAY_FILE', dirname( __DIR__ ) . '/snapsay.php' );
}
if ( ! defined( 'SNAPSAY_DIR' ) ) {
	define( 'SNAPSAY_DIR', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'SNAPSAY_URL' ) ) {
	define( 'SNAPSAY_URL', 'https://example.com/wp-content/plugins/snapsay/' );
}
if ( ! defined( 'SNAPSAY_BASENAME' ) ) {
	define( 'SNAPSAY_BASENAME', 'snapsay/snapsay.php' );
}
