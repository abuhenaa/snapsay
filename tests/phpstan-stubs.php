<?php
/**
 * Minimal WooCommerce stubs for PHPStan static analysis (keeps composer.json free of extra stub packages).
 *
 * @package Snapsay\Tests
 */

namespace {
	/**
	 * @param string $customer_email Customer email.
	 * @param int    $user_id        User ID.
	 * @param int    $product_id     Product ID.
	 * @return bool
	 */
	function wc_customer_bought_product( string $customer_email, int $user_id, int $product_id ): bool {
		return false;
	}

	/**
	 * @param string               $slug Category slug.
	 * @param array<string, mixed> $args Category args.
	 * @return mixed
	 */
	function wp_register_ability_category( string $slug, array $args ): mixed {
		return null;
	}

	/**
	 * @param string               $name Ability name.
	 * @param array<string, mixed> $args Ability definition.
	 * @return mixed
	 */
	function wp_register_ability( string $name, array $args ): mixed {
		return null;
	}

	class WP_CLI {
		/**
		 * @param string                 $name     Command name.
		 * @param callable|object|string $callable Handler.
		 * @param array<string, mixed>   $args     Optional args.
		 * @return bool
		 */
		public static function add_command( string $name, mixed $callable, array $args = array() ): bool {
			return true;
		}
		public static function log( string $message ): void {}
		public static function success( string $message ): void {}
	}
}

namespace Automattic\WooCommerce\Utilities {
	class FeaturesUtil {
		/**
		 * @param string $feature_id  Feature ID.
		 * @param string $plugin_file Plugin file.
		 * @param bool   $positive    Whether compatible.
		 * @return bool
		 */
		public static function declare_compatibility( string $feature_id, string $plugin_file, bool $positive = true ): bool {
			return true;
		}
	}
}
