<?php
/**
 * WooCommerce HPOS and Cart/Checkout Blocks feature compatibility declaration.
 *
 * @package Snapsay\WooCommerce
 */

declare(strict_types=1);

namespace Snapsay\WooCommerce;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class FeatureCompatibility {

	/**
	 * Declare compatibility with WooCommerce HPOS and Cart/Checkout Blocks.
	 *
	 * Called from top-level before_woocommerce_init in snapsay.php.
	 *
	 * @param string $plugin_file Absolute path to main plugin file.
	 * @return void
	 */
	public static function declare_all( string $plugin_file ): void {
		if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', $plugin_file, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', $plugin_file, true );
	}
}
