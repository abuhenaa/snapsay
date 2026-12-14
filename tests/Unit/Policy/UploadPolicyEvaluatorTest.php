<?php
/**
 * Unit tests for UploadPolicyEvaluator combination rules and Free policy providers.
 *
 * @package Snapsay\Tests\Unit\Policy
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Policy;

use Brain\Monkey\Functions;
use Snapsay\Contracts\SettingsServiceInterface;
use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Policy\DTO\MediaLimits;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;
use Snapsay\Policy\Providers\CommentsOpenPolicy;
use Snapsay\Policy\Providers\GuestPolicy;
use Snapsay\Policy\UploadPolicyEvaluator;
use Snapsay\Tests\TestCase;

final class UploadPolicyEvaluatorTest extends TestCase {

	public function test_all_abstain_denies_by_default(): void {
		$evaluator = new UploadPolicyEvaluator();
		$evaluator->register( $this->make_provider( 'p1', 10, PolicyDecision::abstain() ) );

		$decision = $evaluator->evaluate( new UploadContext( 1, null, 'post', 10 ) );

		$this->assertTrue( $decision->is_denied() );
		$this->assertSame( 'snapsay_policy_denied', $decision->deny_code );
	}

	public function test_any_deny_wins_even_when_others_allow(): void {
		$evaluator = new UploadPolicyEvaluator();
		$evaluator->register( $this->make_provider( 'allow1', 10, PolicyDecision::allow( new MediaLimits() ) ) );
		$evaluator->register( $this->make_provider( 'deny1', 20, PolicyDecision::deny( 'snapsay_verified_owner_required', 'Buyers only.' ) ) );
		$evaluator->register( $this->make_provider( 'allow2', 30, PolicyDecision::allow( new MediaLimits() ) ) );

		$decision = $evaluator->evaluate( new UploadContext( 5, null, 'post', 42 ) );

		$this->assertTrue( $decision->is_denied() );
		$this->assertSame( 'snapsay_verified_owner_required', $decision->deny_code );
	}

	public function test_limits_merge_by_min_and_force_moderation_is_ored(): void {
		$evaluator = new UploadPolicyEvaluator();
		$evaluator->register(
			$this->make_provider(
				'base',
				10,
				PolicyDecision::allow(
					new MediaLimits(
						max_total_items: 6,
						max_images: 5,
						max_image_bytes: 10485760,
						max_video_duration_ms: 60000,
						allow_video_record: true
					),
					false
				)
			)
		);
		$evaluator->register(
			$this->make_provider(
				'strict',
				20,
				PolicyDecision::allow(
					new MediaLimits(
						max_total_items: 3,
						max_images: 2,
						max_image_bytes: 2097152,
						max_video_duration_ms: 30000,
						allow_video_record: false
					),
					true
				)
			)
		);

		$decision = $evaluator->evaluate( new UploadContext( 5, null, 'post', 42 ) );

		$this->assertTrue( $decision->is_allowed() );
		$this->assertTrue( $decision->force_moderation );
		$this->assertNotNull( $decision->limits );
		$this->assertSame( 3, $decision->limits->max_total_items );
		$this->assertSame( 2, $decision->limits->max_images );
		$this->assertSame( 2097152, $decision->limits->max_image_bytes );
		$this->assertSame( 30000, $decision->limits->max_video_duration_ms );
		$this->assertFalse( $decision->limits->allow_video_record );
	}

	public function test_size_and_duration_enforced_against_merged_limits(): void {
		$evaluator = new UploadPolicyEvaluator();
		$evaluator->register(
			$this->make_provider(
				'base',
				10,
				PolicyDecision::allow(
					new MediaLimits(
						max_image_bytes: 1000000,
						max_audio_duration_ms: 10000
					)
				)
			)
		);

		$too_big = $evaluator->evaluate( new UploadContext( 1, null, 'post', 10, 'image', 2000000, null, 'session', 'upload' ) );
		$this->assertTrue( $too_big->is_denied() );
		$this->assertSame( 'snapsay_file_too_large', $too_big->deny_code );

		// Within 2s stop-latency grace (11500 <= 10000 + 2000) passes.
		$within_grace = $evaluator->evaluate( new UploadContext( 1, null, 'post', 10, 'audio', 50000, 11500, 'complete', 'recording' ) );
		$this->assertTrue( $within_grace->is_allowed() );

		// Exceeds 10000 + 2000 grace -> denied.
		$too_long = $evaluator->evaluate( new UploadContext( 1, null, 'post', 10, 'audio', 50000, 13000, 'complete', 'recording' ) );
		$this->assertTrue( $too_long->is_denied() );
		$this->assertSame( 'snapsay_duration_exceeded', $too_long->deny_code );
	}

	public function test_guest_policy_and_comments_open_policy(): void {
		$settings_disabled = $this->make_settings( array( 'allow_guests' => false ) );
		$guest_disabled    = new GuestPolicy( $settings_disabled );
		$guest_ctx         = new UploadContext( 0, 'abc', 'post', 10 );

		$denied = $guest_disabled->evaluate( $guest_ctx );
		$this->assertTrue( $denied->is_denied() );
		$this->assertSame( 'snapsay_login_required', $denied->deny_code );

		$settings_enabled = $this->make_settings( array( 'allow_guests' => true ) );
		$guest_enabled    = new GuestPolicy( $settings_enabled );
		$allowed          = $guest_enabled->evaluate( $guest_ctx );
		$this->assertTrue( $allowed->is_allowed() );
		$this->assertTrue( $allowed->force_moderation );

		Functions\when( 'comments_open' )->justReturn( false );
		$comments_policy = new CommentsOpenPolicy();
		$closed          = $comments_policy->evaluate( new UploadContext( 1, null, 'post', 10 ) );
		$this->assertTrue( $closed->is_denied() );
		$this->assertSame( 'snapsay_comments_closed', $closed->deny_code );
	}

	/**
	 * Build an inline test policy provider.
	 *
	 * @param string         $id       Provider ID.
	 * @param int            $priority Priority.
	 * @param PolicyDecision $decision Fixed decision.
	 * @return UploadPolicyProviderInterface
	 */
	private function make_provider( string $id, int $priority, PolicyDecision $decision ): UploadPolicyProviderInterface {
		return new class( $id, $priority, $decision ) implements UploadPolicyProviderInterface {
			public function __construct(
				private readonly string $id,
				private readonly int $priority,
				private readonly PolicyDecision $decision
			) {}

			public function id(): string {
				return $this->id;
			}

			public function priority(): int {
				return $this->priority;
			}

			public function evaluate( UploadContext $ctx ): PolicyDecision {
				return $this->decision;
			}
		};
	}

	/**
	 * Build an in-memory SettingsServiceInterface stub.
	 *
	 * @param array<string, mixed> $values Settings map.
	 * @return SettingsServiceInterface
	 */
	private function make_settings( array $values ): SettingsServiceInterface {
		return new class( $values ) implements SettingsServiceInterface {
			/**
			 * Constructor.
			 *
			 * @param array<string, mixed> $values Settings map.
			 */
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
