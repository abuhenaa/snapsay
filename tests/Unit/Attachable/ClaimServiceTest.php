<?php
/**
 * Unit tests for ClaimService (validation, atomic CAS, double-claim conflict) and CommentClaimHandler.
 *
 * @package Snapsay\Tests\Unit\Attachable
 */

declare(strict_types=1);

namespace Snapsay\Tests\Unit\Attachable;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Snapsay\Attachable\ClaimService;
use Snapsay\Attachable\Comment\CommentClaimHandler;
use Snapsay\Attachable\DTO\AttachableRef;
use Snapsay\Contracts\EventLoggerInterface;
use Snapsay\Contracts\MediaLifecycleServiceInterface;
use Snapsay\Contracts\TransactionManagerInterface;
use Snapsay\Contracts\UploadPolicyProviderInterface;
use Snapsay\Core\Exceptions\DomainValidationException;
use Snapsay\Core\Exceptions\InvalidTokenException;
use Snapsay\Core\Hooks;
use Snapsay\Database\PostCommitQueue;
use Snapsay\Media\DTO\MediaView;
use Snapsay\Media\DTO\OwnerIdentity;
use Snapsay\Media\MediaRepository;
use Snapsay\Policy\DTO\MediaLimits;
use Snapsay\Policy\DTO\PolicyDecision;
use Snapsay\Policy\DTO\UploadContext;
use Snapsay\Policy\UploadPolicyEvaluator;
use Snapsay\Storage\Zone;
use Snapsay\Upload\TokenService;
use Snapsay\Tests\TestCase;

