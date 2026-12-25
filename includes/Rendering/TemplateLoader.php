<?php
/**
 * Theme-overridable template loader (yourtheme/snapsay/{name}.php overrides plugins/snapsay/templates/{name}.php).
 *
 * @package Snapsay\Rendering
 */

declare(strict_types=1);

namespace Snapsay\Rendering;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class TemplateLoader {

	/**
	 * Constructor.
	 *
	 * @param string $templates_dir Absolute plugin templates directory (no trailing slash).
	 */
	public function __construct(
		private readonly string $templates_dir
	) {}

	/**
	 * Resolve a template file (theme override first, then plugin default).
	 *
	 * @param string $name Template name without extension (e.g., 'media-gallery').
	 * @return string Absolute path or '' when not found.
	 */
	public function locate( string $name ): string {
		$name = (string) preg_replace( '/[^a-z0-9_-]/', '', strtolower( $name ) );
		if ( '' === $name ) {
			return '';
		}

		$theme_file = locate_template( 'snapsay/' . $name . '.php' );
		if ( '' !== $theme_file ) {
			return $theme_file;
		}

		$plugin_file = rtrim( $this->templates_dir, '/\\' ) . '/' . $name . '.php';

		return is_file( $plugin_file ) ? $plugin_file : '';
	}

	/**
	 * Render a template to a string.
	 *
	 * @param string               $name Template name.
	 * @param array<string, mixed> $args Variables exposed to the template as $args.
	 * @return string
	 */
	public function render( string $name, array $args = array() ): string {
		$file = $this->locate( $name );
		if ( '' === $file ) {
			return '';
		}

		ob_start();
		( static function ( string $snapsay_template_file, array $args ): void {
			include $snapsay_template_file;
		} )( $file, $args );

		return (string) ob_get_clean();
	}
}
