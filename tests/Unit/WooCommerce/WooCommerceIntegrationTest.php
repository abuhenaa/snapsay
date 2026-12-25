<?php
/**
 * Unit tests for WooCommerce VerifiedOwnerPolicy and ReviewMediaFilter.
 *
 * @package Snapsay\Tests\Unit\WooCommerce
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\WooCommerce;

use Brain\Monkey\Functions;
use Snapsay\Attachable\Comment\CommentClaimHandler;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Policy\DTO\UploadContext;
use Snapsay\WooCommerce\ReviewMediaFilter;
use Snapsay\WooCommerce\VerifiedOwnerPolicy;
use Snapsay\Tests\TestCase;

final class WooCommerceIntegrationTest extends TestCase {

	protected function tearDown(): void {
		unset( $_GET[ ReviewMediaFilter::QUERY_VAR ] );
		parent::tearDown();
	}

	public function test_verified_owner_policy_blocks_guests_and_non_buyers_and_allows_buyers(): void {
		$settings = new class() implements SettingsServiceInterface {
			public bool $only = true;
			public function all(): array {
				return array( 'woo_verified_owners_only' => $this->only );
			}
			public function get( string $key, mixed $default = null ): mixed {
				return 'woo_verified_owners_only' === $key ? $this->only : $default;
			}
			public function update( array $values ): array {
				return $values;
			}
		};

		Functions\when( 'get_post_type' )->alias( static fn( int $id ): string => 50 === $id ? 'product' : 'post' );

		$policy = new VerifiedOwnerPolicy( $settings );

		// Regular blog post -> abstains.
		$this->assertTrue( $policy->evaluate( new UploadContext( 0, 'g', 'post', 10 ) )->is_abstain() );

		// Product review by guest when verified-only is ON -> denied.
		$guest_denied = $policy->evaluate( new UploadContext( 0, 'g', 'post', 50 ) );
		$this->assertTrue( $guest_denied->is_denied() );
		$this->assertSame( 'snapsay_verified_owner_required', $guest_denied->deny_code );

		// Non-buyer logged-in user -> denied.
		Functions\when( 'wc_customer_bought_product' )->alias(
			static fn( string $email, int $user_id, int $product_id ): bool => 99 === $user_id && 50 === $product_id
		);

		$non_buyer = $policy->evaluate( new UploadContext( 12, null, 'post', 50 ) );
		$this->assertTrue( $non_buyer->is_denied() );
		$this->assertSame( 'snapsay_verified_owner_required', $non_buyer->deny_code );

		// Verified buyer -> abstains (passes to remaining policies).
		$buyer = $policy->evaluate( new UploadContext( 99, null, 'post', 50 ) );
		$this->assertTrue( $buyer->is_abstain() );

		// Setting turned OFF -> abstains for everyone.
		$settings->only = false;
		$this->assertTrue( $policy->evaluate( new UploadContext( 0, 'g', 'post', 50 ) )->is_abstain() );
	}

	public function test_review_media_filter_maps_bitmasks_and_renders_pills(): void {
		Functions\when( 'sanitize_key' )->alias( static fn( string $k ): string => strtolower( preg_replace( '/[^a-z0-9_-]/i', '', $k ) ?? '' ) );
		Functions\when( 'wp_unslash' )->alias( static fn( mixed $v ): mixed => $v );
		Functions\when( 'remove_query_arg' )->alias( static fn( string $k, string $u ): string => $u );
		Functions\when( 'add_query_arg' )->alias( static fn( string $k, string $v, string $u ): string => $u . '?' . $k . '=' . $v );

		$filter = new ReviewMediaFilter();

		$this->assertSame( array( 1, 3, 5, 7 ), $filter->masks_for( 'photos' ) );
		$this->assertSame( array( 2, 3, 6, 7 ), $filter->masks_for( 'voice' ) );
		$this->assertSame( array( 4, 5, 6, 7 ), $filter->masks_for( 'video' ) );
		$this->assertSame( array(), $filter->masks_for( 'invalid' ) );

		$_GET[ ReviewMediaFilter::QUERY_VAR ] = 'photos';
		$this->assertSame( 'photos', $filter->active_filter() );

		// Mock wpdb for counts_for_product() and verify filter pill HTML.
		$GLOBALS['wpdb'] = new class() {
			public string $comments    = 'wp_comments';
			public string $commentmeta = 'wp_commentmeta';
			public function prepare( string $sql, mixed ...$args ): string {
				return $sql;
			}
			/** @return array<string, int> */
			public function get_row( string $sql, string $output = 'ARRAY_A' ): array {
				return array(
					'all_count'    => 12,
					'photos_count' => 4,
					'voice_count'  => 2,
					'video_count'  => 0,
				);
			}
		};

		try {
			$html = $filter->render_filter_bar( 50, 'https://example.com/product/mug/' );
			$this->assertStringContainsString( 'All reviews (12)', $html );
			$this->assertStringContainsString( 'With photos (4)', $html );
			$this->assertStringContainsString( 'With voice (2)', $html );
			$this->assertStringNotContainsString( 'With video', $html );
			$this->assertStringContainsString( 'aria-current="true"', $html );
			$this->assertSame( '_snapsay_media_kinds', CommentClaimHandler::META_KINDS );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}
}
