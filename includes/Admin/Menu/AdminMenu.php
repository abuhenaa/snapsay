<?php
/**
 * Registers the single top-level Snapsay WP Admin menu and React SPA mount container.
 *
 * @package Snapsay\Admin\Menu
 */

declare(strict_types=1);

namespace Snapsay\Admin\Menu;

use Snapsay\Compliance\CapabilityManager;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminMenu {

	public const MENU_SLUG = 'snapsay';

	/**
	 * Hook suffix of the registered top-level admin page.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Register WordPress admin_menu hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'register_menus' ) );
	}

	/**
	 * Add top-level Snapsay menu and submenu links into the SPA routes.
	 *
	 * @return void
	 */
	public function register_menus(): void {
		$moderate_cap = current_user_can( CapabilityManager::CAP_MODERATE ) ? CapabilityManager::CAP_MODERATE : 'moderate_comments';
		$manage_cap   = current_user_can( CapabilityManager::CAP_MANAGE ) ? CapabilityManager::CAP_MANAGE : 'manage_options';

		$icon_svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="2"/><circle cx="12" cy="12" r="3"/><path d="M8 5l1.5-2h5L16 5"/></svg>';
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$icon_uri = 'data:image/svg+xml;base64,' . base64_encode( $icon_svg );

		$this->hook_suffix = (string) add_menu_page(
			__( 'Snapsay Media Moderation', 'snapsay' ),
			__( 'Snapsay', 'snapsay' ),
			$moderate_cap,
			self::MENU_SLUG,
			array( $this, 'render_page' ),
			$icon_uri,
			26
		);

		add_submenu_page(
			self::MENU_SLUG,
			__( 'Moderation Inbox', 'snapsay' ),
			__( 'Moderation', 'snapsay' ),
			$moderate_cap,
			self::MENU_SLUG,
			array( $this, 'render_page' )
		);

		if ( current_user_can( $manage_cap ) ) {
			global $submenu;
			if ( is_array( $submenu ) && isset( $submenu[ self::MENU_SLUG ] ) && is_array( $submenu[ self::MENU_SLUG ] ) ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standard WP SPA hash submenu links.
				$submenu[ self::MENU_SLUG ][] = array(
					__( 'Settings', 'snapsay' ),
					$manage_cap,
					'admin.php?page=' . self::MENU_SLUG . '#/settings',
				);
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Standard WP SPA hash submenu links.
				$submenu[ self::MENU_SLUG ][] = array(
					__( 'Health & Tools', 'snapsay' ),
					$manage_cap,
					'admin.php?page=' . self::MENU_SLUG . '#/health',
				);
			}
		}
	}

	/**
	 * Return the top-level menu hook suffix.
	 *
	 * @return string
	 */
	public function hook_suffix(): string {
		return $this->hook_suffix;
	}

	/**
	 * Output the React SPA mount root.
	 *
	 * @return void
	 */
	public function render_page(): void {
		echo '<div class="wrap"><hr class="wp-header-end" /><div id="snapsay-admin-root"></div></div>';
	}
}
