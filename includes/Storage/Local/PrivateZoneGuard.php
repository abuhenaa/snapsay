<?php
/**
 * Directory resolution and web-server hardening for Local Public & Private zones.
 *
 * @package Snapsay\Storage\Local
 */

declare(strict_types=1);

namespace Snapsay\Storage\Local;

use Snapsay\Storage\Zone;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PrivateZoneGuard {

	public const SUFFIX_OPTION = 'snapsay_private_dir_suffix';

	/**
	 * Resolve the absolute root directory for a local storage zone.
	 *
	 * @param Zone $zone Storage zone.
	 * @return string Absolute path without trailing slash.
	 */
	public function zone_dir( Zone $zone ): string {
		if ( Zone::Private === $zone && defined( 'SNAPSAY_PRIVATE_DIR' ) && is_string( SNAPSAY_PRIVATE_DIR ) && '' !== SNAPSAY_PRIVATE_DIR ) {
			return rtrim( SNAPSAY_PRIVATE_DIR, '/\\' );
		}

		$uploads = wp_upload_dir();
		$basedir = rtrim( $uploads['basedir'], '/\\' );

		if ( Zone::Public === $zone ) {
			return $basedir . '/snapsay';
		}

		return $basedir . '/snapsay-private-' . $this->private_suffix();
	}

	/**
	 * Resolve the base HTTP URL for the Public zone.
	 *
	 * @return string Base URL without trailing slash.
	 */
	public function public_base_url(): string {
		$uploads = wp_upload_dir();
		return rtrim( $uploads['baseurl'], '/\\' ) . '/snapsay';
	}

	/**
	 * Ensure the zone directory exists and has web-server hardening files in place.
	 *
	 * @param Zone $zone Storage zone.
	 * @return string Absolute zone directory path.
	 */
	public function ensure_zone_hardened( Zone $zone ): string {
		$dir = $this->zone_dir( $zone );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$index_file = $dir . '/index.php';
		if ( ! file_exists( $index_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
		}

		$htaccess = $dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = Zone::Private === $zone ? $this->private_htaccess_rules() : $this->public_htaccess_rules();
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $htaccess, $rules );
		}

		if ( Zone::Private === $zone ) {
			$web_config = $dir . '/web.config';
			if ( ! file_exists( $web_config ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
				@file_put_contents( $web_config, $this->private_web_config() );
			}
		}

		return $dir;
	}

	/**
	 * Ensure the private tmp/ directory exists for resumable chunk uploads.
	 *
	 * @return string Absolute path without trailing slash.
	 */
	public function ensure_temp_dir(): string {
		$dir = $this->ensure_zone_hardened( Zone::Private ) . '/tmp';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		$index_file = $dir . '/index.php';
		if ( ! file_exists( $index_file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			@file_put_contents( $index_file, "<?php\n// Silence is golden.\n" );
		}

		return $dir;
	}

	/**
	 * Return or generate the per-blog 12-char random private directory suffix.
	 *
	 * @return string
	 */
	public function private_suffix(): string {
		$suffix = get_option( self::SUFFIX_OPTION, '' );
		if ( is_string( $suffix ) && 1 === preg_match( '/^[a-f0-9]{12}$/', $suffix ) ) {
			return $suffix;
		}

		$suffix = bin2hex( random_bytes( 6 ) );
		update_option( self::SUFFIX_OPTION, $suffix, false );

		return $suffix;
	}

	/**
	 * Apache / LiteSpeed rules blocking all direct HTTP access to Private zone.
	 *
	 * @return string
	 */
	private function private_htaccess_rules(): string {
		return implode(
			"\n",
			array(
				'Options -Indexes',
				'<IfModule mod_authz_core.c>',
				'  Require all denied',
				'</IfModule>',
				'<IfModule !mod_authz_core.c>',
				'  Order allow,deny',
				'  Deny from all',
				'</IfModule>',
				'<FilesMatch "\.(php|phtml|phar|php[0-9]|cgi|pl|sh)$">',
				'  SetHandler none',
				'</FilesMatch>',
				'',
			)
		);
	}

	/**
	 * Apache / LiteSpeed rules disabling script execution and content sniffing in Public zone.
	 *
	 * @return string
	 */
	private function public_htaccess_rules(): string {
		return implode(
			"\n",
			array(
				'Options -Indexes',
				'<IfModule mod_headers.c>',
				'  Header set X-Content-Type-Options "nosniff"',
				'</IfModule>',
				'<FilesMatch "\.(php|phtml|phar|php[0-9]|cgi|pl|sh|svg|html|htm)$">',
				'  <IfModule mod_authz_core.c>',
				'    Require all denied',
				'  </IfModule>',
				'  <IfModule !mod_authz_core.c>',
				'    Order allow,deny',
				'    Deny from all',
				'  </IfModule>',
				'</FilesMatch>',
				'',
			)
		);
	}

	/**
	 * IIS web.config blocking all direct HTTP access to Private zone.
	 *
	 * @return string
	 */
	private function private_web_config(): string {
		return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";
	}
}
