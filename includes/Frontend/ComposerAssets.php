<?php
/**
 * Enqueues the tiny (< 1.5 KB) lazy loader module and base display stylesheet on demand.
 *
 * Zero Preact/composer JS is downloaded until a visitor interacts with a comment form or gallery.
 *
 * @package Snapsay\Frontend
 */

declare(strict_types=1);

namespace Snapsay\Frontend;

use Snapsay\Core\Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ComposerAssets {

	public const LOADER_HANDLE = 'snapsay-composer-loader';
	public const STYLE_HANDLE  = 'snapsay-display';

	/**
	 * Whether the loader script has already been enqueued on this request.
	 *
	 * @var bool
	 */
	private bool $enqueued = false;

	/**
	 * Constructor.
	 *
	 * @param ComposerConfigService $config Config & i18n service.
	 */
	public function __construct(
		private readonly ComposerConfigService $config
	) {}

	/**
	 * Register WordPress hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'script_loader_tag', array( $this, 'mark_as_module' ), 10, 2 );
		add_filter( Hooks::RENDER_MEDIA_HTML, array( $this, 'enqueue_for_gallery' ), 5, 1 );
	}

	/**
	 * Enqueue the tiny lazy loader + display stylesheet for a comment/review form context.
	 *
	 * @param string $context_type Context type ('post').
	 * @param int    $context_id   Context ID.
	 * @return void
	 */
	public function enqueue( string $context_type = 'post', int $context_id = 0 ): void {
		if ( ! defined( 'SNAPSAY_DIR' ) || ! defined( 'SNAPSAY_URL' ) || ! defined( 'SNAPSAY_VERSION' ) ) {
			return;
		}

		if ( ! $this->enqueued ) {
			$this->enqueued = true;

			if ( is_file( SNAPSAY_DIR . 'build/composer/display.css' ) ) {
				wp_enqueue_style( self::STYLE_HANDLE, SNAPSAY_URL . 'build/composer/display.css', array(), SNAPSAY_VERSION );
			}

			if ( is_file( SNAPSAY_DIR . 'build/composer/loader.js' ) ) {
				wp_enqueue_script(
					self::LOADER_HANDLE,
					SNAPSAY_URL . 'build/composer/loader.js',
					array(),
					SNAPSAY_VERSION,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);

				$config_json = wp_json_encode(
					array(
						'i18n' => $this->config->localized_strings(),
					)
				);
				if ( is_string( $config_json ) ) {
					wp_add_inline_script(
						self::LOADER_HANDLE,
						'window.snapsayConfig = Object.assign(window.snapsayConfig || {}, ' . $config_json . ');',
						'before'
					);
				}
			}
		}

		if ( $context_id > 0 ) {
			do_action( Hooks::COMPOSER_ENQUEUE_SCRIPTS, $context_type, $context_id );
		}
	}

	/**
	 * Ensure the lazy loader is present when public galleries render (enables lightbox & voice player even when comments are closed).
	 *
	 * @param mixed $html Rendered gallery HTML.
	 * @return mixed
	 */
	public function enqueue_for_gallery( mixed $html ): mixed {
		if ( is_string( $html ) && '' !== $html ) {
			$this->enqueue( 'post', 0 );
		}

		return $html;
	}

	/**
	 * Output type="module" on the Snapsay lazy loader script tag (never on prepended inline scripts).
	 *
	 * @param mixed  $tag    HTML script tag (may include prepended inline/translation script tags).
	 * @param string $handle Script handle.
	 * @return mixed
	 */
	public function mark_as_module( mixed $tag, string $handle ): mixed {
		if ( self::LOADER_HANDLE !== $handle || ! is_string( $tag ) ) {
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
