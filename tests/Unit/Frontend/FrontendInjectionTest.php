<?php
/**
 * Unit tests for Frontend ComposerConfigService, ComposerAssets, and FormFieldInjector.
 *
 * @package Snapsay\Tests\Unit\Frontend
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Frontend;

use Brain\Monkey\Functions;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Frontend\ComposerAssets;
use Snapsay\Frontend\ComposerConfigService;
use Snapsay\Frontend\FormFieldInjector;
use Snapsay\Tests\TestCase;

final class FrontendInjectionTest extends TestCase {

	public function test_logged_out_shell_contains_zero_nonce_and_logged_in_emits_nonce(): void {
		$settings = $this->make_settings(
			array(
				'enabled_post_types'  => array( 'post', 'product' ),
				'enable_images'       => true,
				'enable_audio_upload' => true,
				'enable_video_record' => true,
			)
		);

		Functions\when( 'rest_url' )->justReturn( 'https://example.com/wp-json/snapsay/v1' );
		Functions\when( 'untrailingslashit' )->alias( static fn( string $s ): string => rtrim( $s, '/' ) );
		Functions\when( 'admin_url' )->justReturn( 'https://example.com/wp-admin/admin-ajax.php' );

		$config = new ComposerConfigService( $settings );

		// Logged-out visitor -> zero nonce (100% full-page cache safe).
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$logged_out_attrs = $config->shell_attributes( 'post', 42 );
		$this->assertArrayNotHasKey( 'data-snapsay-rest-nonce', $logged_out_attrs );
		$this->assertSame( 'post', $logged_out_attrs['data-snapsay-context-type'] );
		$this->assertSame( '42', $logged_out_attrs['data-snapsay-context-id'] );

		// Logged-in user -> emits wp_rest nonce.
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce_12345' );
		$logged_in_attrs = $config->shell_attributes( 'post', 42 );
		$this->assertSame( 'nonce_12345', $logged_in_attrs['data-snapsay-rest-nonce'] );
	}

	public function test_form_block_injection_respects_single_mount_guard_and_module_tag(): void {
		$settings = $this->make_settings( array( 'enabled_post_types' => array( 'post' ) ) );
		$config   = new ComposerConfigService( $settings );
		$assets   = new ComposerAssets( $config );
		$injector = new FormFieldInjector( $config, $assets );

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'wp_is_serving_rest_request' )->justReturn( false );

		// Already contains snapsay-composer-shell -> must not duplicate.
		$existing = '<form><div class="snapsay-composer-shell"></div><button>Post</button></form>';
		$this->assertSame( $existing, $injector->inject_into_form_block( $existing, array(), null ) );

		// Module script tag only added for Snapsay loader handle.
		$tag = '<script src="https://example.com/loader.js" id="snapsay-composer-loader-js"></script>';
		$this->assertStringContainsString( 'type="module"', (string) $assets->mark_as_module( $tag, ComposerAssets::LOADER_HANDLE ) );
		$this->assertSame( $tag, $assets->mark_as_module( $tag, 'other-script-handle' ) );
	}

	/**
	 * @param array<string, mixed> $values Settings map.
	 */
	private function make_settings( array $values ): SettingsServiceInterface {
		return new class( $values ) implements SettingsServiceInterface {
			/** @param array<string, mixed> $values */
			public function __construct( private array $values ) {}
			public function all(): array {
				return $this->values;
			}
			public function get( string $key, mixed $default = null ): mixed {
				return $this->values[ $key ] ?? $default;
			}
			public function update( array $values ): array {
				$this->values = array_merge( $this->values, $values );
				return $this->values;
			}
		};
	}
}