final class ClaimServiceTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_salt' )->justReturn( 'claim-test-salt-123456' );
		Functions\when( 'wp_json_encode' )->alias( static fn( mixed $d ): string|false => json_encode( $d ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $s ): string => trim( strip_tags( $s ) ) );
	}

	public function test_prepare_and_atomic_claim_succeeds_and_triggers_post_commit(): void {
		$tokens = new TokenService();
		$owner  = new OwnerIdentity( 7, null );
		$uuid   = 'a1b2c3d4-1111-4111-8111-111111111111';
		$media  = $this->make_media( 10, $uuid, 'image', 7, 42 );
		$token  = $tokens->create_claim_token( $uuid, 'post', 42, $owner->binding_key(), 3600 );

		$repo = $this->make_media_repo( array( $media ), 1 );
		$tx   = $this->make_tx();

		$lifecycle_called = array();
		$lifecycle        = new class( $lifecycle_called ) implements MediaLifecycleServiceInterface {
			/** @var array<int, string> */
			public array $calls;
			/**
			 * Constructor.
			 *
			 * @param array<int, string> $calls Capture buffer.
			 */
			public function __construct( array &$calls ) {
				$this->calls = &$calls;
			}
			public function attachable_changed( string $type, int $id ): void {
				$this->calls[] = $type . ':' . $id;
			}
			public function context_changed( string $context_type, int $context_id ): void {}
			public function attachable_deleted( string $type, int $id ): void {}
			public function desired_zone( MediaView $media ): Zone {
				return Zone::Private;
			}
		};

		$events = $this->make_events();
		$service = new ClaimService( $repo, $tokens, $this->allow_policy(), $tx, $events, $lifecycle );

		$batch = $service->prepare(
			array(
				array(
					'token'      => $token,
					'alt_text'   => 'Clean front photo',
					'sort_order' => 0,
				),
			),
			$owner,
			'post',
			42
		);

		$this->assertNotNull( $batch );
		$this->assertCount( 1, $batch->items );
		$this->assertSame( 'Clean front photo', $batch->items[0]->alt_text );

		$ref = new AttachableRef( 'comment', 99, 'post', 42, 7 );
		Actions\expectDone( Hooks::MEDIA_ATTACHED )->once();

		$service->claim( $batch, $ref );

		$this->assertSame( array( 'comment:99' ), $lifecycle_called );
		$this->assertContains( 'attached', $events->logged );
	}

	public function test_double_claim_race_rolls_back_and_throws_409(): void {
		$tokens = new TokenService();
		$owner  = new OwnerIdentity( 7, null );
		$uuid   = 'a1b2c3d4-2222-4222-8222-222222222222';
		$media  = $this->make_media( 11, $uuid, 'image', 7, 42 );
		$token  = $tokens->create_claim_token( $uuid, 'post', 42, $owner->binding_key(), 3600 );

		// Simulate lost CAS race: claim() returns 0 instead of 1.
		$repo   = $this->make_media_repo( array( $media ), 0 );
		$tx     = $this->make_tx();
		$events = $this->make_events();

		$lifecycle = new class() implements MediaLifecycleServiceInterface {
			public bool $called = false;
			public function attachable_changed( string $type, int $id ): void {
				$this->called = true;
			}
			public function context_changed( string $context_type, int $context_id ): void {}
			public function attachable_deleted( string $type, int $id ): void {}
			public function desired_zone( MediaView $media ): Zone {
				return Zone::Private;
			}
		};

		$service = new ClaimService( $repo, $tokens, $this->allow_policy(), $tx, $events, $lifecycle );
		$batch   = $service->prepare( array( array( 'token' => $token ) ), $owner, 'post', 42 );
		$this->assertNotNull( $batch );

		try {
			$service->claim( $batch, new AttachableRef( 'comment', 100, 'post', 42, 7 ) );
			$this->fail( 'Expected 409 claim conflict exception.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 409, $e->http_status );
			$this->assertSame( 'snapsay_claim_conflict', $e->error_code );
		}

		$this->assertFalse( $lifecycle->called, 'Post-commit lifecycle must NOT run on rolled-back claim.' );
		$this->assertContains( 'claim_mismatch', $events->logged );
	}

	public function test_prepare_rejects_wrong_context_duplicate_uuid_and_recording_limit(): void {
		$tokens  = new TokenService();
		$owner   = new OwnerIdentity( 7, null );
		$audio1  = $this->make_media( 21, '11111111-1111-4111-8111-111111111111', 'audio', 7, 42 );
		$video1  = $this->make_media( 22, '22222222-2222-4222-8222-222222222222', 'video', 7, 42 );
		$tok_a1  = $tokens->create_claim_token( $audio1->uuid, 'post', 42, $owner->binding_key(), 3600 );
		$tok_v1  = $tokens->create_claim_token( $video1->uuid, 'post', 42, $owner->binding_key(), 3600 );
		$service = new ClaimService(
			$this->make_media_repo( array( $audio1, $video1 ), 1 ),
			$tokens,
			$this->allow_policy(),
			$this->make_tx(),
			$this->make_events(),
			new class() implements MediaLifecycleServiceInterface {
				public function attachable_changed( string $type, int $id ): void {}
				public function context_changed( string $context_type, int $context_id ): void {}
				public function attachable_deleted( string $type, int $id ): void {}
				public function desired_zone( MediaView $media ): Zone {
					return Zone::Private;
				}
			}
		);

		// Wrong post context -> 403 InvalidTokenException.
		try {
			$service->prepare( array( array( 'token' => $tok_a1 ) ), $owner, 'post', 999 );
			$this->fail( 'Expected context mismatch.' );
		} catch ( InvalidTokenException $e ) {
			$this->assertSame( 'snapsay_claim_context_mismatch', $e->error_code );
		}

		// Duplicate UUID -> 422 snapsay_duplicate_attachment.
		try {
			$service->prepare( array( array( 'token' => $tok_a1 ), array( 'token' => $tok_a1 ) ), $owner, 'post', 42 );
			$this->fail( 'Expected duplicate attachment rejection.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_duplicate_attachment', $e->error_code );
		}

		// 1 audio + 1 video exceeds default max_recordings_per_comment=1 -> 422.
		try {
			$service->prepare( array( array( 'token' => $tok_a1 ), array( 'token' => $tok_v1 ) ), $owner, 'post', 42 );
			$this->fail( 'Expected recording count rejection.' );
		} catch ( DomainValidationException $e ) {
			$this->assertSame( 'snapsay_too_many_recordings', $e->error_code );
		}
	}

	public function test_sync_media_kinds_meta_computes_exact_bitmask(): void {
		$saved = null;
		Functions\when( 'update_comment_meta' )->alias(
			static function ( int $id, string $key, mixed $val ) use ( &$saved ): bool {
				$saved = array( $id, $key, $val );
				return true;
			}
		);
		Functions\when( 'clean_comment_cache' )->justReturn( true );

		$img = $this->make_media( 1, '11111111-1111-4111-8111-111111111111', 'image', 1, 10 );
		$vid = $this->make_media( 2, '22222222-2222-4222-8222-222222222222', 'video', 1, 10 );

		CommentClaimHandler::sync_media_kinds_meta( 55, array( $img, $vid ) );

		// image(1) | video(4) = 5.
		$this->assertSame( array( 55, CommentClaimHandler::META_KINDS, 5 ), $saved );
	}

	private function make_media( int $id, string $uuid, string $kind, int $user_id, int $context_id ): MediaView {
		$now = gmdate( 'Y-m-d H:i:s' );
		return new MediaView(
			id: $id,
			uuid: $uuid,
			upload_session_id: 1,
			attachable_type: '',
			attachable_id: 0,
			context_type: 'post',
			context_id: $context_id,
			owner_user_id: $user_id,
			owner_guest_hash: null,
			kind: $kind,
			source: 'upload',
			mime_type: 'image' === $kind ? 'image/jpeg' : ( 'audio' === $kind ? 'audio/webm' : 'video/mp4' ),
			file_ext: 'image' === $kind ? 'jpg' : ( 'audio' === $kind ? 'webm' : 'mp4' ),
			size_bytes: 1024,
			duration_ms: 'image' === $kind ? null : 5000,
			width: 'image' === $kind ? 800 : null,
			height: 'image' === $kind ? 600 : null,
			alt_text: null,
			checksum_sha256: str_repeat( 'a', 64 ),
			storage_driver: 'local',
			storage_zone: Zone::Private,
			storage_key: '2026/12/' . $uuid . '/original.jpg',
			status: 'staged',
			is_hidden: false,
			hidden_reason: null,
			variants_state: 'ready',
			sort_order: 0,
			meta: array(),
			expires_at: gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			attached_at: null,
			created_at: $now,
			updated_at: $now
		);
	}

	/**
	 * @param array<int, MediaView> $items
	 */
	private function make_media_repo( array $items, int $claim_result ): MediaRepository {
		return new class( $items, $claim_result ) extends MediaRepository {
			/** @param array<int, MediaView> $items */
			public function __construct(
				private array $items,
				private int $claim_result
			) {}
			public function find_by_uuid( string $uuid ): ?MediaView {
				foreach ( $this->items as $item ) {
					if ( $item->uuid === $uuid ) {
						return $item;
					}
				}
				return null;
			}
			public function claim( array $items, AttachableRef $ref, OwnerIdentity $owner ): int {
				return $this->claim_result;
			}
			public function find_for_attachable( string $type, int $id ): array {
				return $this->items;
			}
		};
	}

	private function allow_policy(): UploadPolicyEvaluator {
		$evaluator = new UploadPolicyEvaluator();
		$evaluator->register(
			new class() implements UploadPolicyProviderInterface {
				public function id(): string {
					return 'allow';
				}
				public function priority(): int {
					return 10;
				}
				public function evaluate( UploadContext $ctx ): PolicyDecision {
					return PolicyDecision::allow( new MediaLimits() );
				}
			}
		);
		return $evaluator;
	}

	private function make_tx(): TransactionManagerInterface {
		return new class() implements TransactionManagerInterface {
			private PostCommitQueue $queue;
			public function __construct() {
				$this->queue = new PostCommitQueue();
			}
			public function run( callable $callback ): mixed {
				try {
					$result = $callback();
					$this->queue->flush();
					return $result;
				} catch ( \Throwable $e ) {
					$this->queue->clear();
					throw $e;
				}
			}
			public function in_transaction(): bool {
				return false;
			}
			public function post_commit(): PostCommitQueue {
				return $this->queue;
			}
		};
	}

	private function make_events(): EventLoggerInterface {
		return new class() implements EventLoggerInterface {
			/** @var array<int, string> */
			public array $logged = array();
			public function log( string $entity_type, int $entity_id, string $event_type, string $actor_type = 'system', int $actor_id = 0, array $context = array() ): int {
				$this->logged[] = $event_type;
				return count( $this->logged );
			}
		};
	}
}
