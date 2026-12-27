<?php
/**
 * Enqueues the compiled React Admin SPA strictly on Snapsay admin screens.
 *
 * @package Snapsay\Admin
 */

declare(strict_types=1);

namespace Snapsay\Admin;

use Snapsay\Admin\Menu\AdminMenu;
use Snapsay\Compliance\CapabilityManager;
use Snapsay\Core\Hooks;
use Snapsay\Storage\StorageRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AdminAssets {

	public const SCRIPT_HANDLE = 'snapsay-admin';
	public const STYLE_HANDLE  = 'snapsay-admin';

	/**
	 * Constructor.
	 *
	 * @param AdminMenu       $menu    Admin menu instance.
	 * @param StorageRegistry $storage Storage registry (exposes available drivers).
	 */
	public function __construct(
		private readonly AdminMenu $menu,
		private readonly StorageRegistry $storage
	) {}

	/**
	 * Register WordPress admin_enqueue_scripts hook.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'script_loader_tag', array( $this, 'mark_as_module' ), 10, 2 );
	}

	/**
	 * Enqueue React SPA bundle only on Snapsay screens.
	 *
	 * @param string $hook_suffix Current WP Admin page hook suffix.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $hook_suffix || $hook_suffix !== $this->menu->hook_suffix() ) {
			return;
		}

		if ( ! defined( 'SNAPSAY_DIR' ) || ! defined( 'SNAPSAY_URL' ) || ! defined( 'SNAPSAY_VERSION' ) ) {
			return;
		}

		if ( is_file( SNAPSAY_DIR . 'build/admin/admin.css' ) ) {
			wp_enqueue_style( self::STYLE_HANDLE, SNAPSAY_URL . 'build/admin/admin.css', array(), SNAPSAY_VERSION );
		}

		if ( is_file( SNAPSAY_DIR . 'build/admin/admin.js' ) ) {
			wp_enqueue_script(
				self::SCRIPT_HANDLE,
				SNAPSAY_URL . 'build/admin/admin.js',
				array( 'wp-element', 'react-jsx-runtime', 'wp-i18n', 'wp-api-fetch' ),
				SNAPSAY_VERSION,
				true
			);
			wp_set_script_translations( self::SCRIPT_HANDLE, 'snapsay', SNAPSAY_DIR . 'languages' );

			$post_types = array();
			foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $pt ) {
				if ( post_type_supports( $pt->name, 'comments' ) ) {
					$post_types[] = array(
						'slug'  => $pt->name,
						'label' => $pt->labels->name ?? $pt->name,
					);
				}
			}

			$drivers = array_keys( $this->storage->all() );

			$data = apply_filters(
				Hooks::ADMIN_LOCALIZED_DATA,
				array(
					'version'        => SNAPSAY_VERSION,
					'restBase'       => '/snapsay/v1',
					'canManage'      => current_user_can( CapabilityManager::CAP_MANAGE ) || current_user_can( 'manage_options' ),
					'hasWooCommerce' => class_exists( 'WooCommerce' ),
					'postTypes'      => $post_types,
					'storageDrivers' => $drivers,
					'adminUrl'       => admin_url( 'admin.php?page=' . AdminMenu::MENU_SLUG ),
					'phpUploadMax'   => (string) ini_get( 'upload_max_filesize' ),
					'phpPostMax'     => (string) ini_get( 'post_max_size' ),
				)
			);

			$json = wp_json_encode( $data );
			if ( is_string( $json ) ) {
				$sync_submenu_js = '(function(){var s=document.querySelector("#toplevel_page_snapsay .wp-submenu");if(!s)return;var h=(window.location.hash||"").replace(/^#/,"");var root="/"+(h.split("/").filter(Boolean)[0]||"media");var target=root==="/settings"?"#/settings":(root==="/health"?"#/health":"");s.querySelectorAll("li").forEach(function(li){var a=li.querySelector("a");if(!a)return;var href=a.getAttribute("href")||"";var m=target?href.slice(-target.length)===target:(href.indexOf("#/")===-1&&href.indexOf("page=snapsay")!==-1);li.classList.toggle("current",m);a.classList.toggle("current",m);if(m){a.setAttribute("aria-current","page");}else{a.removeAttribute("aria-current");}});})();';

				wp_add_inline_script(
					self::SCRIPT_HANDLE,
					'window.snapsayAdminConfig = ' . $json . ';' . $sync_submenu_js,
					'before'
				);
			}
		}

		do_action( Hooks::ADMIN_ENQUEUE_SCRIPTS, $hook_suffix );
	}

	/**
	 * Output type="module" on the Vite-compiled admin script tag (never on prepended inline/translation scripts).
	 *
	 * @param mixed  $tag    HTML script tag (may include prepended inline/translation script tags).
	 * @param string $handle Script handle.
	 * @return mixed
	 */
	public function mark_as_module( mixed $tag, string $handle ): mixed {
		if ( self::SCRIPT_HANDLE !== $handle || ! is_string( $tag ) ) {
			return $tag;
		}

		return preg_replace_callback(
			'/<script\b([^>]*\bsrc=[^>]*)>/i',
			static function ( array $matches ): string {
				$attrs = preg_replace( '/\s+type=(["\']).*?\1/i', '', $matches[1] ) ?? $matches[1];
				return '<script type="module"' . $attrs . '>';
			},
			$tag,
			1
		) ?? $tag;
	}
}
