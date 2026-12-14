<?php
/**
 * Plugin Name:       Snapsay - Photo, Video & Voice Comments and Reviews for WooCommerce
 * Plugin URI:        https://github.com/abuhenaa/snapsay
 * Description:       Add photo, voice, and video comments and WooCommerce product reviews with in-browser recording, chunked uploads, and hardened media moderation.
 * Version:           1.0.0
 * Requires at least: 6.7
 * Requires PHP:      8.1
 * Author:            Abu Hena
 * Author URI:        https://github.com/abuhenaa
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       snapsay
 * Domain Path:       /languages
 * WC requires at least: 9.0
 * WC tested up to:   9.6
 *
 * @package Snapsay
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SNAPSAY_VERSION', '1.0.0' );
define( 'SNAPSAY_FILE', __FILE__ );
define( 'SNAPSAY_DIR', plugin_dir_path( __FILE__ ) );
define( 'SNAPSAY_URL', plugin_dir_url( __FILE__ ) );
define( 'SNAPSAY_BASENAME', plugin_basename( __FILE__ ) );

// Load Strauss-prefixed vendor autoloader when present.
$snapsay_prefixed_autoload = SNAPSAY_DIR . 'vendor-prefixed/autoload.php';
if ( file_exists( $snapsay_prefixed_autoload ) ) {
	require_once $snapsay_prefixed_autoload;
}

// Load Composer autoloader.
$snapsay_autoload = SNAPSAY_DIR . 'vendor/autoload.php';
if ( file_exists( $snapsay_autoload ) ) {
	require_once $snapsay_autoload;
}

// Bootstrap bundled Action Scheduler early so its version resolver negotiates the newest copy.
$snapsay_action_scheduler = SNAPSAY_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
if ( file_exists( $snapsay_action_scheduler ) ) {
	require_once $snapsay_action_scheduler;
}

/**
 * Declare WooCommerce feature compatibility (HPOS & Cart/Checkout Blocks).
 * Registered at top-level because before_woocommerce_init fires before plugins_loaded:20.
 */
add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SNAPSAY_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SNAPSAY_FILE, true );
		}
	}
);

register_activation_hook(
	SNAPSAY_FILE,
	static function ( bool $network_wide = false ): void {
		if ( class_exists( \Snapsay\Core\Plugin::class ) ) {
			\Snapsay\Core\Plugin::activate( $network_wide );
		}
	}
);

register_deactivation_hook(
	SNAPSAY_FILE,
	static function ( bool $network_wide = false ): void {
		if ( class_exists( \Snapsay\Core\Plugin::class ) ) {
			\Snapsay\Core\Plugin::deactivate( $network_wide );
		}
	}
);

/**
 * Boot the Snapsay kernel after third-party addons register providers on plugins_loaded:10.
 */
add_action(
	'plugins_loaded',
	static function (): void {
		if ( class_exists( \Snapsay\Core\Plugin::class ) ) {
			\Snapsay\Core\Plugin::instance()->run();
		}
	},
	20
);
